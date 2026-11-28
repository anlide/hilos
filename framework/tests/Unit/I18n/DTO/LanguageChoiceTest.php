<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\DTO\LanguageChoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The stored language choice a tab's language is built from travels as both keys, the locale explicitly null. */
final class LanguageChoiceTest extends TestCase
{
    public function testChoiceRoundTripsWithAndWithoutALocale(): void
    {
        foreach ([[3, null], [3, 17]] as [$languageId, $localeId]) {
            $choice = new LanguageChoice($languageId, $localeId);

            self::assertSame(['languageId' => $languageId, 'localeId' => $localeId], $choice->toArray());
            self::assertEquals($choice, LanguageChoice::fromArray($choice->toArray()));
        }
    }

    /** @param array<string, mixed> $payload Malformed wire choice */
    #[DataProvider('invalidPayloads')]
    public function testMissingAndMistypedKeysAreRefused(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        LanguageChoice::fromArray($payload);
    }

    /** @return iterable<string, array{array<string, mixed>}> Shape failures */
    public static function invalidPayloads(): iterable
    {
        yield 'missing all' => [[]];
        yield 'missing localeId' => [['languageId' => 3]];
        yield 'missing languageId' => [['localeId' => 17]];
        yield 'languageId null' => [['languageId' => null, 'localeId' => null]];
        yield 'languageId string' => [['languageId' => '3', 'localeId' => null]];
        yield 'localeId string' => [['languageId' => 3, 'localeId' => '17']];
        yield 'localeId boolean' => [['languageId' => 3, 'localeId' => true]];
    }
}
