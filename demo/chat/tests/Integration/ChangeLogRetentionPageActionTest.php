<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Database\Database;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogDashboardPage;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Pages\Appearance\DTO\HilosAppearanceThemeSwitchingSetActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use PHPUnit\Framework\Attributes\DataProvider;

/** The change log overview hands the retention term to the settings library, which judges and writes it. */
final class ChangeLogRetentionPageActionTest extends IntegrationTestCase
{
    private const string SETTINGS_AGENT_ID = 'test-change-log-retention-writer';
    private const string ACCEPT_KEY = 'change-log-retention-ak';
    private const string REQUEST_ID = 'change-log-retention-request';
    private const string TONIGHT = 'Rule saved — the transfer runs tonight.';
    private const string NOTHING_MOVES = 'Rule saved — nothing more moves to the archive.';

    /** Prepares the router that a worker normally supplies. */
    protected function setUp(): void
    {
        parent::setUp();
        Hilos::$sr = new SignalRouter();
    }

    public function testTwelveMonthsAndForeverWriteOnlyTheRetentionKeyWithTheirOwnToast(): void
    {
        $this->withSettingsWriter(function (): void {
            $others = $this->otherSettingRows();

            $this->submit(12, self::TONIGHT);
            self::assertSame(12, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());
            self::assertSame('12', $this->storedRetention());
            self::assertSame($others, $this->otherSettingRows());

            $this->submit(ChangeLogRetention::FOREVER, self::NOTHING_MOVES);
            self::assertSame(ChangeLogRetention::FOREVER, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());
            self::assertSame('0', $this->storedRetention());
            self::assertSame($others, $this->otherSettingRows());
        });
    }

    public function testUnsupportedTermIsRefusedByTheCatalogWithoutWriting(): void
    {
        $this->withSettingsWriter(function (): void {
            $this->submit(12, self::TONIGHT);

            $this->submit(7, self::TONIGHT, 'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months');

            self::assertSame(12, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());
            self::assertSame('12', $this->storedRetention());
        });
    }

    public function testPayloadRoundtripKeepsOnlyTheIntegerForEveryTerm(): void
    {
        foreach (ChangeLogRetention::MONTHS as $months) {
            $dto = HilosChangeLogRetentionSetActionDTO::fromArray([
                SignalPayloadConstants::FIELD_DATA => [
                    HilosChangeLogRetentionSetActionDTO::retentionMonths => $months,
                ],
            ]);
            self::assertSame(['retentionMonths' => $months], $dto->toArray());
            self::assertSame($months, HilosChangeLogRetentionSetActionDTO::fromArray($dto->toArray())->retentionMonths);
            self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET, $dto->getAction());
            self::assertSame([], HilosChangeLogRetentionSetActionDTO::SECRET_FIELDS);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}> Missing and non-integer retentionMonths payloads
     */
    public static function malformedPayloads(): iterable
    {
        yield 'missing' => [[]];
        yield 'null' => [['retentionMonths' => null]];
        yield 'digits as text' => [['retentionMonths' => '12']];
        yield 'fraction' => [['retentionMonths' => 12.0]];
        yield 'boolean' => [['retentionMonths' => true]];
        yield 'array' => [['retentionMonths' => [12]]];
        yield 'wrapped missing' => [[SignalPayloadConstants::FIELD_DATA => []]];
        yield 'invalid wrapper' => [[SignalPayloadConstants::FIELD_DATA => 12]];
    }

    /**
     * @param array<string, mixed> $payload Missing or non-integer retentionMonths field
     */
    #[DataProvider('malformedPayloads')]
    public function testMissingOrNonIntegerTermIsRefusedBeforeForwarding(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        try {
            HilosChangeLogRetentionSetActionDTO::fromArray($payload);
        } finally {
            self::assertSame([], $this->consumeQueuedFrames());
        }
    }

