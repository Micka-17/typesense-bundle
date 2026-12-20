<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Micka17\TypesenseBundle\Attribute\TypesenseIndexable;
use Micka17\TypesenseBundle\Attribute\TypesenseTouch;
use Micka17\TypesenseBundle\Service\TypesenseDispatcher;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * Collects the changes during the flush and sends them to Typesense once it has succeeded:
 * a rolled back flush indexes nothing, and a Typesense failure never breaks a flush.
 */
class AutoUpdateListener
{
    /** @var array<int, object> Entities to index, by object id */
    private array $toIndex = [];

    /** @var array<string, array{collection: string, id: string}> */
    private array $toDelete = [];

    /** @var array<class-string, list<string>> */
    private array $touchPaths = [];

    /**
     * @param array<int, class-string> $indexedEntities
     */
    public function __construct(
        private readonly bool $isEnabled,
        private readonly array $indexedEntities,
        private readonly TypesenseDispatcher $dispatcher,
        private readonly LoggerInterface $logger,
    ) {}

    /** Deletions are read here because the identifier is gone after the flush. */
    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!$this->isEnabled) {
            return;
        }

        $em = $args->getObjectManager();
        $unitOfWork = $em->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $this->collectDeletion($entity);
            $this->collectTouched($entity, $em);
        }

        // Adding or removing related entities does not count as an update of the owner.
        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            $owner = $collection->getOwner();
            if ($owner !== null) {
                $this->collectIndexation($owner);
            }
        }
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->collectChange($args->getObject(), $args->getObjectManager());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->collectChange($args->getObject(), $args->getObjectManager());
    }

    public function postFlush(): void
    {
        $toIndex = $this->toIndex;
        $toDelete = $this->toDelete;
        $this->onClear();

        /** @var list<array{string, callable(): void}> $operations */
        $operations = [];
        foreach ($toDelete as $key => $document) {
            $operations[] = [
                'delete ' . $key,
                fn() => $this->dispatcher->dispatchDelete($document['collection'], $document['id']),
            ];
        }
        foreach ($toIndex as $entity) {
            $operations[] = ['index ' . $entity::class, fn() => $this->dispatcher->dispatchIndex($entity)];
        }

        foreach ($operations as $position => [$label, $operation]) {
            try {
                $operation();
            } catch (ClientExceptionInterface $e) {
                // Typesense is unreachable: do not make the request wait for the timeout of every document.
                $this->logger->error('Typesense auto-update failed: server unreachable, {skipped} document(s) not synchronized.', [
                    'skipped' => count($operations) - $position,
                    'operation' => $label,
                    'exception' => $e,
                ]);

                return;
            } catch (\Throwable $e) {
                $this->logger->error('Typesense auto-update failed: {operation}.', ['operation' => $label, 'exception' => $e]);
            }
        }
    }

    /** Doctrine clears the entity manager when a flush fails. */
    public function onClear(): void
    {
        $this->toIndex = [];
        $this->toDelete = [];
    }

    private function collectChange(object $entity, EntityManagerInterface $em): void
    {
        if (!$this->isEnabled) {
            return;
        }

        $this->collectIndexation($entity);
        $this->collectTouched($entity, $em);
    }

    private function collectIndexation(object $entity): void
    {
        if ($this->indexedClass($entity) !== null) {
            $this->toIndex[spl_object_id($entity)] = $entity;
        }
    }

    private function collectDeletion(object $entity): void
    {
        $class = $this->indexedClass($entity);
        if ($class === null || !method_exists($entity, 'getId')) {
            return;
        }

        $attribute = (new \ReflectionClass($class)->getAttributes(TypesenseIndexable::class)[0] ?? null)?->newInstance();
        if ($attribute === null) {
            return;
        }

        $id = (string) $entity->getId();
        $this->toDelete[$attribute->collection . '/' . $id] = ['collection' => $attribute->collection, 'id' => $id];
    }

    private function collectTouched(object $entity, EntityManagerInterface $em): void
    {
        foreach ($this->touchPaths($em->getClassMetadata($entity::class)->getName()) as $path) {
            $targets = [$entity];
            foreach (explode('.', $path) as $association) {
                $targets = $this->follow($targets, $association, $path, $em);
            }

            foreach ($targets as $target) {
                // A target removed in the same flush must not come back in the index.
                if (!$em->getUnitOfWork()->isScheduledForDelete($target)) {
                    $this->collectIndexation($target);
                }
            }
        }
    }

    /**
     * @param list<object> $entities
     * @return list<object>
     */
    private function follow(array $entities, string $association, string $path, EntityManagerInterface $em): array
    {
        $related = [];
        foreach ($entities as $entity) {
            $metadata = $em->getClassMetadata($entity::class);
            if (!$metadata->hasAssociation($association)) {
                throw new \LogicException(sprintf(
                    'Invalid path "%s" in #[TypesenseTouch]: "%s" is not an association of %s.',
                    $path,
                    $association,
                    $metadata->getName(),
                ));
            }

            $value = $metadata->getFieldValue($entity, $association);
            if (is_iterable($value)) {
                array_push($related, ...$value);
            } elseif ($value !== null) {
                $related[] = $value;
            }
        }

        return $related;
    }

    /**
     * @param class-string $class
     * @return list<string>
     */
    private function touchPaths(string $class): array
    {
        return $this->touchPaths[$class] ??= array_map(
            static fn(\ReflectionAttribute $attribute) => $attribute->newInstance()->path,
            new \ReflectionClass($class)->getAttributes(TypesenseTouch::class),
        );
    }

    /**
     * Matches Doctrine proxies and subclasses of an indexed entity too.
     *
     * @return class-string|null
     */
    private function indexedClass(object $entity): ?string
    {
        return array_find($this->indexedEntities, static fn(string $class) => $entity instanceof $class);
    }
}
