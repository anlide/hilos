<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Library\I18nLibraryAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranslatedGroupRefreshSignalDataTest extends TestCase
{
    /** @return iterable<string, array{?int, ?int}> Accepted language and text variant */
    public static function decisions(): iterable
    {
        yield 'regional' => [7, 18];
        yield 'base' => [7, null];
        yield 'cleared' => [null, null];
    }

    /**
     * @param ?int $languageId Accepted language
     * @param ?int $variantLocaleId Text variant
     */
    #[DataProvider('decisions')]
    public function testConfirmedRequestPreservesBothNullableFieldsAndTheWholeKey(?int $languageId, ?int $variantLocaleId): void
    {
        $request = new TranslatedGroupRefreshSignalData('tab', 'hilos_strings:Menu:more', 0, 'join', 2, $languageId, $variantLocaleId);
        $queued = new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH), new AgentSignalData($request),
        );
        $signal = SignalDTO::fromArray($queued->toArray());
        self::assertSame(SignalSource::DAEMON, $signal->signalSource->getSource());
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal->signalType->getType());
        self::assertSame('hilos_translated_group_refresh', $signal->signalName->getName());
        self::assertTrue(SignalDelivery::confirms($signal));
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $restored = $signal->data->data;
        self::assertInstanceOf(TranslatedGroupRefreshSignalData::class, $restored);
        self::assertSame('Menu:more', $restored->catalogKey());
        self::assertSame([
            'acceptKey' => 'tab', 'group' => 'hilos_strings:Menu:more', 'membershipGeneration' => 0,
            'groupOperationId' => 'join', 'translationRevision' => 2, 'languageId' => $languageId, 'variantLocaleId' => $variantLocaleId,
        ], $restored->toArray());
    }

    public function testTheLanguageListIsNamedWithoutAKey(): void
    {
        $request = TranslatedGroupRefreshSignalData::fromArray(
            new TranslatedGroupRefreshSignalData('tab', 'hilos_languages', 0, 'join', 2, 7, 18)->toArray(),
        );
        self::assertSame('hilos_languages', $request->group);
        self::assertNull($request->catalogKey());

        self::assertFalse(TranslatedGroupRefreshSignalData::isTranslatedGroup('hilos_languages:42'));
        $this->expectException(InvalidFormatException::class);
        new TranslatedGroupRefreshSignalData('tab', 'hilos_languages:42', 0, 'join', 2, 7, 18);
    }

    /** @return iterable<string, array{array<string, mixed>}> Incomplete or inconsistent request */
    public static function incompleteRequests(): iterable
    {
        $valid = new TranslatedGroupRefreshSignalData('tab', 'hilos_strings:layout', 0, 'join', 2, null, null)->toArray();
        foreach ($valid as $field => $value) {
            $missing = $valid;
            unset($missing[$field]);
            yield "missing $field" => [$missing];
        }
        foreach ([
            ['acceptKey' => ''], ['group' => 'hilos_strings:'], ['group' => 'other:layout'], ['membershipGeneration' => -1],
            ['groupOperationId' => ''], ['translationRevision' => 0], ['translationRevision' => 2 ** 53],
            ['variantLocaleId' => 18], ['languageId' => 'ru'],
        ] as $change) {
            yield [$change + $valid];
        }
    }

    /** @param array<string, mixed> $data Internal payload */
    #[DataProvider('incompleteRequests')]
    public function testAnIncompleteRequestCannotBeRead(array $data): void
    {
        $this->expectException(InvalidFormatException::class);
        TranslatedGroupRefreshSignalData::fromArray($data);
    }

    public function testTheHandlerRequiresItsDeclaredPayload(): void
    {
        $this->expectException(InvalidAgentSignalPayloadException::class);
        new I18nLibraryAgent()->onSignalAgent(
            new AgentSignalData(new SignalData()), SignalSource::DAEMON, HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH,
        );
    }

    public function testOnlyTheSocketMasterRequestsARefresh(): void
    {
        $request = new TranslatedGroupRefreshSignalData('tab', 'hilos_strings:layout', 0, 'join', 2, null, null);
        $this->expectException(AgentUnknownSignalException::class);
        new I18nLibraryAgent()->onSignalAgent(
            new AgentSignalData($request), SignalSource::WORKER, HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH,
        );
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> Both answers require safe positive numbers when numbered */
    public static function invalidAnswers(): iterable
    {
        foreach ([null, 0, -1, 2 ** 53, '2'] as $index => $revision) {
            $data = ['group' => 'hilos_strings:layout', 'translationRevision' => $revision];
            yield "response $index" => [GroupResponseSignalData::class, $data];
            yield "failure $index" => [
                GroupSubscriptionErrorSignalData::class, $data + ['httpCode' => 500, 'errorCode' => 'internal_error', 'message' => 'Error'],
            ];
        }
    }

    /**
     * @param class-string<GroupResponseSignalData|GroupSubscriptionErrorSignalData> $class Answer to read
     * @param array<string, mixed> $data Wire payload
     */
    #[DataProvider('invalidAnswers')]
    public function testInvalidAnswerRevisionIsRefused(string $class, array $data): void
    {
        $this->expectException(InvalidFormatException::class);
        $class::fromArray($data);
    }
}
