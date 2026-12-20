<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\EventListener;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Micka17\TypesenseBundle\EventListener\AutoUpdateListener;
use Micka17\TypesenseBundle\Service\TypesenseDispatcher;
use Micka17\TypesenseBundle\Tests\Fixtures\BrokenTouch;
use Micka17\TypesenseBundle\Tests\Fixtures\Product;
use Micka17\TypesenseBundle\Tests\Fixtures\Review;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/** Runs the listener on real Doctrine flushes: the order of events is what matters here. */
class AutoUpdateListenerTest extends TestCase
{
    private EntityManagerInterface $em;
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $sent;
    private AbstractLogger $logger;
    private ?\Throwable $failure = null;

    protected function setUp(): void
    {
        $this->boot([Product::class]);
    }

    /** @param list<class-string> $indexedEntities */
    private function boot(array $indexedEntities, bool $enabled = true): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../Fixtures'], true);
        $config->enableNativeLazyObjects(true);
        $this->em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        new SchemaTool($this->em)->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->sent = new \ArrayObject();
        $this->logger = new class extends AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['message' => $message] + $context;
            }
        };

        $dispatcher = $this->createStub(TypesenseDispatcher::class);
        $dispatcher->method('dispatchIndex')->willReturnCallback(function (object $entity): void {
            $this->record('index ' . $entity->getId());
        });
        $dispatcher->method('dispatchDelete')->willReturnCallback(function (string $collection, string $id): void {
            $this->record("delete $collection/$id");
        });

        $this->em->getEventManager()->addEventListener(
            [Events::onFlush, Events::postPersist, Events::postUpdate, Events::postFlush, Events::onClear],
            new AutoUpdateListener($enabled, $indexedEntities, $dispatcher, $this->logger),
        );
    }

    private function record(string $operation): void
    {
        $this->sent[] = $operation;
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    private function givenProduct(): Product
    {
        $product = new Product('Laptop', 900);
        $product->reviews->add(new Review($product, 4));
        $this->em->persist($product);
        $this->em->flush();
        $this->sent->exchangeArray([]);

        return $product;
    }

    /** @param list<string> $expected */
    private function assertSent(array $expected): void
    {
        $this->assertSame($expected, $this->sent->getArrayCopy());
    }

    public function testPersistIndexesOnceEvenWithTouchingChildren(): void
    {
        $product = new Product('Laptop', 900);
        $product->reviews->add(new Review($product, 4));
        $this->em->persist($product);
        $this->assertSent([]);

        $this->em->flush();

        $this->assertSent(['index 1']);
    }

    public function testUpdateIndexes(): void
    {
        $this->givenProduct()->name = 'Desktop';
        $this->em->flush();

        $this->assertSent(['index 1']);
    }

    public function testRemoveIsOnlySentAfterTheFlush(): void
    {
        $this->em->remove($this->givenProduct());
        $this->assertSent([]);

        $this->em->flush();

        $this->assertSent(['delete bundle_test_products/1']);
    }

    public function testFailedFlushSendsNothing(): void
    {
        $product = $this->givenProduct();
        $this->em->getConnection()->executeStatement("CREATE TRIGGER fail BEFORE UPDATE ON Review BEGIN SELECT RAISE(ABORT, 'no'); END");
        $product->name = 'Desktop';
        $product->reviews->first()->rating = 1;

        try {
            $this->em->flush();
            $this->fail('The flush should have failed.');
        } catch (\Doctrine\DBAL\Exception) {
        }

        $this->assertSent([]);
    }

    public function testChildUpdateReindexesParent(): void
    {
        $this->givenProduct()->reviews->first()->rating = 1;
        $this->em->flush();

        $this->assertSent(['index 1']);
    }

    public function testChildAddedFromOwningSideOnlyReindexesParent(): void
    {
        $this->em->persist(new Review($this->givenProduct(), 5));
        $this->em->flush();

        $this->assertSent(['index 1']);
    }

    public function testChildRemovalReindexesParent(): void
    {
        $this->em->remove($this->givenProduct()->reviews->first());
        $this->em->flush();

        $this->assertSent(['index 1']);
    }

    public function testLazyParentIsRecognised(): void
    {
        $this->givenProduct();
        $this->em->clear();

        $this->em->find(Review::class, 1)->rating = 2;
        $this->em->flush();

        $this->assertSent(['index 1']);
    }

    public function testTypesenseFailureIsLoggedAndDoesNotBreakTheFlush(): void
    {
        $product = $this->givenProduct();
        $this->failure = new \RuntimeException('bad document');
        $product->name = 'Desktop';

        $this->em->flush();

        $this->assertTrue($this->em->isOpen());
        $this->assertCount(1, $this->logger->records);
        $this->assertSame($this->failure, $this->logger->records[0]['exception']);
    }

    public function testUnreachableServerStopsAtTheFirstDocument(): void
    {
        $client = new Psr18Client(new MockHttpClient(static fn() => throw new TransportException('refused')));
        try {
            $client->sendRequest($client->createRequest('GET', 'http://typesense/'));
        } catch (\Throwable $e) {
            $this->failure = $e;
        }

        $this->em->persist(new Product('A', 1));
        $this->em->persist(new Product('B', 2));
        $this->em->flush();

        $this->assertSent(['index 1']);
        $this->assertSame(2, $this->logger->records[0]['skipped']);
    }

    public function testDisabledOrUnlistedEntitiesAreIgnored(): void
    {
        $this->boot([Product::class], enabled: false);
        $this->em->remove($this->givenProduct());
        $this->em->flush();
        $this->assertSent([]);

        $this->boot([]);
        $this->em->remove($this->givenProduct());
        $this->em->flush();
        $this->assertSent([]);
    }

    public function testInvalidTouchPathIsReported(): void
    {
        $this->em->persist(new BrokenTouch());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"nope" is not an association');
        $this->em->flush();
    }
}
