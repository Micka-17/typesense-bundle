<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Fixtures;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Micka17\TypesenseBundle\Attribute\TypesenseField;
use Micka17\TypesenseBundle\Attribute\TypesenseIndexable;

#[ORM\Entity]
#[TypesenseIndexable(collection: 'bundle_test_products', defaultSortingField: 'price', enableNestedFields: true, indexIf: 'isVisible')]
class Product
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    #[TypesenseField]
    public string $name;

    #[ORM\Column]
    #[TypesenseField]
    public float $price;

    #[ORM\Column]
    #[TypesenseField(facet: true)]
    public Availability $availability = Availability::InStock;

    #[ORM\Column]
    public bool $visible = true;

    #[ORM\Column]
    #[TypesenseField]
    public \DateTimeImmutable $createdAt;

    /** @var Collection<int, Review> */
    #[ORM\OneToMany(targetEntity: Review::class, mappedBy: 'product', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[TypesenseField(type: 'object[]', optional: true)]
    public Collection $reviews;

    public function __construct(string $name, float $price)
    {
        $this->name = $name;
        $this->price = $price;
        $this->createdAt = new \DateTimeImmutable('2026-01-01 00:00:00 UTC');
        $this->reviews = new ArrayCollection();
    }

    #[TypesenseField(sort: true, optional: true)]
    public function getAverageRating(): ?float
    {
        if ($this->reviews->isEmpty()) {
            return null;
        }

        return array_sum($this->reviews->map(static fn(Review $review) => $review->rating)->toArray()) / count($this->reviews);
    }

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
