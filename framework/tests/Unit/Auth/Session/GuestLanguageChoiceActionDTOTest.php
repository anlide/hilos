<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Session;

use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidFormatException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A guest chooses a language and optional locale for the browser; the tab's own session names whose row it is. */
final class GuestLanguageChoiceActionDTOTest extends TestCase
{
    public function testChoicesRoundTripExactlyWithoutIdentityFields(): void
    {
        foreach ([
            [1, null],
            [1, 10],
            [2, 5],
        ] as [$languageId, $localeId]) {
            $dto = GuestLanguageChoiceActionDTO::fromArray([
                'languageId' => $languageId,
                'localeId' => $localeId,
                'sessionToken' => 'untrusted',
                'acceptKey' => 'someone-else',
            ]);

            self::assertSame(['languageId' => $languageId, 'localeId' => $localeId], $dto->toArray());
            self::assertSame($languageId, GuestLanguageChoiceActionDTO::fromArray($dto->toArray())->languageId);
            self::assertSame($localeId, GuestLanguageChoiceActionDTO::fromArray($dto->toArray())->localeId);
            self::assertSame(HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE, $dto->getAction());
        }
    }

    /** @param array<string, mixed> $payload Malformed browser choice */
    #[DataProvider('invalidPayloads')]
    public function testMissingMistypedAndNonPositiveChoicesAreRefused(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        GuestLanguageChoiceActionDTO::fromArray($payload);
    }

    /** @return iterable<string, array{array<string, mixed>}> Shape failures */
    public static function invalidPayloads(): iterable
    {
        yield 'missing all' => [[]];
        yield 'missing localeId' => [['languageId' => 1]];
        yield 'missing languageId' => [['localeId' => null]];
        yield 'languageId null' => [['languageId' => null, 'localeId' => null]];
        yield 'languageId string' => [['languageId' => '1', 'localeId' => null]];
        yield 'languageId boolean' => [['languageId' => true, 'localeId' => null]];
        yield 'languageId zero' => [['languageId' => 0, 'localeId' => null]];
        yield 'languageId negative' => [['languageId' => -3, 'localeId' => null]];
        yield 'localeId string' => [['languageId' => 1, 'localeId' => '10']];
        yield 'localeId boolean' => [['languageId' => 1, 'localeId' => false]];
        yield 'localeId zero' => [['languageId' => 1, 'localeId' => 0]];
        yield 'localeId negative' => [['languageId' => 1, 'localeId' => -10]];
    }

    public function testTheSessionsLibraryOwnsTheActionForAnySession(): void
    {
        self::assertSame('hilos_guest_language_choice', HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE);
        self::assertSame(
            GuestLanguageChoiceActionDTO::class,
            AbstractSessionsLibraryAgent::AGENT_ACTIONS[HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE],
        );
        self::assertNotContains(HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE, AbstractSessionsLibraryAgent::AUTH_ACTIONS);
        self::assertSame([], GuestLanguageChoiceActionDTO::SECRET_FIELDS);
    }
}
