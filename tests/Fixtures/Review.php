<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Micka17\TypesenseBundle\Attribute\TypesenseField;
use Micka17\TypesenseBundle\Attribute\TypesenseTouch;

#[ORM\Entity]
#[TypesenseTouch('product')]
class Review
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'reviews')]
    #[ORM\JoinColumn(nullable: false)]
    public Product $product;

    #[ORM\Column]
    #[TypesenseField]
    public int $rating;

    public function __construct(Product $product, int $rating)
    {
        $this->product = $product;
        $this->rating = $rating;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
