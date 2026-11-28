<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Library;

use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\DTO\LanguageChoiceActionDTO;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The browser chooses a language and optional locale; its live session alone identifies the person. */
final class LanguageChoiceActionDTOTest extends TestCase
{
    public function testChoicesRoundTripExactlyWithoutIdentityFields(): void
    {
        foreach ([
            [1, null],
            [1, 10],
            [2, 5],
        ] as [$languageId, $localeId]) {
            $dto = LanguageChoiceActionDTO::fromArray([
                'languageId' => $languageId,
                'localeId' => $localeId,
                'userId' => 99,
                'acceptKey' => 'someone-else',
                'sessionToken' => 'untrusted',
            ]);

            self::assertSame(['languageId' => $languageId, 'localeId' => $localeId], $dto->toArray());
            self::assertSame($languageId, LanguageChoiceActionDTO::fromArray($dto->toArray())->languageId);
            self::assertSame($localeId, LanguageChoiceActionDTO::fromArray($dto->toArray())->localeId);
            self::assertSame(HilosSignalConstants::HILOS_LANGUAGE_CHOICE, $dto->getAction());
        }
    }

    /** @param array<string, mixed> $payload Malformed browser choice */
    #[DataProvider('invalidPayloads')]
    public function testMissingAndMistypedChoicesAreRefused(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        LanguageChoiceActionDTO::fromArray($payload);
    }

    /** @return iterable<string, array{array<string, mixed>}> Shape failures */
    public static function invalidPayloads(): iterable
    {
        yield 'missing all' => [[]];
        yield 'missing localeId' => [['languageId' => 1]];
        yield 'missing languageId' => [['localeId' => null]];
        yield 'languageId null' => [['languageId' => null, 'localeId' => null]];
        yield 'languageId string' => [['languageId' => '1', 'localeId' => null]];
        yield 'languageId boolean' => [['languageId' => false, 'localeId' => null]];
        yield 'languageId float' => [['languageId' => 1.5, 'localeId' => null]];
        yield 'localeId string' => [['languageId' => 1, 'localeId' => '10']];
        yield 'localeId boolean' => [['languageId' => 1, 'localeId' => true]];
        yield 'localeId array' => [['languageId' => 1, 'localeId' => []]];
    }

    public function testTheLibraryOwnsTheAuthenticatedActionAndCompletion(): void
    {
        self::assertSame('hilos_language_choice', HilosSignalConstants::HILOS_LANGUAGE_CHOICE);
        self::assertSame(
            LanguageChoiceActionDTO::class,
            AbstractUsersLibraryAgent::AGENT_ACTIONS[HilosSignalConstants::HILOS_LANGUAGE_CHOICE],
        );
        self::assertContains(HilosSignalConstants::HILOS_LANGUAGE_CHOICE, AbstractUsersLibraryAgent::AUTH_ACTIONS);
        self::assertSame(
            UserLanguageWriteDoneSignalData::class,
            AbstractUsersLibraryAgent::AGENT_SIGNALS[HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE],
        );
        self::assertSame([], LanguageChoiceActionDTO::SECRET_FIELDS);
    }
}