    public function testMismatchedPayloadIsRefusedBeforeForwarding(): void
    {
        $this->expectException(InvalidActionPayloadException::class);
        try {
            new ChangeLogDashboardPage(new DemoHilosChangeLogAgent())->onAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET,
                new HilosAppearanceThemeSwitchingSetActionDTO(false),
            );
        } finally {
            self::assertSame([], $this->consumeQueuedFrames());
        }
    }

    public function testUnknownActionIsRefused(): void
    {
        $this->expectException(AgentUnknownActionException::class);
        try {
            new ChangeLogDashboardPage(new DemoHilosChangeLogAgent())->onAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::SETTING_UPDATE,
                new HilosChangeLogRetentionSetActionDTO(12),
            );
        } finally {
            self::assertSame([], $this->consumeQueuedFrames());
        }
    }

    /**
     * Runs the page, library and page answer with their queued frames carried by the harness.
     *
     * @param int $retentionMonths Term the administrator picked
     * @param string $successMessage Server sentence the page chose for this term
     * @param ?string $expectedError Catalog refusal, or null for success
     */
    private function submit(int $retentionMonths, string $successMessage, ?string $expectedError = null): void
    {
        $page = new ChangeLogDashboardPage(new DemoHilosChangeLogAgent());
        $dto = new HilosChangeLogRetentionSetActionDTO($retentionMonths);
        $page->beginActionDispatch(self::REQUEST_ID);
        try {
            self::assertNull($page->onAction(self::ACCEPT_KEY, $dto->getAction(), $dto));
            self::assertTrue($page->actionReplyDeferred());
        } finally {
            $page->endActionDispatch();
        }

        $requests = $this->consumeQueuedFrames();
        self::assertCount(1, $requests, 'The page owes exactly one write and no immediate client answer');
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $requests[0]->signalType->getType());
        self::assertSame(HilosSignalConstants::HILOS_SETTING_WRITE, $requests[0]->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $requests[0]->data);
        $ask = $requests[0]->data->data;
        self::assertInstanceOf(SettingWriteSignalData::class, $ask);
        self::assertSame(ChangeLogRetention::SETTING_KEY, $ask->key);
        self::assertSame($retentionMonths, $ask->value);
        self::assertSame(self::ACCEPT_KEY, $ask->acceptKey);
        self::assertSame(self::REQUEST_ID, $ask->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET, $ask->action);
        self::assertSame($successMessage, $ask->successMessage);
        self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE, $ask->replySignal);

        new SettingsLibraryAgent()->onSignalAgent(
            new AgentSignalData(SettingWriteSignalData::fromArray($ask->toArray())),
            'agent',
            HilosSignalConstants::HILOS_SETTING_WRITE,
        );

        $answers = [];
        foreach ($this->consumeQueuedFrames() as $signal) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof HandoverAnswerSignalData) {
                self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE, $signal->signalName->getName());
                self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal->signalType->getType());
                $answers[] = $signal->data->data;
            }
        }
        self::assertCount(1, $answers);
        self::assertSame($expectedError, $answers[0]->error);
        self::assertSame($successMessage, $answers[0]->successMessage);

        $page->onSignalAgent(
            new AgentSignalData(HandoverAnswerSignalData::fromArray($answers[0]->toArray())),
            'agent',
            HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE,
        );
        $replies = $this->consumeQueuedFrames();
        self::assertCount(1, $replies);
        self::assertInstanceOf(WebSocketSignalData::class, $replies[0]->data);
        self::assertSame(self::ACCEPT_KEY, $replies[0]->data->targetAcceptKey);
        self::assertSame(self::REQUEST_ID, $replies[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET, $replies[0]->data->data->action);
        if ($expectedError === null) {
            self::assertSame(SignalConstants::ACTION_SUCCESS, $replies[0]->signalName->getName());
            self::assertInstanceOf(PageActionSuccessSignalData::class, $replies[0]->data->data);
            self::assertSame($successMessage, $replies[0]->data->data->message);
        } else {
            self::assertSame(SignalConstants::ACTION_ERROR, $replies[0]->signalName->getName());
            self::assertInstanceOf(PageActionErrorSignalData::class, $replies[0]->data->data);
            self::assertSame($expectedError, $replies[0]->data->data->reason);
            self::assertSame('fail', $replies[0]->data->data->getEnvelopeOutcome());
        }
    }

    /** @return ?string Stored retention value read past the ORM, or null when no row is stored */
    private function storedRetention(): ?string
    {
        $rows = Database::sql(
            'SELECT `value` FROM hilos_setting WHERE `key` = ?',
            [ChangeLogRetention::SETTING_KEY],
        )->rows();

        return $rows === [] ? null : $rows[0]['value'];
    }

    /** @return list<array<string, mixed>> Every stored setting but the retention, read past the ORM */
    private function otherSettingRows(): array
    {
        return Database::sql(
            'SELECT `key`, `type`, `value` FROM hilos_setting WHERE `key` <> ? ORDER BY `key`',
            [ChangeLogRetention::SETTING_KEY],
        )->rows();
    }

    /**
     * @return list<SignalDTO> Queued frames, removed from the router
     */
    private function consumeQueuedFrames(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    /**
     * @param callable():void $body Test body run under the settings writer
     */
    private function withSettingsWriter(callable $body): void
    {
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::SETTINGS_AGENT_ID);
        try {
            if (isset(Hilos::$db->settings[ChangeLogRetention::SETTING_KEY])) {
                Hilos::$db->settings[ChangeLogRetention::SETTING_KEY]->actions->delete();
            }
            $body();
        } finally {
            if (isset(Hilos::$db->settings[ChangeLogRetention::SETTING_KEY])) {
                Hilos::$db->settings[ChangeLogRetention::SETTING_KEY]->actions->delete();
            }
            TruthSourceRegistry::unregisterAgent(self::SETTINGS_AGENT_ID);
        }
    }
}
