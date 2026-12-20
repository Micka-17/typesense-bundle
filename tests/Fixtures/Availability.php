<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Fixtures;

enum Availability: string
{
    case InStock = 'in_stock';
    case SoldOut = 'sold_out';
}
