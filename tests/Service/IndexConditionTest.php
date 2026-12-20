<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Tests\Service;

use Micka17\TypesenseBundle\Attribute\TypesenseIndexable;
use Micka17\TypesenseBundle\Service\IndexCondition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IndexConditionTest extends TestCase
{
    private function entity(): object
    {
        return new class {
            public function yes(): bool { return true; }
            public function no(): bool { return false; }
            public function text(): string { return 'yes'; }
            /** @phpstan-ignore missingType.return */
            public function untyped() { return 1; }
            public function argument(int $x): bool { return true; }
            protected function hidden(): bool { return true; }
        };
    }

    public function testResult(): void
    {
        $this->assertTrue(IndexCondition::isMet($this->entity(), new TypesenseIndexable('c')));
        $this->assertTrue(IndexCondition::isMet($this->entity(), new TypesenseIndexable('c', indexIf: 'yes')));
        $this->assertFalse(IndexCondition::isMet($this->entity(), new TypesenseIndexable('c', indexIf: 'no')));
    }

    /** @return iterable<array{string, string}> */
    public static function invalidMethods(): iterable
    {
        yield ['missing', 'does not exist'];
        yield ['text', 'must return a bool, not string'];
        yield ['untyped', 'must return a bool, int returned'];
        yield ['argument', 'without required argument'];
        yield ['hidden', 'must be public'];
    }

    #[DataProvider('invalidMethods')]
    public function testInvalidMethod(string $method, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        IndexCondition::isMet($this->entity(), new TypesenseIndexable('c', indexIf: $method));
    }
}
