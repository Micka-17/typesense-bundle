<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Attribute;
use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class TypesenseIndexable
{
    /**
     * @param array<string, mixed> $nestedFields
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $options
     * @param string|null $indexIf Public method of the entity, without argument, returning a bool.
     *                             When it returns false, the document is left out of the index, or removed from it.
     */
    public function __construct(
        public string $collection,
        public ?string $normalizerMethod = null,
        public ?string $defaultSortingField = null,
        public bool $enableNestedFields = false,
        public array $nestedFields = [],
        public array $metadata = [],
        public array $options = [],
        public ?string $indexIf = null,
    ) {}
}
