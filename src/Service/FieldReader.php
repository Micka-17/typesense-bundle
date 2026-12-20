<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

use Micka17\TypesenseBundle\Attribute\TypesenseField;

/**
 * Reads the #[TypesenseField] attributes of a class, on its properties then on its methods.
 *
 * @internal
 */
final class FieldReader
{
    /**
     * @param \ReflectionClass<object> $class
     * @return list<array{name: string, member: \ReflectionProperty|\ReflectionMethod, attribute: TypesenseField}>
     */
    public static function read(\ReflectionClass $class): array
    {
        $fields = [];

        foreach ([...$class->getProperties(), ...$class->getMethods()] as $member) {
            $attribute = ($member->getAttributes(TypesenseField::class)[0] ?? null)?->newInstance();
            if ($attribute === null) {
                continue;
            }

            if ($member instanceof \ReflectionMethod) {
                self::validateMethod($member);
            }

            $fields[] = [
                'name' => $attribute->name ?? self::defaultName($member),
                'member' => $member,
                'attribute' => $attribute,
            ];
        }

        return $fields;
    }

    private static function validateMethod(\ReflectionMethod $method): void
    {
        $name = $method->class . '::' . $method->getName() . '()';

        if (!$method->isPublic() || $method->getNumberOfRequiredParameters() > 0) {
            throw new \LogicException("#[TypesenseField]: $name must be public, without required argument.");
        }

        if (in_array((string) $method->getReturnType(), ['void', 'never'], true)) {
            throw new \LogicException("#[TypesenseField]: $name must return a value.");
        }
    }

    /** getPrice(), isVisible() and hasStock() give "price", "visible" and "stock". */
    private static function defaultName(\ReflectionProperty|\ReflectionMethod $member): string
    {
        if ($member instanceof \ReflectionMethod && preg_match('/^(?:get|is|has)([A-Z].*)$/', $member->getName(), $matches) === 1) {
            return lcfirst($matches[1]);
        }

        return $member->getName();
    }
}
