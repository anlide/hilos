<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsCanonicalMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** When two decoded JSON maps are the same set of parameters. */
final class AnalyticsCanonicalMapTest extends TestCase
{
    /** @return iterable<string, array{?array<string, mixed>, ?array<string, mixed>, bool}> Two maps and whether they are the same */
    public static function pairs(): iterable
    {
        yield 'keys in another order at every level' => [
            ['room' => 'a', 'filter' => ['from' => 1, 'to' => [['x' => 1, 'y' => 2]]]],
            ['filter' => ['to' => [['y' => 2, 'x' => 1]], 'from' => 1], 'room' => 'a'],
            true,
        ];
        yield 'nothing and an empty map' => [null, [], true];
        yield 'nothing and a key without a value' => [null, ['room' => null], false];
        yield 'a list in another order' => [['tags' => ['a', 'b']], ['tags' => ['b', 'a']], false];
        yield 'a number and its text' => [['room' => 1], ['room' => '1'], false];
        yield 'an integer and a fraction JSON text writes alike' => [['room' => 1], ['room' => 1.0], false];
        yield 'one key more' => [['room' => 'a'], ['room' => 'a', 'tab' => null], false];
    }

    /**
     * @param ?array<string, mixed> $first Decoded map
     * @param ?array<string, mixed> $second Decoded map
     * @param bool $same Whether they hold the same parameters
     */
    #[DataProvider('pairs')]
    public function testOnlyTheOrderOfKeysIsLeftOut(?array $first, ?array $second, bool $same): void
    {
        self::assertSame($same, AnalyticsCanonicalMap::same($first, $second));
        self::assertSame($same, AnalyticsCanonicalMap::same($second, $first));
    }

    /** What the dictionaries store: map keys sorted at every level, lists as they came. */
    public function testMapsAreSortedByKeyAndListsKeepTheirOrder(): void
    {
        self::assertSame(
            '{"filter":{"from":1,"to":[{"x":1,"y":2},"b","a"]},"room":"a"}',
            json_encode(AnalyticsCanonicalMap::sorted(['room' => 'a', 'filter' => ['to' => [['y' => 2, 'x' => 1], 'b', 'a'], 'from' => 1]])),
        );
    }
}
