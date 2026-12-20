<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

/**
 * Compares the options of a generated field with those of the live one, given that Typesense
 * returns a default value for what was not set, and masks the secrets.
 *
 * @internal
 */
final class FieldOptionsComparator
{
    private const DEFAULTS = [
        'facet' => false,
        'optional' => false,
        'index' => true,
        'infix' => false,
        'locale' => '',
        'stem' => false,
        'stem_dictionary' => '',
        'store' => true,
        'truncate_len' => 100,
        'range_index' => false,
        'token_separators' => [],
        'symbols_to_index' => [],
        'reference' => '',
        'async_reference' => false,
        'cascade_delete' => true,
        'vec_dist' => 'cosine',
        'hnsw_params' => ['M' => 16, 'ef_construction' => 200],
        'embed' => [],
    ];

    /** Types that Typesense makes sortable unless told otherwise. */
    private const SORTED_BY_DEFAULT = ['int32', 'int64', 'float', 'bool', 'geopoint', 'geopoint[]'];

    /**
     * @param array<string, mixed> $generated
     * @param array<string, mixed> $live
     * @return array<string, array{live: mixed, generated: mixed}> By option name
     */
    public static function compare(array $generated, array $live): array
    {
        $defaults = self::DEFAULTS;
        $defaults['sort'] = in_array($generated['type'] ?? null, self::SORTED_BY_DEFAULT, true);

        // A dictionary turns stemming on.
        if (($generated['stem_dictionary'] ?? '') !== '') {
            $generated['stem'] = true;
        }

        // Typesense fills num_dim by itself for an embedding.
        if (isset($generated['num_dim'])) {
            $defaults['num_dim'] = 0;
        }

        $changes = [];
        foreach ($defaults as $option => $default) {
            $generatedValue = $generated[$option] ?? $default;
            $liveValue = $live[$option] ?? $default;

            if ($option === 'hnsw_params') {
                $generatedValue += $default;
            }

            if ($option === 'embed' && $generatedValue === [] && $liveValue !== []) {
                $changes['embed'] = ['live' => 'set', 'generated' => null];
                continue;
            }

            $changes += self::difference($option, $generatedValue, $liveValue);
        }

        return $changes;
    }

    /** @return array<string, array{live: mixed, generated: mixed}> */
    private static function difference(string $path, mixed $generated, mixed $live): array
    {
        if (is_array($generated) && !array_is_list($generated)) {
            $changes = [];
            foreach ($generated as $key => $value) {
                $changes += self::difference("$path.$key", $value, is_array($live) ? ($live[$key] ?? null) : null);
            }

            return $changes;
        }

        // A masked secret ("secre*") cannot be compared.
        if ($generated == $live || (is_string($live) && is_string($generated) && str_ends_with($live, '*'))) {
            return [];
        }

        if (preg_match('/key|token|secret|password/i', substr((string) strrchr($path, '.'), 1)) === 1) {
            return [$path => ['live' => $live === null ? null : '***', 'generated' => '***']];
        }

        return [$path => ['live' => $live, 'generated' => $generated]];
    }
}
