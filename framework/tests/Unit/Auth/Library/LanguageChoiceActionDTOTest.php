<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Library;

use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\DTO\LanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\DTO\AbstractLanguageChoiceActionDTO;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Both browser actions carry the same pair and leave identity to the server. */
final class LanguageChoiceActionDTOTest extends TestCase
{
    /**
     * @param class-string<AbstractLanguageChoiceActionDTO> $dtoClass Payload class for the action
     * @param string $action Expected action name
     */
    #[DataProvider('actions')]
    public function testChoicesRoundTripExactlyWithoutIdentityFields(string $dtoClass, string $action): void
    {
        foreach ([
            [1, null],
            [1, 10],
            [2, 5],
        ] as [$languageId, $localeId]) {
            $dto = $dtoClass::fromArray([
                'languageId' => $languageId,
                'localeId' => $localeId,
                'userId' => 99,
                'acceptKey' => 'someone-else',
                'sessionToken' => 'untrusted',
            ]);

            self::assertSame(['languageId' => $languageId, 'localeId' => $localeId], $dto->toArray());
            $roundtrip = $dtoClass::fromArray($dto->toArray());
            self::assertSame($languageId, $roundtrip->languageId);
            self::assertSame($localeId, $roundtrip->localeId);
            self::assertSame($action, $dto->getAction());
        }
    }

    /** @return iterable<string, array{class-string<AbstractLanguageChoiceActionDTO>, string}> Payload classes and their actions */
    public static function actions(): iterable
    {
        yield 'account' => [LanguageChoiceActionDTO::class, HilosSignalConstants::HILOS_LANGUAGE_CHOICE];
        yield 'guest' => [GuestLanguageChoiceActionDTO::class, HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE];
    }

    /**
     * @param class-string<AbstractLanguageChoiceActionDTO> $dtoClass Payload class for the action
     * @param array<string, mixed> $payload Malformed browser choice
     */
    #[DataProvider('invalidPayloads')]
    public function testMissingMistypedAndNonPositiveChoicesAreRefused(string $dtoClass, array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        $dtoClass::fromArray($payload);
    }

    /** @return iterable<string, array{class-string<AbstractLanguageChoiceActionDTO>, array<string, mixed>}> Shape failures in both actions */
    public static function invalidPayloads(): iterable
    {
        $payloads = [
            'missing all' => [],
            'missing localeId' => ['languageId' => 1],
            'missing languageId' => ['localeId' => null],
            'languageId null' => ['languageId' => null, 'localeId' => null],
        ];
        $invalidIds = ['string' => '1', 'true' => true, 'false' => false, 'float' => 1.5, 'array' => [], 'zero' => 0, 'negative' => -3];
        foreach ($invalidIds as $name => $value) {
            $payloads['languageId ' . $name] = ['languageId' => $value, 'localeId' => null];
            $payloads['localeId ' . $name] = ['languageId' => 1, 'localeId' => $value];
        }
        foreach (self::actions() as $name => [$dtoClass]) {
            foreach ($payloads as $case => $payload) {
                yield $name . ': ' . $case => [$dtoClass, $payload];
            }
        }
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
