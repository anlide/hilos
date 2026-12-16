<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReserveDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Action\ActionReply;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Files\Upload\AbstractUploadTarget;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsTmpDirectory;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Feature\Definition\UploadsFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Process;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Files\Upload\DTO\UploadCancelActionDTO;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\DTO\UploadInitReplyDTO;
use Hilos\Files\Upload\DTO\UploadCreditSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Files\Upload\UploadFrame;
use Hilos\Files\Upload\UploadPhase;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Files\Upload\UploadMemoryPool;
use Hilos\Hilos;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadConsumedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Socket\Worker\DTO\WorkerUploadSettingsDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\WebSocket\Exception\InvalidFrameException;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/** Actual daemon drain, agent-start hold and WorkerServer delivery share one production ledger. */
final class UploadMemoryMasterActivationTest extends TestCase
{
    use UploadPlacementFixture;

    private string $previousApp;
    private ?RtContext $previousRt;
    private ?SignalRouter $previousRouter;
    private ?EnvAccessor $previousEnv;
    private UploadMemoryActivationManager $manager;
    private UploadMemoryMaster $memory;
    private UploadMemoryPool $pool;

    protected function setUp(): void
    {
        $this->previousApp = Hilos::appClass();
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousEnv = Hilos::$env;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, UploadMemoryActivationApp::class);
        Hilos::$env = new EnvAccessor();
        Hilos::$rt = new UploadMemoryActivationContext();
        Hilos::$rt->mountFeatureRuntime([new UploadsFeature()]);
        $this->manager = new UploadMemoryActivationManager();
        $this->memory = new ReflectionProperty(DaemonManager::class, 'uploadMemory')->getValue($this->manager);
        $this->pool = new ReflectionProperty(UploadMemoryMaster::class, 'pool')->getValue($this->memory);
    }

    protected function tearDown(): void
    {
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousRouter;
        Hilos::$env = $this->previousEnv;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
    }

    /** One live socket cannot retain an unbounded set of requests for uploads it never initialized. */
    public function testUnknownCreditRequestsRetainOnlyTheExistingConnectionBound(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->setUploadMemoryPoolSink($this->memory);
        new ReflectionProperty($client, 'handshakeCompleted')->setValue($client, true);
        new ReflectionProperty($client, 'acceptKey')->setValue($client, 'flood');
        $rejected = [];
        for ($index = 0; $index < 320; $index++) {
            new ReflectionMethod($client, 'onFrame')->invoke($client, json_encode([
                'type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST,
                'clientUploadId' => 'unknown_' . $index, 'bytes' => 1,
            ], JSON_THROW_ON_ERROR));
            $request = Hilos::$sr->getNextQueuedSignal();
            self::assertInstanceOf(UploadCreditRequestSignalData::class, $request->data);
            self::assertSame('flood', $request->data->acceptKey);
            $this->memory->requestCredit($request->data);
            while (($reply = Hilos::$sr->getNextQueuedSignal()) !== null) {
                self::assertSame(HilosSignalConstants::HILOS_UPLOAD_STATE, $reply->signalName->getName());
                self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
                self::assertSame('flood', $reply->data->targetAcceptKey);
                self::assertInstanceOf(UploadStateSignalData::class, $reply->data->data);
                self::assertNull($reply->data->data->phase);
                $rejected[] = $reply->data->data->clientUploadId;
            }
        }
        $demands = new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory);
        self::assertCount(UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION, $demands['flood'],
            '320 unknown requests must retain only the 16 existing upload slots');
        self::assertSame(array_map(static fn (int $id): string => 'unknown_' . $id, range(16, 319)), $rejected);
        self::assertSame(0, $this->pool->getUsedBytes());
        for ($pass = 0; $pass < 3; $pass++) {
            $this->memory->onUploadsChanged();
            $this->memory->afterDispatch();
            self::assertFalse(new ReflectionProperty(UploadMemoryMaster::class, 'needsWake')->getValue($this->memory));
            self::assertSame($demands, new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory));
            self::assertSame([], $this->takeCredits());
        }
        $this->memory->getUploadInput('flood')->close();
        $this->memory->onUploadConnectionClosed('flood');
        self::assertSame([], new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory));
    }

    /** @return iterable<string, array{mixed}> The init grammar and strict input types also bind credit requests */
    public static function invalidCreditIds(): iterable
    {
        yield 'above signature limit' => [str_repeat('a', UploadFrame::MAX_ID_LENGTH + 1)];
        yield 'large retained string' => [str_repeat('a', 65536)];
        yield 'separator' => ['file|other'];
        yield 'whitespace' => ['file name'];
        yield 'newline' => ["file\n"];
        yield 'non ASCII' => ['файл'];
        yield 'empty' => [''];
        yield 'integer without coercion' => [123];
        yield 'boolean without coercion' => [false];
        yield 'array without coercion' => [['file']];
        yield 'null without coercion' => [null];
    }

    /** @param mixed $id Invalid wire value which must never reach the router or demand store */
    #[DataProvider('invalidCreditIds')]
    public function testInvalidCreditIdentityIsRefusedBeforeRouting(mixed $id): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->setUploadMemoryPoolSink($this->memory);
        new ReflectionProperty($client, 'handshakeCompleted')->setValue($client, true);
        new ReflectionProperty($client, 'acceptKey')->setValue($client, 'actual');
        try {
            new ReflectionMethod($client, 'onFrame')->invoke($client, json_encode([
                'type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST,
                'clientUploadId' => $id, 'bytes' => 3,
            ], JSON_THROW_ON_ERROR));
            self::fail('Invalid upload identity entered the credit route');
        } catch (InvalidFrameException) {
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame([], new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory));
            self::assertSame(0, $this->pool->getUsedBytes());
        }
    }

    /** All legitimate late replicas fit; repeats and changed-size requests never take another slot. */
    public function testTheWholeConnectionBoundSurvivesLateDeclarationsAndRepeats(): void
    {
        $this->memory->getUploadInput('a');
        $this->memory->getUploadInput('b');
        for ($index = 0; $index < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; $index++) {
            for ($repeat = 0; $repeat < 5; $repeat++) {
                $this->memory->requestCredit(new UploadCreditRequestSignalData('a', 'late_' . $index, 2));
            }
        }
        $this->memory->requestCredit(new UploadCreditRequestSignalData('a', 'late_0', 3));
        $this->memory->requestCredit(new UploadCreditRequestSignalData('b', 'late_0', 7));
        $demands = new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory);
        self::assertCount(16, $demands['a']);
        self::assertCount(1, $demands['b']);
        self::assertSame(2, $demands['a']['late_0']->request->bytes);
        self::assertSame([], $this->takeCredits());
        self::assertSame(0, $this->pool->getUsedBytes());

        for ($index = 0; $index < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; $index++) {
            $this->declare('a', 'late_' . $index, 2);
        }
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes(), 'Declarations do not invent a missing settings report');
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(32));
        self::assertSame(array_map(static fn (int $id): array => ['a', 'late_' . $id, 2], range(0, 15)), $this->takeCredits());
        self::assertSame(32, $this->pool->getUsedBytes());
        self::assertNull($this->pool->getSendUpToBytes('b', 'late_0'), 'The same id on another socket is not declared');
        $this->memory->requestCredit(new UploadCreditRequestSignalData('a', 'late_0', 9));
        $this->memory->cancel('b', 'late_0');
        self::assertSame(2, $this->pool->getSendUpToBytes('a', 'late_0'));
        self::assertSame(32, $this->pool->getUsedBytes());
        self::assertSame([], $this->takeCredits());
    }

    /** A terminal phase applied in the current drain frees its old slot before another request is judged. */
    public function testFullMetadataAdmissionReconcilesAlreadyAppliedSourceChanges(): void
    {
        $this->memory->getUploadInput('a');
        for ($index = 0; $index < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; $index++) {
            $this->declare('a', 'old_' . $index, 1);
        }
        $this->manager->drain();
        for ($index = 0; $index < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; $index++) {
            $this->memory->requestCredit(new UploadCreditRequestSignalData('a', 'old_' . $index, 1));
        }
        self::assertTrue(new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory)['a']['old_0']->admitted);
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::RT_SYNC_UPDATED), new SignalName('rt_sync_updated'),
            new RtSyncUpdatedSignalData(StateHilosUpload::RT_COLLECTION, StateHilosUpload::keyFor('a', 'old_0'),
                [StateHilosUpload::phase => UploadPhase::FAILED->value]));
        $this->request('a', 'next', 1);
        $this->manager->drain();
        self::assertSame(UploadPhase::FAILED, Hilos::$rt->hilosUploads->find('a', 'old_0')->phase);
        $demands = new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory);
        self::assertCount(16, $demands['a']);
        self::assertArrayNotHasKey('old_0', $demands['a']);
        self::assertArrayHasKey('next', $demands['a'], 'A replacement keeps its one original request');
        $this->declare('a', 'next', 1);
        $this->manager->drain();
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(16));
        self::assertCount(16, $this->takeCredits());
        self::assertSame(1, $this->pool->getSendUpToBytes('a', 'next'));
    }

    /** Socket cleanup deletes waits, while already assigned bytes remain owed to the exact worker. */
    public function testWaitingMetadataCleanupPreservesOtherSocketsAndAcceptedDebt(): void
    {
        $this->startUpload('a', 'file', 5, 5);
        $this->queueBytes('a', 'file', 'abc');
        $this->manager->drain();
        $this->manager->started();
        $this->manager->drain();
        $worker = $this->manager->workers->worker;
        $receipt = $worker->messages()[0]->uploadReceiptId;
        $this->memory->getUploadInput('b');
        $this->memory->requestCredit(new UploadCreditRequestSignalData('b', 'file', 2));
        for ($index = 0; $index < 32; $index++) {
            $this->memory->requestCredit(new UploadCreditRequestSignalData('a', 'wait_' . $index, 1));
            $this->memory->cancel('a', 'wait_' . $index);
        }
        $this->memory->requestCredit(new UploadCreditRequestSignalData('a', 'last_wait', 1));
        $this->memory->getUploadInput('a')->close();
        $this->memory->onUploadConnectionClosed('a');
        $demands = new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory);
        self::assertSame(['b'], array_keys($demands));
        self::assertSame(['file'], array_keys($demands['b']));
        self::assertSame(3, $this->pool->getUsedBytes(), 'Closing releases only the two unused bytes');
        $worker->receive(new WorkerUploadConsumedDTO([$receipt]));
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertSame([], $this->takeCredits());
        $this->declare('b', 'file', 2);
        $this->manager->drain();
        self::assertSame(2, $this->pool->getUsedBytes());
        self::assertSame(2, $this->pool->getSendUpToBytes('b', 'file'));
        $this->memory->cancel('b', 'file');
        self::assertSame([], new ReflectionProperty(UploadMemoryMaster::class, 'demands')->getValue($this->memory));
        self::assertSame(0, $this->pool->getUsedBytes());
    }

    public function testSuspensionLateDeclarationAndSettingsReportsWakeTheActualServiceQueue(): void
    {
        $this->memory->getUploadInput('socket-a');
        $this->request('socket-a', 'first', 8);
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertSame([], $this->takeCredits());

        $worker = $this->manager->workers->worker;
        $worker->receive(new WorkerUploadSettingsDTO(3));
        self::assertSame(3, $this->pool->getLimitBytes());
        self::assertSame(0, $this->pool->getUsedBytes(), 'A setting is not an upload declaration');
        $this->declare('socket-a', 'first', 8);
        $this->manager->drain();
        self::assertSame(3, $this->pool->getUsedBytes());
        self::assertSame(3, $this->pool->getSendUpToBytes('socket-a', 'first'));

        $this->request('socket-a', 'first', 8);
        $this->manager->drain();
        self::assertSame(3, $this->pool->getUsedBytes(), 'A repeat never makes a second request');
        $worker->receive(new WorkerUploadSettingsDTO(1));
        self::assertSame(3, $this->pool->getUsedBytes(), 'Shrink preserves published windows');
        $worker->receive(new WorkerUploadSettingsDTO(8));
        $credits = $this->takeCredits();
        self::assertSame([['socket-a', 'first', 8]], $credits);
        self::assertSame(8, $this->pool->getUsedBytes());
    }

    public function testFifoPartialWindowsAndOnlyTheExactWorkerCanSettle(): void
    {
        $this->memory->getUploadInput('a');
        $this->memory->getUploadInput('b');
        $this->declare('a', 'one', 5);
        $this->declare('b', 'two', 2);
        $this->manager->drain();
        $this->request('a', 'one', 5);
        $this->request('b', 'two', 2);
        $this->manager->drain();
        $worker = $this->manager->workers->worker;
        $worker->receive(new WorkerUploadSettingsDTO(3));
        self::assertSame([['a', 'one', 3]], $this->takeCredits());

        $this->queueBytes('a', 'one', 'abc');
        $this->manager->drain();
        self::assertSame(3, $this->pool->getUsedBytes(), 'The real agent-start hold retains raw bytes');
        $this->manager->started();
        $this->manager->drain();
        $wire = $worker->messages();
        self::assertCount(1, $wire);
        self::assertNotNull($wire[0]->uploadReceiptId);
        self::assertSame(3, $this->pool->getUsedBytes(), 'Delivery still awaits the exact worker receipt');

        $foreign = new UploadMemoryActivationWorker($this->manager->roster(), $this->manager->workers);
        $foreign->setUploadMemoryPoolSink($this->memory);
        $foreign->receive(new WorkerUploadConsumedDTO([$wire[0]->uploadReceiptId]));
        self::assertSame(3, $this->pool->getUsedBytes(), 'A replacement with the same worker index is foreign');
        $worker->receive(new WorkerUploadConsumedDTO(['stale:receipt', $wire[0]->uploadReceiptId, $wire[0]->uploadReceiptId]));
        self::assertSame([['b', 'two', 2], ['a', 'one', 4]], $this->takeCredits());
        self::assertSame(3, $this->pool->getUsedBytes());
    }

    public function testFailedStartDropsPayloadBeforePendingBytesAreReleased(): void
    {
        $this->startUpload('a', 'file', 5, 5);
        $this->queueBytes('a', 'file', 'abc');
        $this->manager->drain();
        $this->memory->cancel('a', 'file');
        self::assertSame(3, $this->pool->getUsedBytes());
        $this->manager->onAgentStartFailed(HilosAgentType::HILOS_UPLOADS, 'unit refusal');
        self::assertSame(3, $this->pool->getUsedBytes(), 'No release inside a stack that still held the raw frame');
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes());
    }

    public function testSocketCloseKeepsMasterHeldAndWorkerAssignedBytes(): void
    {
        $this->startUpload('a', 'file', 5, 5);
        $this->queueBytes('a', 'file', 'abc');
        $this->manager->drain();
        $this->memory->getUploadInput('a')->close();
        $this->memory->onUploadConnectionClosed('a');
        $this->manager->drain();
        self::assertSame(3, $this->pool->getUsedBytes());
        $this->manager->started();
        $this->manager->drain();
        self::assertNotNull($this->manager->workers->worker->messages()[0]->uploadReceiptId);
        self::assertSame(3, $this->pool->getUsedBytes());
    }

    /** @return iterable<string, array{bool}> Both orders of the independent lifecycle facts */
    public static function exitOrders(): iterable
    {
        yield 'EOF first' => [true];
        yield 'process exit first' => [false];
    }

    #[DataProvider('exitOrders')]
    public function testOnlyProcessExitTogetherWithQueueDeletionDiscardsTheChannel(bool $eofFirst): void
    {
        $this->startUpload('a', 'file', 3, 3);
        $this->queueBytes('a', 'file', 'abc');
        $this->manager->drain();
        $this->manager->started();
        $this->manager->drain();
        $worker = $this->manager->workers->worker;
        $ipc = $worker->connectIpc(1);
        $worker->write();
        self::assertSame('{', $ipc->acceptorEnd()->read(1));
        self::assertTrue($worker->hasPendingWrite());
        if ($eofFirst) {
            $this->manager->workers->dropClient($worker);
            self::assertFalse($worker->hasPendingWrite());
            self::assertSame(3, $this->pool->getUsedBytes(), 'EOF alone does not prove process exit');
            $this->manager->workers->reportExit();
        } else {
            $this->manager->workers->reportExit();
            self::assertSame(3, $this->pool->getUsedBytes(), 'Process exit alone does not delete queued IPC');
            $this->manager->workers->dropClient($worker);
        }
        self::assertSame(0, $this->pool->getUsedBytes());
        $this->manager->workers->reportExit();
        self::assertSame(0, $this->pool->getUsedBytes(), 'A repeated exit cannot settle twice');
    }

    public function testWrongSizeAndZeroSizeNeverReserve(): void
    {
        $this->memory->getUploadInput('a');
        $this->declare('a', 'file', 3);
        $this->manager->drain();
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(10));
        $this->request('a', 'file', 4);
        $this->request('a', 'empty', 0);
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertSame([], $this->takeCredits());
    }

    public function testTheTwoRegisteredServersReceiveTheSameInitiallySuspendedOwner(): void
    {
        $server = new class('127.0.0.1', 0) extends WebSocketServer {
            protected function onCreateClient($socket): WebSocketClientInterface
            {
                return WebSocketClientTestProbe::createSocketless();
            }
            protected function onStart(): void
            {
            }
        };
        $this->manager->registerServer($server);
        self::assertSame($this->memory, new ReflectionProperty(WebSocketServer::class, 'uploadMemoryPoolSink')->getValue($server));
        self::assertSame($this->memory, new ReflectionProperty(WorkerServer::class, 'uploadMemoryPoolSink')->getValue($this->manager->workers));
        self::assertSame(0, $this->pool->getLimitBytes());
    }

    public function testAStaleDeclarationWaitsForTheActualFreshnessFact(): void
    {
        $this->memory->getUploadInput('a');
        $this->declare('a', 'file', 3);
        $this->manager->drain();
        $rowId = StateHilosUpload::keyFor('a', 'file');
        RtStaleness::mark(StateHilosUpload::RT_COLLECTION, [$rowId], microtime(true));
        try {
            $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(3));
            $this->request('a', 'file', 3);
            $this->manager->drain();
            self::assertSame(0, $this->pool->getUsedBytes());
            new ReflectionMethod(DaemonManager::class, 'clearStaleness')->invoke(
                $this->manager, StateHilosUpload::RT_COLLECTION, [$rowId],
            );
            $this->manager->drain();
            self::assertSame(3, $this->pool->getUsedBytes());
        } finally {
            RtStaleness::clear(StateHilosUpload::RT_COLLECTION, [$rowId]);
        }
    }

    public function testAnUnroutedPayloadReleasesOnlyAfterTheRouterDropsItsLastReference(): void
    {
        $this->startUpload('a', 'file', 5, 5);
        Hilos::$sr = new SignalRouter();
        $this->queueBytes('a', 'file', 'abc');
        $this->memory->cancel('a', 'file');
        self::assertSame(3, $this->pool->getUsedBytes());
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes());
    }

    public function testAStaleCapacityWaitDoesNotHoldTheHealthyUploadBehindIt(): void
    {
        $this->startUpload('a', 'first', 6, 3);
        $this->memory->getUploadInput('b');
        $this->declare('b', 'second', 2);
        $this->request('b', 'second', 2);
        $this->manager->drain();
        $this->queueBytes('a', 'first', 'abc');
        $this->manager->drain();
        $this->manager->started();
        $this->manager->drain();
        $receipt = $this->manager->workers->worker->messages()[0]->uploadReceiptId;
        $rowId = StateHilosUpload::keyFor('a', 'first');
        RtStaleness::mark(StateHilosUpload::RT_COLLECTION, [$rowId], microtime(true));
        try {
            $this->manager->workers->worker->receive(new WorkerUploadConsumedDTO([$receipt]));
            self::assertSame([['b', 'second', 2]], $this->takeCredits());
            self::assertSame(2, $this->pool->getUsedBytes());
            self::assertSame(3, $this->pool->getSendUpToBytes('a', 'first'));
        } finally {
            RtStaleness::clear(StateHilosUpload::RT_COLLECTION, [$rowId]);
        }
    }

    public function testAReusedWorkerIndexCannotSubstituteTheProcessExitFact(): void
    {
        $this->startUpload('a', 'file', 3, 3);
        $this->queueBytes('a', 'file', 'abc');
        $this->manager->drain();
        $this->manager->started();
        $this->manager->drain();
        $worker = $this->manager->workers->worker;
        $ipc = $worker->connectIpc(1);
        $worker->write();
        self::assertSame('{', $ipc->acceptorEnd()->read(1));
        $this->manager->workers->dropClient($worker);
        $foreignProcess = $this->createMock(Process::class);
        $foreignProcess->method('getStatus')->willReturn([Process::STATUS_RUNNING => false]);
        $foreignProcess->method('getStdOut')->willReturn('');
        $foreignProcess->method('getStdErr')->willReturn('');
        new ReflectionMethod(WorkerServer::class, 'tickWorkerProcess')->invoke(
            $this->manager->workers, $foreignProcess, WorkerConstants::TYPE_REGULAR, 1, 'regular:1',
        );
        self::assertSame(3, $this->pool->getUsedBytes());
        $this->manager->workers->reportExit();
        self::assertSame(0, $this->pool->getUsedBytes());
    }

    public function testCreditDtoRoundTripsAndServerIgnoresClientSuppliedAcceptKey(): void
    {
        $request = new UploadCreditRequestSignalData('actual', 'file', 3);
        self::assertEquals($request, UploadCreditRequestSignalData::fromArray($request->toArray()));
        $credit = new UploadCreditSignalData('file', 3);
        self::assertEquals($credit, UploadCreditSignalData::fromArray($credit->toArray()));
        $client = WebSocketClientTestProbe::createSocketless();
        $client->setUploadMemoryPoolSink($this->memory);
        new ReflectionProperty($client, 'handshakeCompleted')->setValue($client, true);
        new ReflectionProperty($client, 'acceptKey')->setValue($client, 'actual');
        new ReflectionMethod($client, 'onFrame')->invoke($client, json_encode([
            'type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST,
            'acceptKey' => 'spoofed', 'clientUploadId' => 'file', 'bytes' => 3,
        ], JSON_THROW_ON_ERROR));
        $queued = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(UploadCreditRequestSignalData::class, $queued->data);
        self::assertSame('actual', $queued->data->acceptKey);
        self::assertSame(SignalSource::WEBSOCKET, $queued->signalSource->getSource());
    }

    /** A browser demand is read on the socket offering upload credit. */
    public function testUploadCreditRequestWireContract(): void
    {
        WireContract::read('frame/hilos_upload_credit_request.json')->prove([
            'declared-file' => function (WireContractCase $case): void {
                $client = $this->uploadClient('browser');
                $client->acceptJson($case->json());

                $queued = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($queued);
                self::assertSame(SignalTypeConstants::UPLOAD_CREDIT_REQUEST, $queued->signalType->getType());
                self::assertSame(SignalSource::WEBSOCKET, $queued->signalSource->getSource());
                self::assertInstanceOf(UploadCreditRequestSignalData::class, $queued->data);
                self::assertSame($client->acceptKey, $queued->data->acceptKey);
                self::assertSame('2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a', $queued->data->clientUploadId);
                self::assertSame(10, $queued->data->bytes);
            },
        ]);
    }

    /** A larger pool produces a second grant for the same declaration. */
    public function testUploadCreditWireContract(): void
    {
        WireContract::read('frame/hilos_upload_credit.json')->prove([
            'extended-window' => function (WireContractCase $case): void {
                $acceptKey = 'browser';
                $id = '2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a';
                $this->memory->getUploadInput($acceptKey);
                $this->declare($acceptKey, $id, 10);
                $this->manager->drain();

                $worker = $this->manager->workers->worker;
                $worker->receive(new WorkerUploadSettingsDTO(2));
                $this->memory->requestCredit(new UploadCreditRequestSignalData($acceptKey, $id, 10));
                self::assertSame([[$acceptKey, $id, 2]], $this->takeCredits());

                $worker->receive(new WorkerUploadSettingsDTO(5));
                $grant = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($grant);
                self::assertInstanceOf(WebSocketSignalData::class, $grant->data);
                self::assertSame($acceptKey, $grant->data->targetAcceptKey);
                $case->assertSent(WireContractServer::frame($grant));
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            },
        ]);
    }

    public function testARemoteOwnerWaitsWithMetadataWithoutPublishingOrAcceptingRawBytes(): void
    {
        $this->memory->getUploadInput('a');
        $this->declare('a', 'file', 3);
        $this->manager->drain();
        Hilos::$sr = new class extends SignalRouter {
            public function placeAgentDestination(AgentAddressedDestination $destination): AgentAddressedDestination
            {
                return new RemoteAgentDestination('node-b', $destination->agentType, $destination->agentIndex);
            }
        };
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(3));
        $this->request('a', 'file', 3);
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertNull($this->pool->getSendUpToBytes('a', 'file'));
        self::assertSame([], $this->takeCredits());
        $this->expectException(InvalidFrameException::class);
        $this->queueBytes('a', 'file', 'abc');
    }

    public function testRemoteBrowserWindowsSplitOneLogicalFrameAndPlacementChangeInterrupts(): void
    {
        $this->memory->getUploadInput('browser');
        $this->declare('browser', 'file', 5);
        $this->manager->drain();
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(8));
        [$server, $link, $pipe] = $this->connectUploadPeer();
        Hilos::$sr = $router = new UploadMemoryActivationPlacementRouter();
        $this->memory->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 5));
        self::assertSame([], $this->takeCredits(), 'No browser permission before the receiver grant');
        $first = PeerDTO::fromWire($pipe->drainWriter($link)[0]);
        self::assertInstanceOf(PeerUploadReserveDTO::class, $first);
        self::assertSame(5, $first->bytes);
        $this->memory->onPeerControl($link, new PeerUploadGrantedDTO($first->reservationId, 3));
        $this->memory->afterDispatch();
        self::assertSame([['browser', 'file', 3]], $this->takeCredits());
        $controls = array_map(PeerDTO::fromWire(...), $pipe->drainWriter($link));
        $requests = array_values(array_filter($controls, static fn(PeerDTO $frame): bool => $frame instanceof PeerUploadReserveDTO));
        self::assertCount(2, $requests);
        self::assertNotSame($requests[0]->reservationId, $requests[1]->reservationId);
        self::assertSame(2, $requests[1]->bytes);
        $this->memory->onPeerControl($link, new PeerUploadGrantedDTO($requests[1]->reservationId, 2));
        $this->memory->afterDispatch();
        self::assertSame([['browser', 'file', 5]], $this->takeCredits());
        $raw = "\x04fileABCDE";
        $this->memory->getUploadInput('browser')->observe($raw, strlen($raw));
        $receipt = $this->memory->getUploadInput('browser')->finishMessage();
        self::assertNotNull($receipt);
        $frame = new WebSocketFrameBinarySignalDTO('browser', $raw);
        $this->memory->onUploadFrameQueued($frame, $receipt);
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::FRAME_BINARY), new SignalName(SignalTypeConstants::FRAME_BINARY), $frame, ['trace' => 17]);
        self::assertTrue($server->sendSignalToNode('B', HilosAgentType::HILOS_UPLOADS, null, $signal));
        $frames = array_map(PeerDTO::fromWire(...), $pipe->drainWriter($link));
        $portions = array_values(array_filter($frames, static fn(PeerDTO $frame): bool => $frame instanceof PeerSignalDTO));
        self::assertCount(2, $portions);
        self::assertSame(['ABC', 'DE'], array_map(static fn(PeerSignalDTO $part): string =>
            UploadFrame::parse($part->signal->data->payload)->bytes, $portions));
        self::assertSame([3, 2], array_map(static fn(PeerSignalDTO $part): int => $part->uploadReservation->bytes, $portions));
        self::assertNotSame($portions[0]->uploadReservation->receiptId, $portions[1]->uploadReservation->receiptId);
        foreach ($portions as $part) {
            self::assertSame(['trace' => 17], $part->signal->meta);
            self::assertSame(SignalSource::WEBSOCKET, $part->signal->signalSource->getSource());
            self::assertSame(HilosAgentType::HILOS_UPLOADS, $part->agentType);
            self::assertSame('browser', $part->signal->data->acceptKey);
            self::assertSame('file', UploadFrame::parse($part->signal->data->payload)->clientUploadId);
        }
        $router->remoteOwner = 'C';
        $this->memory->onUploadsChanged();
        $this->memory->afterDispatch();
        $gone = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(HilosSignalConstants::HILOS_UPLOAD_STATE, $gone->signalName->getName());
        self::assertInstanceOf(UploadStateSignalData::class, $gone->data->data);
        self::assertSame('file', $gone->data->data->clientUploadId);
        self::assertNull($gone->data->data->phase);
        self::assertSame(5, $this->pool->getUsedBytes(), 'Placement change does not release still retained source portions');
    }

    public function testParkedRemoteUploadIsInterruptedBeforeLocalWorkerDelivery(): void
    {
        [$server, $link, $pipe, $router] = $this->grantRemoteBrowserWindow();
        $workers = $this->manager->workers;
        $this->queueBytes('browser', 'file', 'abc');
        $this->queueBytes('browser', 'file', 'd');
        $cancel = HilosSignalConstants::HILOS_UPLOAD_CANCEL;
        self::assertTrue($server->sendSignalToNode('B', HilosAgentType::HILOS_UPLOADS, null,
            new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::ACTION), new SignalName($cancel),
                new WebSocketActionSignalDTO('browser', $cancel, ['clientUploadId' => 'file'], 'cancel-file'))));
        $sentRequests = static function () use ($pipe, $link): array {
            $requests = [];
            foreach ($pipe->drainWriter($link) as $line) {
                $frame = PeerDTO::fromWire($line);
                if ($frame instanceof PeerSignalDTO) {
                    $requests[] = $frame->signal->data->requestId;
                }
            }
            return $requests;
        };

        $router->remoteOwner = null;
        $destination = $router->placeAgentDestination(new AgentDestination(HilosAgentType::HILOS_UPLOADS));
        self::assertInstanceOf(AgentDestination::class, $destination);
        self::assertSame($link, $server->uploadSessionToNode('B')->writer());
        $workers->ensureAgentUp($destination->agentType, $destination->agentIndex);
        $first = $router->getNextQueuedSignal();
        $raw = $first->data;
        $workers->sendSignalToAgent($destination->agentType, null, new DaemonAgentMessageDTO($destination->agentType, $first));
        unset($first);
        $workers->sendSignalToAgent(
            $destination->agentType, null, new DaemonAgentMessageDTO($destination->agentType, $router->getNextQueuedSignal()),
        );
        self::assertSame([], $workers->worker->messages());
        $gone = $router->getNextQueuedSignal();
        self::assertSame(HilosSignalConstants::HILOS_UPLOAD_STATE, $gone?->signalName->getName());
        self::assertSame('browser', $gone->data->targetAcceptKey);
        self::assertEquals(UploadStateSignalData::gone('file'), $gone->data->data);
        self::assertNull($this->pool->getSendUpToBytes('browser', 'file'));
        self::assertSame(4, $this->pool->getUsedBytes(), 'Only unused capacity is returned during interruption');

        $this->memory->afterDispatch();
        self::assertSame(3, $this->pool->getUsedBytes());
        self::assertSame([], $sentRequests(), 'The retained first portion still precedes the cancel');
        unset($raw);
        $this->memory->afterDispatch();
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertSame(['cancel-file'], $sentRequests());
        $this->memory->afterDispatch();
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertSame(['cancel-file'], $sentRequests());
        self::assertNull($router->getNextQueuedSignal());
    }

    /** @return iterable<string, array{string, string, bool}> Two socket reads and the timing of the next declaration */
    public static function partialBrowserUploads(): iterable
    {
        $head = "\x82\x88mask" . ("\x04file" ^ 'maskm');
        yield 'one frame without a current demand' => [$head, 'abc' ^ 'ask', false];
        yield 'one frame with a new demand' => [$head, 'abc' ^ 'ask', true];
        yield 'fragment and continuation with a new demand' => [
            "\x02\x86mask" . ("\x04filea" ^ 'maskma') . "\x80\x82tail", 'bc' ^ 'ta', true,
        ];
    }

    /**
     * @param string $head Enough wire bytes to admit the physical frame
     * @param string $tail Remaining raw bytes, masked for the current frame
     * @param bool $redeclareBeforeTail Whether the same id has already received a fresh local credit
     */
    #[DataProvider('partialBrowserUploads')]
    public function testPartialRemoteUploadKeepsItsCreditAfterPlacementAndRedeclaration(string $head, string $tail, bool $redeclareBeforeTail): void
    {
        [, $link, , $router] = $this->grantRemoteBrowserWindow();
        $client = $this->uploadClient('browser');
        $client->feed($head);
        self::assertNotSame('', $client->inputBytes());
        self::assertNull($router->getNextQueuedSignal());

        $router->remoteOwner = null;
        $this->memory->onUploadsChanged();
        $this->memory->afterDispatch();
        $gone = $router->getNextQueuedSignal();
        self::assertSame(HilosSignalConstants::HILOS_UPLOAD_STATE, $gone?->signalName->getName());
        self::assertSame('browser', $gone->data->targetAcceptKey);
        self::assertEquals(UploadStateSignalData::gone('file'), $gone->data->data);
        self::assertSame(3, $this->pool->getUsedBytes(), 'Admission already charged the entire physical frame');
        self::assertNull($this->pool->getSendUpToBytes('browser', 'file'));
        if ($redeclareBeforeTail) {
            $this->grantReplacementWindow();
        }

        $client->feed($tail);
        $old = $router->getNextQueuedSignal();
        self::assertSame("\x04fileabc", $old?->data->payload);
        $workers = $this->manager->workers;
        $workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
        $workers->sendSignalToAgent(HilosAgentType::HILOS_UPLOADS, null, new DaemonAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $old));
        self::assertSame([], $workers->worker->messages(), 'The previous grant ends before local IPC');
        self::assertNull($router->getNextQueuedSignal(), 'Wake already sent gone for that grant');
        $this->memory->afterDispatch();
        self::assertSame($redeclareBeforeTail ? 5 : 3, $this->pool->getUsedBytes(), 'The old payload is still retained');
        $order = $link->nodeSession()->sentUploadFiles;
        $pending = new ReflectionProperty($order, 'pending');
        self::assertSame([StateHilosUpload::keyFor('browser', 'file') => 1], $pending->getValue($order));
        unset($old);
        $this->memory->afterDispatch();
        self::assertSame([], $pending->getValue($order));
        self::assertSame($redeclareBeforeTail ? 2 : 0, $this->pool->getUsedBytes());

        if (!$redeclareBeforeTail) {
            $this->grantReplacementWindow();
        }
        $client->feed("\x82\x87mask" . ("\x04filede" ^ 'maskmas'));
        $workers->sendSignalToAgent(HilosAgentType::HILOS_UPLOADS, null,
            new DaemonAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $router->getNextQueuedSignal()));
        $messages = $workers->worker->messages();
        self::assertCount(1, $messages);
        self::assertSame("\x04filede", $messages[0]->signal->data->payload);
        self::assertIsString($messages[0]->uploadReceiptId);
        $workers->worker->receive(new WorkerUploadConsumedDTO([$messages[0]->uploadReceiptId]));
        self::assertSame(0, $this->pool->getUsedBytes());
        self::assertNull($router->getNextQueuedSignal());
    }

    public function testTheLocalWorkerWriterRechecksThePlacementOfItsQueuedPortion(): void
    {
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        try {
            $this->installUploadPlacement('a');
            $this->publishUploadPlacement(1, 'a', 1);
            $this->startUpload('browser', 'file', 3, 3);
            $this->queueBytes('browser', 'file', 'old');
            $this->manager->drain();
            $this->manager->started();
            $this->manager->drain();
            $worker = $this->manager->workers->worker;
            self::assertTrue($worker->hasPendingWrite());
            $this->publishUploadPlacement(2, 'b', 2);
            $this->publishUploadPlacement(3, 'a', 1);
            self::assertSame(3, $this->pool->getUsedBytes());
            self::assertSame([], $worker->messages());
            $this->memory->afterDispatch();
            self::assertSame(0, $this->pool->getUsedBytes());
        } finally {
            Hilos::$cluster = $previous;
        }
    }

    #[DataProvider('partialBrowserUploads')]
    public function testLocalFrameAdmittedBeforeTheMoveCannotEnterTheReturningWorker(string $head, string $tail, bool $replace): void
    {
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        try {
            $this->installUploadPlacement('a');
            $this->publishUploadPlacement(1, 'a', 1);
            $client = $this->uploadClient('browser');
            $this->startUpload('browser', 'file', 5, 5);
            $client->feed($head);
            self::assertNotSame('', $client->inputBytes());
            $this->publishUploadPlacement(2, 'b', 2);
            $this->publishUploadPlacement(3, 'a', 1);
            $this->manager->drain();
            self::assertSame(3, $this->pool->getUsedBytes());
            if ($replace) {
                $this->memory->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 5));
                self::assertSame([['browser', 'file', 2]], $this->takeCredits());
            }
            $client->feed($tail);
            $old = Hilos::$sr->getNextQueuedSignal();
            self::assertSame("\x04fileabc", $old?->data->payload);
            $workers = $this->manager->workers;
            $workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
            $workers->sendSignalToAgent(HilosAgentType::HILOS_UPLOADS, null, new DaemonAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $old));
            self::assertSame([], $workers->worker->messages());
            $this->memory->afterDispatch();
            self::assertSame($replace ? 5 : 3, $this->pool->getUsedBytes());
            unset($old);
            $this->memory->afterDispatch();
            if (!$replace) {
                self::assertSame(0, $this->pool->getUsedBytes());
                $this->memory->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 5));
            }
            $this->takeCredits();
            $client->feed("\x82\x87mask" . ("\x04filede" ^ 'maskmas'));
            $workers->sendSignalToAgent(HilosAgentType::HILOS_UPLOADS, null,
                new DaemonAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, Hilos::$sr->getNextQueuedSignal()));
            self::assertSame("\x04filede", $workers->worker->messages()[0]->signal->data->payload);
        } finally {
            Hilos::$cluster = $previous;
        }
    }

    #[TestWith([false], 'replacement order at the same address')]
    #[TestWith([true], 'new authority adopts the same order')]
    public function testAPlacementViewWakesTheOriginalBrowserRequestAndRevokesThePreviousOrder(bool $newAuthority): void
    {
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $server->attach($client);
            $key = $client->acceptKey;
            $mesh = $this->installUploadPlacement('a');
            $this->startUpload($key, 'file', 5, 5);
            self::assertNull($this->pool->getSendUpToBytes($key, 'file'));
            $placement = Hilos::$cluster->placement();
            $placement->requirePlacement(HilosAgentType::HILOS_UPLOADS, null);
            $mesh->answerRequest($mesh->sent[array_key_last($mesh->sent)][1],
                PeerPlacementVerdictDTO::placed(HilosAgentType::HILOS_UPLOADS, null, 'a'));
            $this->manager->drain();
            self::assertNull($this->pool->getSendUpToBytes($key, 'file'));
            $this->publishUploadPlacement(1, 'a', 1);
            $this->manager->drain();
            self::assertSame(5, $this->pool->getSendUpToBytes($key, 'file'));
            $client->write();
            $reader = new PlainSocketTransport($sockets[1]);
            self::assertStringContainsString('"sendUpToBytes":5', $reader->read(4096));
            $this->publishUploadPlacement(2, 'a', 1);
            $this->manager->drain();
            self::assertSame(5, $this->pool->getUsedBytes());
            if ($newAuthority) {
                $this->observeMaster('leader', 2);
                $this->publishUploadPlacement(1, 'a', 1, 2);
            } else {
                $this->publishUploadPlacement(3, 'a', 2);
                $this->publishUploadPlacement(4, 'a', 1);
            }
            $this->manager->drain();
            self::assertSame(0, $this->pool->getUsedBytes());
            $client->now += 1000;
            $client->write();
            self::assertStringContainsString('"phase":null', $reader->read(4096));
        } finally {
            $client->close();
            socket_close($sockets[1]);
            Hilos::$cluster = $previous;
        }
    }

    #[TestWith([false], 'current worker failure ahead of replication')]
    #[TestWith([true], 'old master and worker terminals')]
    public function testWorkerTerminalOnlyClosesItsOriginalBrowserDeclaration(bool $replace): void
    {
        $previous = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $server->attach($client);
            $key = $client->acceptKey;
            $reader = new PlainSocketTransport($sockets[1]);
            $this->installUploadPlacement('a');
            $this->publishUploadPlacement(1, 'a', 1);
            $this->startUpload($key, 'file', 5, 5);
            $client->write();
            self::assertStringContainsString('"sendUpToBytes":5', $reader->read(4096));
            if ($replace) {
                $this->publishUploadPlacement(2, 'b', 2);
                $this->publishUploadPlacement(3, 'a', 1);
                $this->memory->afterDispatch();
                $this->memory->requestCredit(new UploadCreditRequestSignalData($key, 'file', 5));
            }
            $failed = new UploadStateSignalData('file', UploadPhase::FAILED->value, 1, 5, 'write', 'File unavailable');
            $this->manager->workers->worker->receive(new WorkerAgentMessageDTO(null, new SignalDTO(
                new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_UPLOADS), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE), new WebSocketSignalData($failed, targetAcceptKey: $key),
            )));
            $this->manager->drain();
            $client->now += 1000;
            $client->write();
            $wire = $reader->read(4096);
            if ($replace) {
                self::assertStringNotContainsString(HilosSignalConstants::HILOS_UPLOAD_STATE, $wire);
                self::assertStringContainsString('"sendUpToBytes":5', $wire);
                self::assertSame(5, $this->pool->getUsedBytes());
                $id = StateHilosUpload::keyFor($key, 'file');
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                    new SignalName('rt_sync_updated'), new RtSyncUpdatedSignalData(StateHilosUpload::RT_COLLECTION, $id, [
                        StateHilosUpload::phase => UploadPhase::FAILED->value, StateHilosUpload::tmpIndex => null,
                        StateHilosUpload::errorCode => 'current', StateHilosUpload::errorMessage => 'Current failure',
                    ]));
                $this->manager->drain();
                $client->now += 1000;
                $client->write();
                $wire = $reader->read(4096);
                self::assertStringContainsString('Current failure', $wire);
                $current = UploadStateSignalData::fromUpload(Hilos::$rt->hilosUploads->find($key, 'file'));
                $this->manager->workers->worker->receive(new WorkerAgentMessageDTO(null, new SignalDTO(
                    new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_UPLOADS), new SignalType(SignalTypeConstants::WS_USER),
                    new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE), new WebSocketSignalData($current, targetAcceptKey: $key),
                )));
                $this->manager->drain();
                $client->now += 1000;
                $client->write();
                self::assertSame('', $reader->read(4096), 'The RT-confirmed terminal has already reached the browser');
            }
            self::assertSame(1, substr_count($wire, '"phase":"failed"'));
            self::assertSame(0, $this->pool->getUsedBytes());
        } finally {
            $client->close();
            socket_close($sockets[1]);
            Hilos::$cluster = $previous;
        }
    }

    #[TestWith([3, true], 'same size and a separate deletion')]
    #[TestWith([5, false], 'changed size and one replica pass')]
    #[TestWith([3, false, false], 'the owner refuses the repeated init')]
    public function testWorkerInitReplyPrecedesTheNewBrowserWindow(int $size, bool $split, bool $success = true): void
    {
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            Hilos::$rt->bindStateCollectionNames();
            SourceChangeBus::subscribe(new ViewCacheSubscriber());
            $server->attach($client);
            $client->setUploadMemoryPoolSink($this->memory);
            $reader = new PlainSocketTransport($sockets[1]);
            $key = $client->acceptKey;
            $this->startUpload($key, 'file', 3, $size);
            $this->manager->workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
            $this->manager->started();
            $client->write();
            self::assertStringContainsString('"sendUpToBytes":3', $reader->read(4096));
            $client->feed("\x82\x06\x04filex");
            $this->manager->drain();
            $worker = $this->manager->workers->worker;
            $first = $worker->messages()[0];
            $worker->receive(new WorkerUploadConsumedDTO([$first->uploadReceiptId]));
            $init = new UploadInitActionDTO('unit', 'file', 'next.txt', 'text/plain', $size);
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::ACTION),
                new SignalName($init->getAction()), new WebSocketActionSignalDTO($key, $init->getAction(), $init->toArray(), 'reopen'));
            $this->manager->drain();
            $action = $worker->messages()[1]->signal->data;
            $reply = new ActionReply(new UploadsAgent());
            $reply->sendSuccess($key, $action->action, 'another-request', null);
            $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
            $this->manager->drain();
            self::assertSame(2, $this->pool->getUsedBytes(), 'An unrelated success leaves this window available');
            $client->now += 1000;
            $client->write();
            self::assertStringContainsString('"requestId":"another-request"', $reader->read(4096));
            if ($success) {
                $reply->sendSuccess($key, $action->action, $action->requestId, null);
            } else {
                $reply->sendFail($key, $action->action, $action->requestId, 'Upload still in progress');
            }
            $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
            $this->manager->drain();
            $client->now += 1000;
            $client->write();
            $wire = $reader->read(4096);
            self::assertStringContainsString('"requestId":"reopen"', $wire);
            if (!$success) {
                self::assertStringContainsString(SignalConstants::ACTION_ERROR, $wire);
                $client->feed("\x82\x07\x04fileyz");
                $this->manager->drain();
                self::assertSame("\x04fileyz", $worker->messages()[2]->signal->data->payload);
                return;
            }
            self::assertStringContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            $worker->receive(new WorkerAgentMessageDTO(null, new SignalDTO(
                new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_UPLOADS), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE),
                new WebSocketSignalData(UploadStateSignalData::gone('file'), targetAcceptKey: $key),
            )));
            $this->manager->drain();
            $client->acceptJson(json_encode(['type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST, 'clientUploadId' => 'file',
                'bytes' => $size], JSON_THROW_ON_ERROR));
            $this->manager->drain();
            self::assertSame(0, $this->pool->getUsedBytes(), 'A successful init retires the old unused bytes');
            $state = StateHilosUpload::create($key, 'file', 'unit', null, 'next.txt', 'text/plain', $size, 'next', 2);
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
                new SignalName('rt_sync_deleted'), new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId()));
            if ($split) {
                $this->manager->drain();
                self::assertSame(0, $this->pool->getUsedBytes());
            }
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                new SignalName('rt_sync_created'),
                new RtSyncCreatedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId(), $state->toArray(), $key, $action->requestId));
            $this->manager->drain();
            $client->now += 1000;
            $client->write();
            $wire = $reader->read(4096);
            self::assertSame(1, substr_count($wire, '"sendUpToBytes":' . $size));
            self::assertStringNotContainsString('"phase":null', $wire);
            $payload = "\x04file" . substr('newer', 0, $size);
            $client->feed("\x82" . chr(strlen($payload)) . $payload);
            $this->manager->drain();
            self::assertSame($payload, $worker->messages()[2]->signal->data->payload);
        } finally {
            SourceChangeBus::reset();
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false], 'original Create from the worker')]
    #[TestWith([true], 'snapshot of the row named by the worker reply')]
    #[TestWith([false, true], 'one credit requested while READY is still ambiguous')]
    #[TestWith([true, false, true], 'refusal identifies the remaining READY before the success')]
    #[TestWith([false, false, false, true], 'the first owner stops while its READY is held')]
    public function testWorkerRepeatBeforeTheFirstInitReplyKeepsTheOpenedFile(
        bool $snapshot, bool $earlyDemand = false, bool $refusalFirst = false, bool $ends = false,
    ): void {
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: HilosSignalConstants::HILOS_UPLOAD_INIT);
        $reader = new PlainSocketTransport($sockets[1]);
        $tmp = sys_get_temp_dir() . '/upload-worker-' . bin2hex(random_bytes(6));
        $storage = Hilos::$fs;
        $runtime = Hilos::$rt;
        $router = Hilos::$sr;
        try {
            Hilos::$rt->bindStateCollectionNames();
            SourceChangeBus::subscribe(new ViewCacheSubscriber());
            $server->attach($client);
            $client->setUploadMemoryPoolSink($this->memory);
            $this->manager->workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
            $this->manager->started();
            $worker = $this->manager->workers->worker;
            $worker->receive(new WorkerUploadSettingsDTO(3));
            $init = new UploadInitActionDTO('unit', 'file', 'first.txt', 'text/plain', 3);
            $before = $this->memory->inspect();
            $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => $init->getAction(),
                'data' => $init->toArray()], JSON_THROW_ON_ERROR));
            $this->manager->drain();
            $client->write();
            $wire = $reader->read(4096);
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
            self::assertStringContainsString('Upload init requires a non-empty string requestId.', $wire);
            self::assertStringNotContainsString('"requestId":', $wire);
            self::assertSame([], $worker->messages());
            self::assertSame($before, $this->memory->inspect());
            self::assertNull(Hilos::$rt->hilosUploads->find($client->acceptKey, 'file'));
            self::assertDirectoryDoesNotExist($tmp);

            foreach (['first', 'repeat'] as $requestId) {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => $init->getAction(),
                    'requestId' => $requestId, 'data' => $init->toArray()], JSON_THROW_ON_ERROR));
                $this->manager->drain();
            }
            $requests = $worker->messages();
            self::assertCount(2, $requests);
            Hilos::$rt = new UploadMemoryActivationContext();
            new UploadsFeature()->mount(Hilos::$rt);
            Hilos::$rt->bindStateCollectionNames();
            Hilos::$sr = $this->manager->createSignalRouter();
            Hilos::$fs = $this->createStub(FsContext::class);
            Hilos::$fs->method('getTmp')->willReturn(new FsTmpDirectory($tmp, DirectoryScope::CLUSTER));
            $agent = new UploadsAgent();
            $target = $this->createStub(AbstractUploadTarget::class);
            $target->method('accessLevel')->willReturn(PageAccessLevel::PUBLIC);
            new ReflectionProperty($agent, 'targets')->setValue($agent, ['unit' => $target]);
            new ReflectionProperty($agent, 'checks')->setValue($agent, ['unit' => []]);
            SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());
            ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
            OwnershipDeclaration::claimAll($agent);
            $pages = new PageSignalRouter(new HilosPageFactory($agent, UploadMemoryActivationApp::class), new ActionRouteConfig());
            foreach ($requests as $message) {
                $pages->dispatchAction($message->signal->data, SignalSource::WEBSOCKET);
            }
            $signals = [];
            while (($out = Hilos::$sr->getNextQueuedSignal()) !== null) {
                $signals[$out->signalName->getName()] = $out;
            }
            $index = Hilos::$rt->hilosUploads->find($client->acceptKey, 'file')->tmpIndex;
            if ($ends) {
                $agent->onStop();
                while (($out = Hilos::$sr->getNextQueuedSignal()) !== null) {
                    if ($out->signalName->getName() === HilosSignalConstants::HILOS_UPLOAD_STATE) {
                        $gone = $out;
                    }
                }
            }
            Hilos::$rt = $runtime;
            Hilos::$sr = $router;
            ExecutionContext::clear();
            $worker->receive(new WorkerAgentMessageDTO(null, $signals[HilosSignalConstants::HILOS_UPLOAD_STATE]));
            $this->manager->drain();
            if ($ends) {
                $worker->receive(new WorkerAgentMessageDTO(null, $gone));
                $this->manager->drain();
            }
            $client->write();
            self::assertSame('', $reader->read(4096), 'The two requests have no distinguishing fact yet');
            $credit = static function () use ($client): void {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST, 'clientUploadId' => 'file',
                    'bytes' => 3], JSON_THROW_ON_ERROR));
            };
            if ($earlyDemand) {
                $credit();
                $this->manager->drain();
            }
            $results = $refusalFirst ? [SignalConstants::ACTION_ERROR, SignalConstants::ACTION_SUCCESS]
                : [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR];
            foreach ($results as $name) {
                $worker->receive(new WorkerAgentMessageDTO(null, $signals[$name]));
                $this->manager->drain();
            }
            $client->now += 1000;
            $client->write();
            $wire = $reader->read(4096);
            self::assertStringContainsString('"requestId":"first"', $wire);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertLessThan(strpos($wire, '"requestId":"first"'), strpos($wire, '"phase":"ready"'));
            self::assertStringContainsString('"requestId":"repeat"', $wire);
            self::assertStringContainsString('already in progress', $wire);
            self::assertStringNotContainsString($index, $wire);
            if (!$earlyDemand) {
                $credit();
                $this->manager->drain();
            }
            if ($ends) {
                self::assertSame(1, substr_count($wire, '"phase":null'));
                self::assertStringNotContainsString('sendUpToBytes', $wire);
                self::assertSame(0, $this->memory->inspect()['waitingUploads']);
                return;
            }
            $create = $signals[SignalConstants::RT_SYNC_CREATED];
            if ($snapshot) {
                RtSnapshot::replace(StateHilosUpload::RT_COLLECTION, [$create->data->stateId => $create->data->row]);
                $this->memory->onUploadsChanged();
            } else {
                Hilos::$sr->queueSignalEnvelope($create);
            }
            $this->manager->drain();
            $client->now += 1000;
            $client->write();
            self::assertSame(1, substr_count($reader->read(4096), '"sendUpToBytes":3'));
            self::assertSame($index, $signals[SignalConstants::ACTION_SUCCESS]->meta['uploadTmpIndex']);
            $client->feed("\x82\x08\x04fileabc");
            $this->manager->drain();
            $messages = $worker->messages();
            self::assertSame("\x04fileabc", end($messages)->signal->data->payload);
        } finally {
            RtTruthSourceRegistry::unregister(StateHilosUpload::RT_COLLECTION, HilosAgentType::HILOS_UPLOADS);
            SourceChangeBus::reset();
            ExecutionContext::clear();
            Hilos::$fs = $storage;
            Hilos::$rt = $runtime;
            Hilos::$sr = $router;
            foreach (glob($tmp . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($tmp)) {
                rmdir($tmp);
            }
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false], 'the assigned worker reports absence')]
    #[TestWith([true], 'the worker was replaced after reading the file')]
    #[TestWith([false, 'visible'], 'Cancel of the visible local file leaves the earlier request for the same worker')]
    #[TestWith([false, 'first'], 'the first tracked Cancel survives saturation and a later refusal')]
    #[TestWith([false, 'replacement'], 'a refusal frees its own Cancel slot even with the Init budget full')]
    #[TestWith([false, 'close'], 'closing the socket with both budgets full drops its outstanding Cancel replies')]
    public function testTheSocketAcceptsOnlyItsLocalWorkersOutstandingRead(bool $replace, ?string $cancel = null): void
    {
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: [
            HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL,
        ]);
        $reader = new PlainSocketTransport($sockets[1]);
        try {
            Hilos::$rt->bindStateCollectionNames();
            $server->attach($client);
            $client->setUploadMemoryPoolSink($this->memory);
            $key = $client->acceptKey;
            $this->manager->workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
            $this->manager->started();
            $worker = $this->manager->workers->worker;
            $send = function (UploadInitActionDTO|UploadCancelActionDTO $action, string $id) use ($client, $worker): void {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => $action->getAction(),
                    'requestId' => $id, 'data' => $action->toArray()], JSON_THROW_ON_ERROR));
                $this->manager->drain();
                $messages = $worker->messages();
                self::assertSame($id, end($messages)->signal->data->requestId);
            };
            $init = new UploadInitActionDTO('unit', 'file', 'a.bin', 'application/octet-stream', 3);
            $send($init, 'first');
            $send($init, 'second');
            $agent = new UploadsAgent();
            $reply = new ActionReply($agent);
            $reply->sendSuccess($key, $init->getAction(), 'second', new UploadInitReplyDTO('unit'));
            $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
            $this->declare($key, 'file', 3);
            $this->manager->drain();
            if ($cancel === 'visible') {
                $drop = new UploadCancelActionDTO('file');
                $send($drop, 'end-second');
            }
            $state = Hilos::$rt->hilosUploads->find($key, 'file');
            $worker->receive(new WorkerAgentMessageDTO(null, new SignalDTO($agent->getAgentSignalSource(),
                new SignalType(SignalTypeConstants::WS_USER), new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE),
                new WebSocketSignalData(UploadStateSignalData::gone('file'), targetAcceptKey: $key))));
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
                new SignalName(SignalConstants::RT_SYNC_DELETED), new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId()));
            $this->manager->drain();
            $client->write();
            self::assertStringContainsString('"phase":null', $reader->read(4096));
            if ($cancel === 'visible') {
                $reply->sendSuccess($key, $drop->getAction(), 'end-second', null);
                $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
                $this->manager->drain();
                $client->now += 1000;
                $client->write();
                self::assertStringContainsString('"requestId":"end-second"', $reader->read(4096));
            }

            $reply->sendSuccess($key, $init->getAction(), 'first', new UploadInitReplyDTO('prior-file'));
            $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
            $this->manager->drain();
            $client->now += 1000;
            $client->write();
            self::assertStringContainsString('"requestId":"first"', $reader->read(4096));
            $this->request($key, 'file', 3);
            $this->manager->drain();
            $messages = $worker->messages();
            $check = end($messages)->signal;
            self::assertSame(HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK, $check->signalName->getName());
            $agent->onSignalAgent($check->data, SignalSource::DAEMON, $check->signalName->getName());
            $result = Hilos::$sr->getNextQueuedSignal();
            $fillBudget = in_array($cancel, ['first', 'replacement', 'close'], true);
            if ($fillBudget) {
                $drop = new UploadCancelActionDTO('file');
                $outcome = function (string $id, bool $success) use ($reply, $key, $drop, $worker, $client, $reader): void {
                    if ($success) {
                        $reply->sendSuccess($key, $drop->getAction(), $id, null);
                    } else {
                        $reply->sendFail($key, $drop->getAction(), $id, 'File is in use');
                    }
                    $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
                    $this->manager->drain();
                    $client->now += 1000;
                    $client->write();
                    $wire = $reader->read(4096);
                    self::assertStringContainsString('"requestId":"' . $id . '"', $wire);
                    self::assertSame(1, substr_count($wire, $success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR));
                };
                $limit = UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION;
                for ($i = 1; $i < $limit; ++$i) {
                    $file = 'queued_' . $i;
                    $send(new UploadInitActionDTO('unit', $file, 'q.txt', 'text/plain', 3), $file);
                }
                for ($i = 0; $i <= $limit; ++$i) {
                    $send($drop, 'cancel_' . $i);
                }
                $outcome('cancel_' . $limit, true);
                self::assertSame(1, $this->memory->inspect()['waitingUploads']);
                $outcome('cancel_1', false);
                $send($drop, 'replacement');
                if ($cancel === 'close') {
                    $client->notifyClose = true;
                    $client->close();
                    $reply->sendSuccess($key, $drop->getAction(), 'replacement', null);
                    $worker->receive(new WorkerAgentMessageDTO(null, Hilos::$sr->getNextQueuedSignal()));
                    $worker->receive(new WorkerAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $result, $result->localSend->sendId));
                    $this->manager->drain();
                    self::assertSame(0, $this->memory->inspect()['waitingUploads']);
                    self::assertSame(0, $this->memory->inspect()['usedBytes']);
                    return;
                }
                $outcome($cancel === 'first' ? 'cancel_0' : 'replacement', true);
                self::assertSame(0, $this->memory->inspect()['waitingUploads']);
                $outcome('cancel_2', false);
                $send(new UploadInitActionDTO('unit', 'last', 'q.txt', 'text/plain', 3), 'last');
            }
            if ($replace) {
                $this->manager->workers->worker = new UploadMemoryActivationWorker($this->manager->roster(), $this->manager->workers);
                $this->manager->workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
                $this->manager->started();
            }
            $worker->receive(new WorkerAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $result, $result->localSend->sendId));
            $this->manager->drain();
            $client->now += 1000;
            $client->write();
            $wire = $reader->read(4096);
            self::assertSame($replace || $fillBudget ? 0 : 1, substr_count($wire, '"phase":"failed"'));
            self::assertStringNotContainsString('"phase":"ready"', $wire);
            self::assertStringNotContainsString('"sendUpToBytes"', $wire);
            self::assertStringNotContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            self::assertSame($replace ? 1 : 0, $this->memory->inspect()['waitingUploads']);
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false], 'permission revoked')]
    #[TestWith([true], 'replica goes stale before credit admission')]
    public function testRevokedCreditCannotReachTheSocketAfterThePhysicalDispatchYield(bool $stale): void
    {
        $server = new DeliveryTestServer();
        $this->manager->registerServer($server);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $server->attach($client);
            $key = $client->acceptKey;
            $this->memory->getUploadInput($key);
            $this->declare($key, 'file', 5);
            $this->manager->drain();
            $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(5));
            $request = new UploadCreditRequestSignalData($key, 'file', 5);
            $this->memory->requestCredit($request);
            $dispatcher = new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager);
            $dispatch = $dispatcher->createSignalDispatch(Hilos::$sr->getNextQueuedSignal(), false,
                $this->manager->workers, $server, null, null, null);
            while ($dispatch->physical === null) {
                self::assertTrue($dispatch->hasWork());
                $dispatcher->runSignalPortion($dispatch, 1);
            }
            $dispatcher->runSignalPortion($dispatch, 1);
            self::assertSame([], $client->prepared);
            $rowId = StateHilosUpload::keyFor($key, 'file');
            if ($stale) {
                RtStaleness::mark(StateHilosUpload::RT_COLLECTION, [$rowId], 1.0);
            } else {
                $this->memory->cancel($key, 'file');
                $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(2));
                $this->memory->requestCredit($request);
            }
            while ($dispatch->hasWork()) {
                $dispatcher->runSignalPortion($dispatch, 1);
            }
            $this->manager->drain();
            $client->write();
            $wire = new PlainSocketTransport($sockets[1])->read(4096);
            self::assertStringNotContainsString('"sendUpToBytes":5', $wire);
            if ($stale) {
                new ReflectionMethod(DaemonManager::class, 'clearStaleness')->invoke($this->manager, StateHilosUpload::RT_COLLECTION, [$rowId]);
                $this->manager->drain();
                $client->write();
                self::assertSame(1, substr_count(new PlainSocketTransport($sockets[1])->read(4096), '"sendUpToBytes":5'));
                self::assertSame(5, $this->pool->getUsedBytes());
                $client->setUploadMemoryPoolSink($this->memory);
                $client->feed("\x82\x06\x04filex");
                $this->manager->drain();
                $this->manager->started();
                $this->manager->drain();
                $messages = $this->manager->workers->worker->messages();
                self::assertCount(1, $messages);
                self::assertSame('x', UploadFrame::parse($messages[0]->signal->data->payload)->bytes);
            } else {
                self::assertStringContainsString('"sendUpToBytes":2', $wire);
            }
        } finally {
            if (isset($rowId)) {
                RtStaleness::clear(StateHilosUpload::RT_COLLECTION, [$rowId]);
            }
            $client->close();
            socket_close($sockets[1]);
        }
    }

    public function testTheCreditServiceDoesNotAcceptAWorkerStampedBrowserDemand(): void
    {
        $this->memory->getUploadInput('a');
        $this->declare('a', 'file', 3);
        $this->manager->drain();
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(3));
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::UPLOAD_CREDIT_REQUEST),
            new SignalName(SignalTypeConstants::UPLOAD_CREDIT_REQUEST),
            new UploadCreditRequestSignalData('a', 'file', 3),
        );
        $this->manager->drain();
        self::assertSame(0, $this->pool->getUsedBytes());
    }

    /** @return array{PeerServer, PeerLink, ScriptedPeerPipe, UploadMemoryActivationPlacementRouter} Five browser bytes granted by both nodes */
    private function grantRemoteBrowserWindow(): array
    {
        $this->memory->getUploadInput('browser');
        $this->declare('browser', 'file', 5);
        $this->manager->drain();
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO(5));
        [$server, $link, $pipe] = $this->connectUploadPeer();
        Hilos::$sr = $router = new UploadMemoryActivationPlacementRouter();
        $this->memory->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 5));
        $reserve = PeerDTO::fromWire($pipe->drainWriter($link)[0]);
        self::assertInstanceOf(PeerUploadReserveDTO::class, $reserve);
        $this->memory->onPeerControl($link, new PeerUploadGrantedDTO($reserve->reservationId, 5));
        $this->memory->afterDispatch();
        self::assertSame([['browser', 'file', 5]], $this->takeCredits());
        return [$server, $link, $pipe, $router];
    }

    private function grantReplacementWindow(): void
    {
        Hilos::$rt->bindStateCollectionNames();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        try {
            RtSyncApplicator::applyDeleted(new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, StateHilosUpload::keyFor('browser', 'file')));
            $this->declare('browser', 'file', 2);
            $this->manager->drain();
        } finally {
            SourceChangeBus::reset();
        }
        self::assertSame(2, Hilos::$rt->hilosUploads->find('browser', 'file')?->declaredSize);
        $this->memory->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 2));
        self::assertSame([['browser', 'file', 2]], $this->takeCredits());
    }

    /** @return array{PeerServer, PeerLink, ScriptedPeerPipe} Live session from browser node A to upload owner B */
    private function connectUploadPeer(): array
    {
        $identity = NodeIdentity::of('A', 'Node A', NodeRole::Master, []);
        $server = new PeerServer('127.0.0.1', 0, $identity, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $pipe = new ScriptedPeerPipe('A', 'B');
        $end = $pipe->dialerEnd();
        $link = new PeerLink($end, $server, $identity, false, $end);
        $link->activate(NodeIdentity::of('B', 'Node B', NodeRole::Master, []));
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($server, $link);
        new ReflectionProperty(PeerServer::class, 'activeLinks')->setValue($server, ['B' => $link]);
        PeerTestSession::attach($server, $link);
        $server->setUploadMemoryMaster($this->memory);
        return [$server, $link, $pipe];
    }

    private function startUpload(string $acceptKey, string $id, int $bytes, int $budget): void
    {
        $this->memory->getUploadInput($acceptKey);
        $this->declare($acceptKey, $id, $bytes);
        $this->manager->drain();
        $this->manager->workers->worker->receive(new WorkerUploadSettingsDTO($budget));
        $this->request($acceptKey, $id, $bytes);
        $this->manager->drain();
    }

    private function declare(string $acceptKey, string $id, int $bytes): void
    {
        $state = StateHilosUpload::create($acceptKey, $id, 'unit', null, 'a.bin', 'application/octet-stream', $bytes, 'unit', time());
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
            new SignalName('rt_sync_created'),
            new RtSyncCreatedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId(), $state->toArray()),
        );
    }

    private function request(string $acceptKey, string $id, int $bytes): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::UPLOAD_CREDIT_REQUEST),
            new SignalName(SignalTypeConstants::UPLOAD_CREDIT_REQUEST),
            new UploadCreditRequestSignalData($acceptKey, $id, $bytes),
        );
    }

    private function queueBytes(string $acceptKey, string $id, string $bytes): void
    {
        $payload = chr(strlen($id)) . $id . $bytes;
        $this->uploadClient($acceptKey)->feed("\x82" . chr(strlen($payload)) . $payload);
    }

    private function uploadClient(string $acceptKey): WebSocketClientTestProbe
    {
        $client = WebSocketClientTestProbe::createSocketless();
        new ReflectionProperty($client, 'handshakeCompleted')->setValue($client, true);
        new ReflectionProperty($client, 'acceptKey')->setValue($client, $acceptKey);
        $client->setUploadMemoryPoolSink($this->memory);
        return $client;
    }

    /** @return list<array{string, string, int}> Addressed credit frames queued by actual reports */
    private function takeCredits(): array
    {
        $credits = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            self::assertSame(HilosSignalConstants::HILOS_UPLOAD_CREDIT, $signal->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(UploadCreditSignalData::class, $signal->data->data);
            $credits[] = [$signal->data->targetAcceptKey, $signal->data->data->clientUploadId, $signal->data->data->sendUpToBytes];
        }
        return $credits;
    }
}

