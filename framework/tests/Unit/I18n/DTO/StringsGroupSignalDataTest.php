<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\DTO\StringsGroupSignalData;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\I18n\Translation\TranslationTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StringsGroupSignalDataTest extends TestCase
{
    public function testMergedGroupRoundTripsOnlyItsPublicStringsInDeclarationOrder(): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            TranslationKey::GROUPS => [
                'inbox' => [
                    TranslationKey::PURPOSE => 'Inbox toolbar',
                    TranslationKey::STRINGS => [
                        'title' => [TranslationKey::TEXT => ['en' => 'Inbox']],
                        'unread' => [
                            TranslationKey::PARAMS => ['name', 'count'],
                            TranslationKey::NUMBER => 'count',
                            TranslationKey::TEXT => [
                                'en' => [
                                    TranslationKey::ONE => '[[:name]] has [[:count]] unread message',
                                    TranslationKey::OTHER => '[[:name]] has [[:count]] unread messages',
                                ],
                            ],
                        ],
                    ],
                ],
                'archive' => [
                    TranslationKey::PURPOSE => 'Archive toolbar',
                    TranslationKey::STRINGS => ['title' => [TranslationKey::TEXT => ['en' => 'Archive']]],
                ],
            ],
        ], [
            TranslationKey::GROUPS => [
                'inbox' => [
                    TranslationKey::STRINGS => [
                        'title' => [TranslationKey::TEXT => ['en' => 'My inbox']],
                        'drafts' => [TranslationKey::PARAMS => ['total'], TranslationKey::NUMBER => 'total'],
                    ],
                ],
            ],
        ]);
        $payload = StringsGroupSignalData::fromGroup(
            $catalog->group('inbox'),
            new TranslationReader($catalog, new TranslationTags('en', null, 'en')),
        );

        self::assertSame(['strings' => [
            ['key' => 'title', 'tag' => 'en', 'params' => [], 'number' => null, 'text' => 'My inbox'],
            [
                'key' => 'unread',
                'tag' => 'en',
                'params' => ['name', 'count'],
                'number' => 'count',
                'text' => [
                    'one' => '[[:name]] has [[:count]] unread message',
                    'other' => '[[:name]] has [[:count]] unread messages',
                ],
            ],
            ['key' => 'drafts', 'tag' => null, 'params' => ['total'], 'number' => 'total', 'text' => null],
        ]], $payload->toArray());
        self::assertEquals($payload, StringsGroupSignalData::fromArray($payload->toArray()));
    }

    public function testEmptyGroupAndMissingReaderBothKeepTheEmptyList(): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            TranslationKey::GROUPS => [
                'empty' => [TranslationKey::PURPOSE => 'Reserved for project strings'],
                'menu' => [
                    TranslationKey::PURPOSE => 'Main menu',
                    TranslationKey::STRINGS => ['home' => [TranslationKey::TEXT => ['en' => 'Home']]],
                ],
            ],
        ], []);
        $reader = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));

        self::assertSame(['strings' => []], StringsGroupSignalData::fromGroup($catalog->group('empty'), $reader)->toArray());
        self::assertSame(['strings' => []], StringsGroupSignalData::fromGroup($catalog->group('menu'), null)->toArray());
    }

    /** @param array<string, mixed> $payload Malformed group payload */
    #[DataProvider('invalidPayloads')]
    public function testRefusesAMalformedListOrRow(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        StringsGroupSignalData::fromArray($payload);
    }

    /** @return iterable<string, array{array<string, mixed>}> Mistakes in the list or its rows */
    public static function invalidPayloads(): iterable
    {
        $row = ['key' => 'home', 'tag' => 'en', 'params' => [], 'number' => null, 'text' => 'Home'];
        yield 'missing list' => [[]];
        yield 'keyed by string name' => [['strings' => ['home' => $row]]];
        yield 'bare text after a valid row' => [['strings' => [$row, 'Settings']]];
        yield 'missing text' => [['strings' => [['key' => 'home', 'tag' => 'en', 'params' => [], 'number' => null]]]];
    }
}
