<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Attribute;

use Attribute;

/**
 * Reindexes related entities when the annotated entity is created, updated or deleted.
 *
 * Doctrine only reports the entity that changed: without this attribute, a document that
 * embeds data from other entities (reviews, ingredients…) goes stale when those change.
 *
 *     #[TypesenseTouch('product')]            // Review::$product
 *     #[TypesenseTouch('lines.product')]      // Supplier::$lines, then SupplierLine::$product
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class TypesenseTouch
{
    /**
     * @param string $path Doctrine associations leading to the indexed entity, separated by dots
     */
    public function __construct(
        public string $path,
    ) {}
}
