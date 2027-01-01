<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Group\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\TranslatedGroupEdition;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Groups\AbstractHilosLanguagesGroup;
use Hilos\I18n\DTO\AvailableLanguageRow;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\DTO\AvailableLocaleRow;
use Hilos\I18n\Translation\TranslationPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranslatedGroupSignalDataTest extends TestCase
{
    public function testAQueuedGroupUpdateKeepsEveryEditionWithItsReadersAndTypedContent(): void
    {
        $update = new TranslatedGroupSignalData([
            new TranslatedGroupEdition([new TranslationPair(null, null), new TranslationPair(7, null)], self::content('Estados Unidos')),
            new TranslatedGroupEdition([new TranslationPair(8, 18)], self::content('United States')),
        ]);
        $queued = new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName(HilosSignalConstants::HILOS_LANGUAGES_STATE),
            new WebSocketSignalData($update, targetGroup: AbstractHilosLanguagesGroup::GROUP),
        );

        $signal = SignalDTO::fromArray($queued->toArray());

        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(AbstractHilosLanguagesGroup::GROUP, $signal->data->targetGroup);
        $restored = $signal->data->data;
        self::assertInstanceOf(TranslatedGroupSignalData::class, $restored);
        self::assertEquals($update, $restored);
        self::assertSame([
            [[null, null], [7, null]],
            [[8, 18]],
        ], array_map(static fn (TranslatedGroupEdition $edition): array => array_map(
            static fn (TranslationPair $reader): array => [$reader->languageId, $reader->variantLocaleId],
            $edition->readers,
        ), $restored->editions));
        self::assertInstanceOf(AvailableLanguagesSignalData::class, $restored->editions[1]->data);
        self::assertSame('United States', $restored->editions[1]->data->languages[0]->locales[0]->countryName);
    }

    /** @return iterable<string, array{mixed}> An edition that cannot be addressed or restored */
    public static function brokenEditions(): iterable
    {
        $valid = new TranslatedGroupEdition([new TranslationPair(7, 18)], self::content('United States'))->toArray();
        foreach (array_keys($valid) as $field) {
            yield "no $field" => [array_diff_key($valid, [$field => true])];
        }
        yield 'not an object' => ['edition'];
        yield 'nobody reads it' => [['readers' => []] + $valid];
        yield 'reader is not an object' => [['readers' => [7]] + $valid];
        yield 'reader without the variant field' => [['readers' => [['languageId' => 7]]] + $valid];
        yield 'variant without its language' => [['readers' => [['languageId' => null, 'variantLocaleId' => 18]]] + $valid];
        yield 'unknown content type' => [['dataType' => 'Hilos\\I18n\\DTO\\Missing'] + $valid];
        yield 'content its type refuses' => [['data' => []] + $valid];
    }

    /** @param mixed $edition One malformed entry of the editions list */
    #[DataProvider('brokenEditions')]
    public function testABrokenEditionIsRefused(mixed $edition): void
    {
        $this->expectException(InvalidFormatException::class);

        TranslatedGroupSignalData::fromArray(['editions' => [$edition]]);
    }

    /**
     * @param string $countryName Country name of this edition
     * @return AvailableLanguagesSignalData One language with one named variant
     */
    private static function content(string $countryName): AvailableLanguagesSignalData
    {
        return new AvailableLanguagesSignalData([
            new AvailableLanguageRow(8, 'en', 'English', [new AvailableLocaleRow(18, 'en-US', 'us', $countryName)]),
        ]);
    }
}
