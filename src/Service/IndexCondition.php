<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

use Micka17\TypesenseBundle\Attribute\TypesenseIndexable;

/**
 * Reads the "indexIf" method of an entity.
 *
 * @internal
 */
final class IndexCondition
{
    public static function isMet(object $entity, TypesenseIndexable $indexable): bool
    {
        if ($indexable->indexIf === null) {
            return true;
        }

        self::validate($entity::class, $indexable);
        $result = $entity->{$indexable->indexIf}();

        if (!is_bool($result)) {
            throw new \LogicException(sprintf(
                'indexIf: %s::%s() must return a bool, %s returned.',
                $entity::class,
                $indexable->indexIf,
                get_debug_type($result),
            ));
        }

        return $result;
    }

    /** @param class-string $class */
    public static function validate(string $class, TypesenseIndexable $indexable): void
    {
        if ($indexable->indexIf === null) {
            return;
        }

        if (!method_exists($class, $indexable->indexIf)) {
            throw new \LogicException(sprintf('indexIf: the method %s::%s() does not exist.', $class, $indexable->indexIf));
        }

        $method = new \ReflectionMethod($class, $indexable->indexIf);
        if (!$method->isPublic() || $method->getNumberOfRequiredParameters() > 0) {
            throw new \LogicException(sprintf('indexIf: %s::%s() must be public, without required argument.', $class, $indexable->indexIf));
        }

        $type = $method->getReturnType();
        if ($type !== null && !in_array((string) $type, ['bool', 'true', 'false'], true)) {
            throw new \LogicException(sprintf('indexIf: %s::%s() must return a bool, not %s.', $class, $indexable->indexIf, $type));
        }
    }
}
