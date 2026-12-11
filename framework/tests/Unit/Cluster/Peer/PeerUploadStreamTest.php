<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Closure;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadAcceptedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReleaseDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReserveDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEnd;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerUploadFileOrder;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Action\ActionReply;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\Daemon\SignalDispatchHost;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Feature\Definition\UploadsFeature;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\FsTmpDirectory;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Tests\Unit\RosterStates;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Tests\Unit\UploadMemoryActivationApp;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Files\Upload\AbstractUploadTarget;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Files\Upload\DTO\UploadCancelActionDTO;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\DTO\UploadInitReplyDTO;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Files\Upload\DTO\UploadCreditSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Files\Upload\UploadFrame;
use Hilos\Files\Upload\UploadPhase;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Hilos;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Tests\Unit\Cluster\Placement\PlacementViewTestMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlacementViewTestExecutor;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\UploadMemoryActivationContext;
use Hilos\Tests\Unit\UploadMemoryActivationManager;
use Hilos\Tests\Unit\UploadMemoryActivationServer;
use Hilos\Tests\Unit\UploadPlacementFixture;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadConsumedDTO;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use ReflectionProperty;

/** Drive the ordinary writer on either side of a cut and observe its independent upload positions. */
final class PeerUploadStreamTest extends TestCase
{
    use UploadPlacementFixture;
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private UploadMemoryMaster $source;
    private UploadMemoryMaster $receiver;
    private SignalRouter $router;
    private UploadPoolSignalSink $sink;
    private int $receiverClockOffsetMs = 0;

    protected function setUp(): void
    {
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $this->network = new ScriptedPeerNetwork(useConfiguredLiveness: true);
        $this->router = new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return Hilos::appClass();
            }

