<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Micka17\TypesenseBundle\Attribute\TypesenseTouch;

#[ORM\Entity]
#[TypesenseTouch('nope')]
class BrokenTouch
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
}
