<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Micka17\TypesenseBundle\Messenger\IndexDocumentMessage;
use Micka17\TypesenseBundle\Messenger\IndexDocumentMessageHandler;
use Micka17\TypesenseBundle\Service\FinderService;
use Micka17\TypesenseBundle\Service\SchemaDiffService;
use Micka17\TypesenseBundle\Service\TypesenseClient;
use Micka17\TypesenseBundle\Tests\Fixtures\Availability;
use Micka17\TypesenseBundle\Tests\Fixtures\Product;
use Micka17\TypesenseBundle\Tests\Fixtures\Review;
use Micka17\TypesenseBundle\Tests\Fixtures\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpFoundation\Request;
use Typesense\Exceptions\ObjectNotFound;

/**
 * Typesense ignores unknown parameters without any error, so only a real server proves ours are right.
 *
 *     docker run --rm -p 8108:8108 typesense/typesense:30.2 --data-dir /tmp --api-key=xyz
 *     TYPESENSE_TEST_HOST=localhost vendor/bin/phpunit tests/Integration
 */
class TypesenseServerTest extends TestCase
{
    private const COLLECTION = 'bundle_test_products';

    private TestKernel $kernel;
    private EntityManagerInterface $em;
    private TypesenseClient $client;
    private FinderService $finder;

    protected function setUp(): void
    {
        if (!getenv('TYPESENSE_TEST_HOST')) {
            $this->markTestSkipped('Set TYPESENSE_TEST_HOST to run the tests that need a Typesense server.');
        }

        $this->boot();
        $this->client->deleteCollection(self::COLLECTION);
        $this->runCommand('micka17:typesense:sync');
    }

    protected function tearDown(): void
    {
        if (isset($this->client)) {
            $this->client->deleteCollection(self::COLLECTION);
            restore_exception_handler();
        }
    }

