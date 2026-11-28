<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Session;

use Hilos\Auth\Session\DTO\TabSessionsRestateSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Transport contract of the ask to restate the sessions of named tabs: a non-empty list of accept keys.
 */
final class TabSessionsRestateSignalDataTest extends TestCase
{
    public function testRoundtripPreservesTheTabs(): void
    {
        $payload = new TabSessionsRestateSignalData(['key-1', 'key-2']);

        self::assertSame(['acceptKeys' => ['key-1', 'key-2']], $payload->toArray());

        $roundtrip = TabSessionsRestateSignalData::fromArray($payload->toArray());

        self::assertSame($payload->acceptKeys, $roundtrip->acceptKeys);
        self::assertSame($payload->toArray(), $roundtrip->toArray());
    }

    /** @return array<string, array{array<string, mixed>}> Payloads that name no tabs the ask can be built from */
    public static function refusedPayloads(): array
    {
        return [
            'no key' => [[]],
            'empty list' => [[TabSessionsRestateSignalData::acceptKeys => []]],
            'a tab that is no string' => [[TabSessionsRestateSignalData::acceptKeys => ['key-1', 7]]],
        ];
    }

    /** @param array<string, mixed> $data Transport payload */
    #[DataProvider('refusedPayloads')]
    public function testAPayloadNamingNoTabsIsRefused(array $data): void
    {
        $this->expectException(InvalidFormatException::class);

        TabSessionsRestateSignalData::fromArray($data);
    }

    public function testAnAskNamingNoTabCannotBeBuilt(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TabSessionsRestateSignalData([]);
    }
}
