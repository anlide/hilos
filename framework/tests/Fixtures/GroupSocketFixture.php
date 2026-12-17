<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupOperationDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use PHPUnit\Framework\Assert;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

require_once dirname(__DIR__) . '/Unit/Socket/WebSocket/WebSocketClientDeliveryTest.php';

/** Standalone socket master with a real IPC parser and independently mounted membership router. */
final class GroupSocketFixture
{
    public readonly SignalRouter $router;

    private DaemonManager $master;

    private WebSocketServer $server;

    private WorkerClient $origin;

    private WorkerDaemonClient $ipc;

    /** @var array<string, array{WebSocketClient, Socket}> Live physical sockets */
    private array $sockets = [];

    private int $attempt = 0;

    public function __construct()
    {
        $workerRouter = Hilos::$sr;
        try {
            $this->master = new class extends DaemonManager {
                protected function createSignalRouter(): SignalRouter
                {
                    return new SignalRouter();
                }

                protected function createAgentManagerDaemon(): AgentManagerDaemon
                {
                    return new class extends AgentManagerDaemon {
                        protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
                        {
                            throw new AgentDaemonCreationFailedException('No agent startup in the socket fixture');
                        }
                    };
                }
            };
            $this->router = Hilos::$sr;
        } finally {
            Hilos::$sr = $workerRouter;
        }
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, new EventLoop());
        $this->server = new class ('127.0.0.1', 0) extends WebSocketServer {
            protected function onStart(): void
            {
            }

            protected function onCreateClient($socket): WebSocketClientInterface
            {
                return new DeliveryTestClient($socket);
            }
        };
        $workers = new class ($this->master->getAgentManagerDaemon()) extends WorkerServer {
            public function __construct(AgentManagerDaemon $agents)
            {
                new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $agents);
            }

            protected function onStart(): void
            {
            }
        };
        $this->master->registerServer($this->server);
        $this->master->registerServer($workers);
        [$daemon, $worker] = self::pair();
        $this->origin = new WorkerClient($daemon, $this->master->getAgentManagerDaemon(), $workers);
        $this->origin->setWorkerIndex(1);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($this->origin, true);
        $this->ipc = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($this->ipc, $worker);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($this->ipc, DaemonConnectionState::CONNECTED);
    }

    /** @param string $acceptKey Connection named by the fixture's runtime row */
    public function open(string $acceptKey): void
    {
        if (isset($this->sockets[$acceptKey])) {
            return;
        }
        [$local, $browser] = self::pair();
        $client = new DeliveryTestClient($local);
        $client->acceptKey = $acceptKey;
        new ReflectionProperty(WebSocketClient::class, 'handshakeCompleted')->setValue($client, true);
        new ReflectionMethod(WebSocketServer::class, 'addClient')->invoke($this->server, $client);
        $this->sockets[$acceptKey] = [$client, $browser];
    }

    public function close(): void
    {
        if (!isset($this->master)) {
            return;
        }

        $workerRouter = Hilos::$sr;
        $arena = RtRowArena::process();
        $arenaWake = new ReflectionProperty(RtRowArena::class, 'passWake');
        $nativeQueue = new ReflectionProperty(RtNativeRetirement::class, 'pending');
        $nativeWake = new ReflectionProperty(RtNativeRetirement::class, 'wake');
        $previousArenaWake = $arenaWake->getValue($arena);
        $previousNativeQueue = $nativeQueue->getValue();
        $previousNativeWake = $nativeWake->getValue();

        // Give teardown its own retirement queues and keep the caller's RT pass and backlog intact.
        $arena->bindPassWake(static function (): void {});
        $arena->openDoor();
        $nativeQueue->setValue(null, null);
        RtNativeRetirement::bindWake(null);
        try {
            Hilos::$sr = $this->router;
            $this->closeMaster();
        } finally {
            Hilos::$sr = $workerRouter;
            unset($this->origin, $this->ipc, $this->server, $this->master);
            try {
                gc_collect_cycles();
                while (RtNativeRetirement::hasPending() || $arena->retention()->pendingReleases > 0) {
                    RtNativeRetirement::advanceProcessShare(new RtWorkBudget());
                    gc_collect_cycles();
                }
            } finally {
                try {
                    $arena->closeDoor();
                } finally {
                    $arenaWake->setValue($arena, $previousArenaWake);
                    $nativeQueue->setValue(null, $previousNativeQueue);
                    $nativeWake->setValue(null, $previousNativeWake);
                }
            }
        }
    }

    /**
     * @param GroupOperationDispatch $work Original request taken from the worker queue
     * @return GroupOperationResultDTO Receipt parsed from the original IPC
     */
    public function apply(GroupOperationDispatch $work): GroupOperationResultDTO
    {
        $operation = $work->operation;
        $requestId = 'group-' . ++$this->attempt;
        $frame = $operation->kind === ConnectionsOrderKind::JoinGroup
            ? new WorkerGroupJoinDTO(new GroupJoinSignalData(
                $operation->group, $work->acceptKey, $operation->params, $operation->membershipGeneration, $requestId, $operation->family,
            ))
            : new WorkerGroupOperationDTO($requestId, $work->acceptKey, $operation);
        $this->exchange($frame);
        $receipt = $this->ipc->getNextMessage();
        Assert::assertInstanceOf(GroupOperationResultDTO::class, $receipt);
        Assert::assertSame($requestId, $receipt->requestId);
        Assert::assertNull($this->ipc->getNextMessage());
        return $receipt;
    }

    /** @param GroupLeaveAllSignalData $data Original cutoff taken from the worker queue */
    public function cutoff(GroupLeaveAllSignalData $data): void
    {
        $this->exchange(new WorkerGroupLeaveAllDTO($data));
        Assert::assertNull($this->ipc->getNextMessage());
    }

    /** @return list<SignalDTO> Worker queue in order, including the operations whose receipts it consumed */
    public function drain(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr?->takeNextQueuedSignal()) !== null) {
            $frames[] = $signal;
            if ($signal instanceof GroupOperationDispatch) {
                $receipt = $this->apply($signal);
                $signal->complete?->__invoke($receipt->groupResult, $receipt->groupOperationId);
            } elseif ($signal->data instanceof GroupLeaveAllSignalData) {
                $this->cutoff($signal->data);
            }
        }
        return $frames;
    }

    private function closeMaster(): void
    {
        try {
            foreach ($this->sockets as [$client, $browser]) {
                try {
                    $this->server->dropClient($client);
                } finally {
                    socket_close($browser);
                }
            }
            $this->origin->close();
        } finally {
            $this->sockets = [];
            try {
                $this->ipc->close();
            } finally {
                new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this->master);
            }
        }
    }

    /** @param WorkerGroupJoinDTO|WorkerGroupOperationDTO|WorkerGroupLeaveAllDTO $frame Worker frame to exchange */
    private function exchange(WorkerGroupJoinDTO|WorkerGroupOperationDTO|WorkerGroupLeaveAllDTO $frame): void
    {
        $workerRouter = Hilos::$sr;
        try {
            Hilos::$sr = $this->router;
            $this->ipc->send($frame);
            $this->ipc->write();
            $this->origin->read();
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
            do {
                $dispatch->invoke($this->master);
            } while ($runnable->invoke($this->master));
            $this->origin->write();
            $this->ipc->read();
        } finally {
            Hilos::$sr = $workerRouter;
        }
    }

    /** @return array{Socket, Socket} Nonblocking local transport and its peer */
    private static function pair(): array
    {
        $pair = [];
        Assert::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
        }
        return $pair;
    }
}