final class UploadMemoryActivationPlacementRouter extends SignalRouter
{
    public ?string $remoteOwner = 'B';

    /**
     * @param AgentAddressedDestination $destination Local agent before placement
     * @return AgentAddressedDestination Current location of the upload owner
     */
    public function placeAgentDestination(AgentAddressedDestination $destination): AgentAddressedDestination
    {
        return $this->remoteOwner === null
            ? $destination : new RemoteAgentDestination($this->remoteOwner, $destination->agentType, $destination->agentIndex);
    }
}

abstract class UploadMemoryActivationApp extends Hilos
{
    protected const array FEATURES = [HilosFeature::UPLOADS];

    public const array AGENTS = [
        HilosAgentType::HILOS_UPLOADS => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY, AgentRegistryKey::WORKER => UploadsAgent::class],
    ];
}

final class UploadMemoryActivationContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class UploadMemoryActivationManager extends DaemonManager
{
    public UploadMemoryActivationServer $workers;

    public function __construct()
    {
        parent::__construct();
        $this->workers = new UploadMemoryActivationServer($this->agentManagerDaemon);
        $this->registerServer($this->workers);
    }

    public function drain(): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        do {
            $dispatch->invoke($this);
        } while ($runnable->invoke($this));
    }

    public function started(): void
    {
        new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds')->setValue(
            $this->agentManagerDaemon, [HilosAgentType::HILOS_UPLOADS => true],
        );
        $this->onAgentStarted(HilosAgentType::HILOS_UPLOADS);
    }

    public function roster(): AgentManagerDaemon
    {
        return $this->agentManagerDaemon;
    }

    public function createSignalRouter(): SignalRouter
    {
        return new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return UploadMemoryActivationApp::class;
            }
        };
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new class extends AgentManagerDaemon {
            protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
            {
                return new UploadMemoryActivationAgent();
            }
        };
    }
}

