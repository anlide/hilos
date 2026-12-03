<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Database\Database;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogArchivePage;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Daemon\WorkerManager;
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
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverReturnMonthSignalData;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Files\ContentHash;
use Hilos\Hilos;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchReturnActionDTO;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTableRow;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

/** The Archive page hands a tracked request to the batch owner and relays the owner's decision. */
final class ChangeLogBatchReturnActionTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-return-action-test';
    private const string ACCEPT_KEY = 'archive-return-admin';
    private const string REQUEST_ID = 'return-month-request';
    private const string MONTH = '2004-08';
    private const string OTHER_MONTH = '2004-07';
    private const string SUCCESS = 'Month ' . self::MONTH . ' is returning to the database';

    private ?SignalRouter $previousRouter;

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
                'DELETE FROM ' . self::batchTable() . ' WHERE month IN (?, ?)',
                [self::MONTH, self::OTHER_MONTH],
                index: ChangeLogDatabase::CONNECTION_INDEX,
            );
        } finally {
            TruthSourceRegistry::unregisterAgent(self::OWNER);
            Hilos::$sr = $this->previousRouter;
            parent::tearDown();
        }
    }

    public function testTheOwnerAcceptsBeforeDoingFileWorkAndThePageAnswersTheTrackedRequest(): void
    {
        self::putBatch(self::MONTH, ChangeLogBatchState::Archived, ChangeLogBatchReturnRefusal::FileMissing);
        $worker = new ChatWorkerManager(1);
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $owner = new DemoHilosChangeLogArchiverAgent();
        $owner->onStart();
        $owner->armCronRuleForTest(ChangeLogNightlyTransfer::RULE_NAME);
        $ask = $this->sendRequest($page);
        self::assertSame(ChangeLogBatchState::Archived->value, Hilos::$db->changeLogBatches->readForTransfer(self::MONTH)?->state);

        $this->acceptAtOwner($owner, $ask);
        ExecutionContext::run(new ExecutionFrame(self::OWNER), static function () use ($owner): void {
            $owner->onSignalAgent(
                new AgentSignalData(new ChangeLogArchiverPrepareBackupSignalData('prepare-copy', '2026-03-19_03-29-50')),
                'agent',
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP,
            );
            $owner->onTick();
        });

        $batch = Hilos::$db->changeLogBatches->readForTransfer(self::MONTH);
        self::assertNotNull($batch);
        self::assertSame(ChangeLogBatchState::Returning->value, $batch->state);
        self::assertNull($batch->returnManifestSha256);
        self::assertNull($batch->returnRefusal);

        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$workerSocket, $daemonSocket] = $sockets;
        $link = new ArchiveReturnActionTestLink($workerSocket);
        $peer = new ArchiveReturnActionTestLink($daemonSocket);
        (new ReflectionProperty(WorkerManager::class, 'daemonClient'))->setValue($worker, $link);
        $receivedBeforeWork = null;
        try {
            (new ReflectionMethod(WorkerManager::class, 'dispatchSignals'))->invoke($worker);
            self::assertTrue($link->hasPendingWrite());
            $declare = new ReflectionMethod(WorkerManager::class, 'declareLongOperation');
            $owner->bindLongOperation(static function (string $what, float $seconds) use ($declare, $worker, $peer, &$receivedBeforeWork): void {
                $declare->invoke($worker, self::OWNER, $what, $seconds);
                if ($receivedBeforeWork === null) {
                    $peer->read();
                    $receivedBeforeWork = [];
                    while (($frame = $peer->getNextMessage()) !== null) {
                        $receivedBeforeWork[] = $frame;
                    }
                }
            });
            ExecutionContext::run(new ExecutionFrame(self::OWNER), $owner->onTick(...));
        } finally {
            $link->close();
            $peer->close();
        }

        self::assertNotNull($receivedBeforeWork);
        $dbSync = $receivedBeforeWork[0] ?? null;
        self::assertInstanceOf(WorkerDbSyncUpdatedMessageDTO::class, $dbSync);
        self::assertSame(self::MONTH, $dbSync->signalData->idString);
        self::assertSame(ChangeLogBatchState::Returning->value, $dbSync->signalData->row[EntityChangeLogBatch::state]);
        $answerFrame = $receivedBeforeWork[1] ?? null;
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $answerFrame);
        self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE, $answerFrame->signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $answerFrame->signal->data);
        $answer = $answerFrame->signal->data->data;
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        self::assertInstanceOf(WorkerLongOperationDTO::class, end($receivedBeforeWork));
        self::assertSame(ChangeLogBatchState::Archived->value, Hilos::$db->changeLogBatches->readForTransfer(self::MONTH)?->state);

        // Switch to the page worker's outgoing queue to relay the reply.
        Hilos::$sr = new SignalRouter();
        $reply = $this->relayAnswer($page, $answer);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply);
        self::assertSame(self::SUCCESS, $reply->message);
    }

    public function testTheBackgroundAttemptRecordsTheFileRefusalOnTheArchivedRow(): void
    {
        self::putBatch(self::MONTH, ChangeLogBatchState::Archived);
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $owner = new DemoHilosChangeLogArchiverAgent();
        $ask = $this->sendRequest($page);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $this->deliver($page, $ask, $owner));

        ExecutionContext::run(new ExecutionFrame(self::OWNER), $owner->onTick(...));
        ExecutionContext::run(new ExecutionFrame(self::OWNER), $owner->onTick(...));

        $batch = Hilos::$db->changeLogBatches->readForTransfer(self::MONTH);
        self::assertNotNull($batch);
        $row = HilosChangeLogBatchesTableRow::fromBatch($batch);
        self::assertSame(ChangeLogBatchState::Archived->value, $row->state);
        self::assertTrue($row->canReturn);
        self::assertSame('Month 2004-08 stays in the archive: its file 2004-08.v1.jsonl.gz is missing', $row->returnRefusal);
    }

    #[DataProvider('pageRefusals')]
    public function testThePageRefusesWithoutForwarding(
        ?ChangeLogBatchState $state,
        ?ChangeLogBatchState $otherState,
        string $reason,
    ): void {
        if ($state !== null) {
            self::putBatch(self::MONTH, $state);
        }
        if ($otherState !== null) {
            self::putBatch(self::OTHER_MONTH, $otherState);
        }
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $page->beginActionDispatch(self::REQUEST_ID);
        try {
            $page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN, self::request());
            self::fail('The page should refuse before asking the archive owner');
        } catch (ValidationException $failure) {
            self::assertSame($reason, $failure->getMessage());
            self::assertFalse($page->actionReplyDeferred());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $page->endActionDispatch();
        }
    }

    /** @return iterable<string, array{?ChangeLogBatchState, ?ChangeLogBatchState, string}> Persisted facts that prevent acceptance */
    public static function pageRefusals(): iterable
    {
        yield 'no batch' => [null, null, 'Month ' . self::MONTH . ' is not in the archive'];
        yield 'transferring' => [ChangeLogBatchState::Transferring, null, 'Month ' . self::MONTH . ' is moving to the archive'];
        yield 'returning' => [ChangeLogBatchState::Returning, null, 'Month ' . self::MONTH . ' is already returning to the database'];
        yield 'returned' => [ChangeLogBatchState::Returned, null, 'Month ' . self::MONTH . ' is already in the database'];
        $otherMoving = 'Month ' . self::OTHER_MONTH . ' is still on its way: return another month when it is done';
        yield 'another transfer' => [ChangeLogBatchState::Archived, ChangeLogBatchState::Transferring, $otherMoving];
        yield 'another return' => [ChangeLogBatchState::Archived, ChangeLogBatchState::Returning, $otherMoving];
    }

    public function testTheOwnerRechecksACompetingReturnAndThePageRelaysTheRefusal(): void
    {
        self::putBatch(self::MONTH, ChangeLogBatchState::Archived);
        self::putBatch(self::OTHER_MONTH, ChangeLogBatchState::Archived);
        $page = new ChangeLogArchivePage(new DemoHilosChangeLogAgent());
        $ask = $this->sendRequest($page);

        self::assertInstanceOf(ChangeLogBatch::class, ExecutionContext::run(
            new ExecutionFrame(self::OWNER),
            static fn () => (new ChangeLogBatchReturn())->request(ChangeLogMonth::fromString(self::OTHER_MONTH)),
        ));
        $this->drainSignals();

        $reply = $this->deliver($page, $ask);

        self::assertInstanceOf(PageActionErrorSignalData::class, $reply);
        self::assertSame('Month ' . self::OTHER_MONTH . ' is still on its way: return another month when it is done', $reply->reason);
        self::assertSame('fail', $reply->getEnvelopeOutcome());
        self::assertSame(ChangeLogBatchState::Archived->value, Hilos::$db->changeLogBatches->readForTransfer(self::MONTH)?->state);
    }

    private function sendRequest(ChangeLogArchivePage $page): ChangeLogArchiverReturnMonthSignalData
    {
        $page->beginActionDispatch(self::REQUEST_ID);
        try {
            self::assertNull($page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN, self::request()));
            self::assertTrue($page->actionReplyDeferred());
        } finally {
            $page->endActionDispatch();
        }

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal->signalType->getType());
        self::assertSame(HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $ask = $signal->data->data;
        self::assertInstanceOf(ChangeLogArchiverReturnMonthSignalData::class, $ask);
        self::assertSame(self::MONTH, $ask->month->toString());
        self::assertSame(self::REQUEST_ID, $ask->requestId);
        self::assertSame(self::ACCEPT_KEY, $ask->acceptKey);
        self::assertSame(self::SUCCESS, $ask->successMessage);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return ChangeLogArchiverReturnMonthSignalData::fromArray($ask->toArray());
    }

    private function deliver(
        ChangeLogArchivePage $page,
        ChangeLogArchiverReturnMonthSignalData $ask,
        ?DemoHilosChangeLogArchiverAgent $owner = null,
    ): PageActionSuccessSignalData|PageActionErrorSignalData {
        $this->acceptAtOwner($owner ?? new DemoHilosChangeLogArchiverAgent(), $ask);
        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
                self::assertNull($answer);
                self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE, $signal->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $answer = $signal->data->data;
                self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
            }
        }
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);

        return $this->relayAnswer($page, $answer);
    }

    private function acceptAtOwner(DemoHilosChangeLogArchiverAgent $owner, ChangeLogArchiverReturnMonthSignalData $ask): void
    {
        ExecutionContext::run(
            new ExecutionFrame(self::OWNER),
            static fn () => $owner->onSignalAgent(
                new AgentSignalData($ask),
                'agent',
                HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH,
            ),
        );
    }

    private function relayAnswer(ChangeLogArchivePage $page, HandoverAnswerSignalData $answer): PageActionSuccessSignalData|PageActionErrorSignalData
    {
        $page->onSignalAgent(
            new AgentSignalData(HandoverAnswerSignalData::fromArray($answer->toArray())),
            'agent',
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE,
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
        self::assertSame(HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN, $reply->action);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $reply;
    }

    private static function request(): HilosChangeLogBatchReturnActionDTO
    {
        return HilosChangeLogBatchReturnActionDTO::fromArray([HilosChangeLogBatchReturnActionDTO::month => self::MONTH]);
    }

    private static function putBatch(string $month, ChangeLogBatchState $state, ?ChangeLogBatchReturnRefusal $refusal = null): void
    {
        Database::sql(
            'INSERT INTO ' . self::batchTable() . ' (month, state, file_version, file_sha256, return_refusal) VALUES (?, ?, 1, ?, ?)',
            [$month, $state->value, hash(ContentHash::ALGORITHM, $month), $refusal?->value],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        );
    }

    private static function batchTable(): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.' . ChangeLogDatabase::identifier(EntityChangeLogBatch::_table);
    }
}

final class ArchiveReturnActionTestLink extends WorkerDaemonClient
{
    public function __construct(Socket $socket)
    {
        socket_set_nonblock($socket);
        $this->socket = $socket;
        $this->state = DaemonConnectionState::CONNECTED;
    }
}