    /** @param array<string, mixed> $config */
    private function boot(array $config = []): void
    {
        $this->kernel = new TestKernel($config);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $this->em = $container->get('doctrine')->getManager();
        $this->client = $container->get(TypesenseClient::class);
        $this->finder = $container->get(FinderService::class);
        new SchemaTool($this->em)->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    private function runCommand(string $name, string|bool ...$arguments): string
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => $name] + $arguments);
        $this->assertSame(0, $status, $tester->getDisplay());

        return $tester->getDisplay();
    }

    /** @return array<string, mixed> */
    private function document(int $id): array
    {
        return $this->client->retrieveDocument(self::COLLECTION, (string) $id);
    }

    private function givenProducts(): void
    {
        $this->em->persist(new Product('Laptop Bleu', 900));
        $this->em->persist(new Product('Laptop Rouge', 1900));
        $this->em->flush();
    }

    public function testDocumentFollowsTheEntity(): void
    {
        $product = new Product('Laptop', 900);
        $this->em->persist($product);
        $this->em->flush();

        $document = $this->document(1);
        $this->assertSame('in_stock', $document['availability']);
        $this->assertSame($product->createdAt->getTimestamp(), $document['createdAt']);

        $product->availability = Availability::SoldOut;
        $review = new Review($product, 4);
        $product->reviews->add($review);
        $this->em->flush();
        $this->assertSame('sold_out', $this->document(1)['availability']);
        $this->assertSame(4, $this->document(1)['reviews'][0]['rating']);

        $review->rating = 2;
        $this->em->flush();
        $this->assertSame(2, $this->document(1)['reviews'][0]['rating']);

        $this->em->remove($product);
        $this->em->flush();
        $this->expectException(ObjectNotFound::class);
        $this->document(1);
    }

    public function testVisibilityTransitions(): void
    {
        $product = new Product('Secret', 1);
        $product->visible = false;
        $this->em->persist($product);
        $this->em->flush();
        $this->assertFalse($this->client->documentExists(self::COLLECTION, '1'));

        $product->visible = true;
        $this->em->flush();
        $this->assertTrue($this->client->documentExists(self::COLLECTION, '1'));

        $product->visible = false;
        $this->em->flush();
        $this->assertFalse($this->client->documentExists(self::COLLECTION, '1'));

        // Through #[TypesenseTouch]: changing a child must not bring the parent back.
        $product->reviews->add(new Review($product, 5));
        $this->em->flush();
        $this->assertFalse($this->client->documentExists(self::COLLECTION, '1'));
    }

    public function testSchemaDiffCommandShowsAndAppliesAnOptionChange(): void
    {
        $this->givenProducts();
        $this->client->updateCollection(self::COLLECTION, [
            ['name' => 'availability', 'drop' => true],
            ['name' => 'availability', 'type' => 'string', 'facet' => false],
        ]);

        $output = $this->runCommand('micka17:typesense:schema:diff', ...['entity' => Product::class, '--apply' => true]);

        $this->assertMatchesRegularExpression('/availability\s+facet\s+false\s+true/', $output);
        $this->assertStringContainsString('1 field(s) rebuilt', $output);
        $this->assertNotEmpty($this->finder->search(self::COLLECTION, ['q' => '*', 'facet_by' => 'availability'])->facetCounts);
    }

    public function testComputedFieldFollowsTheChildren(): void
    {
        $product = new Product('Laptop', 1);
        $product->reviews->add(new Review($product, 5));
        $this->em->persist($product);
        $this->em->flush();
        $this->assertSame(1, $this->finder->search(self::COLLECTION, ['q' => '*', 'filter_by' => 'averageRating:=5'])->found);

        $product->reviews->add(new Review($product, 2));
        $this->em->flush();
        $this->assertSame(1, $this->finder->search(self::COLLECTION, ['q' => '*', 'filter_by' => 'averageRating:=3.5', 'sort_by' => 'averageRating:desc'])->found);
    }

    public function testMessengerHandlerFollowsVisibility(): void
    {
        $this->givenProducts();
        $handler = $this->kernel->getContainer()->get(IndexDocumentMessageHandler::class);

        // SQL updates are not seen by the listener: only the handler can react.
        $this->em->getConnection()->executeStatement('UPDATE Product SET visible = 0 WHERE id = 1');
        $this->em->clear();
        $handler(new IndexDocumentMessage(Product::class, '1'));
        $this->assertFalse($this->client->documentExists(self::COLLECTION, '1'));

        $this->em->getConnection()->executeStatement('UPDATE Product SET visible = 1 WHERE id = 1');
        $this->em->clear();
        $handler(new IndexDocumentMessage(Product::class, '1'));
        $this->assertTrue($this->client->documentExists(self::COLLECTION, '1'));

        $this->em->getConnection()->executeStatement('DELETE FROM Product WHERE id = 1');
        $this->em->clear();
        $handler(new IndexDocumentMessage(Product::class, '1'));
        $this->assertFalse($this->client->documentExists(self::COLLECTION, '1'));
    }

    public function testReindexRemovesExcludedDocuments(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->em->persist(new Product("Product $i", $i));
        }
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE Product SET visible = 0 WHERE id <= 55');
        $this->em->clear();

        $this->assertStringContainsString('55', $this->runCommand('typesense:reindex', ...['entity' => Product::class]));

        $this->assertSame(5, $this->client->retrieveCollection(self::COLLECTION)['num_documents']);
    }

    public function testRemovingAnEntityMissingFromTheIndexIsFine(): void
    {
        $this->givenProducts();
        $this->client->deleteDocument(self::COLLECTION, '1');

        $this->assertSame(['id' => '1'], $this->client->deleteDocument(self::COLLECTION, '1'));
    }

    public function testReindexCommand(): void
    {
        $this->givenProducts();
        $this->client->deleteDocument(self::COLLECTION, '1');

        $this->runCommand('typesense:reindex', ...['entity' => Product::class]);

        $this->assertSame('Laptop Bleu', $this->document(1)['name']);
    }

    public function testSchemaDiffIsEmptyRightAfterCreation(): void
    {
        $product = new Product('Laptop', 900);
        $product->reviews->add(new Review($product, 4));
        $this->em->persist($product);
        $this->em->flush();

        $diff = $this->kernel->getContainer()->get('test.service_container')->get(SchemaDiffService::class)->diff(Product::class);

        $this->assertFalse($diff->hasChanges(), print_r($diff, true));
    }

    public function testMultiAndUnionSearchApplyCommonParams(): void
    {
        $this->givenProducts();
        $searches = [
            ['collection' => self::COLLECTION, 'q' => 'bleu', 'query_by' => 'name'],
            ['collection' => self::COLLECTION, 'q' => 'laptop', 'query_by' => 'name'],
        ];

        $results = $this->finder->multiSearch(['searches' => $searches, 'common_search_params' => ['per_page' => 1]]);
        $this->assertSame(2, $results[1]->found);
        $this->assertCount(1, $results[1]->hits);

        $union = $this->finder->unionSearch($searches, ['per_page' => 1]);
        $this->assertSame(2, $union->found);
        $this->assertCount(1, $union->hits);
        $this->assertSame(self::COLLECTION, $union->hits[0]['collection']);
    }

    public function testLongSearchGivesTheSameResultAsAShortOne(): void
    {
        $this->givenProducts();
        $params = ['q' => 'laptop', 'query_by' => 'name', 'facet_by' => 'availability', 'per_page' => 1];

        $short = $this->finder->search(self::COLLECTION, $params + ['filter_by' => 'id:[1,2]']);
        $long = $this->finder->search(self::COLLECTION, $params + ['filter_by' => 'id:[' . implode(',', range(1, 3000)) . ']']);

        $this->assertSame(2, $long->found);
        $this->assertEquals($short->hits, $long->hits);
        $this->assertEquals($short->facetCounts, $long->facetCounts);
    }

    /** Right below and above the limit: the switch must happen before Typesense refuses the request. */
    public function testSearchAroundTheQueryStringLimit(): void
    {
        $this->givenProducts();

        foreach (range(3998, 4002) as $length) {
            $params = ['query_by' => 'name', 'q' => ''];
            $params['q'] = str_repeat('a', $length - strlen(http_build_query($params)));
            $this->assertSame(0, $this->client->search(self::COLLECTION, $params)['found'], "Length $length");
        }
    }

    public function testLongSearchThrowsTheSameExceptionAsAShortOne(): void
    {
        $this->expectException(ObjectNotFound::class);

        $this->client->search('bundle_test_missing', ['q' => '*', 'filter_by' => 'id:[' . implode(',', range(1, 3000)) . ']']);
    }

    public function testLongNaturalLanguageSearchReachesTheModel(): void
    {
        $this->givenProducts();

        $result = $this->finder->naturalLanguageSearch(self::COLLECTION, 'laptop', 'missing', [
            'query_by' => 'name',
            'filter_by' => 'id:[' . implode(',', range(1, 3000)) . ']',
        ]);

        $this->assertStringContainsString('Model not found', (string) $result->llmError);
    }

    public function testPresetOnCollection(): void
    {
        $this->givenProducts();
        $this->client->upsertPreset('bundle_test_preset', ['value' => ['query_by' => 'name', 'per_page' => 1]]);

        $result = $this->finder->searchWithPreset('bundle_test_preset', ['q' => 'laptop'], self::COLLECTION);
        $this->client->deletePreset('bundle_test_preset');

        $this->assertSame(2, $result->found);
        $this->assertCount(1, $result->hits);
    }

    /** Without an LLM, "model not found" still proves that Typesense understood the parameters. */
    public function testNaturalLanguageSearchReachesTheModel(): void
    {
        $this->givenProducts();

        $result = $this->finder->naturalLanguageSearch(self::COLLECTION, 'laptop', 'missing', ['query_by' => 'name']);

        $this->assertStringContainsString('Model not found', (string) $result->llmError);
        $this->assertSame(2, $result->found);
    }

    public function testAnalyticsRulesAreUpdatedWhenAppliedAgain(): void
    {
        $this->client->createCollection(['name' => 'bundle_test_queries', 'fields' => [
            ['name' => 'q', 'type' => 'string'],
            ['name' => 'count', 'type' => 'int32'],
        ]]);

        try {
            foreach ([10, 20] as $limit) {
                $this->boot(['analytics_rules' => ['bundle_test_rule' => [
                    'type' => 'popular_queries',
                    'collection' => self::COLLECTION,
                    'event_type' => 'search',
                    'params' => ['destination_collection' => 'bundle_test_queries', 'limit' => $limit],
                ]], 'api_key' => getenv('TYPESENSE_TEST_API_KEY') ?: 'xyz']);
                $this->runCommand('micka17:typesense:sync');
                $this->assertSame($limit, $this->client->retrieveAnalyticsRule('bundle_test_rule')['params']['limit']);
            }
            $this->client->deleteAnalyticsRule('bundle_test_rule');
        } finally {
            $this->client->deleteCollection('bundle_test_queries');
            restore_exception_handler();
            restore_exception_handler();
        }
    }

    public function testAdminPagesRender(): void
    {
        $this->givenProducts();
        $this->client->upsertSynonymSet('bundle_test_set', ['items' => [['id' => 'a', 'synonyms' => ['laptop', 'portable']]]]);
        $this->client->upsertStemmingDictionary('bundle_test_dict', [['word' => 'people', 'root' => 'person']]);

        $expected = [
            '/admin/typesense/' => 'bundle_test_products',
            '/admin/typesense/synonym-sets' => 'bundle_test_set',
            '/admin/typesense/stemming' => 'bundle_test_dict',
            '/admin/typesense/admin/entities' => 'Indexable',
        ];

        try {
            foreach ($expected as $url => $text) {
                $response = $this->kernel->handle(Request::create($url));
                $this->assertSame(200, $response->getStatusCode(), $url);
                $this->assertStringContainsString($text, (string) $response->getContent(), $url);
            }
            $this->assertStringContainsString('bundle_test_dict', $this->runCommand('micka17:typesense:stemming:list'));
        } finally {
            $this->client->deleteSynonymSet('bundle_test_set');
            $this->client->deleteStemmingDictionary('bundle_test_dict');
        }
    }
}