final class UploadMemoryActivationAgent extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_UPLOADS;

    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}

/** Fake process status, with the real WorkerServer delivery, deletion and process-tick entrypoints. */
final class UploadMemoryActivationServer extends WorkerServer
{
    public UploadMemoryActivationWorker $worker;
    private AgentManagerDaemon $roster;
    private Process $process;

    public function __construct(AgentManagerDaemon $roster)
    {
        $this->roster = $roster;
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $roster);
        new ReflectionProperty(WorkerServer::class, 'cachedLogDirectory')->setValue($this, '/tmp');
        $this->worker = new UploadMemoryActivationWorker($roster, $this);
        $this->addClient($this->worker);
        $this->process = new class extends Process {
            public function __construct()
            {
            }
            public function tick(): void
            {
            }
            public function getStatus(): array
            {
                return [self::STATUS_RUNNING => false];
            }
            public function getStdOut(): string
            {
                return '';
            }
            public function getStdErr(): string
            {
                return '';
            }
        };
        new ReflectionProperty(WorkerServer::class, 'workers')->setValue($this, [
            'regular:1' => [
                WorkerConstants::FIELD_WORKER_PROCESS => $this->process,
                WorkerConstants::FIELD_WORKER_TYPE => WorkerConstants::TYPE_REGULAR,
                WorkerConstants::FIELD_WORKER_INDEX => 1,
            ],
        ]);
    }

    public function reportExit(): void
    {
        new ReflectionMethod(WorkerServer::class, 'tickWorkerProcess')->invoke($this, $this->process, WorkerConstants::TYPE_REGULAR, 1, 'regular:1');
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function ensureAgentUp(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): void
    {
        $agent = new UploadMemoryActivationAgent();
        $agent->setWorkerClient($this->worker);
        $this->roster->addAgent(HilosAgentType::HILOS_UPLOADS, $agent, 1, false);
    }

    protected function onStart(): void
    {
    }
}

