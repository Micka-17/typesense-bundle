<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Service;

use Micka17\TypesenseBundle\Attribute\TypesenseField;
use Micka17\TypesenseBundle\Attribute\TypesenseIndexable;
use Micka17\TypesenseBundle\Service\SchemaGenerator;
use Micka17\TypesenseBundle\Service\TypesenseNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[TypesenseIndexable('c')]
class MethodFields
{
    #[TypesenseField]
    public string $title = 'x';

    public function getId(): int { return 1; }

    #[TypesenseField(facet: true)]
    public function isVisible(): bool { return true; }

    #[TypesenseField]
    public function getScore(): ?float { return 1.5; }

    #[TypesenseField(name: 'published')]
    public function publicationDate(): \DateTimeImmutable { return new \DateTimeImmutable('@100'); }

    /** Not a prefix: "is" is not followed by a capital letter. */
    #[TypesenseField]
    public function issue(): int { return 7; }
}

#[TypesenseIndexable('c')]
class DuplicateFields
{
    #[TypesenseField]
    public string $name = 'x';

    #[TypesenseField]
    public function getName(): string { return 'y'; }
}

#[TypesenseIndexable('c')]
class ArgumentField
{
    #[TypesenseField]
    public function getName(int $x): string { return 'y'; }
}

#[TypesenseIndexable('c')]
class PrivateField
{
    #[TypesenseField]
    protected function getName(): string { return 'y'; }
}

#[TypesenseIndexable('c')]
class VoidField
{
    #[TypesenseField]
    public function getName(): void {}
}

class FieldOnMethodTest extends TestCase
{
    public function testSchema(): void
    {
        $types = array_column(new SchemaGenerator()->generate(MethodFields::class)['fields'], 'type', 'name');

        $this->assertSame(
            ['title' => 'string', 'visible' => 'bool', 'score' => 'float', 'published' => 'int64', 'issue' => 'int32'],
            $types,
        );
    }

    public function testDocument(): void
    {
        $this->assertSame(
            ['title' => 'x', 'visible' => true, 'score' => 1.5, 'published' => 100, 'issue' => 7, 'id' => '1'],
            new TypesenseNormalizer()->normalize(new MethodFields())['document'] ?? null,
        );
    }

    /** @return iterable<array{class-string, string}> */
    public static function invalidClasses(): iterable
    {
        yield [DuplicateFields::class, 'have the same name: name'];
        yield [ArgumentField::class, 'without required argument'];
        yield [PrivateField::class, 'must be public'];
        yield [VoidField::class, 'must return a value'];
    }

    /** @param class-string $class */
    #[DataProvider('invalidClasses')]
    public function testInvalidFieldsThrow(string $class, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        new SchemaGenerator()->generate($class);
    }
}