            public function placeAgentDestination(AgentAddressedDestination $destination): AgentAddressedDestination
            {
                return Hilos::appClass() === UploadMemoryActivationApp::class
                    ? parent::placeAgentDestination($destination)
                    : new RemoteAgentDestination('b', $destination->agentType, $destination->agentIndex);
            }
        };
        $this->network->addNode('a', router: $this->router, rt: new UploadMemoryActivationContext());
        $this->network->addNode('b', router: new SignalRouter(), rt: new UploadMemoryActivationContext(),
            requestNowMs: fn (): int => TimeHelper::nowMs() + $this->receiverClockOffsetMs);
        $this->source = new UploadMemoryMaster('a');
        $this->receiver = new UploadMemoryMaster('b');
        $this->network->server('a')->setUploadMemoryMaster($this->source);
        $this->network->server('b')->setUploadMemoryMaster($this->receiver);
        $this->sink = new UploadPoolSignalSink();
        $this->network->within('b', fn () => Hilos::$cluster->registerAgentSignalSink($this->sink));
        $this->pipe = $this->network->link('b', 'a');
        $this->network->run();
    }

    protected function tearDown(): void
    {
        SourceChangeBus::reset();
        $this->network->close();
    }

    public function testUnansweredPrefixPrecedesNewAdmissionsAcrossTheCut(): void
    {
        $server = $this->network->server('a');
        $held = $server->uploadSessionToNode('b');
        $first = new PeerUploadReserveDTO('a:window:1', 4);
        self::assertTrue($server->sendToNode('b', $first));
        $this->network->run();
        self::assertSame(1, $this->receiver->inspect()['pendingPeerReservations']);
        $this->pipe->cut();
        $this->network->run();
        self::assertNull($held->writer());
        self::assertTrue($server->sendToNode('b', new PeerUploadReserveDTO('a:window:2', 3)));
        $replacement = $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame($held, $server->uploadSessionToNode('b'));
        self::assertSame([1, 2], array_column($this->uploads($replacement, 'a'), 'uploadSeq'));
        self::assertSame(['a:window:1', 'a:window:2'], array_column($this->uploads($replacement, 'a'), 'reservationId'));
        self::assertSame(2, $this->receiver->inspect()['pendingPeerReservations']);
        $this->receiver->setTestLimit(7);
        $this->network->within('b', $this->receiver->afterDispatch(...));
        $this->network->run();
        self::assertSame([2, 2], array_column($this->uploads($replacement, 'b'), 'uploadAck'));
        self::assertSame(7, $this->receiver->inspect()['usedBytes']);
        self::assertFalse($held->uploadStream->retains(2));
        self::assertFalse($held->writer()->hasPendingWrite());
    }

    public function testEncodingRefusalAcrossBothUploadEntrancesLeavesTheNextPositionFree(): void
    {
        $server = $this->network->server('a');
        $held = $server->uploadSessionToNode('b');
        $valid = new PeerUploadAcceptedDTO('settled');
        $refused = false;
        self::assertSame(PeerSendAdmission::Refused, $held->writer()->sendPackedFrame($valid, PeerDTO::JSON_ENCODING_FAILURE, $refused));
        self::assertTrue($refused);
        $this->pipe->cut();
        $this->network->run();
        self::assertNull($held->writer());
        $raw = new WebSocketFrameBinarySignalDTO('browser', "\x04filez");
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::FRAME_BINARY),
            new SignalName(SignalTypeConstants::FRAME_BINARY), $raw, ['measurement' => INF]);
        $portion = new PeerSignalDTO('a', 'b', HilosAgentType::HILOS_UPLOADS, null, $signal, new UploadMemoryReservationData('window', 'portion', 1));
        self::assertFalse($server->sendToNode('b', $portion));
        self::assertTrue($server->sendToNode('b', $valid));
        $replacement = $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame([['uploadSeq' => 1, 'uploadAck' => 0, ...$valid->toArray()]], $this->uploads($replacement, 'a'));
    }

    /** @param bool $retry Whether the router keeps the logical frame and retries with corrected metadata */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnUnencodableLogicalFrameKeepsItsOriginalReceiptAndBothGrants(bool $retry): void
    {
        $this->openUpload(5, 3);
        $this->receiver->setTestLimit(5);
        $this->network->within('b', $this->receiver->afterDispatch(...));
        $this->network->run();
        $this->network->within('a', $this->source->afterDispatch(...));
        $this->assertCredit(5);
        $server = $this->network->server('a');
        $session = $server->uploadSessionToNode('b');
        $last = array_column($this->uploads($this->pipe, 'a'), 'uploadSeq');
        $next = end($last) + 1;
        $this->network->within('a', function () use ($retry, $server, $session, $next): void {
            $raw = new WebSocketFrameBinarySignalDTO('browser', "\x04fileabcde");
            $input = $this->source->getUploadInput('browser');
            $input->observe($raw->payload, strlen($raw->payload));
            $receipt = $input->finishMessage();
            self::assertCount(2, $receipt->reservationBytes);
            $this->source->onUploadFrameQueued($raw, $receipt);
            $bad = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::FRAME_BINARY),
                new SignalName(SignalTypeConstants::FRAME_BINARY), $raw, ['measurement' => INF]);
            $peer = new ReflectionMethod($this->source, 'peer')->invoke($this->source, $session);
            $envelope = new UploadMemoryReservationData('window', $receipt->id, $receipt->byteCount);
            try {
                $peer->sendPortion($raw, new PeerSignalDTO('a', 'b', HilosAgentType::HILOS_UPLOADS, null, $bad, $envelope));
                self::fail('An unencodable portion cannot take the pending receipt');
            } catch (PeerTransportException $failure) {
                self::assertStringContainsString('encoding failed', $failure->getMessage());
            }
            self::assertFalse($server->sendSignalToNode('b', HilosAgentType::HILOS_UPLOADS, null, $bad));
            self::assertFalse($session->uploadStream->retains($next));
            $this->source->afterDispatch();
            self::assertSame(5, $this->source->inspect()['usedBytes']);
            if ($retry) {
                $good = new SignalDTO($bad->signalSource, $bad->signalType, $bad->signalName, $raw);
                self::assertTrue($server->sendSignalToNode('b', HilosAgentType::HILOS_UPLOADS, null, $good));
            }
        });
        $this->network->run();
        if ($retry) {
            self::assertSame(['abc', 'de'], $this->receivedBytes());
            $this->consume(5);
        } else {
            self::assertSame([], $this->receivedBytes());
        }
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(0, $this->source->inspect()['usedBytes']);
    }

    public function testRepeatedPositionCanReceiptTheReverseStreamWithoutAnotherDelivery(): void
    {
        $sender = $this->network->server('a')->uploadSessionToNode('b');
        $receiver = $this->network->server('b')->uploadSessionToNode('a');
        $sender->writer()->sendFrame(new PeerUploadAcceptedDTO('portion'));
        $this->pipe->drainWriter($sender->writer());
        $original = $this->uploads($this->pipe, 'a')[0];
        // Both directions wrote before either side read the other's position.
        $receiver->writer()->sendFrame(new PeerUploadAcceptedDTO('reverse'));
        $this->pipe->drainWriter($receiver->writer());
        $answer = $this->uploads($this->pipe, 'b')[0];
        self::assertSame(0, $answer['uploadAck']);
        $deliveries = 0;
        $deliver = static function () use (&$deliveries): void { ++$deliveries; };
        $receiver->uploadStream->receive($original, $deliver);
        $sender->uploadStream->receive($answer, static function (): void {});
        self::assertTrue($receiver->uploadStream->retains(1));
        $sender->uploadStream->resume();
        $this->pipe->drainWriter($sender->writer());
        $repeat = $this->uploads($this->pipe, 'a')[1];
        self::assertSame(1, $repeat['uploadSeq']);
        self::assertSame(1, $repeat['uploadAck']);
        $receiver->uploadStream->receive($repeat, $deliver);
        self::assertFalse($receiver->uploadStream->retains(1));
        self::assertSame(1, $deliveries);
    }

    public function testAWriterMissingAPositionAfterReconnectIsDroppedBeforeTheGrant(): void
    {
        $this->pipe->cut();
        $this->network->run();
        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        $sender = $this->network->server('a')->uploadSessionToNode('b')->writer();
        $receiver = $this->network->server('b')->uploadSessionToNode('a')->writer();
        $this->receiver->setTestLimit(8);
        $sender->sendFrame(new PeerUploadAcceptedDTO('previous'));
        $sender->sendFrame(new PeerUploadReserveDTO('a:window:1', 4));
        // Lose the first ordinary write before dispatch, as if the writer had advanced one position too far.
        $sender->write();
        $replacement->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
        $sender->write();
        $this->network->within('b', $receiver->read(...));
        self::assertSame([1, 2], array_column($this->uploads($replacement, 'a'), 'uploadSeq'));
        self::assertTrue($receiver->shouldClose());
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
    }

    public function testReplacementDeliversOneBrowserFrameAcrossItsOriginalWindows(): void
    {
        $this->openUpload(5, 3);
        $server = $this->network->server('a');
        $session = $server->uploadSessionToNode('b');
        $this->receiver->setTestLimit(5);
        $this->network->within('b', $this->receiver->afterDispatch(...));
        $this->network->run();
        $this->network->within('a', $this->source->afterDispatch(...));
        $this->assertCredit(5);
        $grants = array_column($this->uploads($this->pipe, 'b'), 'reservationId');
        self::assertCount(2, $grants);
        self::assertSame([1, 2], array_column($this->uploads($this->pipe, 'a'), PeerUploadStream::FIELD_SEQUENCE));

        $rt = $this->createMock(RtSyncSink::class);
        $rt->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $settleRt = null;
        $rt->expects(self::once())->method('applyRemoteRtSync')->willReturnCallback(
            static function (string $node, string $type, SignalDTO $signal) use (&$settleRt): void {
                self::assertSame('between', $signal->data->stateId);
                $settleRt = static fn () => RtSyncStreamSettle::settle($signal->data, true);
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($rt));

        $recipient = $this->network->server('b');
        $incoming = $recipient->uploadSessionToNode('a');
        $outcomes = [];
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($recipient);
        $pending = $requests->open($incoming, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        });
        $before = $session->session->counters()->sent;
        $this->pipe->hold('a');
        self::assertTrue($server->sendToNode('b', new PeerTopicResyncDTO(PeerTopicName::PlacementView)));
        $this->network->within('a', fn () => $session->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'between', ['value' => 1]), 'a'));
        $status = PeerAgentStatusDTO::started('reader', '1', 1, new PlacementId('b', 1, 1), 1);
        self::assertTrue($server->sendToNode('b', new PeerRequestOutcomeDTO($pending->id, DeliveryOutcome::Done, reply: $status)));
        $this->network->run();
        $this->sendBytes('abcde');
        $this->network->run();
        self::assertSame([], $this->sink->signals);
        self::assertSame(5, $this->source->inspect()['usedBytes']);
        self::assertSame($this->pipe->endFor('a'), $session->writer()->getSocket());
        self::assertSame($before + 2, $session->session->writtenThrough());
        self::assertTrue($session->uploadStream->retains(3));
        self::assertTrue($session->uploadStream->retains(5));

        $replacement = $this->network->link('a', 'b', capacityBytes: 128);
        $this->network->run();
        self::assertSame($session, $server->uploadSessionToNode('b'));
        self::assertSame($replacement->endFor('a'), $session->writer()->getSocket());
        $order = [];
        $windows = [];
        $control = [];
        foreach ($replacement->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerTopicResyncDTO || $frame instanceof PeerRtSyncStreamDTO
                || $frame instanceof PeerRequestOutcomeDTO || $frame instanceof PeerSignalDTO) {
                $order[] = $frame->getType();
            }
            if ($frame instanceof PeerTopicResyncDTO || $frame instanceof PeerRequestOutcomeDTO) {
                $control[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($frame instanceof PeerSignalDTO) {
                $windows[] = $frame->uploadReservation->reservationId;
            }
        }
        self::assertSame([
            PeerTopicResyncDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerRtSyncStreamDTO::MESSAGE_TYPE,
            PeerSignalDTO::MESSAGE_TYPE, PeerSignalDTO::MESSAGE_TYPE,
        ], $order);
        self::assertSame([$before + 1, $before + 2], array_column($control, PeerSessionWire::FIELD_SEQUENCE));
        self::assertSame(1, $control[1][PeerSessionWire::FIELD_AFTER]);
        self::assertSame($pending->id, $control[1][PeerRequestWire::FIELD_REQUEST_ID]);
        self::assertNotNull($settleRt);
        self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
        self::assertSame([], $outcomes);
        $this->network->within('b', $settleRt);
        $this->network->run();
        self::assertSame(1, $incoming->rtSyncStream()->incomingCompletedThrough());
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $status)], $outcomes);
        self::assertSame($grants, $windows);
        $portions = array_filter($this->uploads($replacement, 'a'),
            static fn (array $header): bool => $header[PeerDTO::TYPE] === PeerSignalDTO::MESSAGE_TYPE);
        self::assertSame([3, 5], array_column($portions, PeerUploadStream::FIELD_SEQUENCE));
        $this->pipe->release('a');
        $this->network->run();
        self::assertTrue($this->pipe->isCut());
        self::assertSame(['abc', 'de'], $this->receivedBytes());
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertNull($this->router->getNextQueuedSignal());
        self::assertSame(0, $this->source->inspect()['usedBytes']);
        $this->consume(5);
    }

    #[TestWith([false], 'original peer writer')]
    #[TestWith([true], 'replacement peer writer on the same session')]
    public function testLocalWorkerServesItsGrantBeforeAndAfterThePlacementView(bool $replaceWriter): void
    {
        $agent = HilosAgentType::HILOS_UPLOADS;
        $order = new PlacementId('leader', 1, 1);
        [$workers, $entry] = $this->network->within('b', function () use ($agent, $order): array {
            $mesh = $this->installUploadPlacement('b');
            $placement = Hilos::$cluster->placement();
            $manager = new UploadMemoryActivationManager();
            new ReflectionMethod($manager, 'bindParkedSignalOwners')->invoke($manager);
            $manager->workers->setUploadMemoryPoolSink($this->receiver);
            $manager->workers->ensureAgentUp($agent, null);
            $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO($agent, null, $order));
            $placement->noteAgentStarted($agent, null, placementId: $order);
            self::assertEquals($order, $placement->confirmedLocalWorkerOrder($agent));
            self::assertNull($placement->confirmedWorkerOrder($agent, 'b'));
            $entry = $placement->hostedAgentsPicture()->agents[0];
            self::assertEquals($order, $entry->placementId);
            self::assertTrue($entry->workerStarted);

            return [$manager->workers, $entry];
        });
        $this->network->addNode('leader');
        $view = $this->network->within('leader', function () use ($agent, $order, $entry): PlacementView {
            $this->observeMaster('leader', 1);
            $mesh = new PlacementViewTestMesh(['leader', 'b']);
            $leader = new ClusterPlacement('leader', $mesh, new PlacementViewTestExecutor());
            $topics = new PlacementTopicsFixture('leader', $leader);
            $leader->onBecameLeader(1.0, 1);
            $topics->hosted('b', new HostedAgentsPicture([$entry], null));
            $leader->tick(2.0);
            $leader->tick(2.0);
            self::assertEquals($order, $leader->confirmedWorkerOrder($agent, 'b'));

            return $topics->original->snapshot()->picture->view;
        });
        $this->network->within('a', function () use ($view): void {
            $this->installUploadPlacement('a');
            PlacementTopicsFixture::receiveView(Hilos::$cluster->placement(), 'leader', $view);
        });
        $this->openUpload(2, 2);
        if ($replaceWriter) {
            $session = $this->network->server('b')->uploadSessionToNode('a');
            $replacement = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($session, $this->network->server('b')->uploadSessionToNode('a'));
            self::assertSame($replacement->endFor('b'), $session->writer()->getSocket());
        }
        $ipc = $workers->worker->connectIpc();
        foreach (['x', 'y'] as $bytes) {
            $this->sendBytes($bytes);
            $this->network->run();
            self::assertSame([$bytes], $this->receivedBytes());
            $this->network->within('b', function () use ($agent, $workers, $ipc, $bytes): void {
                $workers->sendSignalToAgent($agent, null, new DaemonAgentMessageDTO($agent, $this->sink->signals[0]));
                $this->sink->signals = [];
                $workers->worker->write();
                $message = WorkerDTO::factoryWorkerDTO(trim($ipc->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES)));
                self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
                self::assertSame("\x04file" . $bytes, $message->signal->data->payload);
                $workers->worker->receive(new WorkerUploadConsumedDTO([$message->uploadReceiptId]));
            });
            if ($bytes === 'x') {
                $this->network->within('b', static fn () => PlacementTopicsFixture::receiveView(Hilos::$cluster->placement(), 'leader', $view));
            }
        }
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(0, $this->source->inspect()['usedBytes']);
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
    }

    #[TestWith([false], 'ended session')]
    #[TestWith([true], 'replacement writer on the original session')]
    public function testTheUploadChecksItsPeerSessionAtTheWorkerRtTurn(bool $replace): void
    {
        $workers = $this->acceptWorkerPortions('old');
        $worker = $workers->worker;
        $this->holdWorkerTurn($worker);
        $this->queueWorkerPortions($workers);
        $this->sink->signals = [];
        self::assertFalse($worker->hasPendingWrite());
        if ($replace) {
            $session = $this->network->server('b')->uploadSessionToNode('a');
            $replacement = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($session, $this->network->server('b')->uploadSessionToNode('a'));
            self::assertSame($replacement->endFor('b'), $session->writer()->getSocket());
        } else {
            $this->endUploadSession();
        }
        $this->assertReceiverDebt(3);
        $this->network->within('b', static fn () => $worker->rtSyncStream()->pump(new RtWorkBudget()));
        $this->assertReceiverDebt($replace ? 3 : 0);
        $messages = $this->network->within('b', $worker->messages(...));
        if ($replace) {
            self::assertCount(1, $messages);
            self::assertSame("\x04fileold", $messages[0]->signal->data->payload);
            $this->network->within('b', static fn () => $worker->receive(new WorkerUploadConsumedDTO([$messages[0]->uploadReceiptId])));
        } else {
            self::assertSame([], $messages);
        }
        $this->assertReceiverDebt(0);
    }

    #[TestWith([false], 'session ends after a zero write')]
    #[TestWith([true], 'declaration changes after a zero write')]
    public function testTheWriterDropsOnlyTheUnstartedPortion(bool $redeclare): void
    {
        $workers = $this->acceptWorkerPortions('old');
        $worker = $workers->worker;
        $ping = new WorkerPingDTO()->toJson();
        $ipc = $worker->connectIpc(strlen($ping) + 1);
        $worker->send($ping);
        $this->queueWorkerPortions($workers);
        $this->network->within('b', $worker->write(...)); // Only the preceding line fits.
        $this->network->within('b', $worker->write(...)); // The upload gets a zero write.
        self::assertSame($ping . "\n", $ipc->acceptorEnd()->read(strlen($ping) + 1));
        self::assertTrue($worker->hasPendingWrite());
        if ($redeclare) {
            $this->network->within('b', fn () => $this->replaceDeclaration(3));
        } else {
            $this->endUploadSession();
        }
        $this->network->within('b', $worker->write(...));
        self::assertSame('', $ipc->acceptorEnd()->read(1));
        self::assertFalse($worker->hasPendingWrite());
        $this->assertReceiverDebt(3);
        $this->sink->signals = [];
        $this->assertReceiverDebt(0);
    }

    public function testAClosingWorkerDeclinesTheUploadBeforeItsTurn(): void
    {
        $workers = $this->acceptWorkerPortions('old');
        $ipc = $workers->worker->connectIpc();
        $workers->worker->markShouldClose();
        $this->queueWorkerPortions($workers);
        self::assertFalse($workers->worker->hasPendingWrite());
        $this->network->within('b', $workers->worker->write(...));
        self::assertSame('', $ipc->acceptorEnd()->read(1));
        $this->assertReceiverDebt(3);
        $this->sink->signals = [];
        $this->assertReceiverDebt(0);
    }

    #[TestWith([false], 'zero write before EOF')]
    #[TestWith([true], 'detached RT queue outlives the worker process')]
    public function testAnUnwrittenUploadEndsWithItsLastQueuedCopy(bool $behindRt): void
    {
        $workers = $this->acceptWorkerPortions('old');
        $worker = $workers->worker;
        $ipc = $worker->connectIpc(0);
        if ($behindRt) {
            $this->holdWorkerTurn($worker);
        }
        $this->queueWorkerPortions($workers);
        $this->sink->signals = [];
        $this->network->within('b', $worker->write(...));
        self::assertSame('', $ipc->acceptorEnd()->read(1));
        self::assertSame(!$behindRt, $worker->hasPendingWrite());
        $this->assertReceiverDebt(3);
        $this->network->within('b', static fn () => $workers->dropClient($worker));
        self::assertFalse($worker->hasPendingWrite());
        $this->assertReceiverDebt($behindRt ? 3 : 0);
        $this->network->within('b', $workers->reportExit(...));
        if ($behindRt) {
            $this->assertReceiverDebt(3);
            $this->network->within('b', static function (): void {
                while (RtNativeRetirement::hasPending()) {
                    RtNativeRetirement::advance(new RtWorkBudget());
                }
            });
        }
        $this->assertReceiverDebt(0);
        self::assertSame('', $ipc->acceptorEnd()->read(1));
    }

    public function testAStartedUploadFinishesOnItsIpcAfterThePeerSessionEnds(): void
    {
        $workers = $this->acceptWorkerPortions('ab', 'c');
        $worker = $workers->worker;
        $ipc = $worker->connectIpc(1);
        $this->queueWorkerPortions($workers);
        $this->sink->signals = [];
        $this->network->within('b', $worker->write(...));
        self::assertSame('{', $ipc->acceptorEnd()->read(1));
        self::assertTrue($worker->hasPendingWrite());
        $this->endUploadSession();
        $this->assertReceiverDebt(3);
        $messages = $this->network->within('b', $worker->messages(...));
        self::assertCount(1, $messages);
        self::assertSame("\x04fileab", $messages[0]->signal->data->payload);
        $this->assertReceiverDebt(2);
        $this->network->within('b', static fn () => $worker->receive(new WorkerUploadConsumedDTO([$messages[0]->uploadReceiptId])));
        $this->assertReceiverDebt(0);
    }

    /**
     * @param string ...$portions Signed chunks of one declaration
     * @return UploadMemoryActivationServer Registered destination with peer acceptance complete
     */
    private function acceptWorkerPortions(string ...$portions): UploadMemoryActivationServer
    {
        $workers = $this->network->within('b', function (): UploadMemoryActivationServer {
            $workers = new UploadMemoryActivationManager()->workers;
            $workers->setUploadMemoryPoolSink($this->receiver);
            $workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
            return $workers;
        });
        $size = strlen(implode('', $portions));
        $this->openUpload($size, $size);
        foreach ($portions as $bytes) {
            $this->sendBytes($bytes);
        }
        $this->network->run();
        self::assertSame($portions, $this->receivedBytes());
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(0, $this->source->inspect()['usedBytes']);
        return $workers;
    }

    /** @param WorkerClient $worker Occupied RT stream ahead of the upload */
    private function holdWorkerTurn(WorkerClient $worker): void
    {
        $this->network->within('b', static function () use ($worker): void {
            $worker->setRtSyncStreamWake(static function (): void {});
            $worker->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row', []));
        });
    }

    /** @param WorkerServer $workers Owner of the actual IPC writer */
    private function queueWorkerPortions(WorkerServer $workers): void
    {
        $agent = HilosAgentType::HILOS_UPLOADS;
        $this->network->within('b', function () use ($agent, $workers): void {
            foreach ($this->sink->signals as $portion) {
                $workers->sendSignalToAgent($agent, null, new DaemonAgentMessageDTO($agent, $portion));
            }
        });
    }

    private function endUploadSession(): void
    {
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
    }

    /** @param int $bytes Expected live receiver ledger after routing and worker writes */
    private function assertReceiverDebt(int $bytes): void
    {
        $this->network->within('b', $this->receiver->afterDispatch(...));
        self::assertSame($bytes, $this->receiver->inspect()['usedBytes']);
    }

    #[TestWith([true, false], 'move while the peer writer waits')]
    #[TestWith([false, false], 'move at worker ingress')]
    #[TestWith([true, true], 'replacement declaration while the peer writer waits')]
    #[TestWith([false, true], 'replacement declaration at worker ingress')]
    public function testAReturningUploadWorkerReceivesOnlyTheNewGrant(bool $delayWriter, bool $replaceFile): void
    {
        $workers = $this->network->within('b', function () {
            $this->installUploadPlacement('b');
            $manager = new UploadMemoryActivationManager();
            new ReflectionMethod($manager, 'bindParkedSignalOwners')->invoke($manager);
            $this->publishUploadPlacement(1, 'b', 1);
            $manager->workers->setUploadMemoryPoolSink($this->receiver);
            $manager->workers->ensureAgentUp(HilosAgentType::HILOS_UPLOADS, null);
            return $manager;
        });
        $this->openUpload(3, 3);
        if ($delayWriter) {
            $this->pipe->hold('a');
        }
        $this->sendBytes('old');
        $this->network->run();
        $this->network->within('b', function () use ($replaceFile): void {
            if ($replaceFile) {
                $this->replaceDeclaration(3);
            } else {
                $this->publishUploadPlacement(2, 'c', 2);
                $this->publishUploadPlacement(3, 'b', 1);
            }
        });
        $this->pipe->release('a');
        $this->network->run();
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(0, $this->source->inspect()['usedBytes'], 'The original acceptance reached the source');
        $deliver = function () use ($workers): void {
            foreach ($this->sink->signals as $signal) {
                $workers->workers->sendSignalToAgent(HilosAgentType::HILOS_UPLOADS, null,
                    new DaemonAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $signal));
            }
        };
        $this->network->within('b', $deliver);
        self::assertSame([], $workers->workers->worker->messages());
        $this->network->within('b', $this->receiver->afterDispatch(...));
        if (!$delayWriter) {
            self::assertSame(3, $this->receiver->inspect()['usedBytes']);
        }
        $this->sink->signals = [];
        $this->network->within('b', $this->receiver->afterDispatch(...));
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
        $this->network->within('a', function () use ($replaceFile): void {
            $this->source->cancel('browser', 'file');
            if ($replaceFile) {
                $this->replaceDeclaration(3);
            }
            $this->source->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 3));
        });
        $this->network->run();
        $this->network->within('a', $this->source->afterDispatch(...));
        $this->assertCredit(3);
        $this->sendBytes('new');
        $this->network->run();
        $this->network->within('b', $deliver);
        $messages = $this->network->within('b', $workers->workers->worker->messages(...));
        self::assertCount(1, $messages);
        self::assertSame("\x04filenew", $messages[0]->signal->data->payload);
        $this->network->within('b', fn () => $workers->workers->worker->receive(new WorkerUploadConsumedDTO([$messages[0]->uploadReceiptId])));
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
    }

    #[TestWith([false], 'current terminal before replication')]
    #[TestWith([true], 'delayed terminal followed by a confirmed cancel')]
    public function testPeerTerminalBelongsToTheDeclarationSeenByTheBrowser(bool $replacement): void
    {
        $this->openUpload(5, 5);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $manager = $this->attachBrowser($client);
            $terminal = $this->network->within('b', $this->cancelOnReceiver(...));
            if ($replacement) {
                $this->network->within('b', fn () => $this->replaceDeclaration(5));
                $this->network->within('a', function (): void {
                    $this->source->cancel('browser', 'file');
                    $this->replaceDeclaration(5);
                    $this->source->requestCredit(new UploadCreditRequestSignalData('browser', 'file', 5));
                });
                $this->network->run();
                $this->network->within('a', $this->source->afterDispatch(...));
                $this->assertCredit(5);
            }
            $send = fn (SignalDTO $state) => $this->network->server('b')->sendSignalToClientNode('a', 'browser', $state);
            self::assertTrue($this->network->within('b', fn () => $send($terminal)));
            $this->network->run();
            $this->network->within('a', $this->source->afterDispatch(...));
            $client->write();
            $reader = new PlainSocketTransport($sockets[1]);
            if ($replacement) {
                self::assertSame('', $reader->read(4096));
                self::assertSame(5, $this->source->inspect()['usedBytes']);
                self::assertTrue($this->network->within('b', fn () => $send($this->cancelOnReceiver())));
                $this->network->run();
                $this->network->within('a', function () use ($manager): void {
                    Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
                        new SignalName('rt_sync_deleted'),
                        new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, StateHilosUpload::keyFor('browser', 'file')));
                    $manager->drain();
                });
                $client->now += 1000;
                $client->write();
            }
            self::assertSame(0, $this->source->inspect()['usedBytes']);
            self::assertSame(1, substr_count($reader->read(4096), '"phase":null'));
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([3, false], 'same size and one replica pass')]
    #[TestWith([5, true], 'changed size and a separate deletion')]
    public function testPeerInitReplyPrecedesTheNewBrowserWindow(int $size, bool $split): void
    {
        $this->openUpload(3, 3);
        $this->source->setTestLimit($size);
        $this->receiver->setTestLimit($size);
        $this->sendBytes('old');
        $this->network->run();
        $this->consume(3);
        $this->network->within('b', $this->receiver->afterDispatch(...));
        $this->network->within('a', $this->source->afterDispatch(...));
        $this->network->run();
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $this->sendFileAction(new UploadInitActionDTO('unit', 'file', 'next.txt', 'text/plain', $size), 'peer-reopen');
            $this->network->run();
            $action = array_pop($this->sink->signals)->data;
            $this->network->within('b', function () use ($action, $size): void {
                $this->replaceDeclaration($size);
                new ActionReply(new UploadsAgent())->sendSuccess($action->acceptKey, $action->action, $action->requestId, null);
                self::assertTrue($this->network->server('b')->sendSignalToClientNode('a', $action->acceptKey, Hilos::$sr->getNextQueuedSignal()));
            });
            $this->network->run();
            $client->write();
            $reader = new PlainSocketTransport($sockets[1]);
            $wire = $reader->read(4096);
            self::assertStringContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            self::assertStringContainsString('"requestId":"peer-reopen"', $wire);
            $this->network->within('a', function () use ($size, $manager, $client): void {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST, 'clientUploadId' => 'file',
                    'bytes' => $size], JSON_THROW_ON_ERROR));
                $manager->drain();
            });
            $this->network->run();
            $this->network->within('a', function () use ($manager, $size, $split, $action): void {
                Hilos::$rt->bindStateCollectionNames();
                $manager->drain();
                $state = StateHilosUpload::create('browser', 'file', 'unit', null, 'next.txt', 'text/plain', $size, 'replacement', 2);
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
                    new SignalName('rt_sync_deleted'), new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId()));
                if ($split) {
                    $manager->drain();
                }
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                    new SignalName('rt_sync_created'),
                    new RtSyncCreatedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId(), $state->toArray(),
                        $action->acceptKey, $action->requestId));
                $manager->drain();
            });
            $this->network->run();
            $this->network->within('a', function () use ($manager): void {
                $this->source->afterDispatch();
                $manager->drain();
            });
            $client->now += 1000;
            $client->write();
            $wire = $reader->read(4096);
            self::assertSame(1, substr_count($wire, '"sendUpToBytes":' . $size));
            self::assertStringNotContainsString('"phase":null', $wire);
            $bytes = substr('newer', 0, $size);
            $this->network->within('a', function () use ($client, $bytes): void {
                $payload = "\x04file" . $bytes;
                $client->feed("\x82" . chr(strlen($payload)) . $payload);
                self::assertTrue($this->network->server('a')->sendSignalToNode('b', HilosAgentType::HILOS_UPLOADS, null,
                    Hilos::$sr->getNextQueuedSignal()));
            });
            $this->network->run();
            self::assertSame([$bytes], $this->receivedBytes());
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false, false], 'first owner stops before any replica row')]
    #[TestWith([true, false], 'replacement created and removed in one drain')]
    #[TestWith([true, true], 'replacement creation and removal in separate drains')]
    #[TestWith([false, false, true], 'first owner stops before any credit request')]
    public function testPeerTerminalAcrossReadyCreditAndReplication(bool $reuse, bool $split, bool $endBeforeCredit = false): void
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        $reader = new PlainSocketTransport($sockets[1]);
        try {
            if ($reuse) {
                $this->openUpload(3, 3);
                $old = $this->network->within('b', $this->cancelOnReceiver(...));
                $this->network->within('a', fn () => $this->source->cancel('browser', 'file'));
            } else {
                foreach (['a', 'b'] as $node) {
                    $this->network->within($node, static fn () => new UploadsFeature()->mount(Hilos::$rt));
                }
                $this->source->getUploadInput('browser');
            }
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $send = function (SignalDTO $state): void {
                self::assertTrue($this->network->within('b',
                    fn () => $this->network->server('b')->sendSignalToClientNode('a', 'browser', $state)));
                $this->network->run();
            };
            [$ready, $row] = $this->network->within('b', function (): array {
                $this->replaceDeclaration(3);
                $upload = Hilos::$rt->hilosUploads->find('browser', 'file');
                new UploadsAgent()->sendToUser(HilosSignalConstants::HILOS_UPLOAD_STATE, 'browser', UploadStateSignalData::fromUpload($upload));
                return [Hilos::$sr->getNextQueuedSignal(), $upload->toArray()];
            });
            $send($ready);
            self::assertStringContainsString('"phase":"ready"', $this->readBrowser($client, $reader));
            if ($reuse) {
                $send($old);
                self::assertSame('', $this->readBrowser($client, $reader), 'The old gone cannot close the next READY');
            }
            if (!$endBeforeCredit) {
                $this->requestBrowserCredit($client, $manager);
            }
            $gone = $this->network->within('b', fn () => $this->cancelOnReceiver(stop: true));
            $send($gone);
            $early = $this->readBrowser($client, $reader);
            if ($endBeforeCredit) {
                $this->requestBrowserCredit($client, $manager);
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
            }
            self::assertSame($reuse ? 0 : 1, substr_count($early, '"phase":null'));
            $this->network->within('a', function () use ($manager, $row, $reuse, $split): void {
                Hilos::$rt->bindStateCollectionNames();
                if ($reuse) {
                    $this->queueFileDeletion();
                    $manager->drain();
                }
                $this->queueFileCreation($row);
                if ($split) {
                    $manager->drain();
                }
                $this->queueFileDeletion();
                $manager->drain();
            });
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $wire = $early . $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":null'));
            self::assertStringNotContainsString('sendUpToBytes', $wire);
            self::assertSame(0, $this->source->inspect()['usedBytes']);
            self::assertSame(0, $this->source->inspect()['waitingUploads']);
            $send($gone);
            self::assertSame('', $this->readBrowser($client, $reader));
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false, false, false], 'relay while the original session lives')]
    #[TestWith([true, true, false], 'ordinary reply after the original session ends')]
    #[TestWith([false, true, true], 'older result after the next success and credit request')]
    #[TestWith([false, false, false, true], 'replacement replicated and removed before READY')]
    #[TestWith([false, false, false, false, 'after'], 'first replica snapshot follows the owner reply')]
    #[TestWith([true, false, false, false, 'before'], 'first replica snapshot precedes the late owner reply')]
    #[TestWith([true, false, false, false, 'stale'], 'late owner reply waits for the snapshot row to thaw')]
    #[TestWith([false, false, false, false, 'removed'], 'first snapshot removed before the owner success')]
    #[TestWith([false, false, false, false, 'churn'], 'live opening survives a full turn of completed ids')]
    public function testRelayedInitStartsOneNewBrowserWindow(
        bool $endSession, bool $split, bool $supersede, bool $removedBeforeReady = false, ?string $snapshotOrder = null,
    ): void {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousFs = Hilos::$fs;
        $tmp = sys_get_temp_dir() . '/upload-relay-' . bin2hex(random_bytes(6));
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: HilosSignalConstants::HILOS_UPLOAD_INIT);
        $reader = new PlainSocketTransport($sockets[1]);
        try {
            $app->setValue(null, UploadMemoryActivationApp::class);
            [$owner, $serving, $returnPipe, $ledger] = $this->addUploadOwner();
            $this->network->within('a', function (): void {
                $this->installUploadPlacement('a');
                $this->publishUploadPlacement(1, 'b', 1);
            });
            $this->openUpload(3, 3);
            $this->sendBytes('old');
            $this->network->run();
            $this->consume(3);
            $this->network->within('b', $this->receiver->afterDispatch(...));
            $this->network->within('a', $this->source->afterDispatch(...));
            $this->network->run();
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $this->network->registerMaster('a', $manager);
            $relay = $this->recoverUploadOwner();
            $init = new UploadInitActionDTO('unit', 'file', 'next.txt', 'text/plain', 3);
            $this->sendBrowserAction($client, $manager, $init, '1');
            $this->network->within('b', function () use ($relay): void {
                $relay->drain();
                self::assertSame(1, $relay->agentSignalHolds()->getWatermark());
                $this->publishUploadPlacement(2, 'c', 2);
                $relay->drain();
            });
            $this->network->run();
            self::assertCount(1, $owner->signals);
            $order = $this->network->server('a')->uploadSessionToNode('b')->sentUploadFiles;
            $charge = new ReflectionProperty(PeerUploadFileOrder::class, 'waitingBytes');
            self::assertGreaterThan(0, $charge->getValue($order));
            if ($endSession) {
                $this->endUploadSession();
                self::assertSame(0, $charge->getValue($order));
                $this->network->link('a', 'b');
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                self::assertStringNotContainsString(SignalConstants::ACTION_ERROR, $this->readBrowser($client, $reader));
            }
            Hilos::$fs = $this->createStub(FsContext::class);
            Hilos::$fs->method('getTmp')->willReturn(new FsTmpDirectory($tmp, DirectoryScope::CLUSTER));
            $agent = $this->uploadAgent();
            [$ready, $reply, $create] = $this->runOwnerInit($agent, $owner->signals[0]);
            if ($removedBeforeReady) {
                $gone = $this->network->within('c', static function () use ($agent): SignalDTO {
                    $agent->onStop();
                    return self::takeOwnerSignals()[HilosSignalConstants::HILOS_UPLOAD_STATE];
                });
                $this->network->within('a', function () use ($create, $manager): void {
                    Hilos::$rt->bindStateCollectionNames();
                    $this->queueFileDeletion();
                    Hilos::$sr->queueSignalEnvelope($create);
                    $this->queueFileDeletion();
                    $manager->drain();
                });
            }
            if ($supersede) {
                $oldGone = $this->network->within('b', $this->cancelOnReceiver(...));
                $this->network->within('a', function () use ($manager): void {
                    $this->publishUploadPlacement(2, 'c', 2);
                    $manager->drain();
                });
                self::assertStringContainsString('"phase":null', $this->readBrowser($client, $reader));
            }
            if ($endSession) {
                // READY was handed to the old return link. The ordinary result is still at its sender.
                $returnPipe->hold('c');
                $this->routeOwnerReply($serving, $ready);
                $returnPipe->cut();
                $this->network->run();
                $this->network->outlast('c', 'a');
                $this->network->outlast('a', 'c');
                $this->network->link('c', 'a');
                $this->network->run();
                self::assertSame('', $this->readBrowser($client, $reader));
            } else {
                $this->routeOwnerReply($serving, $ready);
                self::assertStringContainsString('"phase":"ready"', $this->readBrowser($client, $reader));
            }
            if ($supersede) {
                self::assertTrue($this->network->within('b',
                    fn () => $this->network->server('b')->sendSignalToClientNode('a', 'browser', $oldGone)));
                $this->network->run();
                self::assertSame('', $this->readBrowser($client, $reader));
                $late = $reply;
                $this->network->within('c', $this->cancelOnReceiver(...));
                $this->sendBrowserAction($client, $manager, $init, '2');
                self::assertCount(2, $owner->signals);
                [$ready, $reply, $create] = $this->runOwnerInit($agent, $owner->signals[1]);
                $this->routeOwnerReply($serving, $ready);
            }
            if ($snapshotOrder !== null) {
                $this->network->within('a', function () use ($manager): void {
                    $this->publishUploadPlacement(2, 'c', 2);
                    Hilos::$rt->bindStateCollectionNames();
                    Hilos::$cluster->registerRtSyncSink($manager);
                    $manager->roster()->rtCopyConfirmation()->announce([StateHilosUpload::RT_COLLECTION], [], null);
                    $manager->drain();
                });
                $this->readBrowser($client, $reader);
            }
            $rowId = StateHilosUpload::keyFor('browser', 'file');
            if (in_array($snapshotOrder, ['before', 'stale', 'removed'], true)) {
                $this->sendOwnerSnapshot($serving, $manager);
                if ($snapshotOrder === 'removed') {
                    $cancel = new UploadCancelActionDTO('file');
                    $closed = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
                    $this->applyOwnerFacts($manager, $closed[SignalConstants::RT_SYNC_DELETED]);
                }
                if ($snapshotOrder === 'stale') {
                    RtStaleness::mark(StateHilosUpload::RT_COLLECTION, [$rowId], 1.0);
                }
            }
            $this->routeOwnerReply($serving, $reply);
            $wire = $this->readBrowser($client, $reader);
            self::assertStringContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            self::assertStringContainsString('"requestId":"' . ($supersede ? '2' : '1') . '"', $wire);
            self::assertStringNotContainsString('uploadTmpIndex', $wire);
            if ($snapshotOrder === 'churn') {
                $this->turnFileHistory($client, $reader, $manager, $agent, $owner, $serving);
            }
            $this->requestBrowserCredit($client, $manager);
            if ($snapshotOrder !== null) {
                if ($snapshotOrder === 'removed') {
                    $this->routeOwnerReply($serving, $closed[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                    $this->network->within('a', $manager->drain(...));
                    $wire = $this->readBrowser($client, $reader);
                    self::assertSame(1, substr_count($wire, '"phase":null'));
                    self::assertStringNotContainsString('sendUpToBytes', $wire);
                    self::assertSame(0, $this->source->inspect()['waitingUploads']);
                    return;
                }
                if ($snapshotOrder !== 'before') {
                    self::assertSame('', $this->readBrowser($client, $reader), 'A previous file or stale snapshot cannot supply credit');
                }
                if ($snapshotOrder === 'churn') {
                    self::assertSame(0, $this->source->inspect()['usedBytes']);
                    self::assertSame(0, $this->source->inspect()['pendingPeerReservations']);
                }
                if ($snapshotOrder === 'stale') {
                    $this->network->within('a', static function () use ($manager, $rowId): void {
                        new ReflectionMethod(DaemonManager::class, 'clearStaleness')->invoke($manager, StateHilosUpload::RT_COLLECTION, [$rowId]);
                        $manager->drain();
                    });
                } elseif (in_array($snapshotOrder, ['after', 'churn'], true)) {
                    $this->sendOwnerSnapshot($serving, $manager);
                }
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
                $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, 'n');
                $index = $create->data->row[StateHilosUpload::tmpIndex];
                self::assertSame('n', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
                $cancel = new UploadCancelActionDTO('file');
                $closed = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
                $this->routeOwnerReply($serving, $closed[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                $this->applyOwnerFacts($manager, $closed[SignalConstants::RT_SYNC_DELETED]);
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
                self::assertSame(0, $this->source->inspect()['usedBytes']);
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
                if ($snapshotOrder === 'churn') {
                    $this->sendBrowserAction($client, $manager, $init, 'again');
                    [$ready, $reply, $again] = $this->runOwnerInit($agent, end($owner->signals));
                    $this->routeOwnerReply($serving, $ready);
                    $this->routeOwnerReply($serving, $reply);
                    self::assertStringContainsString('"requestId":"again"', $this->readBrowser($client, $reader));
                    $this->requestBrowserCredit($client, $manager);
                    $this->applyOwnerFacts($manager, $again);
                    self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
                }
                return;
            }
            if ($removedBeforeReady) {
                $this->routeOwnerReply($serving, $gone);
                $this->network->within('a', $manager->drain(...));
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
                return;
            }
            if ($supersede) {
                $this->routeOwnerReply($serving, $late);
                self::assertStringContainsString('"requestId":"1"', $this->readBrowser($client, $reader));
            }
            $this->network->within('a', $manager->drain(...));
            self::assertSame('', $this->readBrowser($client, $reader), 'Credit must wait while the old row is visible');
            if (!$supersede) {
                $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            }
            $this->network->within('a', function () use ($manager, $create, $split): void {
                Hilos::$rt->bindStateCollectionNames();
                $this->queueFileDeletion();
                if ($split) {
                    $manager->drain();
                }
                Hilos::$sr->queueSignalEnvelope($create);
                $manager->drain();
            });
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"sendUpToBytes":3'));
            self::assertStringNotContainsString('"phase":null', $wire);
            self::assertSame(0, $charge->getValue($order));
            $this->network->within('a', function () use ($client, $manager): void {
                $client->feed("\x82\x08\x04filenew");
                $manager->drain();
            });
            $this->network->run();
            self::assertSame("\x04filenew", end($owner->signals)->data->payload);
        } finally {
            if ($snapshotOrder === 'stale') {
                RtStaleness::clear(StateHilosUpload::RT_COLLECTION, [StateHilosUpload::keyFor('browser', 'file')]);
            }
            RtTruthSourceRegistry::unregister(StateHilosUpload::RT_COLLECTION, HilosAgentType::HILOS_UPLOADS);
            ExecutionContext::clear();
            Hilos::$fs = $previousFs;
            $app->setValue(null, $previousApp);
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

    #[TestWith([null], 'request id omitted')]
    #[TestWith([''], 'empty request id')]
    #[TestWith([17], 'numeric request id')]
    public function testBrowserInitWithoutARequestIdStopsBeforeThePeerRoute(string|int|null $id): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use ($id): void {
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $order = $this->network->server('a')->uploadSessionToNode('c')->sentUploadFiles;
            $waiting = new ReflectionProperty(PeerUploadFileOrder::class, 'waitingBytes');
            $pending = new ReflectionProperty(UploadMemoryMaster::class, 'pendingInits');
            $before = [$this->source->inspect(), $ledger->inspect(), $waiting->getValue($order), $pending->getValue($this->source)];

            $this->sendBrowserAction($client, $manager, $init, $id);
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
            self::assertStringContainsString('Upload init requires a non-empty string requestId.', $wire);
            self::assertStringNotContainsString('"requestId":', $wire);
            self::assertSame([], $owner->signals);
            $this->network->within('c', static function (): void {
                self::assertNull(Hilos::$rt->hilosUploads->find('browser', 'file'));
            });
            self::assertDirectoryDoesNotExist(Hilos::$fs->getTmp()->getPath());
            self::assertSame($before, [
                $this->source->inspect(), $ledger->inspect(), $waiting->getValue($order), $pending->getValue($this->source),
            ]);

            $this->sendBrowserAction($client, $manager, $init, 'retry');
            self::assertCount(1, $owner->signals);
            [$ready, $success, $create] = $this->runOwnerInit($agent, $owner->signals[0]);
            $this->applyOwnerFacts($manager, $create);
            $this->routeOwnerReply($serving, $ready);
            $this->routeOwnerReply($serving, $success);
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_SUCCESS));
            self::assertStringContainsString('"requestId":"retry"', $wire);

            $cancel = new UploadCancelActionDTO('already-gone');
            $this->sendBrowserAction($client, $manager, $cancel, null);
            self::assertCount(2, $owner->signals);
            $action = $owner->signals[1]->data;
            self::assertSame($cancel->getAction(), $action->action);
            self::assertNull($action->requestId);
            self::assertSame([], $this->ownerAction($agent, $action));

            $this->requestBrowserCredit($client, $manager);
            $this->network->within('a', $manager->drain(...));
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
            $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, 'abc');
            self::assertSame('abc', file_get_contents(Hilos::$fs->getTmp()[$success->meta['uploadTmpIndex']]->getPath()));
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    #[TestWith([false], 'Create before the reply')]
    #[TestWith([true], 'first snapshot after the reply')]
    #[TestWith([true, 'before'], 'empty Cancel before the parked Init reaches the same owner')]
    #[TestWith([true, 'after'], 'the empty Cancel reply follows the parked Init reply from the same owner')]
    public function testTheOlderPlacementWaitExecutesAfterTheSecondFileEnds(bool $snapshot, ?string $cancelReply = null): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use ($snapshot, $cancelReply): void {
            $relay = $this->recoverUploadOwner();
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $this->sendBrowserAction($client, $manager, $init, 'parked');
            $this->network->within('b', $relay->drain(...));
            self::assertSame(1, $relay->agentSignalHolds()->getWatermark());
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $this->sendBrowserAction($client, $manager, $init, 'direct');
            self::assertCount(1, $owner->signals);
            $direct = $this->ownerAction($agent, $owner->signals[0]->data);
            $this->routeOwnerReply($serving, $direct[HilosSignalConstants::HILOS_UPLOAD_STATE]);
            $this->routeOwnerReply($serving, $direct[SignalConstants::ACTION_SUCCESS]);
            $this->applyOwnerFacts($manager, $direct[SignalConstants::RT_SYNC_CREATED]);
            $directWire = $this->readBrowser($client, $reader);
            self::assertStringContainsString('"requestId":"direct"', $directWire);
            $cancel = new UploadCancelActionDTO('file');
            $ended = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
            $this->applyOwnerFacts($manager, $ended[SignalConstants::RT_SYNC_DELETED]);
            $this->routeOwnerReply($serving, $ended[HilosSignalConstants::HILOS_UPLOAD_STATE]);
            $this->network->within('a', $manager->drain(...));
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));

            if ($cancelReply !== null) {
                $this->sendBrowserAction($client, $manager, $cancel, 'empty');
                $empty = $this->ownerAction($agent, end($owner->signals)->data);
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $empty);
                if ($cancelReply === 'before') {
                    $this->routeOwnerReply($serving, $empty[SignalConstants::ACTION_SUCCESS]);
                    self::assertStringContainsString('"requestId":"empty"', $this->readBrowser($client, $reader));
                }
            }
            $this->network->within('b', function () use ($relay): void {
                $this->publishUploadPlacement(2, 'c', 2);
                $relay->drain();
            });
            $this->network->run();
            self::assertCount($cancelReply === null ? 2 : 3, $owner->signals);
            $parked = end($owner->signals);
            self::assertSame('parked', $parked->data->requestId);
            [$ready, $success, $create] = $this->runOwnerInit($agent, $parked);
            $this->startCheckWorker('c', $serving, 2);
            if ($snapshot) {
                $this->network->within('c', static fn () => Hilos::$cluster->registerAgentSignalSink($serving));
            }
            if (!$snapshot) {
                $this->applyOwnerFacts($manager, $create);
            }
            $this->routeOwnerReply($serving, $ready);
            $this->routeOwnerReply($serving, $success);
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            if ($snapshot) {
                self::assertStringContainsString('"requestId":"parked"', $wire);
                self::assertStringNotContainsString('"phase":"ready"', $wire);
                if ($cancelReply === 'after') {
                    $this->routeOwnerReply($serving, $empty[SignalConstants::ACTION_SUCCESS]);
                    self::assertStringContainsString('"requestId":"empty"', $this->readBrowser($client, $reader));
                }
                if ($cancelReply !== null) {
                    $this->requestBrowserCredit($client, $manager);
                    $this->requestBrowserCredit($client, $manager);
                }
                $this->sendOwnerSnapshot($serving, $manager);
                self::assertSame('', $this->readBrowser($client, $reader));
                $message = $this->readWorkerCheck('c', $serving, $agent, $owner);
                $this->deliverWorkerAnswer('c', $serving, $message);
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                $wire .= $this->readBrowser($client, $reader);
            }
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertStringContainsString('"requestId":"parked"', $wire);
            if ($snapshot) {
                self::assertLessThan(strpos($wire, '"phase":"ready"'), strpos($wire, '"requestId":"parked"'));
            } else {
                self::assertLessThan(strpos($wire, '"requestId":"parked"'), strpos($wire, '"phase":"ready"'));
            }
            if ($cancelReply === null) {
                $this->requestBrowserCredit($client, $manager);
            }
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $wire .= $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"sendUpToBytes":3'));
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_SUCCESS));
            $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, 'n');
            self::assertSame('n', file_get_contents(Hilos::$fs->getTmp()[$success->meta['uploadTmpIndex']]->getPath()));
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    #[TestWith(['before-credit'], 'old owner stops between READY and the owner reply')]
    #[TestWith(['other-node'], 'old owner progress arrives after placement changed')]
    #[TestWith(['other-failed'], 'failed status from the old issuer')]
    #[TestWith(['same-node'], 'identical phases from two files on the same issuer')]
    public function testOnlyTheVisibleOwnerCanPublishProgressAndCompletion(string $order): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use ($order): void {
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $node = $order === 'same-node' ? 'c' : 'b';
            $oldOwner = $node === 'c' ? $owner : $this->sink;
            $oldAgent = $node === 'c' ? $agent : $this->uploadAgent();
            if ($node === 'b') {
                $this->network->within('b', static function (): void {
                    new UploadsFeature()->mount(Hilos::$rt);
                    Hilos::$rt->bindStateCollectionNames();
                });
                $this->receiver->setTestLimit(3);
            } else {
                $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            }
            $this->sendBrowserAction($client, $manager, $init, 'original');
            $original = $this->ownerAction($oldAgent, end($oldOwner->signals)->data, $node, $manager->createSignalRouter());
            $send = function (SignalDTO $signal) use ($node): void {
                self::assertTrue($this->network->within($node,
                    fn () => $this->network->server($node)->sendSignalToClientNode('a', 'browser', $signal)));
                $this->network->run();
            };
            $send($original[HilosSignalConstants::HILOS_UPLOAD_STATE]);
            self::assertStringContainsString('"phase":"ready"', $this->readBrowser($client, $reader));
            $send($original[SignalConstants::ACTION_SUCCESS]);
            self::assertStringContainsString('"requestId":"original"', $this->readBrowser($client, $reader));
            $this->requestBrowserCredit($client, $manager);
            $late = [$original[HilosSignalConstants::HILOS_UPLOAD_STATE]];
            if ($order !== 'before-credit') {
                $this->applyFactsFrom($node, $manager, $original[SignalConstants::RT_SYNC_CREATED]);
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
                $oldLedger = $node === 'c' ? $ledger : $this->receiver;
                $oldMaster = $node === 'c' ? $serving : $this->network->within('b', static fn () => new UploadMemoryActivationManager());
                foreach (['o', 'ld'] as $bytes) {
                    if ($order === 'other-failed' && $bytes === 'ld') {
                        $storage = Hilos::$fs;
                        Hilos::$fs = $this->createStub(FsContext::class);
                        Hilos::$fs->method('getTmp')->willReturnCallback(static function () use ($storage): never {
                            Hilos::$fs = $storage;
                            throw new DirectoryNotFoundException('Upload directory temporarily unavailable');
                        });
                    }
                    $out = $this->writeOwnerPortion($client, $manager, $oldMaster, $oldLedger, $oldOwner, $oldAgent, $bytes, $node);
                    $late[] = $out[HilosSignalConstants::HILOS_UPLOAD_STATE];
                }
                $this->network->within($node, $oldLedger->afterDispatch(...));
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
            }
            $cancel = new UploadCancelActionDTO('file');
            $closed = $this->ownerAction($oldAgent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'),
                $node, $manager->createSignalRouter());
            $gone = $closed[HilosSignalConstants::HILOS_UPLOAD_STATE];
            $late[] = $gone;
            if ($node === 'b') {
                $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            }
            $this->sendBrowserAction($client, $manager, $init, 'next');
            if ($node === 'b' && $order !== 'before-credit') {
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'), 'The original grant ended at placement');
            }
            [$ready, $success, $create] = $this->runOwnerInit($agent, end($owner->signals));
            $this->routeOwnerReply($serving, $ready);
            $send($gone);
            $this->routeOwnerReply($serving, $success);
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            self::assertStringNotContainsString('"phase":null', $wire);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertGreaterThan(strpos($wire, '"phase":"ready"'), strpos($wire, '"requestId":"next"'));
            $this->requestBrowserCredit($client, $manager);
            if ($order !== 'before-credit') {
                $this->applyFactsFrom($node, $manager, $closed[SignalConstants::RT_SYNC_DELETED]);
            }
            $this->applyOwnerFacts($manager, $create);
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
            foreach ($late as $old) {
                $send($old);
            }
            $this->network->within('a', $manager->drain(...));
            self::assertSame('', $this->readBrowser($client, $reader));
            foreach (['n' => 'uploading', 'ew' => 'complete'] as $bytes => $phase) {
                $out = $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, $bytes);
                $this->routeOwnerReply($serving, $out[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                $this->sendOwnerSnapshot($serving, $manager);
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":"' . $phase . '"'));
            }
            self::assertSame('new', file_get_contents(Hilos::$fs->getTmp()[$success->meta['uploadTmpIndex']]->getPath()));
        });
    }

    /** Exercise the full recent-file ring with completed independent actions. */
    private function turnFileHistory(
        DeliveryTestClient $client, PlainSocketTransport $reader, UploadMemoryActivationManager $manager, UploadsAgent $agent,
        UploadPoolSignalSink $owner, UploadMemoryActivationManager $serving,
    ): void {
        for ($i = 0; $i < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; ++$i) {
            $file = 'other_' . $i;
            $action = new UploadInitActionDTO('unit', $file, 'other.txt', 'text/plain', 3);
            $this->sendBrowserAction($client, $manager, $action, $file);
            [$otherReady, $otherReply, $otherCreate] = $this->runOwnerInit($agent, end($owner->signals));
            $this->applyOwnerFacts($manager, $otherCreate);
            $this->routeOwnerReply($serving, $otherReady);
            $this->routeOwnerReply($serving, $otherReply);
            $cancel = new UploadCancelActionDTO($file);
            $end = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
            $this->applyOwnerFacts($manager, $end[SignalConstants::RT_SYNC_DELETED]);
            $this->routeOwnerReply($serving, $end[HilosSignalConstants::HILOS_UPLOAD_STATE]);
            $this->network->within('a', $manager->drain(...));
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
        }
    }

    /** @return array{SignalDTO, string} READY and temporary file of the tracked opening the browser canceled */
    private function finishTrackedFile(
        DeliveryTestClient $client, PlainSocketTransport $reader, UploadMemoryActivationManager $manager, UploadInitActionDTO $init,
        UploadsAgent $agent, UploadPoolSignalSink $owner, UploadMemoryActivationManager $serving,
    ): array {
        $this->sendBrowserAction($client, $manager, $init, 'tracked');
        [$ready, $success, $create] = $this->runOwnerInit($agent, end($owner->signals));
        $this->routeOwnerReply($serving, $ready);
        $this->routeOwnerReply($serving, $success);
        $this->applyOwnerFacts($manager, $create);
        self::assertStringContainsString('"requestId":"tracked"', $this->readBrowser($client, $reader));
        $cancel = new UploadCancelActionDTO('file');
        $this->sendBrowserAction($client, $manager, $cancel, 'cancel');
        $old = $this->ownerAction($agent, end($owner->signals)->data);
        $this->routeOwnerReply($serving, $old[SignalConstants::ACTION_SUCCESS]);
        $this->routeOwnerReply($serving, $old[HilosSignalConstants::HILOS_UPLOAD_STATE]);
        $this->applyOwnerFacts($manager, $old[SignalConstants::RT_SYNC_DELETED]);
        self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
        return [$ready, $create->data->row[StateHilosUpload::tmpIndex]];
    }

    #[TestWith([true], 'Create before READY')]
    #[TestWith([false], 'READY before Create')]
    public function testParkedInitSurvivesFileHistoryTurnover(bool $createFirst): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use ($createFirst): void {
            $relay = $this->recoverUploadOwner();
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            [, $oldIndex] = $this->finishTrackedFile($client, $reader, $manager, $init, $agent, $owner, $serving);

            $this->network->within('a', fn () => $this->publishUploadPlacement(3, 'b', 3));
            $this->sendBrowserAction($client, $manager, $init, 'parked');
            $this->network->within('b', $relay->drain(...));
            self::assertSame(1, $relay->agentSignalHolds()->getWatermark());
            $this->network->within('a', fn () => $this->publishUploadPlacement(4, 'c', 4));
            $this->turnFileHistory($client, $reader, $manager, $agent, $owner, $serving);
            $this->network->within('b', function () use ($relay): void {
                $this->publishUploadPlacement(4, 'c', 4);
                $relay->drain();
            });
            $this->network->run();
            $signal = end($owner->signals);
            self::assertSame('parked', $signal->data->requestId);
            [$ready, $success, $create] = $this->runOwnerInit($agent, $signal);
            $index = $create->data->row[StateHilosUpload::tmpIndex];
            self::assertNotSame($oldIndex, $index);
            if ($createFirst) {
                $this->applyOwnerFacts($manager, $create);
                self::assertSame('', $this->readBrowser($client, $reader));
                $this->routeOwnerReply($serving, $ready);
            } else {
                $this->routeOwnerReply($serving, $ready);
                $this->applyOwnerFacts($manager, $create);
            }
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertStringNotContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            $this->routeOwnerReply($serving, $success);
            $this->network->within('a', $manager->drain(...));
            $wire .= $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_SUCCESS));
            self::assertLessThan(strpos($wire, '"requestId":"parked"'), strpos($wire, '"phase":"ready"'));
            self::assertStringNotContainsString('"sendUpToBytes"', $wire);
            self::assertSame(0, $this->source->inspect()['usedBytes']);
            $this->requestBrowserCredit($client, $manager);
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"sendUpToBytes":3'));
            self::assertSame(3, $this->source->inspect()['usedBytes']);
            self::assertStringNotContainsString('"phase":"ready"', $wire);
            $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, 'u');
            self::assertSame('u', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    public function testOwnerRefusalsLeaveRoomForTheNextFile(): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent): void {
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            for ($i = 0; $i < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; ++$i) {
                $init = new UploadInitActionDTO('former-target', 'old_' . $i, 'old.txt', 'text/plain', 3);
                $this->sendBrowserAction($client, $manager, $init, 'refused_' . $i);
                $refused = $this->ownerAction($agent, end($owner->signals)->data);
                $this->routeOwnerReply($serving, $refused[SignalConstants::ACTION_ERROR]);
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString(SignalConstants::ACTION_ERROR, $wire);
                self::assertStringContainsString('"requestId":"refused_' . $i . '"', $wire);
            }
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $this->sendBrowserAction($client, $manager, $init, 'next');
            [$ready, $success, $create] = $this->runOwnerInit($agent, end($owner->signals));
            $this->applyOwnerFacts($manager, $create);
            $this->routeOwnerReply($serving, $ready);
            $this->routeOwnerReply($serving, $success);
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertStringContainsString('"requestId":"next"', $wire);
        });
    }

    #[TestWith([false], 'ordinary reopening')]
    #[TestWith([true], 'replay after history turnover and a later genuine Init')]
    #[TestWith([false, true], 'the credit replica goes stale before its reserved boundary reaches the socket')]
    public function testReopeningUsesItsNewMembership(bool $churn, bool $stale = false): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use ($churn, $stale): void {
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            [$ready] = $this->finishTrackedFile($client, $reader, $manager, $init, $agent, $owner, $serving);
            if ($churn) {
                $this->turnFileHistory($client, $reader, $manager, $agent, $owner, $serving);
                $this->routeOwnerReply($serving, $ready);
                self::assertSame('', $this->readBrowser($client, $reader));
                $this->requestBrowserCredit($client, $manager);
                $this->routeOwnerReply($serving, $ready);
                self::assertSame('', $this->readBrowser($client, $reader), 'No new file was requested');
            }
            $this->sendBrowserAction($client, $manager, $init, 'reopen');
            $signal = end($owner->signals);
            self::assertSame('reopen', $signal->data->requestId);
            [$ready, $success, $create] = $this->runOwnerInit($agent, $signal);
            $this->routeOwnerReply($serving, $ready);
            self::assertSame('', $this->readBrowser($client, $reader), 'The new file still lacks an identifying Create');
            $this->applyOwnerFacts($manager, $create);
            $this->routeOwnerReply($serving, $success);
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertStringContainsString('"requestId":"reopen"', $wire);
            $this->requestBrowserCredit($client, $manager);
            if ($stale) {
                $this->network->within('a', function () use ($manager, $client, $reader): void {
                    $this->source->afterDispatch();
                    $rowId = StateHilosUpload::keyFor('browser', 'file');
                    self::assertSame(3, $this->source->inspect()['usedBytes']);
                    RtStaleness::mark(StateHilosUpload::RT_COLLECTION, [$rowId], 1.0);
                    try {
                        $manager->drain();
                        self::assertSame('', $this->readBrowser($client, $reader));
                    } finally {
                        new ReflectionMethod(DaemonManager::class, 'clearStaleness')->invoke($manager, StateHilosUpload::RT_COLLECTION, [$rowId]);
                    }
                });
            }
            $this->network->within('a', $manager->drain(...));
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
            self::assertSame(3, $this->source->inspect()['usedBytes']);
            $index = $create->data->row[StateHilosUpload::tmpIndex];
            $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, 'u');
            self::assertSame('u', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    #[TestWith([false, false], 'X was removed before its genuine success')]
    #[TestWith([true, false], 'X opened after Y ended')]
    #[TestWith([false, true], 'a cut containing X arrives after Y ended and X was removed')]
    #[TestWith([true, false, 'success-first'], 'success and demand precede confirmation of the competing end')]
    #[TestWith([false, false, 'expired'], 'the read expires before reaching the uploads worker')]
    #[TestWith([false, false, 'limit'], 'an ambiguous success still occupies its bounded request slot')]
    #[TestWith([false, false, 'before-snapshot'], 'absence reaches the socket without any replica repair')]
    #[TestWith([false, false, 'cancel'], 'the owner confirms cancellation of the already absent file')]
    #[TestWith([true, false, 'cancel-refused'], 'a refused Cancel preserves the outstanding read of a live file')]
    #[TestWith([true, false, 'cancel-y'], 'the browser cancels visible Y before parked X actually opens')]
    #[TestWith([true, false, 'other-owner'], 'an empty Cancel on C precedes the genuine Init reply from B')]
    #[TestWith([true, false, 'refusal-first'], 'second Init refused before the Cancel acknowledgment')]
    #[TestWith([true, false, 'cancel-first'], 'Cancel acknowledged before the second Init refusal')]
    #[TestWith([false, false, 'two-cancels'], 'the first of two cancellations succeeds before the second is refused')]
    #[TestWith([false, false, 'early-cancel'], 'Cancel is sent before Init succeeds and confirmed while the check is outstanding')]
    #[TestWith([false, false, 'cancel-moved'], 'the new owner confirms Cancel after the genuine Init reply')]
    #[TestWith([false, false, 'move-absent'], 'the placement changes between the negative verdict and its socket write')]
    #[TestWith([true, false, 'move'], 'the placement leaves and returns before the READY write')]
    #[TestWith([false, false, 'replace'], 'a newer opening has taken the socket before the absence arrives')]
    #[TestWith([true, false, 'close'], 'the socket closes before the worker answers')]
    #[TestWith([true, false, 'session'], 'the exact session ends before the worker answers')]
    public function testTheSocketWaitsForItsOwnersCheckAfterTwoOpenings(bool $late, bool $oldCut, ?string $change = null): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use ($late, $oldCut, $change): void {
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $masterB = $this->mountCheckMaster();
            $channel = $this->network->within('b', function () {
                $server = $this->network->server('b');
                $server->setRtSyncStreamWake(static function (): void {});
                return $server->uploadSessionToNode('a')->rtSyncStream();
            });
            $firstOwner = $this->uploadAgent();
            $firstSignals = [];
            $openX = function () use ($firstOwner, $manager, &$firstSignals): string {
                $action = end($this->sink->signals)->data;
                self::assertSame('first', $action->requestId);
                $firstSignals = $signals = $this->ownerAction($firstOwner, $action, 'b', $manager->createSignalRouter());
                return $this->network->within('b', function () use ($signals): string {
                    foreach ([HilosSignalConstants::HILOS_UPLOAD_STATE, SignalConstants::ACTION_SUCCESS] as $name) {
                        self::assertTrue($this->network->server('b')->sendSignalToClientNode('a', 'browser', $signals[$name]));
                    }
                    return Hilos::$rt->hilosUploads->find('browser', 'file')->tmpIndex;
                });
            };
            $cut = fn () => $this->network->within('b', static fn () =>
                $channel->sendSnapshot(StateHilosUpload::RT_COLLECTION, RtSnapshotScope::whole(), 'b'));
            $this->pipe->hold('b');
            if ($late) {
                $this->pipe->hold('a');
            }
            $this->sendBrowserAction($client, $manager, $init, 'first');
            if ($late) {
                self::assertSame([], $this->sink->signals);
            } else {
                $index = $openX();
                if ($oldCut) {
                    $cut();
                }
                $this->network->within('b', static function () use ($firstOwner): void {
                    $firstOwner->onStop();
                    self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, self::takeOwnerSignals());
                    self::assertNull(Hilos::$rt->hilosUploads->find('browser', 'file'));
                });
            }
            $this->network->run();
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $this->network->within('b', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $this->sendBrowserAction($client, $manager, $init, 'second');
            [$ready, $success, $create] = $this->runOwnerInit($agent, end($owner->signals));
            $this->routeOwnerReply($serving, $ready);
            $this->routeOwnerReply($serving, $success);
            $this->applyOwnerFacts($manager, $create);
            self::assertStringContainsString('"requestId":"second"', $this->readBrowser($client, $reader));
            $cancel = new UploadCancelActionDTO('file');
            $endY = function () use ($agent, $cancel, $manager, $serving, $client, $reader, $owner, $change): void {
                if ($change === 'cancel-y') {
                    $this->sendBrowserAction($client, $manager, $cancel, 'end-y');
                    $end = $this->ownerAction($agent, end($owner->signals)->data);
                } else {
                    $end = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
                }
                $this->applyOwnerFacts($manager, $end[SignalConstants::RT_SYNC_DELETED]);
                $this->routeOwnerReply($serving, $end[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                $this->network->within('a', $manager->drain(...));
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
                if ($change === 'cancel-y') {
                    $this->routeOwnerReply($serving, $end[SignalConstants::ACTION_SUCCESS]);
                    self::assertStringContainsString('"requestId":"end-y"', $this->readBrowser($client, $reader));
                }
            };
            if (!in_array($change, ['success-first', 'cancel-moved'], true)) {
                $endY();
            }
            if ($change === 'other-owner') {
                $this->sendBrowserAction($client, $manager, $cancel, 'empty');
                $out = $this->ownerAction($agent, end($owner->signals)->data);
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $out);
                $this->routeOwnerReply($serving, $out[SignalConstants::ACTION_SUCCESS]);
                self::assertStringContainsString('"requestId":"empty"', $this->readBrowser($client, $reader));
            }

            $this->network->within('a', fn () => $this->publishUploadPlacement(3, 'b', 3));
            $this->startCheckWorker('b', $masterB, 3);
            if ($late) {
                $this->pipe->release('a');
                $this->network->run();
                $index = $openX();
            }
            if ($change === 'early-cancel') {
                $this->sendBrowserAction($client, $manager, $cancel, 'drop');
                $earlyCancel = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
            }
            // Let the owner's already issued result through while a new A-to-B check cannot reach it.
            $this->pipe->hold('a');
            $this->pipe->release('b');
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $early = $this->readBrowser($client, $reader);
            $row = $this->network->within('a', static fn () => Hilos::$rt->hilosUploads->find('browser', 'file'));
            self::assertSame(in_array($change, ['success-first', 'cancel-moved'], true), $row !== null);
            $this->requestBrowserCredit($client, $manager);
            $this->requestBrowserCredit($client, $manager);
            if ($change === 'cancel-moved') {
                self::assertStringContainsString('"requestId":"first"', $early);
                $this->network->within('a', fn () => $this->publishUploadPlacement(4, 'c', 4));
                $this->startCheckWorker('c', $serving, 4);
                $this->network->within('c', static fn () => Hilos::$cluster->registerAgentSignalSink($serving));
                $endY();
                $this->network->within('a', $manager->drain(...));
                $this->network->run();
                $answer = $this->readWorkerCheck('c', $serving, $agent, $owner, requestId: 'first');
                $this->sendBrowserAction($client, $manager, $cancel, 'drop');
                $out = $this->ownerAction($agent, end($owner->signals)->data);
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $out);
                $this->routeOwnerReply($serving, $out[SignalConstants::ACTION_SUCCESS]);
                self::assertStringContainsString('"requestId":"drop"', $this->readBrowser($client, $reader));
                $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION);
                self::assertSame('', $this->readBrowser($client, $reader), 'Cancel freed the Init slot before the read returned');
                $this->deliverWorkerAnswer('c', $serving, $answer);
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                self::assertSame('', $this->readBrowser($client, $reader));
                return;
            }
            if ($change === 'success-first') {
                $this->pipe->release('a');
                $this->network->run();
                self::assertSame('first', end($this->sink->signals)->data->requestId, 'No owner check before the competing end');
                $this->pipe->hold('a');
                $endY();
            }
            if (!$oldCut && $change !== 'before-snapshot') {
                $cut();
            }
            $this->network->within('b', static function () use ($channel): void {
                while ($channel->pump(new RtWorkBudget())) {
                }
            });
            $this->network->within('b', $masterB->drain(...));
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $afterCut = $this->readBrowser($client, $reader);
            $replica = $this->network->within('a', static fn () => Hilos::$rt->hilosUploads->find('browser', 'file')?->tmpIndex);
            self::assertSame($oldCut || $late ? $index : null, $replica);

            if ($change === 'expired') {
                $this->receiverClockOffsetMs = PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
            }
            if ($change === 'limit') {
                $limit = UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION;
                $this->sendWaitingInits($client, $manager, $limit);
                $overflow = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"waiting_' . $limit . '"', $overflow);
                self::assertSame(1, substr_count($overflow, SignalConstants::ACTION_ERROR));
            }
            $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
            $this->pipe->release('a');
            $this->network->run();
            if ($change === 'expired') {
                $this->network->within('b', $masterB->drain(...));
                self::assertSame([], $masterB->workers->worker->messages());
                $this->network->within('a', $manager->drain(...));
                self::assertSame('', $this->readBrowser($client, $reader));
                self::assertSame(1, $this->source->inspect()['waitingUploads']);
                self::assertSame(0, $this->source->inspect()['usedBytes']);
                return;
            }
            $answer = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink);
            if ($change === 'refusal-first' || $change === 'cancel-first') {
                $this->sendBrowserAction($client, $manager, $init, 'repeat');
                $repeat = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                $this->sendBrowserAction($client, $manager, $cancel, 'drop');
                $drop = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                $error = $repeat[SignalConstants::ACTION_ERROR];
                $ack = $drop[SignalConstants::ACTION_SUCCESS];
                foreach ($change === 'refusal-first' ? [$error, $ack] : [$ack, $error] as $signal) {
                    $this->sendReplyFromB($signal);
                }
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"repeat"', $wire);
                self::assertStringContainsString('"requestId":"drop"', $wire);
                $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION);
                self::assertSame('', $this->readBrowser($client, $reader), 'All original slots have been released');
                $this->deliverWorkerAnswer('b', $masterB, $answer);
                $this->sendReplyFromB($ack);
                $this->network->within('a', $manager->drain(...));
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"drop"', $wire);
                self::assertStringNotContainsString('"phase":', $wire);
                self::assertStringNotContainsString('"sendUpToBytes"', $wire);
                return;
            }
            if ($change === 'close') {
                $this->network->within('a', static function () use ($client): void {
                    $client->notifyClose = true;
                    $client->close();
                });
            } elseif ($change === 'session') {
                $this->endUploadSession();
                $this->network->link('a', 'b');
                $this->network->run();
            } elseif (in_array($change, ['cancel', 'early-cancel', 'two-cancels'], true)) {
                if ($change !== 'early-cancel') {
                    $this->sendBrowserAction($client, $manager, $cancel, 'drop');
                }
                $out = $earlyCancel ?? $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $out);
                if ($change === 'two-cancels') {
                    $this->sendBrowserAction($client, $manager, $cancel, 'second-drop');
                    $second = end($this->sink->signals)->data;
                }
                $this->network->within('b', fn () =>
                    $this->network->server('b')->sendSignalToClientNode('a', 'browser', $out[SignalConstants::ACTION_SUCCESS]));
                $this->network->run();
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"drop"', $wire);
                self::assertSame(1, substr_count($wire, SignalConstants::ACTION_SUCCESS));
                if ($change === 'early-cancel' || $change === 'two-cancels') {
                    $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION);
                    self::assertSame('', $this->readBrowser($client, $reader), 'Confirmed Cancel released its exact Init slot');
                }
            }
            if ($change === 'cancel-refused' || $change === 'two-cancels') {
                if ($change === 'cancel-refused') {
                    $this->sendBrowserAction($client, $manager, $cancel, 'drop');
                }
                $action = $second ?? end($this->sink->signals)->data;
                $this->network->within('b', function () use ($firstOwner, $action): void {
                    new ActionReply($firstOwner)->sendFail($action->acceptKey, $action->action, $action->requestId, 'File is in use');
                    $this->network->server('b')->sendSignalToClientNode('a', 'browser', Hilos::$sr->getNextQueuedSignal());
                });
                $this->network->run();
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"' . $action->requestId . '"', $wire);
                self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
                if ($change === 'two-cancels') {
                    $this->network->within('b', fn () =>
                        $this->network->server('b')->sendSignalToClientNode('a', 'browser', $out[SignalConstants::ACTION_SUCCESS]));
                    $this->network->run();
                    $repeat = $this->readBrowser($client, $reader);
                    self::assertStringContainsString('"requestId":"drop"', $repeat);
                    self::assertSame(1, substr_count($repeat, SignalConstants::ACTION_SUCCESS));
                    self::assertStringNotContainsString('"phase":', $repeat);
                    self::assertStringNotContainsString('"sendUpToBytes"', $repeat);
                }
            } elseif ($change === 'replace') {
                $this->sendBrowserAction($client, $manager, $init, 'third');
                $out = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                $this->applyFactsFrom('b', $manager, $out[SignalConstants::RT_SYNC_CREATED]);
                $this->network->within('b', function () use ($out): void {
                    foreach ([HilosSignalConstants::HILOS_UPLOAD_STATE, SignalConstants::ACTION_SUCCESS] as $name) {
                        $this->network->server('b')->sendSignalToClientNode('a', 'browser', $out[$name]);
                    }
                });
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                self::assertStringContainsString('"requestId":"third"', $this->readBrowser($client, $reader));
            }
            $this->deliverWorkerAnswer('b', $masterB, $answer);
            if ($change === 'close') {
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
                self::assertSame(0, $this->source->inspect()['usedBytes']);
                return;
            }
            $this->network->run();
            if ($change === 'move' || $change === 'move-absent') {
                $this->network->within('a', function () use ($change): void {
                    $this->source->afterDispatch();
                    $this->publishUploadPlacement(4, 'c', 4);
                    $this->publishUploadPlacement(5, 'b', $change === 'move-absent' ? 5 : 3);
                });
            }
            if ($change === 'move-absent') {
                $this->startCheckWorker('b', $masterB, 5);
                $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
                $this->network->within('a', $manager->drain(...));
                self::assertSame('', $this->readBrowser($client, $reader), 'The former owner cannot finish this wait');
                $this->network->run();
                $fresh = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, offset: 1);
                $this->deliverWorkerAnswer('b', $masterB, $fresh);
                $this->network->run();
            }
            $this->network->within('a', $manager->drain(...));
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $final = $this->readBrowser($client, $reader);
            $this->deliverWorkerAnswer('b', $masterB, [$answer[0]]);
            $this->network->within('b', fn () =>
                $this->network->server('b')->sendSignalToClientNode('a', 'browser', $firstSignals[SignalConstants::ACTION_SUCCESS]));
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            self::assertSame('', $this->readBrowser($client, $reader), 'A repeated read or action result must not reopen the file');
            $all = $early . $afterCut . $final;
            $accepted = $late && in_array($change, [null, 'success-first', 'cancel-refused', 'cancel-y', 'other-owner'], true);
            self::assertSame([
                'first reply before the cut' => true, 'early successes' => 1,
                'READY before proof' => 0, 'credits before proof' => 0,
                'total successes' => 1, 'total READY' => $accepted ? 1 : 0,
                'first credit through byte three' => $accepted ? 1 : 0,
                'failed' => !$late && in_array($change, [null, 'limit', 'before-snapshot', 'move-absent'], true) ? 1 : 0,
            ], [
                'first reply before the cut' => str_contains($early, '"requestId":"first"'),
                'early successes' => substr_count($early, SignalConstants::ACTION_SUCCESS),
                'READY before proof' => substr_count($early . $afterCut, '"phase":"ready"'),
                'credits before proof' => substr_count($early . $afterCut, '"sendUpToBytes"'),
                'total successes' => substr_count($all, SignalConstants::ACTION_SUCCESS),
                'total READY' => substr_count($all, '"phase":"ready"'),
                'first credit through byte three' => substr_count($all, '"sendUpToBytes":3'),
                'failed' => substr_count($all, '"phase":"failed"'),
            ]);
            if ($change === 'cancel' || $change === 'replace' || (!$late && $change === null)) {
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
            }
            if ($accepted) {
                $this->writeOwnerPortion($client, $manager, $masterB, $this->receiver, $this->sink, $firstOwner, 'x', 'b');
                self::assertSame('x', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
            }
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    #[TestWith([false], 'the absent answer precedes the live answer')]
    #[TestWith([true], 'Cancel confirms only the opening declared when it was sent')]
    #[TestWith([false, true], 'an empty Cancel after both requests cannot claim either opening')]
    #[TestWith([false, false, true], 'the owner deletes X2 while the socket still sees X1')]
    #[TestWith([false, true, true, 'both-absent'], 'two exact absences with the old receiving replica')]
    #[TestWith([false, true, true, 'replace'], 'a new file is installed before the common absence write')]
    #[TestWith([false, false, false, 'before'], 'positive read held for capacity when Cancel succeeds')]
    #[TestWith([false, false, false, 'after'], 'the old positive read arrives after Cancel')]
    #[TestWith([false, false, false, 'queued'], 'Cancel arrives before admission of the checked READY')]
    #[TestWith([false, false, false, 'installed'], 'Cancel arrives after the checked READY and before the first credit')]
    #[TestWith([false, true, true, 'reread'], 'a new placement must read both original absences')]
    #[TestWith([false, true, true, 'reread-empty'], 'a new placement must read both original absences with an empty replica')]
    public function testTheSocketKeepsTheLiveOpeningAfterAnotherOwnerCheckFindsNoFile(
        bool $confirmCancel, bool $ambiguous = false, bool $oldRow = false, ?string $order = null,
    ): void {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent) use (
            $confirmCancel, $ambiguous, $oldRow, $order,
        ): void {
            $masterB = $this->mountCheckMaster();
            $firstOwner = $this->uploadAgent();
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $this->sendBrowserAction($client, $manager, $init, 'x1');
            $old = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
            $this->network->within('b', static function () use ($firstOwner): void {
                $firstOwner->onStop();
                self::takeOwnerSignals();
                self::assertNull(Hilos::$rt->hilosUploads->find('browser', 'file'));
            });
            $cancel = new UploadCancelActionDTO('file');
            if ($confirmCancel) {
                $this->sendBrowserAction($client, $manager, $cancel, 'cancel-x1');
                $reply = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
            }
            $this->pipe->hold('a');
            $this->sendBrowserAction($client, $manager, $init, 'x2');
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $lateCancel = in_array($order, ['queued', 'installed'], true);
            if ($lateCancel) {
                $this->sendBrowserAction($client, $manager, $cancel, 'empty');
                $empty = $this->ownerAction($agent, end($owner->signals)->data);
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $empty);
            }
            $this->sendBrowserAction($client, $manager, $init, 'y');
            [$ready, $success, $create] = $this->runOwnerInit($agent, end($owner->signals));
            $this->routeOwnerReply($serving, $ready);
            $this->routeOwnerReply($serving, $success);
            $this->applyOwnerFacts($manager, $create);
            self::assertStringContainsString('"requestId":"y"', $this->readBrowser($client, $reader));
            $end = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'end-y'));
            $this->applyOwnerFacts($manager, $end[SignalConstants::RT_SYNC_DELETED]);
            $this->routeOwnerReply($serving, $end[HilosSignalConstants::HILOS_UPLOAD_STATE]);
            $this->network->within('a', $manager->drain(...));
            self::assertStringContainsString('"phase":null', $this->readBrowser($client, $reader));

            $this->network->within('a', fn () => $this->publishUploadPlacement(3, 'b', 3));
            $this->startCheckWorker('b', $masterB, 3);
            $this->pipe->release('a');
            $this->network->run();
            $next = end($this->sink->signals)->data;
            self::assertSame('x2', $next->requestId);
            $live = $this->ownerAction($firstOwner, $next, 'b', $manager->createSignalRouter());
            $index = $this->network->within('b', static fn () => Hilos::$rt->hilosUploads->find('browser', 'file')->tmpIndex);
            self::assertNotSame($old[SignalConstants::ACTION_SUCCESS]->meta[UploadInitReplyDTO::uploadTmpIndex], $index);
            $this->network->within('b', function () use ($masterB, $old, $live): void {
                Hilos::$cluster->registerAgentSignalSink($masterB);
                foreach ([$old, $live] as $signals) {
                    foreach ([HilosSignalConstants::HILOS_UPLOAD_STATE, SignalConstants::ACTION_SUCCESS] as $name) {
                        self::assertTrue($this->network->server('b')->sendSignalToClientNode('a', 'browser', $signals[$name]));
                    }
                }
            });
            $this->network->run();
            if ($order === 'before' || $order === 'after') {
                $this->network->within('a', function () use ($client, $manager): void {
                    for ($i = 0; $i < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; ++$i) {
                        $client->acceptJson(json_encode(['type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST,
                            'clientUploadId' => 'busy_' . $i, 'bytes' => 3], JSON_THROW_ON_ERROR));
                        $manager->drain();
                    }
                });
            }
            $this->requestBrowserCredit($client, $manager);
            $before = $this->readBrowser($client, $reader);
            self::assertStringContainsString('"requestId":"x1"', $before);
            self::assertStringContainsString('"requestId":"x2"', $before);
            self::assertSame(2, substr_count($before, SignalConstants::ACTION_SUCCESS));
            self::assertStringNotContainsString('"phase":', $before);
            self::assertStringNotContainsString('"sendUpToBytes"', $before);
            self::assertNull($this->network->within('a', static fn () => Hilos::$rt->hilosUploads->find('browser', 'file')));
            $absent = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, requestId: 'x1');
            if ($lateCancel) {
                $positive = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, requestId: 'x2');
                $this->deliverWorkerAnswer('b', $masterB, $positive);
                $this->network->run();
                $this->network->within('a', $this->source->afterDispatch(...));
                $held = null;
                if ($order === 'installed') {
                    $this->network->within('a', $manager->drain(...));
                } else {
                    $held = $this->network->within('a', static fn () => Hilos::$sr->getNextQueuedSignal());
                    self::assertSame(UploadPhase::READY->value, $held->data->data->phase);
                }
                $wire = $this->readBrowser($client, $reader);
                self::assertSame($order === 'installed' ? 1 : 0, substr_count($wire, '"phase":"ready"'));
                $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
                $this->routeOwnerReply($serving, $empty[SignalConstants::ACTION_SUCCESS]);
                $this->applyFactsFrom('b', $manager, $live[SignalConstants::RT_SYNC_CREATED]);
                $this->requestBrowserCredit($client, $manager);
                $wait = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"empty"', $wait);
                self::assertStringNotContainsString('"phase":', $wait);
                self::assertStringNotContainsString('"sendUpToBytes"', $wait);
                $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
                $fresh = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, offset: 1, requestId: 'x2');
                self::assertNotSame($positive[0]->signal->data->data->attemptId, $fresh[0]->signal->data->data->attemptId);
                $this->deliverWorkerAnswer('b', $masterB, $fresh);
                $this->network->run();
                $this->network->within('a', function () use ($held, $manager): void {
                    $this->source->afterDispatch();
                    if ($held !== null) {
                        Hilos::$sr->queueSignalEnvelope($held);
                    }
                    $manager->drain();
                });
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                $wire .= $this->readBrowser($client, $reader);
                self::assertSame(1, substr_count($wire, '"phase":"ready"'));
                self::assertSame(1, substr_count($wire, '"sendUpToBytes":3'));
                self::assertStringNotContainsString(SignalConstants::ACTION_SUCCESS, $wire);
                $this->writeOwnerPortion($client, $manager, $masterB, $this->receiver, $this->sink, $firstOwner, 'x', 'b');
                self::assertSame('x', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
                return;
            }
            if ($order === 'before' || $order === 'after') {
                $positive = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, requestId: 'x2');
                if ($order === 'before') {
                    $this->deliverWorkerAnswer('b', $masterB, $positive);
                    $this->network->run();
                    $this->network->within('a', $manager->drain(...));
                }
                $this->sendBrowserAction($client, $manager, $cancel, 'drop');
                $drop = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
                $this->sendReplyFromB($drop[SignalConstants::ACTION_SUCCESS]);
                if ($order === 'after') {
                    $this->deliverWorkerAnswer('b', $masterB, $positive);
                    $this->network->run();
                }
                $this->network->within('a', function () use ($manager): void {
                    $this->source->cancel('browser', 'busy_0');
                    $manager->drain();
                });
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"drop"', $wire);
                self::assertStringNotContainsString('"phase":', $wire);
                self::assertStringNotContainsString('"sendUpToBytes"', $wire);
                $this->deliverWorkerAnswer('b', $masterB, [$positive[0]]);
                $this->network->run();
                $fresh = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, offset: 1, requestId: 'x2');
                $this->deliverWorkerAnswer('b', $masterB, $fresh);
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - 1);
                self::assertSame('', $this->readBrowser($client, $reader));
                $this->sendBrowserAction($client, $manager, $init, 'full');
                self::assertStringContainsString(SignalConstants::ACTION_ERROR, $this->readBrowser($client, $reader));
                return;
            }
            if ($oldRow) {
                $this->applyFactsFrom('b', $manager, $old[SignalConstants::RT_SYNC_CREATED]);
                $this->sendBrowserAction($client, $manager, $cancel, 'drop-x2');
                $drop = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                $delete = $drop[SignalConstants::RT_SYNC_DELETED];
                self::assertSame('browser', $delete->data->origin);
                self::assertSame('drop-x2', $delete->data->originRequestId);
                self::assertSame($index, $delete->data->row[StateHilosUpload::tmpIndex]);
                if ($order === null) {
                    $this->applyFactsFrom('b', $manager, $live[SignalConstants::RT_SYNC_CREATED], $delete);
                }
                $this->network->within('b', function () use ($drop): void {
                    foreach ([HilosSignalConstants::HILOS_UPLOAD_STATE, SignalConstants::ACTION_SUCCESS] as $name) {
                        $this->network->server('b')->sendSignalToClientNode('a', 'browser', $drop[$name]);
                    }
                });
                $this->network->run();
                self::assertStringContainsString('"requestId":"drop-x2"', $this->readBrowser($client, $reader));
                $answer = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, requestId: 'x2');
                if ($order !== null) {
                    $this->deliverWorkerAnswer('b', $masterB, $absent);
                    $this->network->run();
                    $this->network->within('a', $manager->drain(...));
                    $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - 1);
                    self::assertSame('', $this->readBrowser($client, $reader), 'The first absence only released its own slot');
                    $this->deliverWorkerAnswer('b', $masterB, $answer);
                    $this->network->run();
                    $this->network->within('a', $this->source->afterDispatch(...));
                    if ($order === 'reread' || $order === 'reread-empty') {
                        $this->network->within('a', function () use ($manager): void {
                            $this->publishUploadPlacement(4, 'c', 4);
                            $this->publishUploadPlacement(5, 'b', 5);
                            $manager->drain();
                        });
                        $this->startCheckWorker('b', $masterB, 5);
                        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
                        if ($order === 'reread-empty') {
                            $this->applyFactsFrom('b', $manager, $delete);
                        }
                        $this->network->run();
                        self::assertSame('', $this->readBrowser($client, $reader));
                        foreach (['x2', 'x1'] as $requestId) {
                            $fresh = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, offset: 1, requestId: $requestId);
                            $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($masterB));
                            $this->deliverWorkerAnswer('b', $masterB, $fresh);
                            $this->network->run();
                            $this->network->within('a', $manager->drain(...));
                            if ($requestId === 'x2') {
                                self::assertSame('', $this->readBrowser($client, $reader), 'The former X1 read expired');
                                $this->network->run();
                            }
                        }
                    }
                    if ($order === 'replace') {
                        $failed = $this->network->within('a', static fn () => Hilos::$sr->getNextQueuedSignal());
                        self::assertSame(UploadPhase::FAILED->value, $failed->data->data->phase);
                        $new = $this->ownerAction($firstOwner, new WebSocketActionSignalDTO('browser', $init->getAction(),
                            $init->toArray(), 'replacement'), 'b', $manager->createSignalRouter());
                        $this->applyFactsFrom('b', $manager, $delete, $new[SignalConstants::RT_SYNC_CREATED]);
                        $this->network->within('a', static function () use ($manager, $failed, $new): void {
                            self::assertSame($new[SignalConstants::ACTION_SUCCESS]->meta[UploadInitReplyDTO::uploadTmpIndex],
                                Hilos::$rt->hilosUploads->find('browser', 'file')?->tmpIndex);
                            Hilos::$sr->queueSignalEnvelope($failed);
                            $manager->drain();
                        });
                        self::assertSame('', $this->readBrowser($client, $reader));
                        return;
                    }
                    $this->network->within('a', $manager->drain(...));
                    $wire = $this->readBrowser($client, $reader);
                    self::assertSame(1, substr_count($wire, '"phase":"failed"'));
                    self::assertStringNotContainsString('"sendUpToBytes"', $wire);
                    self::assertSame(0, $this->source->inspect()['waitingUploads']);
                    $this->sendBrowserAction($client, $manager, $init, 'last');
                    self::assertSame('', $this->readBrowser($client, $reader));
                    return;
                }
                $this->deliverWorkerAnswer('b', $masterB, $answer);
                $this->network->run();
                $this->network->within('a', $manager->drain(...));
                self::assertSame('', $this->readBrowser($client, $reader), 'Only X1 still awaits its own answer');
                $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - 1);
                self::assertSame('', $this->readBrowser($client, $reader));
                $this->sendBrowserAction($client, $manager, new UploadInitActionDTO('unit', 'last', 'q.txt', 'text/plain', 3), 'full');
                self::assertStringContainsString(SignalConstants::ACTION_ERROR, $this->readBrowser($client, $reader), 'X1 still owns its slot');
                return;
            }
            if ($ambiguous) {
                $this->network->within('b', static function () use ($firstOwner): void {
                    $firstOwner->onStop();
                    self::takeOwnerSignals();
                    self::assertNull(Hilos::$rt->hilosUploads->find('browser', 'file'));
                });
                $this->sendBrowserAction($client, $manager, $cancel, 'empty');
                $empty = $this->ownerAction($firstOwner, end($this->sink->signals)->data, 'b', $manager->createSignalRouter());
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $empty);
                $this->network->within('b', fn () =>
                    $this->network->server('b')->sendSignalToClientNode('a', 'browser', $empty[SignalConstants::ACTION_SUCCESS]));
                $this->network->run();
                self::assertStringContainsString('"requestId":"empty"', $this->readBrowser($client, $reader));
                self::assertNull($this->source->getUploadInput('browser')->cancelRequest('empty'),
                    'Both genuine Init successes were already known when this Cancel ended');
                $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - 1);
                $wire = $this->readBrowser($client, $reader);
                self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR), 'The empty Cancel left both Init slots occupied');
                self::assertStringContainsString('"requestId":"waiting_' . (UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - 1) . '"', $wire);
            }
            $secondAnswer = $this->readWorkerCheck('b', $masterB, $firstOwner, $this->sink, requestId: 'x2');
            self::assertSame(1, $this->source->inspect()['waitingUploads']);
            self::assertSame(0, $this->source->inspect()['usedBytes']);
            if ($confirmCancel) {
                $this->network->within('b', fn () =>
                    $this->network->server('b')->sendSignalToClientNode('a', 'browser', $reply[SignalConstants::ACTION_SUCCESS]));
                $this->network->run();
                self::assertStringContainsString('"requestId":"cancel-x1"', $this->readBrowser($client, $reader));
                $this->sendWaitingInits($client, $manager, UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - 1);
                self::assertSame('', $this->readBrowser($client, $reader), 'Only X2 still occupies its Init slot');
                $last = new UploadInitActionDTO('unit', 'last', 'q.txt', 'text/plain', 3);
                $this->sendBrowserAction($client, $manager, $last, 'full');
                self::assertStringContainsString(SignalConstants::ACTION_ERROR, $this->readBrowser($client, $reader));
            }
            $this->deliverWorkerAnswer('b', $masterB, $absent);
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            self::assertSame('', $this->readBrowser($client, $reader), 'An absent file cannot take the live file’s socket');
            $this->deliverWorkerAnswer('b', $masterB, $secondAnswer);
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            if ($ambiguous) {
                self::assertSame(1, substr_count($wire, '"phase":"failed"'));
                self::assertStringNotContainsString('"sendUpToBytes"', $wire);
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
                return;
            }
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertStringNotContainsString('"sendUpToBytes"', $wire);
            $this->applyFactsFrom('b', $manager, $live[SignalConstants::RT_SYNC_CREATED]);
            $wire .= $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"ready"'));
            self::assertSame(1, substr_count($wire, '"sendUpToBytes"'));
            self::assertStringContainsString('"sendUpToBytes":3', $wire);
            self::assertSame(3, $this->source->inspect()['usedBytes'], 'The first grant covers all three bytes from offset zero');
            self::assertStringNotContainsString('"phase":"failed"', $wire);
            self::assertStringNotContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            $this->writeOwnerPortion($client, $manager, $masterB, $this->receiver, $this->sink, $firstOwner, 'x', 'b');
            self::assertSame('x', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
            if ($confirmCancel) {
                $this->sendBrowserAction($client, $manager, $last, 'last');
                self::assertSame('last', end($this->sink->signals)->data->requestId);
                self::assertSame('', $this->readBrowser($client, $reader));
            }
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    /** Deliver an addressed outcome from the active worker's node. */
    private function sendReplyFromB(SignalDTO $signal): void
    {
        $this->network->within('b', fn () => $this->network->server('b')->sendSignalToClientNode('a', 'browser', $signal));
        $this->network->run();
    }

    /** Mount the uploads worker and its peer return path on B. */
    private function mountCheckMaster(): UploadMemoryActivationManager
    {
        $masterB = $this->network->within('b', function (): UploadMemoryActivationManager {
            new UploadsFeature()->mount(Hilos::$rt);
            Hilos::$rt->mountFeatureCollection('connections', RosterStates::init());
            Hilos::$rt->bindStateCollectionNames();
            $this->installUploadPlacement('b');
            $this->publishUploadPlacement(1, 'b', 1);
            $this->receiver->setTestLimit(3);
            $master = new UploadMemoryActivationManager();
            new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($master, $this->receiver);
            return $master;
        });
        $this->network->registerMaster('b', $masterB);
        return $masterB;
    }

    /** Establish the worker's own confirmation as well as the leader's view. */
    private function startCheckWorker(string $node, UploadMemoryActivationManager $manager, int $sequence): void
    {
        $this->network->within($node, function () use ($node, $manager, $sequence): void {
            $agent = HilosAgentType::HILOS_UPLOADS;
            $mesh = $this->installUploadPlacement($node);
            $placement = Hilos::$cluster->placement();
            $order = new PlacementId('leader', 1, $sequence);
            $manager->workers->ensureAgentUp($agent, null);
            $manager->started();
            $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO($agent, null, $order));
            $placement->noteAgentStarted($agent, null, placementId: $order);
            $this->publishUploadPlacement($sequence, $node, $sequence);
            self::assertEquals($order, $placement->confirmedLocalWorkerOrder($agent));
        });
    }

    /**
     * Run the read from the assigned worker's IPC. Its two messages can reach the master on separate turns.
     * @return array{WorkerAgentMessageDTO, WorkerAgentSignalOutcomeDTO} Application answer and transport outcome
     */
    private function readWorkerCheck(
        string $node, UploadMemoryActivationManager $manager, UploadsAgent $agent, UploadPoolSignalSink $subsequent,
        int $offset = 0, ?string $requestId = null,
    ): array {
        return $this->network->within($node, static function () use ($manager, $agent, $subsequent, $offset, $requestId): array {
            $manager->drain();
            $messages = $manager->workers->worker->messages();
            self::assertNotEmpty($messages);
            $checks = array_slice(array_filter($messages, static fn ($frame): bool =>
                $frame->signal->signalName->getName() === HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK
                && ($requestId === null || $frame->signal->data->data->requestId === $requestId)), $offset);
            self::assertCount(1, $checks);
            $request = $checks[0]->signal;
            Hilos::$cluster->registerAgentSignalSink($subsequent);
            $masterRouter = Hilos::$sr;
            Hilos::$sr = $manager->createSignalRouter();
            try {
                $agent->onSignalAgent($request->data, SignalSource::DAEMON, $request->signalName->getName());
                $result = self::takeOwnerSignals()[HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK_RESULT];
                return [new WorkerAgentMessageDTO(HilosAgentType::HILOS_UPLOADS, $result, $result->localSend->sendId),
                    new WorkerAgentSignalOutcomeDTO($checks[0]->deliveryId, DeliveryOutcome::Done)];
            } finally {
                Hilos::$sr = $masterRouter;
            }
        });
    }

    /** @param list<WorkerAgentMessageDTO|WorkerAgentSignalOutcomeDTO> $answer Already issued worker messages */
    private function deliverWorkerAnswer(string $node, UploadMemoryActivationManager $manager, array $answer): void
    {
        $this->network->within($node, static function () use ($manager, $answer): void {
            foreach ($answer as $frame) {
                $manager->workers->worker->receive($frame);
            }
            $manager->drain();
        });
    }

    #[TestWith([false], 'the old owner confirms room')]
    #[TestWith([true], 'exact cancellation releases the saved Init result while all other slots are occupied')]
    #[TestWith([true, true], 'exact cancellation precedes the Init result while all other slots are occupied')]
    #[TestWith([true, true, true], 'both READY and the Init result arrive after the exact cancellation')]
    #[TestWith([true, false, false, 'new-session'], 'the new owner session releases a held genuine Init result')]
    #[TestWith([true, true, true, 'snapshot'], 'snapshot identifies the opening before Cancel and before READY')]
    #[TestWith([true, true, true, 'last-slot'], 'the sixteenth pre-credit slot follows its outstanding Cancel')]
    public function testTheSocketReleasesAHeldSuccess(
        bool $cancelFile, bool $beforeReply = false, bool $beforeReady = false, ?string $order = null,
    ): void {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner, $serving, $ledger, $agent, $returnPipe) use (
            $cancelFile, $beforeReply, $beforeReady, $order,
        ): void {
            $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'c', 2));
            $open = function (string $file) use ($client, $manager, $owner, $agent, $serving, $beforeReply, $beforeReady, $order): array {
                $this->sendBrowserAction($client, $manager, new UploadInitActionDTO('unit', $file, 'a.txt', 'text/plain', 3), $file);
                [$ready, $success, $create] = $this->runOwnerInit($agent, end($owner->signals));
                if ($file === 'file' && $order === 'snapshot') {
                    $this->sendOwnerSnapshot($serving, $manager);
                } else {
                    $this->applyOwnerFacts($manager, $create);
                }
                if (!$beforeReady || $file !== 'file') {
                    $this->routeOwnerReply($serving, $ready);
                }
                if (!$beforeReply || $file !== 'file') {
                    $this->routeOwnerReply($serving, $success);
                }
                return [$ready, $success];
            };
            $slots = UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION - ($order === 'last-slot' ? 1 : 0);
            for ($i = 0; $i < $slots; ++$i) {
                $open('held_' . $i);
                self::assertStringContainsString('"requestId":"held_' . $i . '"', $this->readBrowser($client, $reader));
            }
            $cancel = new UploadCancelActionDTO('held_0');
            $old = $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
            [$ready, $success] = $open('file');
            self::assertStringNotContainsString('"requestId":"file"', $this->readBrowser($client, $reader));
            if ($cancelFile) {
                $this->network->within('c', static function () use ($agent): void {
                    $agent->onStop();
                    self::takeOwnerSignals();
                    self::assertNull(Hilos::$rt->hilosUploads->find('browser', 'file'));
                });
                if ($order === 'new-session') {
                    $returnPipe->cut();
                    $this->network->run();
                    $this->network->outlast('c', 'a');
                    $this->network->outlast('a', 'c');
                    $this->network->link('c', 'a');
                    $this->network->run();
                }
                $this->sendBrowserAction($client, $manager, new UploadCancelActionDTO('file'), 'cancel-file');
                $end = $this->ownerAction($agent, end($owner->signals)->data);
                self::assertArrayNotHasKey(HilosSignalConstants::HILOS_UPLOAD_STATE, $end);
                if ($order === 'last-slot') {
                    $this->routeOwnerReply($serving, $ready);
                    $this->routeOwnerReply($serving, $success);
                    $wire = $this->readBrowser($client, $reader);
                    self::assertSame(1, substr_count($wire, '"phase":"ready"'));
                    self::assertSame(1, substr_count($wire, SignalConstants::ACTION_SUCCESS));
                    self::assertStringContainsString('"requestId":"file"', $wire);
                    $this->routeOwnerReply($serving, $end[SignalConstants::ACTION_SUCCESS]);
                    self::assertStringContainsString('"requestId":"cancel-file"', $this->readBrowser($client, $reader));
                    $open('independent');
                    self::assertStringContainsString('"requestId":"independent"', $this->readBrowser($client, $reader));
                    return;
                }
                $this->routeOwnerReply($serving, $end[SignalConstants::ACTION_SUCCESS]);
                if ($beforeReply) {
                    self::assertStringContainsString('"requestId":"cancel-file"', $this->readBrowser($client, $reader));
                    $this->requestBrowserCredit($client, $manager);
                    if ($beforeReady) {
                        $this->routeOwnerReply($serving, $ready);
                    }
                    $this->routeOwnerReply($serving, $success);
                }
                $this->network->within('a', $manager->drain(...));
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"file"', $wire);
                self::assertSame(!$beforeReply, str_contains($wire, '"requestId":"cancel-file"'));
                self::assertSame($beforeReply ? 1 : 2, substr_count($wire, SignalConstants::ACTION_SUCCESS));
                self::assertStringNotContainsString('"phase":"ready"', $wire);
                self::assertStringNotContainsString('"sendUpToBytes"', $wire);
                $this->routeOwnerReply($serving, $ready);
                $this->requestBrowserCredit($client, $manager);
                $this->routeOwnerReply($serving, $success);
                $this->network->within('a', $manager->drain(...));
                self::assertSame('', $this->readBrowser($client, $reader));
                self::assertSame(0, $this->source->inspect()['usedBytes']);
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
                return;
            }
            $this->routeOwnerReply($serving, $old[HilosSignalConstants::HILOS_UPLOAD_STATE]);
            $this->applyOwnerFacts($manager, $old[SignalConstants::RT_SYNC_DELETED]);
            $wire = $this->readBrowser($client, $reader);
            self::assertStringContainsString('"requestId":"file"', $wire);
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_SUCCESS));
            $this->requestBrowserCredit($client, $manager);
            $this->network->within('a', $manager->drain(...));
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
        }, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL]);
    }

    /**
     * @param Closure(DeliveryTestClient, PlainSocketTransport, UploadMemoryActivationManager, UploadPoolSignalSink,
     *     UploadMemoryActivationManager, UploadMemoryMaster, UploadsAgent, ScriptedPeerPipe): void $scenario Browser on A and the upload owner on C
     * @param string|list<string> $action Actions accepted by the browser fixture
     */
    private function withUploadSocket(Closure $scenario, string|array $action = HilosSignalConstants::HILOS_UPLOAD_INIT): void
    {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousFs = Hilos::$fs;
        $tmp = sys_get_temp_dir() . '/upload-owners-' . bin2hex(random_bytes(6));
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: $action);
        try {
            $app->setValue(null, UploadMemoryActivationApp::class);
            [$owner, $serving, $returnPipe, $ledger] = $this->addUploadOwner();
            $this->network->within('a', function (): void {
                $this->installUploadPlacement('a');
                $this->publishUploadPlacement(1, 'b', 1);
                new UploadsFeature()->mount(Hilos::$rt);
                Hilos::$rt->bindStateCollectionNames();
            });
            $this->source->setTestLimit(3);
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $this->network->registerMaster('a', $manager);
            $this->network->within('a', static function () use ($manager): void {
                Hilos::$cluster->registerRtSyncSink($manager);
                $manager->roster()->rtCopyConfirmation()->announce([StateHilosUpload::RT_COLLECTION], [], null);
                $manager->drain();
            });
            Hilos::$fs = $this->createStub(FsContext::class);
            Hilos::$fs->method('getTmp')->willReturn(new FsTmpDirectory($tmp, DirectoryScope::CLUSTER));
            $scenario($client, new PlainSocketTransport($sockets[1]), $manager, $owner, $serving, $ledger, $this->uploadAgent(), $returnPipe);
        } finally {
            RtTruthSourceRegistry::unregister(StateHilosUpload::RT_COLLECTION, HilosAgentType::HILOS_UPLOADS);
            ExecutionContext::clear();
            Hilos::$fs = $previousFs;
            $app->setValue(null, $previousApp);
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

    /** Cut at the owner and let the peer stream reader stage and publish the snapshot on the socket master. */
    private function sendOwnerSnapshot(UploadMemoryActivationManager $serving, UploadMemoryActivationManager $reader): void
    {
        $index = $this->network->within('c', function () use ($serving): string {
            $session = $this->network->server('c')->uploadSessionToNode('a');
            $session->rtSyncStream()->sendSnapshot(StateHilosUpload::RT_COLLECTION, RtSnapshotScope::whole(), 'c');
            $serving->drain();
            return Hilos::$rt->hilosUploads->find('browser', 'file')->tmpIndex;
        });
        $this->network->run();
        $this->network->within('a', static function () use ($reader, $index): void {
            $reader->drain();
            self::assertSame($index, Hilos::$rt->hilosUploads->find('browser', 'file')?->tmpIndex);
        });
        $this->network->run();
    }

    #[TestWith([false, false, false, true, true], 'early repeat is refused while the first file is receiving')]
    #[TestWith([true, false, false, true], 'one credit after both replacement facts')]
    #[TestWith([true, true, false, true], 'one credit across a separate deletion')]
    #[TestWith([true, true, true, true], 'terminal waits through the previous creation and deletion')]
    #[TestWith([false, false, true, false], 'return session changes before the first request')]
    #[TestWith([false, true, true, true], 'return session changes with one request waiting')]
    #[TestWith([true, false, false, true, true], 'a repeated init supersedes an unanswered opening')]
    public function testBrowserWaitsForItsOwnCommittedCreate(
        bool $reuse, bool $split, bool $terminal, bool $demand, bool $unanswered = false,
    ): void {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousFs = Hilos::$fs;
        $tmp = sys_get_temp_dir() . '/upload-declaration-' . bin2hex(random_bytes(6));
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: HilosSignalConstants::HILOS_UPLOAD_INIT);
        $reader = new PlainSocketTransport($sockets[1]);
        try {
            $app->setValue(null, UploadMemoryActivationApp::class);
            [$owner, $serving, $returnPipe, $ledger] = $this->addUploadOwner();
            $this->network->within('a', function (): void {
                $this->installUploadPlacement('a');
                $this->publishUploadPlacement(1, 'c', 1);
                new UploadsFeature()->mount(Hilos::$rt);
                Hilos::$rt->bindStateCollectionNames();
            });
            $this->source->setTestLimit(3);
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $this->network->registerMaster('a', $manager);
            $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($manager));
            Hilos::$fs = $this->createStub(FsContext::class);
            Hilos::$fs->method('getTmp')->willReturn(new FsTmpDirectory($tmp, DirectoryScope::CLUSTER));
            $agent = $this->uploadAgent();
            $init = new UploadInitActionDTO('unit', 'file', 'a.txt', 'text/plain', 3);
            $open = function (string $id) use ($client, $manager, $init, $agent, $owner): array {
                $this->sendBrowserAction($client, $manager, $init, $id);
                return $this->ownerAction($agent, end($owner->signals)->data);
            };
            $cancel = function () use ($agent): array {
                $cancel = new UploadCancelActionDTO('file');
                return $this->ownerAction($agent, new WebSocketActionSignalDTO('browser', $cancel->getAction(), $cancel->toArray(), 'cancel'));
            };
            $showOpening = function (array $signals, string $id) use ($client, $reader, $serving): void {
                $this->routeOwnerReply($serving, $signals[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                $this->routeOwnerReply($serving, $signals[SignalConstants::ACTION_SUCCESS]);
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"phase":"ready"', $wire);
                self::assertStringContainsString('"requestId":"' . $id . '"', $wire);
            };
            $current = $open('first');
            if (!$reuse && !$terminal) {
                $repeat = $open('repeat');
                $showOpening($current, 'first');
                $this->requestBrowserCredit($client, $manager);
                $this->routeOwnerReply($serving, $repeat[SignalConstants::ACTION_ERROR]);
                $wire = $this->readBrowser($client, $reader);
                self::assertStringContainsString('"requestId":"repeat"', $wire);
                self::assertStringContainsString('already in progress', $wire);
                $this->applyOwnerFacts($manager, $current[SignalConstants::RT_SYNC_CREATED]);
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
                return;
            }
            if (!$unanswered) {
                $showOpening($current, 'first');
            }
            if ($reuse) {
                $first = $current;
                $busy = $this->refusedRelayedInit($client, $manager, $init, $agent, $owner);
                $old = $cancel();
                if (!$unanswered) {
                    $this->routeOwnerReply($serving, $old[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                    self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
                }
                $current = $open('second');
                $showOpening($current, 'second');
                $this->routeOwnerReply($serving, $old[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                self::assertSame('', $this->readBrowser($client, $reader));
            }
            if ($demand) {
                $this->requestBrowserCredit($client, $manager);
                self::assertSame(1, $this->source->inspect()['waitingUploads']);
            }
            if ($terminal) {
                $returnPipe->cut();
                $this->network->run();
                $this->network->outlast('c', 'a');
                $this->network->outlast('a', 'c');
                $this->network->link('c', 'a');
                $this->network->run();
                $end = $cancel();
                $this->routeOwnerReply($serving, $end[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                $this->network->within('a', function () use ($manager): void {
                    RtSnapshot::replace(StateHilosUpload::RT_COLLECTION, []);
                    $this->source->onUploadsChanged();
                    $manager->drain();
                });
                self::assertSame('', $this->readBrowser($client, $reader), 'An empty replica does not establish which opening ended');
            }
            if ($reuse) {
                $this->applyOwnerFacts($manager, $first[SignalConstants::RT_SYNC_CREATED]);
                self::assertSame('', $this->readBrowser($client, $reader));
                self::assertSame(0, $this->source->inspect()['pendingPeerReservations'], 'The late first Create cannot reserve for the second init');
                if ($split) {
                    $this->applyOwnerFacts($manager, $old[SignalConstants::RT_SYNC_DELETED]);
                    self::assertSame('', $this->readBrowser($client, $reader));
                    self::assertSame(1, $this->source->inspect()['waitingUploads']);
                }
            }
            $facts = $reuse && !$split ? [$old[SignalConstants::RT_SYNC_DELETED]] : [];
            $facts[] = $current[SignalConstants::RT_SYNC_CREATED];
            if ($terminal) {
                $facts[] = $end[SignalConstants::RT_SYNC_DELETED];
            }
            $this->applyOwnerFacts($manager, ...$facts);
            if ($terminal) {
                self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"phase":null'));
                $this->routeOwnerReply($serving, $end[HilosSignalConstants::HILOS_UPLOAD_STATE]);
                $this->requestBrowserCredit($client, $manager);
                self::assertSame('', $this->readBrowser($client, $reader));
                self::assertSame(0, $this->source->inspect()['waitingUploads']);
                self::assertSame(0, $this->source->inspect()['usedBytes']);
                return;
            }
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
            $this->routeOwnerReply($serving, $busy);
            $wire = $this->readBrowser($client, $reader);
            self::assertStringContainsString('"requestId":"still-receiving"', $wire);
            self::assertStringContainsString('already in progress', $wire);
            $portion = fn (string $bytes): array => $this->writeOwnerPortion($client, $manager, $serving, $ledger, $owner, $agent, $bytes);
            $progress = $portion('n');
            $index = $current[SignalConstants::RT_SYNC_CREATED]->data->row[StateHilosUpload::tmpIndex];
            self::assertSame('n', file_get_contents(Hilos::$fs->getTmp()[$index]->getPath()));
            $this->applyOwnerFacts($manager, $progress[SignalConstants::RT_SYNC_UPDATED]);

            // The next append loses its directory. Cleanup and the following declaration see storage again.
            $storage = Hilos::$fs;
            Hilos::$fs = $this->createStub(FsContext::class);
            Hilos::$fs->method('getTmp')->willReturnCallback(static function () use ($storage): never {
                Hilos::$fs = $storage;
                throw new DirectoryNotFoundException('Upload directory temporarily unavailable');
            });
            $failed = $portion('e');
            $terminalState = $failed[HilosSignalConstants::HILOS_UPLOAD_STATE];
            $this->routeOwnerReply($serving, $terminalState);
            self::assertSame('', $this->readBrowser($client, $reader));
            $this->applyOwnerFacts($manager, $failed[SignalConstants::RT_SYNC_UPDATED]);
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, '"phase":"failed"'));
            self::assertStringContainsString('write_error', $wire);
            self::assertSame(0, $this->source->inspect()['usedBytes']);

            $third = $open('third');
            $showOpening($third, 'third');
            $this->routeOwnerReply($serving, $terminalState);
            $this->requestBrowserCredit($client, $manager);
            self::assertSame('', $this->readBrowser($client, $reader), 'The replica still holds the failed second opening');
            $this->applyOwnerFacts($manager, $third[SignalConstants::RT_SYNC_DELETED], $third[SignalConstants::RT_SYNC_CREATED]);
            self::assertSame(1, substr_count($this->readBrowser($client, $reader), '"sendUpToBytes":3'));
        } finally {
            RtTruthSourceRegistry::unregister(StateHilosUpload::RT_COLLECTION, HilosAgentType::HILOS_UPLOADS);
            ExecutionContext::clear();
            Hilos::$fs = $previousFs;
            $app->setValue(null, $previousApp);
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

    /** A's request reaches C through placement recovery at B. Only the original A–B transport ends. */
    private function refusedRelayedInit(
        DeliveryTestClient $client, UploadMemoryActivationManager $manager, UploadInitActionDTO $init,
        UploadsAgent $agent, UploadPoolSignalSink $owner,
    ): SignalDTO {
        $relay = $this->recoverUploadOwner();
        $this->network->within('a', fn () => $this->publishUploadPlacement(2, 'b', 2));
        $this->sendBrowserAction($client, $manager, $init, 'still-receiving');
        $this->network->within('b', function () use ($relay): void {
            $relay->drain();
            self::assertSame(1, $relay->agentSignalHolds()->getWatermark());
            $this->publishUploadPlacement(2, 'c', 2);
            $relay->drain();
        });
        $this->network->run();
        $action = end($owner->signals)->data;
        self::assertSame('still-receiving', $action->requestId);
        $reply = $this->ownerAction($agent, $action)[SignalConstants::ACTION_ERROR];
        $this->endUploadSession();
        $this->network->within('a', fn () => $this->publishUploadPlacement(3, 'c', 3));
        return $reply;
    }

    /** @return array<string, SignalDTO> Worker output from one admitted browser portion on C */
    private function writeOwnerPortion(
        DeliveryTestClient $client, UploadMemoryActivationManager $manager, UploadMemoryActivationManager $serving,
        UploadMemoryMaster $ledger, UploadPoolSignalSink $owner, UploadsAgent $agent, string $bytes, string $node = 'c',
    ): array {
        $this->network->within('a', static function () use ($client, $manager, $bytes): void {
            $payload = "\x04file" . $bytes;
            $client->feed("\x82" . chr(strlen($payload)) . $payload);
            $manager->drain();
        });
        $this->network->run();
        return $this->network->within($node, static function () use ($serving, $ledger, $owner, $agent, $bytes): array {
            $chunk = end($owner->signals);
            self::assertSame("\x04file" . $bytes, $chunk->data->payload);
            $worker = $serving->workers->worker;
            $receipt = $ledger->assignUploadFrame($chunk->data, $worker);
            $agent->onSignalFrameBinary($chunk->data, $chunk->signalSource->getSource(), $chunk->signalName->getName());
            $ledger->onUploadConsumed($worker, [$receipt]);
            return self::takeOwnerSignals();
        });
    }

    /** @return array<string, SignalDTO> Addressed statuses, result and replication from the same action */
    private function ownerAction(
        UploadsAgent $agent, WebSocketActionSignalDTO $action, string $node = 'c', ?SignalRouter $workerRouter = null,
    ): array {
        return $this->network->within($node, static function () use ($agent, $action, $workerRouter): array {
            Hilos::$sr = $workerRouter ?? Hilos::$sr;
            ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
            OwnershipDeclaration::claimAll($agent);
            $pages = new PageSignalRouter(new HilosPageFactory($agent, UploadMemoryActivationApp::class), new ActionRouteConfig());
            $pages->dispatchAction($action, SignalSource::WEBSOCKET);
            return self::takeOwnerSignals();
        });
    }

    /** @return array<string, SignalDTO> Worker output waiting at the end of one owner callback */
    private static function takeOwnerSignals(): array
    {
        $signals = [];
        while (($out = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[$out->signalName->getName()] = $out;
        }
        return $signals;
    }

    /** Apply the owner's real RT payloads in order, then drain the socket master's credit and return paths. */
    private function applyOwnerFacts(UploadMemoryActivationManager $manager, SignalDTO ...$facts): void
    {
        $this->applyFactsFrom('c', $manager, ...$facts);
    }

    /** Apply committed file facts from their actual owner session on the browser node. */
    private function applyFactsFrom(string $node, UploadMemoryActivationManager $manager, SignalDTO ...$facts): void
    {
        $this->network->within('a', function () use ($node, $manager, $facts): void {
            $applied = [];
            foreach ($facts as $i => $fact) {
                $operation = RtSyncStreamOperation::fromSignalData($fact->data, $i + 1, $node);
                $this->network->server('a')->onRtSyncStreamReceived($node, $operation,
                    static function (bool $ok) use (&$applied): void { $applied[] = $ok; });
            }
            $manager->drain();
            self::assertSame(array_fill(0, count($facts), true), $applied);
        });
        $this->network->run();
        $this->network->within('a', $manager->drain(...));
    }

    #[TestWith([false, false], 'the live return writer owes the known refusal')]
    #[TestWith([false, true], 'the original return session has ended')]
    #[TestWith([false, false, true], 'the return session is waiting for a replacement writer')]
    #[TestWith([true, false], 'the next writer already received the action')]
    #[TestWith([false, false, false, true], 'the known refusal waits behind a full return window')]
    public function testShutdownBetweenRelayCleanupPasses(bool $handed, bool $originEnded, bool $cut = false, bool $full = false): void
    {
        $this->withUploadSocket(function ($client, $reader, $manager, $owner) use ($handed, $originEnded, $cut, $full): void {
            if ($full) {
                $sink = $this->createStub(DbSyncSink::class);
                $this->network->within('a', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
            }
            $relay = $this->recoverUploadOwner();
            $this->sendBrowserAction($client, $manager, new UploadCancelActionDTO('file'), 'cancel');
            $server = $this->network->server('b');
            $target = $server->uploadSessionToNode('c');
            $origin = $server->uploadSessionToNode('a');
            $outcomes = [];
            $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use ($target, &$outcomes): void {
                if ($end->sessionId === $target->id && $frame->frameType === PeerSignalDTO::MESSAGE_TYPE) {
                    $outcomes[] = $frame->outcome;
                }
            });
            $this->network->within('b', function () use ($relay, $target, $handed): void {
                $relay->drain();
                self::assertSame(1, $relay->agentSignalHolds()->getWatermark());
                if ($handed) {
                    $target->writer()->getSocket()->holdIncoming();
                } else {
                    $target->writer()->markShouldClose();
                }
                $sent = $target->session->counters()->sent;
                $written = $target->session->writtenThrough();
                $this->publishUploadPlacement(2, 'c', 2);
                $relay->drain();
                self::assertSame($sent + 1, $target->session->counters()->sent);
                if (!$handed) {
                    self::assertSame($written, $target->session->writtenThrough());
                }
            });
            if ($cut) {
                $this->pipe->cut();
                $this->network->run();
                self::assertNull($origin->writer());
                self::assertSame($origin, $server->uploadSessionToNode('a'));
            }
            $this->network->within('b', $server->prepareShutdown(...));
            $this->network->run();
            self::assertCount($handed ? 1 : 0, $owner->signals);
            self::assertTrue($server->isReadyToShutdown());
            if ($full) {
                $this->fillResendWindow($this->pipe, 'a', holdReceipts: true);
                self::assertTrue($server->isReadyToShutdown());
            }
            $this->network->within('b', static function () use ($server, $origin, $target, $originEnded): void {
                for ($i = 0; $i < PeerCleanup::STEPS_PER_TURN; ++$i) {
                    $server->discardPeerData(static fn (): bool => false);
                }
                if ($originEnded) {
                    $origin->session->end(PeerSessionEndReason::Left);
                }
                $target->session->end(PeerSessionEndReason::Left);
                $server->onTick();
            });
            if (!$originEnded && !$cut) {
                self::assertNotNull($origin->writer());
                $this->network->within('b', $origin->writer()->write(...));
                self::assertFalse($origin->writer()->hasPendingWrite());
            }
            self::assertSame([$handed ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered], $outcomes);
            $owesReturn = !$handed && !$originEnded && !$cut;
            self::assertSame(!$full, $server->isReadyToShutdown());
            self::assertSame('', $this->readBrowser($client, $reader));
            $this->network->run();
            if ($full) {
                self::assertSame($origin->session->admittedThrough() + 1, $origin->session->counters()->sent);
                self::assertFalse($origin->writer()->hasPendingWrite());
                self::assertFalse($server->isReadyToShutdown(), 'The callback passed its refusal to the waiting session position');
                $this->pipe->release('a');
                $this->network->run();
            }
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            self::assertSame($owesReturn ? 1 : 0, substr_count($wire, SignalConstants::ACTION_ERROR));
            self::assertSame($owesReturn, str_contains($wire, '"requestId":"cancel"'));
            self::assertTrue($server->isReadyToShutdown());
            if ($cut) {
                $replacement = $this->network->link('a', 'b');
                $this->network->run();
                self::assertSame($origin, $server->uploadSessionToNode('a'));
                self::assertSame($replacement->endFor('b'), $origin->writer()->getSocket());
                $this->network->within('a', $manager->drain(...));
                $wire = $this->readBrowser($client, $reader);
                self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
                self::assertStringContainsString('"requestId":"cancel"', $wire);
                self::assertTrue($server->isReadyToShutdown());
            }
        }, HilosSignalConstants::HILOS_UPLOAD_CANCEL);
    }

    #[TestWith([false, false], 'init refusal on the replacement writer')]
    #[TestWith([false, true], 'cancel refusal on the replacement writer')]
    #[TestWith([true, false], 'superseded init after the original session ended')]
    #[TestWith([true, true], 'cancel after the original session ended')]
    public function testPlacementRelayRefusalBelongsToTheIncomingSession(bool $end, bool $cancel): void
    {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $init = new UploadInitActionDTO('unit', 'file', 'next.txt', 'text/plain', 3);
        $action = $cancel ? new UploadCancelActionDTO('file') : $init;
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: $action->getAction());
        $reader = new PlainSocketTransport($sockets[1]);
        try {
            $app->setValue(null, UploadMemoryActivationApp::class);
            $this->network->within('a', function (): void {
                $this->installUploadPlacement('a');
                $this->publishUploadPlacement(1, 'b', 1);
            });
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $this->network->registerMaster('a', $manager);
            $relay = $this->recoverUploadOwner();
            $this->network->within('b', static function (): void {
                $location = new ClusterClientLocation('b');
                $location->applySnapshot('a', ['browser']);
                Hilos::$cluster->registerClientLocation($location);
            });
            $this->sendBrowserAction($client, $manager, $action, 'held');
            $this->network->within('b', $relay->drain(...));
            self::assertSame(1, $relay->agentSignalHolds()->getWatermark());
            $session = $this->network->server('b')->uploadSessionToNode('a');
            $this->pipe->cut();
            $this->network->run();
            if ($end) {
                $this->network->outlast('a', 'b');
                $this->network->outlast('b', 'a');
            }
            $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame(!$end, $session === $this->network->server('b')->uploadSessionToNode('a'));
            if ($end && !$cancel) {
                $this->sendBrowserAction($client, $manager, $init, 'next');
            }
            $this->network->within('b', function () use ($relay): void {
                $this->publishUploadPlacement(2, 'c', 2);
                $relay->drain();
            });
            $this->network->run();
            $this->network->within('a', $manager->drain(...));
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(!$end, str_contains($wire, '"requestId":"held"'));
            self::assertSame($end && $cancel ? 0 : 1, substr_count($wire, SignalConstants::ACTION_ERROR));
            if ($end && !$cancel) {
                self::assertStringContainsString('"requestId":"next"', $wire);
            }
        } finally {
            $app->setValue(null, $previousApp);
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false], 'distinct files')]
    #[TestWith([true], 'requests for the same file')]
    public function testPendingInitLimitOutlivesThePeerByteCharge(bool $sameFile): void
    {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0], allowedAction: HilosSignalConstants::HILOS_UPLOAD_INIT);
        $reader = new PlainSocketTransport($sockets[1]);
        try {
            $app->setValue(null, UploadMemoryActivationApp::class);
            $this->network->within('a', function (): void {
                $this->installUploadPlacement('a');
                $this->publishUploadPlacement(1, 'b', 1);
            });
            $manager = $this->attachBrowser($client);
            $client->setUploadMemoryPoolSink($this->source);
            $this->network->registerMaster('a', $manager);
            $send = function (string $file, string $request) use ($client, $manager): void {
                $this->sendBrowserAction($client, $manager, new UploadInitActionDTO('unit', $file, 'a.txt', 'text/plain', 3), $request);
            };
            for ($i = 0; $i < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION; ++$i) {
                $send($sameFile ? 'file_0' : 'file_' . $i, 'init_' . $i);
            }
            self::assertCount(UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION, $this->sink->signals);
            $order = $this->network->server('a')->uploadSessionToNode('b')->sentUploadFiles;
            $bytes = new ReflectionProperty($order, 'waitingBytes');
            self::assertGreaterThan(0, $bytes->getValue($order));
            $this->endUploadSession();
            self::assertSame(0, $bytes->getValue($order));
            $this->network->link('a', 'b');
            $this->network->run();
            $send('extra', 'full');
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
            self::assertStringContainsString('"requestId":"full"', $wire);
            self::assertCount(UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION, $this->sink->signals);
            $send('file_0', 'replace');
            $wire = $this->readBrowser($client, $reader);
            self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
            self::assertStringContainsString('"requestId":"replace"', $wire);
            self::assertCount(UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION, $this->sink->signals);
            $this->network->within('b', function (): void {
                $action = $this->sink->signals[0]->data;
                new ActionReply(new UploadsAgent())->sendSuccess($action->acceptKey, $action->action, $action->requestId, null);
                self::assertTrue($this->network->server('b')->sendSignalToClientNode('a', $action->acceptKey, Hilos::$sr->getNextQueuedSignal()));
            });
            $this->network->run();
            self::assertStringContainsString('"requestId":"init_0"', $this->readBrowser($client, $reader));
            $send('extra', 'admitted');
            self::assertSame('admitted', end($this->sink->signals)->data->requestId);
            self::assertSame('', $this->readBrowser($client, $reader));
        } finally {
            $app->setValue(null, $previousApp);
            $client->close();
            socket_close($sockets[1]);
        }
    }

    /** Put B's received browser action in its local placement recovery FIFO. */
    private function recoverUploadOwner(): UploadMemoryActivationManager
    {
        $master = $this->network->within('b', function (): UploadMemoryActivationManager {
            $mesh = $this->installUploadPlacement('b');
            $agent = HilosAgentType::HILOS_UPLOADS;
            $order = new PlacementId('leader', 1, 1);
            $placement = Hilos::$cluster->placement();
            $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO($agent, null, $order));
            $placement->beginLocalPlacementRecovery($agent, $order);
            $master = new UploadMemoryActivationManager();
            new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($master, $this->receiver);
            Hilos::$cluster->registerAgentSignalSink($master);
            new ReflectionMethod($master, 'bindParkedSignalOwners')->invoke($master);
            return $master;
        });
        $this->network->registerMaster('b', $master);
        return $master;
    }

    /** @return array{UploadPoolSignalSink, UploadMemoryActivationManager, ScriptedPeerPipe, UploadMemoryMaster} C's upload owner and return path */
    private function addUploadOwner(): array
    {
        SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());
        $router = new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return UploadMemoryActivationApp::class;
            }
        };
        $this->network->addNode('c', router: $router, rt: new UploadMemoryActivationContext());
        $returnPipe = $this->network->link('c', 'a');
        $this->network->link('c', 'b');
        $this->network->run();
        $sink = new UploadPoolSignalSink();
        $this->network->within('c', static function () use ($sink): void {
            new UploadsFeature()->mount(Hilos::$rt);
            Hilos::$rt->bindStateCollectionNames();
            Hilos::$cluster->registerAgentSignalSink($sink);
            $location = new ClusterClientLocation('c');
            $location->applySnapshot('a', ['browser']);
            Hilos::$cluster->registerClientLocation($location);
        });
        $ledger = new UploadMemoryMaster('c');
        $ledger->setTestLimit(3);
        $master = $this->network->within('c', static fn () => new UploadMemoryActivationManager());
        new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($master, $ledger);
        $this->network->registerMaster('c', $master);
        return [$sink, $master, $returnPipe, $ledger];
    }

    private function uploadAgent(): UploadsAgent
    {
        $agent = new UploadsAgent();
        $target = $this->createStub(AbstractUploadTarget::class);
        $target->method('accessLevel')->willReturn(PageAccessLevel::PUBLIC);
        new ReflectionProperty($agent, 'targets')->setValue($agent, ['unit' => $target]);
        new ReflectionProperty($agent, 'checks')->setValue($agent, ['unit' => []]);
        return $agent;
    }

    /** @return array{SignalDTO, SignalDTO, SignalDTO} READY, tracked success and the committed Create from this request on C */
    private function runOwnerInit(UploadsAgent $agent, SignalDTO $signal): array
    {
        $signals = $this->ownerAction($agent, $signal->data);
        self::assertArrayHasKey(SignalConstants::ACTION_SUCCESS, $signals);
        return [$signals[HilosSignalConstants::HILOS_UPLOAD_STATE], $signals[SignalConstants::ACTION_SUCCESS],
            $signals[SignalConstants::RT_SYNC_CREATED]];
    }

    /** Run the normal WS_USER destination walk on the node that executed the init. */
    private function routeOwnerReply(UploadMemoryActivationManager $serving, SignalDTO $signal): void
    {
        $this->network->within('c', static function () use ($serving, $signal): void {
            Hilos::$sr->queueSignalEnvelope($signal);
            $serving->drain();
        });
        $this->network->run();
    }

    private function sendBrowserAction(
        DeliveryTestClient $client, UploadMemoryActivationManager $manager, UploadInitActionDTO|UploadCancelActionDTO $action, string|int|null $id,
    ): void {
        $this->network->within('a', static function () use ($client, $manager, $action, $id): void {
            $client->acceptJson(json_encode(['type' => SignalTypeConstants::ACTION, 'action' => $action->getAction(),
                ...($id === null ? [] : ['requestId' => $id]), 'data' => $action->toArray()], JSON_THROW_ON_ERROR));
            $manager->drain();
        });
        $this->network->run();
    }

    /** Leave real Init actions outstanding while a Cancel or owner check settles. */
    private function sendWaitingInits(DeliveryTestClient $client, UploadMemoryActivationManager $manager, int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $id = 'waiting_' . $i;
            $this->sendBrowserAction($client, $manager, new UploadInitActionDTO('unit', $id, 'q.txt', 'text/plain', 3), $id);
        }
    }

    private function requestBrowserCredit(DeliveryTestClient $client, UploadMemoryActivationManager $manager): void
    {
        $this->network->within('a', static function () use ($client, $manager): void {
            $client->acceptJson(json_encode(['type' => SignalTypeConstants::UPLOAD_CREDIT_REQUEST, 'clientUploadId' => 'file',
                'bytes' => 3], JSON_THROW_ON_ERROR));
            $manager->drain();
        });
        $this->network->run();
    }

    private function readBrowser(DeliveryTestClient $client, PlainSocketTransport $reader): string
    {
        $client->now += 1000;
        $client->write();
        return $reader->read(4096);
    }

    private function queueFileDeletion(): void
    {
        $id = StateHilosUpload::keyFor('browser', 'file');
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
            new SignalName('rt_sync_deleted'), new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, $id));
    }

    /** @param array<string, mixed> $row Replicated upload declaration */
    private function queueFileCreation(array $row): void
    {
        $id = StateHilosUpload::keyFor('browser', 'file');
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
            new SignalName('rt_sync_created'), new RtSyncCreatedSignalData(StateHilosUpload::RT_COLLECTION, $id, $row));
    }

    /** Connect the source node's addressed peer ingress to the browser socket. */
    private function attachBrowser(DeliveryTestClient $client): UploadMemoryActivationManager
    {
        return $this->network->within('a', function () use ($client) {
            new ReflectionProperty($client, 'acceptKey')->setValue($client, 'browser');
            $server = new DeliveryTestServer();
            $manager = new UploadMemoryActivationManager();
            $manager->registerServer($server);
            new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($manager, $this->source);
            $server->attach($client);
            Hilos::$cluster->registerClientSignalSink($manager);
            return $manager;
        });
    }

    /** Run the owner's cancel and retain its browser signal independently of its RT deletion. */
    private function cancelOnReceiver(bool $stop = false): SignalDTO
    {
        $agent = new UploadsAgent();
        $target = $this->createStub(AbstractUploadTarget::class);
        $target->method('accessLevel')->willReturn(PageAccessLevel::PUBLIC);
        new ReflectionProperty(UploadsAgent::class, 'targets')->setValue($agent, ['unit' => $target]);
        Hilos::$rt->bindStateCollectionNames();
        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
        try {
            OwnershipDeclaration::claimAll($agent);
            if ($stop) {
                $agent->onStop();
            } else {
                $cancel = new UploadCancelActionDTO('file');
                $agent->onAgentAction('browser', $cancel->getAction(), $cancel);
            }
            self::assertNull(Hilos::$rt->hilosUploads->find('browser', 'file'));
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal->signalName->getName() === HilosSignalConstants::HILOS_UPLOAD_STATE) {
                    return $signal;
                }
            }
            self::fail('Cancel must return the upload state to the declaring browser');
        } finally {
            RtTruthSourceRegistry::unregister(StateHilosUpload::RT_COLLECTION, HilosAgentType::HILOS_UPLOADS);
            ExecutionContext::clear();
        }
    }

    private function replaceDeclaration(int $bytes): void
    {
        Hilos::$rt->bindStateCollectionNames();
        $state = StateHilosUpload::create('browser', 'file', 'unit', null, 'a.bin', 'application/octet-stream', $bytes, 'replacement', 2);
        RtSyncApplicator::applyDeleted(new RtSyncDeletedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId()));
        RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId(), $state->toArray()));
    }

    public function testLostAcceptanceAndReleaseReplayWithoutDeliveringThePortionTwice(): void
    {
        $this->openUpload(8, 8);
        $session = $this->network->server('a')->uploadSessionToNode('b');
        $this->pipe->hold('b');
        $this->sendBytes('abc');
        $this->network->run();
        self::assertSame(['abc'], $this->receivedBytes());
        $old = $this->uploads($this->pipe, 'a');
        $portion = $old[array_key_last($old)];
        self::assertSame(PeerSignalDTO::MESSAGE_TYPE, $portion[PeerDTO::TYPE]);

        $this->pipe->hold('a');
        $this->pipe->cutAfterFirst('a', PeerUploadReleaseDTO::MESSAGE_TYPE);
        $this->network->within('a', fn () => $this->source->cancel('browser', 'file'));
        $this->network->run();
        self::assertTrue($this->pipe->isCut());
        self::assertNull($session->writer());
        self::assertSame($old, $this->uploads($this->pipe, 'a'));
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(3, $this->source->inspect()['usedBytes']);
        self::assertSame(8, $this->receiver->inspect()['usedBytes']);

        // B dials so A can replay the portion before B's retained acceptance reaches it.
        $replacement = $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame($session, $this->network->server('a')->uploadSessionToNode('b'));
        $replay = $this->uploads($replacement, 'a');
        $receipts = $this->uploads($replacement, 'b');
        self::assertSame([PeerUploadAcceptedDTO::MESSAGE_TYPE], array_column($receipts, PeerDTO::TYPE));
        self::assertSame($portion['uploadReservation']['receiptId'], $receipts[0]['receiptId']);
        self::assertSame([PeerSignalDTO::MESSAGE_TYPE, PeerUploadReleaseDTO::MESSAGE_TYPE], array_column($replay, PeerDTO::TYPE));
        self::assertSame($portion['uploadSeq'], $replay[0]['uploadSeq']);
        self::assertSame($portion['uploadReservation'], $replay[0]['uploadReservation']);
        self::assertSame($portion['uploadReservation']['reservationId'], $replay[1]['reservationId']);
        self::assertSame(0, $replay[1]['remainingBytes']);
        self::assertSame(['abc'], $this->receivedBytes());
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(0, $this->source->inspect()['usedBytes']);
        self::assertNull($this->router->getNextQueuedSignal());
        $this->consume(3);
    }

    public function testTheSourceRefusesAFileActionStillWaitingForPeerAcceptance(): void
    {
        $this->openUpload(4, 4);
        $original = $this->network->server('a')->uploadSessionToNode('b');
        $this->pipe->hold('a');
        $this->sendBytes('abc');
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'previous');
        $this->network->run();
        self::assertSame([], $this->sink->signals);
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($original, $this->network->server('a')->uploadSessionToNode('b'));
        self::assertSame([['browser', HilosSignalConstants::HILOS_UPLOAD_CANCEL, 'previous']], $this->browserActionErrors());
        self::assertSame([], $this->sink->signals);
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
    }

    /** @param bool $reconnect Whether a new session is available when the receiver dispatches queued replies */
    #[TestWith([false], 'no route to the browser')]
    #[TestWith([true], 'new session to the same browser')]
    public function testAcknowledgedFileActionsWaitingForAWorkerEndWithoutABrowserReply(bool $reconnect): void
    {
        $this->openUpload(4, 4);
        $original = $this->network->server('a')->uploadSessionToNode('b');
        $receiver = $this->network->server('b');
        $order = $receiver->uploadSessionToNode('a')->receivedUploadFiles;
        $occupied = new ReflectionProperty(PeerUploadFileOrder::class, 'waitingBytes');
        $this->sendBytes('abc');
        $this->network->run();
        $first = $original->session->nextPosition();
        for ($i = 0; $i < PeerCleanup::STEPS_PER_TURN; ++$i) {
            $this->sendFileAction(new UploadCancelActionDTO('file'), "cancel-$i");
        }
        $this->sendFileAction(new UploadInitActionDTO('unit', 'file', 'new.txt', 'text/plain', 4), 'declare');
        $this->network->run();
        self::assertTrue($original->session->hasReceipt($first + PeerCleanup::STEPS_PER_TURN));
        self::assertSame(['abc'], $this->receivedBytes());
        $queued = $occupied->getValue($order);

        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $this->network->within('b', $receiver->onTick(...));
        self::assertLessThan($queued, $occupied->getValue($order));
        self::assertGreaterThan(0, $occupied->getValue($order));
        if ($reconnect) {
            $this->network->link('a', 'b');
        }
        $this->network->run();
        self::assertSame($reconnect, $receiver->hasActiveLinkToNode('a'));
        self::assertNotSame($original, $this->network->server('a')->uploadSessionToNode('b'));
        self::assertSame(0, $occupied->getValue($order));
        $queuedReplies = $this->network->within('b', static fn () => Hilos::$sr->getQueuedSignalCount());
        self::assertSame([], $this->dispatchReceiverReplies());
        self::assertSame([], $this->browserActionErrors());
        self::assertSame(0, $queuedReplies, 'Session cleanup must leave the browser outcome unknown even without a route');
        self::assertSame(['abc'], $this->receivedBytes());

        self::assertSame(3, $this->receiver->inspect()['usedBytes']);
        try {
            $this->receiver->assignUploadFrame($this->sink->signals[0]->data, $this->createStub(WorkerClient::class));
            self::fail('A parked file portion outlived its original declaration session');
        } catch (LogicException $failure) {
            self::assertStringContainsString('ended peer session', $failure->getMessage());
        }
        unset($failure);
        $this->sink->signals = [];
        $this->network->within('b', $this->receiver->afterDispatch(...));
        $this->network->run();
        self::assertSame([], $this->sink->signals);
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
    }

    #[TestWith([false, true], 'replacement writer of the original session')]
    #[TestWith([true, false], 'session ended without a route')]
    #[TestWith([true, true], 'new session between the same nodes')]
    #[TestWith([false, true, true], 'init refusal on the replacement writer')]
    #[TestWith([true, true, true], 'init refusal retires with its original session')]
    public function testTheLiveReceiverQuotaAnswersOnlyOnTheOriginalSession(bool $expire, bool $redial, bool $init = false): void
    {
        $this->openUpload(3, 3);
        $this->sendBytes('abc');
        $this->network->run();
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $this->attachBrowser($client);
            $held = $this->network->server('b')->uploadSessionToNode('a');
            $occupied = new ReflectionProperty(PeerUploadFileOrder::class, 'waitingBytes');
            $occupied->setValue($held->receivedUploadFiles, PeerSession::RESEND_LIMIT_BYTES - 1);
            $this->pipe->hold('b');
            $action = $init ? new UploadInitActionDTO('unit', 'file', 'next.txt', 'text/plain', 3) : new UploadCancelActionDTO('file');
            $this->sendFileAction($action, 'receiver-full');
            $this->network->run();
            $occupied->setValue($held->receivedUploadFiles, 0);
            $this->consume(3);
            $this->pipe->cut();
            $this->network->run();
            if ($expire) {
                $this->network->outlast('a', 'b');
                $this->network->outlast('b', 'a');
            }
            if ($redial) {
                $this->network->link('a', 'b');
            }
            $this->network->run();
            self::assertSame(!$expire, $held === $this->network->server('b')->uploadSessionToNode('a'));
            $client->write();
            $wire = new PlainSocketTransport($sockets[1])->read(4096);
            if ($expire) {
                self::assertSame('', $wire);
            } else {
                self::assertSame(1, substr_count($wire, SignalConstants::ACTION_ERROR));
                self::assertStringContainsString('"requestId":"receiver-full"', $wire);
                self::assertStringContainsString('"action":"' . $action->getAction() . '"', $wire);
            }
            self::assertSame([], $this->browserActionErrors());
            self::assertSame([], $this->sink->signals);
            self::assertSame(0, $this->network->within('b', static fn () => Hilos::$sr->getQueuedSignalCount()));
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
    }

    #[TestWith([false], 'live receive quota')]
    #[TestWith([true], 'placement relay after the return writer disconnects')]
    public function testUploadRefusalPropagatesEntropyAfterSessionCleanup(bool $relay): void
    {
        $server = $this->network->server('b');
        $held = $server->uploadSessionToNode('a');
        $action = new UploadCancelActionDTO('file');
        if ($relay) {
            $this->sendFileAction($action, 'cancel');
            $this->network->run();
            $this->pipe->cut();
            $this->network->run();
            $held->disconnectDeadline = 0.0;
        } else {
            $held->receivedUploadFiles->begin(StateHilosUpload::keyFor('browser', 'file'));
            self::assertTrue($held->receivedUploadFiles->holdBytes(PeerSession::RESEND_LIMIT_BYTES));
            // The reverse direction already has a full resend window and a full waiting window.
            foreach (['resendBytes', 'waitingBytes'] as $bytes) {
                new ReflectionProperty(PeerSession::class, $bytes)->setValue($held->session, PeerSession::RESEND_LIMIT_BYTES);
            }
            $this->sendFileAction($action, 'cancel');
        }
        $failure = new RandomException('Entropy unavailable while ending the return session');
        $replica = $this->createMock(RtSyncSink::class);
        $replica->expects(self::once())->method('freezeRtSessionReplicas')->with($held)->willThrowException($failure);
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($replica));
        try {
            if ($relay) {
                $this->network->within('b', fn () => $server->sendSignalToNode('c', HilosAgentType::HILOS_UPLOADS, null,
                    $this->sink->signals[0], placementRecoveryRelay: true));
            } else {
                $this->network->run();
            }
            self::fail('The master must receive the entropy refusal');
        } catch (RandomException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame($relay ? PeerSessionEndReason::Silence : PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
        self::assertNull($server->uploadSessionToNode('a'));
        self::assertContains('a', $this->network->membership('b')->left);
    }

    #[TestWith([false], 'last position')]
    #[TestWith([true], 'middle of the suffix')]
    #[TestWith([true, 'rebind'], 'listener replaces the native loop')]
    #[TestWith([true, 'stop'], 'listener retires the recipients')]
    public function testNumberedRelayFinishesItsPositionBeforeEntropyLeavesTheNativeLoop(bool $suffix, ?string $change = null): void
    {
        $server = $this->network->server('b');
        $this->network->addNode('c');
        $this->network->addNode('d');
        $toC = $this->network->link('b', 'c');
        $toD = $this->network->link('b', 'd');
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'cancel');
        $this->network->run();
        $return = $server->uploadSessionToNode('a');
        $held = $server->uploadSessionToNode('c');
        $later = $server->uploadSessionToNode('d');
        $this->pipe->cut();
        $toC->cut();
        $toD->cut();
        $this->network->run();
        $stop = new PeerStopAgentDTO('reader', '1', 1, 'last');
        $this->network->within('b', function () use ($server, $suffix, $stop): void {
            self::assertTrue($server->sendSignalToNode('c', HilosAgentType::HILOS_UPLOADS, null,
                $this->sink->signals[0], placementRecoveryRelay: true));
            if ($suffix) {
                self::assertTrue($server->sendToNode('c', $stop));
            }
            self::assertTrue($server->sendToNode('d', $stop));
        });
        $frames = [];
        $replacement = new EventLoop();
        foreach ([1, 2] as $listener) {
            $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use (
                &$frames, $listener, $held, $server, $change, $replacement,
            ): void {
                $frames[] = [$listener, $end->sessionId, $frame->frameType, $frame->outcome];
                if ($listener === 1 && $end->sessionId === $held->id && $frame->frameType === PeerSignalDTO::MESSAGE_TYPE) {
                    if ($change === 'rebind') {
                        $server->attachEventLoop($replacement);
                    } elseif ($change === 'stop') {
                        $server->stop();
                    }
                }
            });
        }
        $log = tempnam(sys_get_temp_dir(), 'upload-outcome');
        self::assertIsString($log);
        Logger::setLogFile($log);
        $loop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($loop));
            $this->network->within('b', static fn () => $held->session->end(PeerSessionEndReason::Left));
            $failure = $this->failReturnFreeze();
            $return->disconnectDeadline = 0.0;
            try {
                $this->network->within('b', $loop->tick(...));
                self::fail('The failed return must reach the native loop');
            } catch (RandomException $caught) {
                self::assertSame($failure, $caught);
            }
            $expected = [];
            foreach ($change === 'stop' ? [1] : [1, 2] as $listener) {
                $expected[] = [$listener, $held->id, PeerSignalDTO::MESSAGE_TYPE, DeliveryOutcome::NotDelivered];
            }
            self::assertSame($expected, $frames);
            $this->network->within('b', static fn () => $loop->tick());
            if ($change === 'rebind') {
                self::assertSame($expected, $frames, 'The detached loop has no continuation');
                $this->network->within('b', $replacement->tick(...));
            }
            if ($suffix && $change !== 'stop') {
                foreach ([1, 2] as $listener) {
                    $expected[] = [$listener, $held->id, $stop->getType(), DeliveryOutcome::NotDelivered];
                }
            }
            self::assertSame($expected, $frames);
            $count = $suffix ? 2 : 1;
            self::assertSame(1, substr_count((string)file_get_contents($log), "Peer session to c ended: left, {$count} frames unacknowledged"));
            if ($change === 'stop') {
                return;
            }
            $this->network->within('b', static fn () => $later->session->end(PeerSessionEndReason::Left));
            $this->network->within('b', ($change === 'rebind' ? $replacement : $loop)->tick(...));
            foreach ([1, 2] as $listener) {
                $expected[] = [$listener, $later->id, $stop->getType(), DeliveryOutcome::NotDelivered];
            }
            self::assertSame($expected, $frames);
            self::assertNull($server->uploadSessionToNode('a'));
        } finally {
            $server->detachEventLoop();
            $loop->close();
            $replacement->close();
            Logger::resetLogFile();
            unlink($log);
        }
    }

    public function testUnwrittenUploadRefusalLeavesThePageReplyOnItsCleanupQueue(): void
    {
        $server = $this->network->server('b');
        $this->network->addNode('c');
        $this->network->link('b', 'c');
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'relay');
        $this->network->run();
        $held = $server->uploadSessionToNode('c');
        $return = $server->uploadSessionToNode('a');
        $this->pipe->cut();
        $this->network->run();
        $sent = $held->session->counters()->sent;
        $held->writer()->markShouldClose();
        $pages = [];
        $numbered = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use ($held, &$numbered): void {
            if ($end->sessionId === $held->id) {
                $numbered[] = $frame;
            }
        });
        $this->network->within('b', function () use ($server, &$pages): void {
            $received = $this->sink->signals[0];
            $local = new SignalDTO($received->signalSource, $received->signalType, $received->signalName,
                new WebSocketActionSignalDTO('local', $received->data->action, $received->data->data, 'local'));
            self::assertTrue($server->sendSignalToNode('c', HilosAgentType::HILOS_UPLOADS, null, $local));
            self::assertTrue($server->sendSignalToNode('c', HilosAgentType::HILOS_UPLOADS, null, $received, placementRecoveryRelay: true));
            $request = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('room'), new WebSocketPageSubscribeSignalDTO('tab', 'room', deliveryId: 'tab:1'));
            $reply = new PeerFrameReply(PeerSignalDTO::MESSAGE_TYPE, static function (string $node) use (&$pages): void {
                $pages[] = $node;
            });
            self::assertSame(PeerSendAdmission::Accepted,
                $server->sendPageRelayToNode('c', 'reader', '1', $request, $reply, static fn (): bool => true));
        });
        self::assertSame($sent + 3, $held->session->counters()->sent);
        self::assertSame($sent, $held->session->writtenThrough());
        $this->network->within('b', static fn () => $held->session->end(PeerSessionEndReason::Left));
        $failure = $this->failReturnFreeze();
        $return->disconnectDeadline = 0.0;
        try {
            $this->network->within('b', $server->onTick(...));
            self::fail('The original upload return must surface its entropy failure');
        } catch (RandomException $caught) {
            self::assertSame($failure, $caught);
        }
        $this->network->run();
        self::assertSame(['c'], $pages);
        self::assertSame(array_fill(0, 3, DeliveryOutcome::NotDelivered), array_column($numbered, 'outcome'));
        $local = $this->network->within('b', static fn () => Hilos::$sr->getNextQueuedSignal());
        self::assertSame('local', $local?->data->data->requestId);
        self::assertSame(0, $this->network->within('b', static fn () => Hilos::$sr->getQueuedSignalCount()));
    }

    /** @return RandomException Exact failure raised while sending the upload refusal back to A */
    private function failReturnFreeze(): RandomException
    {
        $return = $this->network->server('b')->uploadSessionToNode('a');
        $failure = new RandomException('Entropy unavailable on upload return');
        $replica = $this->createStub(RtSyncSink::class);
        $replica->method('freezeRtSessionReplicas')->willReturnCallback(static function ($session) use ($return, $failure): void {
            if ($session === $return) {
                throw $failure;
            }
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($replica));
        return $failure;
    }

    /** @param bool $handed Whether the replacement writer receives the actions before the session ends */
    #[TestWith([false], 'numbered and still waiting for a writer slot')]
    #[TestWith([true], 'handed to the writer')]
    public function testTheBrowserReceivesOnlyProvenFileActionRefusals(bool $handed): void
    {
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $this->openUpload(3, 3);
        $held = $server->uploadSessionToNode('b');
        $writer = $held->writer();
        $this->pipe->hold('b');
        $this->sendBytes('abc');
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'cancel');
        $this->network->run();
        self::assertSame(['abc'], $this->receivedBytes());
        $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $sent = $held->session->counters()->sent;
        // Let the grant settle in the read pass after this writer has spent its handoff allowance.
        new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($writer, 0);
        $this->pipe->release('b');
        $this->network->within('a', $writer->read(...));
        self::assertContains(PeerUploadAcceptedDTO::MESSAGE_TYPE, array_column($this->uploads($this->pipe, 'b'), PeerDTO::TYPE));
        $this->sendFileAction(new UploadInitActionDTO('unit', 'file', 'new.txt', 'text/plain', 4), 'declare');
        self::assertSame($sent + 2, $held->session->counters()->sent);
        self::assertSame($sent, $held->session->writtenThrough());
        self::assertSame([], $this->browserActionErrors());
        $this->consume(3);

        $outcomes = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use ($held, &$outcomes): void {
            if ($end->sessionId === $held->id && $frame->frameType === PeerSignalDTO::MESSAGE_TYPE) {
                $outcomes[] = $frame->outcome;
            }
        });
        if ($handed) {
            $this->pipe->hold('a');
            $this->network->within('a', static function () use ($writer): void {
                $writer->write();
                $writer->write();
            });
            self::assertSame($sent + 2, $held->session->writtenThrough());
        }
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held, $server->uploadSessionToNode('b'));
        self::assertSame(array_fill(0, 2, $handed ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered), $outcomes);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $manager = $this->attachBrowser($client);
            $this->network->within('a', $manager->drain(...));
            $client->write();
            $wire = new PlainSocketTransport($sockets[1])->read(4096);
            self::assertSame($handed ? 0 : 2, substr_count($wire, SignalConstants::ACTION_ERROR));
            self::assertStringNotContainsString(SignalConstants::ACTION_SUCCESS, $wire);
            $errors = [];
            foreach ($client->prepared as $delivery) {
                if ($delivery->getType() === SignalConstants::ACTION_ERROR) {
                    $envelope = $delivery->getEnvelope();
                    $errors[] = [$client->acceptKey, $envelope->data->action, $envelope->requestId];
                }
            }
            self::assertSame($handed ? [] : [
                ['browser', HilosSignalConstants::HILOS_UPLOAD_CANCEL, 'cancel'],
                ['browser', HilosSignalConstants::HILOS_UPLOAD_INIT, 'declare'],
            ], $errors);
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
        self::assertSame([], $this->sink->signals, 'The successor did not execute either old action');
    }

    public function testANumberedFileActionBetweenWritersAnswersItsOriginalBrowser(): void
    {
        $this->openUpload(3, 3);
        $held = $this->network->server('a')->uploadSessionToNode('b');
        $this->pipe->cut();
        $this->network->run();
        self::assertNull($held->writer());
        $position = $held->session->nextPosition();
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'between-writers');
        self::assertSame($position, $held->session->counters()->sent);
        self::assertLessThan($position, $held->session->writtenThrough());
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame([['browser', HilosSignalConstants::HILOS_UPLOAD_CANCEL, 'between-writers']], $this->browserActionErrors());
        self::assertSame([], $this->sink->signals);
    }

    public function testTheBrowserReceivesOneErrorWhenTheFileWaitIsFullOrTheRouteIsGone(): void
    {
        $this->openUpload(3, 3);
        $held = $this->network->server('a')->uploadSessionToNode('b');
        $this->pipe->hold('b');
        $this->sendBytes('abc');
        $this->network->run();
        self::assertSame(['abc'], $this->receivedBytes());
        // Model the occupied allowance with one byte left for the next ordinary cancel.
        $occupied = new ReflectionProperty(PeerUploadFileOrder::class, 'waitingBytes');
        $occupied->setValue($held->sentUploadFiles, PeerSession::RESEND_LIMIT_BYTES - 1);
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'full');
        self::assertSame([['browser', HilosSignalConstants::HILOS_UPLOAD_CANCEL, 'full']], $this->browserActionErrors());
        $this->sendFileAction(new UploadCancelActionDTO('other'), 'independent');
        $this->network->run();
        self::assertCount(2, $this->sink->signals);
        self::assertSame('independent', $this->sink->signals[1]->data->requestId);
        $occupied->setValue($held->sentUploadFiles, 0);

        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->sendFileAction(new UploadInitActionDTO('unit', 'file', 'new.txt', 'text/plain', 3), 'no-route');
        self::assertSame([['browser', HilosSignalConstants::HILOS_UPLOAD_INIT, 'no-route']], $this->browserActionErrors());
        $this->network->outlast('b', 'a');
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame([], $this->browserActionErrors());
    }

    public function testThePeerInitCorrelationSharesTheFileWaitAllowanceUntilReply(): void
    {
        $this->openUpload(3, 3);
        $order = $this->network->server('a')->uploadSessionToNode('b')->sentUploadFiles;
        $occupied = new ReflectionProperty(PeerUploadFileOrder::class, 'waitingBytes');
        $occupied->setValue($order, PeerSession::RESEND_LIMIT_BYTES - 1);
        $init = new UploadInitActionDTO('unit', 'file', 'next.txt', 'text/plain', 3);
        $this->sendFileAction($init, 'full');
        $this->network->run();
        self::assertSame([['browser', $init->getAction(), 'full']], $this->browserActionErrors());
        self::assertSame([], $this->sink->signals);
        $occupied->setValue($order, 0);
        $this->sendFileAction($init, 'retry');
        $this->network->run();
        self::assertGreaterThan(0, $occupied->getValue($order), 'The owner can still refuse an acknowledged action');
        $action = array_pop($this->sink->signals)->data;
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[1]);
        $client = new DeliveryTestClient($sockets[0]);
        try {
            $this->attachBrowser($client);
            $this->network->within('b', function () use ($action): void {
                new ActionReply(new UploadsAgent())->sendFail($action->acceptKey, $action->action, $action->requestId, 'Upload still in progress');
                self::assertTrue($this->network->server('b')->sendSignalToClientNode('a', $action->acceptKey, Hilos::$sr->getNextQueuedSignal()));
            });
            $this->network->run();
            $client->write();
            $wire = new PlainSocketTransport($sockets[1])->read(4096);
            self::assertStringContainsString(SignalConstants::ACTION_ERROR, $wire);
            self::assertStringContainsString('"requestId":"retry"', $wire);
            self::assertSame(0, $occupied->getValue($order));
            $this->sendBytes('old');
            $this->network->run();
            self::assertSame(['old'], $this->receivedBytes());
        } finally {
            $client->close();
            socket_close($sockets[1]);
        }
    }

    /** @param bool $deferred Whether the exact session ends at admission after the send has returned */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSessionDepartureDuringFileActionAdmissionAnswersOnce(bool $deferred): void
    {
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $held = $server->uploadSessionToNode('b');
        if ($deferred) {
            $this->openUpload(3, 3);
            $this->pipe->hold('b');
            $this->sendBytes('abc');
            $this->network->run();
            self::assertSame(['abc'], $this->receivedBytes());
            $this->consume(3);
        }
        $this->sendFileAction(new UploadCancelActionDTO('file'), 'at-admission', static function () use ($held): bool {
            $held->session->end(PeerSessionEndReason::Left);
            return true;
        });
        if ($deferred) {
            self::assertSame([], $this->browserActionErrors());
            $this->pipe->release('b');
        }
        $this->network->run();
        self::assertSame([['browser', HilosSignalConstants::HILOS_UPLOAD_CANCEL, 'at-admission']], $this->browserActionErrors());
        self::assertSame([], $this->sink->signals);
    }

    public function testOnlyTheEndOfTheSessionInterruptsTheBrowserAndReleasesBothWindows(): void
    {
        $this->openUpload(8, 8);
        $original = $this->network->server('a')->uploadSessionToNode('b');
        $this->pipe->hold('a');
        $this->sendBytes('lost');
        $this->network->run();
        $this->pipe->cut();
        $this->network->run();
        self::assertNull($original->writer());
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(8, $this->source->inspect()['usedBytes']);
        self::assertSame(8, $this->receiver->inspect()['usedBytes']);
        self::assertNull($this->router->getNextQueuedSignal());

        $this->network->outlast('a', 'b');
        $gone = $this->router->getNextQueuedSignal();
        self::assertSame(HilosSignalConstants::HILOS_UPLOAD_STATE, $gone?->signalName->getName());
        self::assertSame('browser', $gone->data->targetAcceptKey);
        self::assertEquals(UploadStateSignalData::gone('file'), $gone->data->data);
        $this->network->within('a', $this->source->afterDispatch(...));
        self::assertSame(0, $this->source->inspect()['usedBytes']);
        self::assertSame(8, $this->receiver->inspect()['usedBytes']);
        $this->network->outlast('b', 'a');
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);

        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($original, $this->network->server('a')->uploadSessionToNode('b'));
        self::assertSame([], $this->uploads($next, 'a'));
        self::assertSame([], $this->receivedBytes());
        self::assertNull($this->router->getNextQueuedSignal());
    }

    /**
     * @param bool $disconnected Whether an upload route lookup finds the expired session between writers
     * @param bool $entropy Whether the failed interruption must reach the node
     */
    #[TestWith([false, false], 'membership published during a new handshake')]
    #[TestWith([true, false], 'route lookup between writers')]
    #[TestWith([true, true], 'entropy refusal between writers')]
    public function testAnotherCallerFinishesOnlyTheEndedUploadSession(bool $disconnected, bool $entropy): void
    {
        $this->openUpload(4, 4);
        $server = $this->network->server('a');
        $held = $server->uploadSessionToNode('b');
        $failure = $entropy ? new RandomException('Entropy unavailable') : new PeerTransportException('Browser notification unavailable');
        $router = $this->createMock(SignalRouter::class);
        $router->expects(self::once())->method('queueGuardedSignal')->willThrowException($failure);
        $sink = $this->createMock(ContainedFailureSink::class);
        $sink->expects($entropy ? self::never() : self::once())->method('reportContainedFailure')->with(self::callback(
            static fn (ContainedFailure $report): bool => $report->unit === MasterFailureUnit::CONNECTION
                && $report->address === $server->getServerName() && $report->failure === $failure,
        ));
        $server->setContainedFailureSink($sink);
        if ($disconnected) {
            $this->pipe->cut();
            $this->network->run();
            self::assertNull($held->writer());
            $held->disconnectDeadline = 0.0;
            try {
                $this->network->within('a', static function () use ($router, $server): void {
                    Hilos::$sr = $router;
                    self::assertNull($server->uploadSessionToNode('b'));
                });
                self::assertFalse($entropy);
            } catch (RandomException $fatal) {
                self::assertSame($failure, $fatal);
            }
            self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        } else {
            $query = new PeerTopicResyncDTO(PeerTopicName::HostedAgents);
            $line = str_pad($query->toJson(), PeerSession::RESEND_LIMIT_BYTES);
            self::assertSame(PeerSendAdmission::Accepted, $held->session->send($line, $query->getType()));
            self::assertSame(PeerSendAdmission::Accepted, $held->session->send($line, $query->getType()));
            $this->network->addNode('c');
            $candidate = $this->network->link('c', 'a');
            [$dialer] = array_values($this->network->server('c')->getClients());
            $reader = array_find($server->getClients(), static fn ($link) => $link->getSocket() === $candidate->acceptorEnd());
            $dialer->write();
            $this->network->within('a', static function () use ($router, $reader): void {
                Hilos::$sr = $router;
                $reader->read();
            });
            self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
            self::assertSame($reader, $server->uploadSessionToNode('c')->writer());
            self::assertFalse($reader->shouldClose());
        }
        $this->network->run();
        self::assertContains('b', $this->network->membership('a')->left);
        self::assertSame([], $held->boundLinks());
        self::assertNull($held->uploadStream);
        self::assertSame(0, $this->source->inspect()['usedBytes']);
    }

    /**
     * @param UploadCancelActionDTO|UploadInitActionDTO $action Ordinary browser action for the uploads agent
     * @param string $requestId Original browser correlation
     * @param ?Closure(): bool $mayAdmit Local decision at the transport admission turn
     */
    private function sendFileAction(UploadCancelActionDTO|UploadInitActionDTO $action, string $requestId, ?Closure $mayAdmit = null): void
    {
        $name = $action->getAction();
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::ACTION), new SignalName($name),
            new WebSocketActionSignalDTO('browser', $name, $action->toArray(), $requestId));
        $server = $this->network->server('a');
        self::assertTrue($this->network->within('a', static fn () =>
            $server->sendSignalToNode('b', HilosAgentType::HILOS_UPLOADS, null, $signal, mayAdmit: $mayAdmit)));
    }

    /** @return list<array{string, string, string, ?string}> Replies received at the browser socket's node */
    private function dispatchReceiverReplies(): array
    {
        $replies = [];
        $sink = $this->createStub(ClientSignalSink::class);
        $sink->method('deliverSignalToClient')->willReturnCallback(static function (string $key, SignalDTO $signal) use (&$replies): void {
            $replies[] = [$key, $signal->signalName->getName(), $signal->data->data->action, $signal->data->data->requestId];
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $this->network->within('b', function (): void {
            $location = new ClusterClientLocation('b');
            $location->applySnapshot('a', ['browser']);
            Hilos::$cluster->registerClientLocation($location);
            $host = $this->createStub(SignalDispatchHost::class);
            $host->method('mayContinueSignalDispatch')->willReturn(true);
            $dispatcher = new SignalDispatcher($host);
            $workers = $this->createStub(WorkerServer::class);
            while ($dispatcher->hasRunnableSignalDispatch($workers)) {
                $dispatcher->dispatch($workers, null, null, null, $this->network->server('b'), false);
            }
        });
        $this->network->run();
        return $replies;
    }

    /** @return list<array{string, string, ?string}> Action refusals addressed to local browsers on the source node */
    private function browserActionErrors(): array
    {
        $replies = [];
        while (($signal = $this->router->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalConstants::ACTION_ERROR) {
                $replies[] = [$signal->data->targetAcceptKey, $signal->data->data->action, $signal->data->data->requestId];
            }
        }
        return $replies;
    }

    /**
     * @param int $bytes File declared by the browser
     * @param int $firstWindow Receiver capacity for its first grant
     */
    private function openUpload(int $bytes, int $firstWindow): void
    {
        $this->source->setTestLimit($bytes);
        $this->receiver->setTestLimit($firstWindow);
        foreach (['a', 'b'] as $node) {
            $this->network->within($node, static function () use ($bytes): void {
                new UploadsFeature()->mount(Hilos::$rt);
                $state = StateHilosUpload::create('browser', 'file', 'unit', null, 'a.bin', 'application/octet-stream', $bytes, 'unit', 1);
                RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData(StateHilosUpload::RT_COLLECTION, $state->getId(), $state->toArray()));
            });
        }
        $this->network->within('a', function () use ($bytes): void {
            $this->source->getUploadInput('browser');
            $this->source->requestCredit(new UploadCreditRequestSignalData('browser', 'file', $bytes));
        });
        $this->network->run();
        $this->network->within('a', $this->source->afterDispatch(...));
        $this->assertCredit($firstWindow);
        $this->network->run();
    }

    /** @param int $boundary Cumulative browser permission backed by both ledgers */
    private function assertCredit(int $boundary): void
    {
        $credit = $this->router->getNextQueuedSignal();
        self::assertSame(HilosSignalConstants::HILOS_UPLOAD_CREDIT, $credit?->signalName->getName());
        self::assertSame('browser', $credit->data->targetAcceptKey);
        self::assertEquals(new UploadCreditSignalData('file', $boundary), $credit->data->data);
    }

    /** @param string $bytes One browser message spending its published permission */
    private function sendBytes(string $bytes): void
    {
        $this->network->within('a', function () use ($bytes): void {
            $frame = new WebSocketFrameBinarySignalDTO('browser', "\x04file" . $bytes);
            $input = $this->source->getUploadInput('browser');
            $input->observe($frame->payload, strlen($frame->payload));
            $receipt = $input->finishMessage();
            self::assertNotNull($receipt);
            $this->source->onUploadFrameQueued($frame, $receipt);
            $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::FRAME_BINARY),
                new SignalName(SignalTypeConstants::FRAME_BINARY), $frame);
            self::assertTrue($this->network->server('a')->sendSignalToNode('b', HilosAgentType::HILOS_UPLOADS, null, $signal));
        });
    }

    /** @return list<string> Raw signed portions handed to the receiving agent sink */
    private function receivedBytes(): array
    {
        return array_map(static fn (SignalDTO $signal): string => UploadFrame::parse($signal->data->payload)->bytes, $this->sink->signals);
    }

    /** @param int $bytes Receiver debt that survives source acceptance until worker consumption */
    private function consume(int $bytes): void
    {
        self::assertSame($bytes, $this->receiver->inspect()['usedBytes']);
        $worker = $this->createStub(WorkerClient::class);
        $worker->method('isRegistered')->willReturn(true);
        $receipts = $this->network->within('b', fn () =>
            array_map(fn (SignalDTO $signal): string => $this->receiver->assignUploadFrame($signal->data, $worker), $this->sink->signals));
        $this->sink->signals = [];
        $this->network->within('b', fn () => $this->receiver->onUploadConsumed($worker, $receipts));
        self::assertSame(0, $this->receiver->inspect()['usedBytes']);
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection whose peer read the frames
     * @param string $node Sending endpoint
     * @return list<array<string, mixed>> Upload envelopes in wire order
     */
    private function uploads(ScriptedPeerPipe $pipe, string $node): array
    {
        $uploads = [];
        foreach ($pipe->deliveredFrames($node) as $line) {
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($data['uploadSeq'])) {
                $uploads[] = $data;
            }
        }
        return $uploads;
    }
    /** @param bool $cancel Whether this action cancels or replaces the open declaration */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFileActionsKeepTheRtMarkTheyTookWhileWaitingForAnUploadReceipt(bool $cancel): void
    {
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $this->openUpload(3, 3);
        $held = $server->uploadSessionToNode('b');
        $offset = count($this->pipe->deliveredFrames('a'));
        $this->pipe->hold('b');
        $this->sendBytes('abc');
        $this->network->run();
        self::assertSame(['abc'], $this->receivedBytes());
        $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'first', []), 'a');
        $action = $cancel ? new UploadCancelActionDTO('file') : new UploadInitActionDTO('unit', 'file', 'new.txt', 'text/plain', 4);
        $this->sendFileAction($action, 'waiting');
        $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'second', []), 'a');
        $this->pipe->release('b');
        $this->network->run();

        $marks = [];
        foreach (array_slice($this->pipe->deliveredFrames('a'), $offset) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerSignalDTO && $frame->signal->data instanceof WebSocketActionSignalDTO) {
                $marks[$frame->signal->data->requestId] = json_decode($line, true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_AFTER];
            }
        }
        self::assertSame(['waiting' => 1], $marks);
    }

}
