<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Dto;

class SchemaDiff
{
    /**
     * @param array<int, array<string, mixed>> $fieldsToAdd
     * @param array<int, string>               $fieldsToDrop
     * @param array<int, array<string, mixed>> $fieldConflicts  fields with same name but different type
     * @param list<array{name: string, changes: array<string, array{live: mixed, generated: mixed}>, field: array<string, mixed>, patchable: bool}> $fieldsToUpdate
     *                                                          fields with same type but different options
     */
    public function __construct(
        public readonly string $collectionName,
        public readonly array $fieldsToAdd,
        public readonly array $fieldsToDrop,
        public readonly array $fieldConflicts,
        public readonly bool $metadataChanged,
        public readonly array $fieldsToUpdate = [],
    ) {}

    public function hasChanges(): bool
    {
        return $this->fieldsToAdd !== []
            || $this->fieldsToDrop !== []
            || $this->fieldsToUpdate !== []
            || $this->fieldConflicts !== []
            || $this->metadataChanged;
    }

    /** True when the diff cannot be applied via PATCH and requires a full recreation. */
    public function requiresRecreation(): bool
    {
        return $this->fieldConflicts !== []
            || $this->metadataChanged
            || array_any($this->fieldsToUpdate, static fn(array $update) => !$update['patchable']);
    }
}
