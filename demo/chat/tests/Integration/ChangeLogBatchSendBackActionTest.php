<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\Database;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverSendBackMonthSignalData;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Files\ContentHash;
use Hilos\Hilos;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchSendBackActionDTO;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

/** The Archive page relays the result of the owner's send-back write to the initiating administrator. */
final class ChangeLogBatchSendBackActionTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-send-back-action-test';
    private const string RETENTION_OWNER = 'archive-send-back-retention-test';
    private const string ACCEPT_KEY = 'archive-send-back-admin';
    private const string REQUEST_ID = 'send-back-month-request';
    private const string MONTH = '2004-08';

    private ?SignalRouter $previousRouter;

    private string $month = self::MONTH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
    }

    protected function tearDown(): void
    {
        try {
            Database::sql(
                'DELETE FROM ' . self::batchTable() . ' WHERE month = ?',
                [$this->month],
                index: ChangeLogDatabase::CONNECTION_INDEX,
            );
        } finally {
            TruthSourceRegistry::unregisterAgent(self::OWNER);
            Hilos::$sr = $this->previousRouter;
            parent::tearDown();
        }
    }

    #[DataProvider('retentionTerms')]
    public function testTheOwnerLiftsNightProtectionAndThePageReportsWhenTheBatchCanLeave(int $retention, string $month, string $message): void
    {
        $this->month = $month;
        $this->putBatch(ChangeLogBatchState::Returned, protected: true);
        $this->withRetention($retention, function () use ($month, $message): void {
            $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
            $ask = $this->sendRequest($page);
            self::assertTrue($this->nightProtection());

            $reply = $this->deliver($page, $ask);

            self::assertInstanceOf(PageActionSuccessSignalData::class, $reply);
            self::assertSame("Month {$month} {$message}", $reply->message);
            self::assertFalse($this->nightProtection());
            self::assertSame(ChangeLogBatchState::Returned->value, Hilos::$db->changeLogBatches->readForTransfer($month)?->state);
        });
    }

    /** @return iterable<string, array{int, string, string}> Retention term, batch month, and acceptance message after the month */
    public static function retentionTerms(): iterable
    {
        yield 'old month' => [3, self::MONTH, 'leaves for the archive tonight'];
        yield 'recent month' => [
            60,
            ChangeLogMonth::current(TimeHelper::nowMs())->toString(),
            'leaves for the archive once it is older than the retention',
        ];
        yield 'forever' => [ChangeLogRetention::FOREVER, self::MONTH, 'stays in the database while the journal is kept forever'];
    }

    #[DataProvider('pageRefusals')]
    public function testThePageRefusesWithoutForwarding(?ChangeLogBatchState $state, string $reason): void
    {
        if ($state !== null) {
            $this->putBatch($state);
        }
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $page->beginActionDispatch(self::REQUEST_ID);
        try {
            $page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK, $this->request());
            self::fail('The page should refuse before asking the archive owner');
        } catch (ValidationException $failure) {
            self::assertSame($reason, $failure->getMessage());
            self::assertFalse($page->actionReplyDeferred());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $page->endActionDispatch();
        }
    }

    /** @return iterable<string, array{?ChangeLogBatchState, string}> Persisted facts that prevent acceptance */
    public static function pageRefusals(): iterable
    {
        yield 'no batch' => [null, 'Month ' . self::MONTH . ' is not in the archive'];
        yield 'transferring' => [ChangeLogBatchState::Transferring, 'Month ' . self::MONTH . ' is moving to the archive'];
        yield 'archived' => [ChangeLogBatchState::Archived, 'Month ' . self::MONTH . ' is already in the archive'];
        yield 'returning' => [
            ChangeLogBatchState::Returning,
            'Month ' . self::MONTH . ' is returning to the database: send it back when it is returned',
        ];
        yield 'already sent back' => [ChangeLogBatchState::Returned, 'Month ' . self::MONTH . ' has already been sent back'];
    }

    public function testTheOwnerRefusesWhenTheBatchIsNoLongerReturned(): void
    {
        $this->putBatch(ChangeLogBatchState::Returned, protected: true);
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $ask = $this->sendRequest($page);
        $this->putBatch(ChangeLogBatchState::Archived);

        $reply = $this->deliver($page, $ask);

        self::assertInstanceOf(PageActionErrorSignalData::class, $reply);
        self::assertSame('Only a returned month can be sent back', $reply->reason);
        self::assertSame('fail', $reply->getEnvelopeOutcome());
        self::assertSame(ChangeLogBatchState::Archived->value, Hilos::$db->changeLogBatches->readForTransfer($this->month)?->state);
    }

    public function testTheOwnerRefusesWhileTheBackupHoldsTheBoundary(): void
    {
        $this->putBatch(ChangeLogBatchState::Returned, protected: true);
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $ask = $this->sendRequest($page);

        $reply = ChangeLogArchiveBoundary::tryHold(fn () => $this->deliver($page, $ask));

        self::assertInstanceOf(PageActionErrorSignalData::class, $reply);
        self::assertSame('The archive is being backed up: send month ' . self::MONTH . ' back when the backup is done', $reply->reason);
        self::assertSame('fail', $reply->getEnvelopeOutcome());
        self::assertTrue($this->nightProtection());
    }

    private function sendRequest(ChangeLogArchivePage $page): ChangeLogArchiverSendBackMonthSignalData
    {
        $page->beginActionDispatch(self::REQUEST_ID);
        try {
            self::assertNull($page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK, $this->request()));
            self::assertTrue($page->actionReplyDeferred());
        } finally {
            $page->endActionDispatch();
        }

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal->signalType->getType());
        self::assertSame(HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $ask = $signal->data->data;
        self::assertInstanceOf(ChangeLogArchiverSendBackMonthSignalData::class, $ask);
        self::assertSame($this->month, $ask->month->toString());
        self::assertSame(self::REQUEST_ID, $ask->requestId);
        self::assertSame(self::ACCEPT_KEY, $ask->acceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return ChangeLogArchiverSendBackMonthSignalData::fromArray($ask->toArray());
    }

    private function deliver(
        ChangeLogArchivePage $page,
        ChangeLogArchiverSendBackMonthSignalData $ask,
    ): PageActionSuccessSignalData|PageActionErrorSignalData {
        $this->acceptAtOwner(new DemoHilosChangeLogArchiverAgent(), $ask);
        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
                self::assertNull($answer);
                self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE, $signal->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $answer = $signal->data->data;
                self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
            }
        }
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);

        return $this->relayAnswer($page, $answer);
    }

    private function acceptAtOwner(DemoHilosChangeLogArchiverAgent $owner, ChangeLogArchiverSendBackMonthSignalData $ask): void
    {
        ExecutionContext::run(
            new ExecutionFrame(self::OWNER),
            static fn () => $owner->onSignalAgent(
                new AgentSignalData($ask),
                'agent',
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH,
            ),
        );
    }

    private function relayAnswer(ChangeLogArchivePage $page, HandoverAnswerSignalData $answer): PageActionSuccessSignalData|PageActionErrorSignalData
    {
        $page->onSignalAgent(
            new AgentSignalData(HandoverAnswerSignalData::fromArray($answer->toArray())),
            'agent',
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE,
        );

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $reply = $signal->data->data;
        self::assertTrue($reply instanceof PageActionSuccessSignalData || $reply instanceof PageActionErrorSignalData);
        self::assertSame(
            $reply instanceof PageActionSuccessSignalData ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR,
            $signal->signalName->getName(),
        );
        self::assertSame(self::REQUEST_ID, $reply->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK, $reply->action);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $reply;
    }

    private function request(): HilosChangeLogBatchSendBackActionDTO
    {
        return HilosChangeLogBatchSendBackActionDTO::fromArray([HilosChangeLogBatchSendBackActionDTO::month => $this->month]);
    }

    private function putBatch(ChangeLogBatchState $state, bool $protected = false): void
    {
        Database::sql(
            'INSERT INTO ' . self::batchTable() . ' (month, state, protected_from_night, file_version, file_sha256) VALUES (?, ?, ?, 1, ?)'
            . ' ON DUPLICATE KEY UPDATE state = ?, protected_from_night = ?',
            [$this->month, $state->value, (int)$protected, hash(ContentHash::ALGORITHM, $this->month), $state->value, (int)$protected],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        );
    }

    private function nightProtection(): bool
    {
        $protected = Database::sql(
            'SELECT protected_from_night FROM ' . self::batchTable() . ' WHERE month = ?',
            [$this->month],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->field(EntityChangeLogBatch::protected_from_night);
        self::assertNotNull($protected);

        return (bool)$protected;
    }

    private static function batchTable(): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.' . ChangeLogDatabase::identifier(EntityChangeLogBatch::_table);
    }

    /**
     * @param int $months Persisted retention for the case
     * @param Closure(): void $work Case run with the retention override in place
     */
    private function withRetention(int $months, Closure $work): void
    {
        OwnershipDeclaration::claimDb(SettingsLibraryAgent::class, self::RETENTION_OWNER);
        $writer = new ExecutionFrame(self::RETENTION_OWNER);
        try {
            $setting = ExecutionContext::run($writer, static fn () => Hilos::$db->settings->actions->add(
                ChangeLogRetention::SETTING_KEY,
                $months,
                Hilos::$setting->catalog(),
            ));
            try {
                $this->drainSignals();
                $work();
            } finally {
                ExecutionContext::run($writer, $setting->actions->delete(...));
            }
        } finally {
            TruthSourceRegistry::unregisterAgent(self::RETENTION_OWNER);
        }
    }
}
