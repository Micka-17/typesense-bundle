<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Integration;

use Micka17\TypesenseBundle\Service\SchemaDiffService;
use Micka17\TypesenseBundle\Service\SchemaGenerator;
use Micka17\TypesenseBundle\Service\TypesenseClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Needs a real server: the defaults and what a PATCH really changes are its own. */
class SchemaDiffOptionsTest extends TestCase
{
    private const COLLECTION = 'bundle_test_options';
    private const HISTORY = 'bundle_test_brands';

    private TypesenseClient $client;

    protected function setUp(): void
    {
        $host = getenv('TYPESENSE_TEST_HOST');
        if (!$host) {
            $this->markTestSkipped('Set TYPESENSE_TEST_HOST to run the tests that need a Typesense server.');
        }

        $this->client = new TypesenseClient(getenv('TYPESENSE_TEST_API_KEY') ?: 'xyz', [[
            'host' => $host,
            'port' => getenv('TYPESENSE_TEST_PORT') ?: 8108,
            'protocol' => 'http',
            'role' => 'leader',
        ]], numRetries: 0);
        $this->clean();
        $this->client->createCollection(['name' => self::HISTORY, 'fields' => [['name' => 'name', 'type' => 'string']]]);
        $this->client->upsertStemmingDictionary('bundle_test_dict', [['word' => 'people', 'root' => 'person']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->client)) {
            $this->clean();
            $this->client->deleteStemmingDictionary('bundle_test_dict');
        }
    }

    private function clean(): void
    {
        $this->client->deleteCollection(self::COLLECTION);
        $this->client->deleteCollection(self::HISTORY);
    }

    /** @param list<array<string, mixed>> $fields */
    private function service(array $fields, ?string $sort = null): SchemaDiffService
    {
        $generator = $this->createStub(SchemaGenerator::class);
        $generator->method('generate')->willReturn(['name' => self::COLLECTION, 'fields' => $fields, 'enable_nested_fields' => true]
            + ($sort === null ? [] : ['default_sorting_field' => $sort]));

        return new SchemaDiffService($this->client, $generator);
    }

    /** @param list<array<string, mixed>> $fields */
    private function create(array $fields, ?string $sort = null): void
    {
        $this->client->createCollection(['name' => self::COLLECTION, 'fields' => $fields, 'enable_nested_fields' => true]
            + ($sort === null ? [] : ['default_sorting_field' => $sort]));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'facet' => ['string', ['facet' => true]];
        yield 'sort on' => ['string', ['sort' => true]];
        yield 'sort off' => ['int32', ['sort' => false]];
        yield 'optional' => ['string', ['optional' => true]];
        yield 'index' => ['string', ['index' => false, 'optional' => true]];
        yield 'infix' => ['string', ['infix' => true]];
        yield 'locale' => ['string', ['locale' => 'fr']];
        yield 'stem' => ['string', ['stem' => true]];
        yield 'stem_dictionary' => ['string', ['stem_dictionary' => 'bundle_test_dict']];
        yield 'store' => ['string', ['store' => false]];
        yield 'truncate_len' => ['string', ['truncate_len' => 50]];
        yield 'range_index' => ['int32', ['range_index' => true]];
        yield 'token_separators' => ['string', ['token_separators' => ['-']]];
        yield 'symbols_to_index' => ['string', ['symbols_to_index' => ['+']]];
        yield 'reference' => ['string', ['reference' => self::HISTORY . '.id', 'optional' => true]];
        yield 'async_reference' => ['string', ['reference' => self::HISTORY . '.id', 'async_reference' => true, 'optional' => true]];
        yield 'cascade_delete' => ['string', ['reference' => self::HISTORY . '.id', 'async_reference' => true, 'cascade_delete' => false, 'optional' => true]];
        yield 'vec_dist' => ['float[]', ['num_dim' => 4, 'vec_dist' => 'ip', 'optional' => true]];
        yield 'hnsw_params' => ['float[]', ['num_dim' => 4, 'hnsw_params' => ['M' => 8], 'optional' => true]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('options')]
    public function testOptionIsDetectedThenApplied(string $type, array $options): void
    {
        $base = ['name' => 'field', 'type' => $type] + (isset($options['num_dim']) ? ['num_dim' => 4, 'optional' => true] : []);
        $changed = $options + $base;
        $this->create([$base]);

        $this->assertFalse($this->service([$base])->diff('X')->hasChanges(), 'False positive before the change');

        $service = $this->service([$changed]);
        $diff = $service->diff('X');
        $this->assertCount(1, $diff->fieldsToUpdate);
        $this->assertFalse($diff->requiresRecreation());

        $service->applyDiff($diff);

        $this->assertSame([], $service->diff('X')->fieldsToUpdate);
    }

    public function testSchemaAsGeneratedHasNoDiffForAnyType(): void
    {
        $fields = [];
        foreach (['string', 'int32', 'int64', 'float', 'bool', 'geopoint', 'object'] as $type) {
            foreach ([$type, $type . '[]'] as $i => $fullType) {
                $fields[] = ['name' => $type . $i, 'type' => $fullType, 'facet' => false, 'sort' => str_starts_with($fullType, 'geopoint'), 'optional' => true];
            }
        }
        $this->create($fields);

        $this->assertSame([], $this->service($fields)->diff('X')->fieldsToUpdate);
    }

    public function testDocumentsAreKeptAndReindexed(): void
    {
        $this->create([['name' => 'tag', 'type' => 'string']]);
        $this->client->createOrUpdateDocument(self::COLLECTION, ['id' => '1', 'tag' => 'a']);

        $service = $this->service([['name' => 'tag', 'type' => 'string', 'facet' => true]]);
        $service->applyDiff($service->diff('X'));

        $result = $this->client->search(self::COLLECTION, ['q' => '*', 'facet_by' => 'tag']);
        $this->assertSame('a', $result['facet_counts'][0]['counts'][0]['value']);
    }

    public function testParentAndChildFieldsCanChangeTogether(): void
    {
        $fields = static fn(bool $facet) => [
            ['name' => 'lines', 'type' => 'object[]', 'optional' => true, 'facet' => $facet],
            ['name' => 'lines.qty', 'type' => 'int32[]', 'optional' => true, 'facet' => $facet],
        ];
        $this->create($fields(false));
        $this->client->createOrUpdateDocument(self::COLLECTION, ['id' => '1', 'lines' => [['qty' => 3, 'note' => 'x']]]);

        $service = $this->service($fields(true));
        $service->applyDiff($service->diff('X'));

        $this->assertFalse($service->diff('X')->hasChanges());
    }

    /** Typesense would silently forget the default sorting field. */
    public function testDefaultSortingFieldRequiresRecreation(): void
    {
        $this->create([['name' => 'rank', 'type' => 'int32']], 'rank');

        $diff = $this->service([['name' => 'rank', 'type' => 'int32', 'facet' => true]], 'rank')->diff('X');

        $this->assertSame(['facet' => ['live' => false, 'generated' => true]], $diff->fieldsToUpdate[0]['changes']);
        $this->assertTrue($diff->requiresRecreation());
    }

    public function testUnstoredFieldRequiresRecreation(): void
    {
        $this->create([['name' => 'field', 'type' => 'string', 'store' => false]]);

        $this->assertTrue($this->service([['name' => 'field', 'type' => 'string', 'store' => false, 'facet' => true]])->diff('X')->requiresRecreation());
    }
}