final class UploadMemoryActivationWorker extends WorkerClient
{
    private ScriptedPeerPipe $ipc;

    /**
     * @param AgentManagerDaemon $roster Agent ownership exercised by the fixture
     * @param WorkerServer $server Owner receiving this channel's close notification
     */
    public function __construct(AgentManagerDaemon $roster, WorkerServer $server)
    {
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue($this, $roster);
        new ReflectionProperty(WorkerClient::class, 'workerServer')->setValue($this, $server);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($this, true);
        $this->setWorkerIndex(1);
        $this->connectIpc();
    }

    /** @param int $capacityBytes Unread bytes allowed at either end */
    public function connectIpc(int $capacityBytes = ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES): ScriptedPeerPipe
    {
        $this->ipc = new ScriptedPeerPipe('master', 'worker', $capacityBytes);
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($this, $this->ipc->dialerEnd());
        return $this->ipc;
    }

    public function receive(WorkerDTO $dto): void
    {
        new ReflectionMethod(WorkerClient::class, 'processMessage')->invoke($this, $dto->toJson());
    }

    /** @return list<DaemonAgentMessageDTO> Complete agent messages read by the worker */
    public function messages(): array
    {
        while ($this->hasPendingWrite()) {
            $queued = strlen($this->writeBuffer);
            $this->write();
            $read = $this->ipc->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
            if ($read === '' && strlen($this->writeBuffer) === $queued) {
                break;
            }
        }
        return array_values(array_filter(
            array_map(WorkerDTO::factoryWorkerDTO(...), $this->ipc->acceptorEnd()->deliveredFrames),
            static fn (WorkerDTO $dto): bool => $dto instanceof DaemonAgentMessageDTO,
        ));
    }

    /** This fixture has no socket or transport binding to release. */
    public function detachEventLoop(): void
    {
    }

    public function close(): void
    {
        $this->onClose();
    }
}
