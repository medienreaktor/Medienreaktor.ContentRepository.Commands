<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Tests\Unit\Import;

use Medienreaktor\ContentRepository\Commands\Import\PropertyValueComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PropertyValueComparisonTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, mixed, bool}>
     */
    public static function pairs(): iterable
    {
        yield 'both unset' => [null, null, true];
        yield 'unset and empty string' => [null, '', false];
        yield 'same string' => ['Netzkapazität', 'Netzkapazität', true];
        yield 'different string' => ['a', 'b', false];
        yield 'integer and its string' => [5, '5', false];
        yield 'integer and float' => [5, 5.0, false];
        yield 'false and unset' => [false, null, false];
        yield 'same list' => [['marketing', 'statistics'], ['marketing', 'statistics'], true];
        yield 'list in another order' => [['marketing', 'statistics'], ['statistics', 'marketing'], false];
        yield 'same map' => [['a' => 1, 'b' => [true]], ['a' => 1, 'b' => [true]], true];
        yield 'same instant, same offset' => [new \DateTimeImmutable('2026-12-10T14:15:56+01:00'), new \DateTime('2026-12-10T14:15:56+01:00'), true];
        yield 'same instant, other offset' => [new \DateTimeImmutable('2026-12-10T14:15:56+01:00'), new \DateTimeImmutable('2026-12-10T13:15:56+00:00'), false];
        yield 'date and its string' => [new \DateTimeImmutable('2026-12-10T14:15:56+01:00'), '2026-12-10T14:15:56+01:00', false];
        yield 'same entity' => [self::entity('99c289da'), self::entity('99c289da'), true];
        yield 'other entity' => [self::entity('99c289da'), self::entity('4f0c1a2b'), false];
        yield 'entity and its identifier' => [self::entity('99c289da'), '99c289da', false];
        yield 'same value object' => [self::value(['x' => 1]), self::value(['x' => 1]), true];
        yield 'other value object' => [self::value(['x' => 1]), self::value(['x' => 2]), false];
    }

    #[Test]
    #[DataProvider('pairs')]
    public function comparesByWhatAValueIs(mixed $a, mixed $b, bool $equal): void
    {
        self::assertSame($equal, self::comparison()->equals($a, $b));
        self::assertSame($equal, self::comparison()->equals($b, $a));
    }

    #[Test]
    public function anObjectItKnowsNoIdentityForIsNeverEqual(): void
    {
        $object = new \stdClass();

        self::assertFalse(self::comparison()->equals($object, $object));
        self::assertFalse(self::comparison()->equals([$object], [$object]));
    }

    private static function comparison(): PropertyValueComparison
    {
        return new PropertyValueComparison(static fn (object $object): ?string => $object instanceof \ArrayObject ? (string)$object['identifier'] : null);
    }

    /**
     * Stands for an entity, which the comparison knows by the identifier the resolver gives.
     *
     * @return \ArrayObject<string, string>
     */
    private static function entity(string $identifier): \ArrayObject
    {
        return new \ArrayObject(['identifier' => $identifier]);
    }

    /** @param array<string, int> $data */
    private static function value(array $data): \JsonSerializable
    {
        return new class ($data) implements \JsonSerializable {
            /** @param array<string, int> $data */
            public function __construct(private readonly array $data)
            {
            }

            /** @return array<string, int> */
            public function jsonSerialize(): array
            {
                return $this->data;
            }
        };
    }
}
