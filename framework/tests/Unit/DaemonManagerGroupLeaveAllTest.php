<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Cluster\ClientMesh;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\ConnectionOrderWrite;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SubscriptionRegistry;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * The master's half of a change of person on a connection (HIL-1284).
 *
 * The leave is applied to the master's registry the moment the worker's frame arrives, as a join
 * is - so a join the same worker sends right after it survives. What is queued is only the
 * fan-out: every other worker of the node, never the sender, and every other node. A node that
 * receives the fan-out applies it to its registry and to all of its workers, and goes no further.
 */
final class DaemonManagerGroupLeaveAllTest extends TestCase
{
    private const string ACCEPT_KEY = 'ak-tab';
    private const string GROUP = 'hilos_notifications:7';
    private const string CARD_GROUP = 'hilos_data_export:9';

    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-group-leave-all-');
        Logger::setLogFile($this->logFile);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        unlink($this->logFile);
        Hilos::$sr = null;

        parent::tearDown();
    }

    public function testTheMasterDropsTheGroupsOnReceiptAndQueuesTheFanOutNamingTheSender(): void
    {
        $daemon = new GroupLeaveAllTestManager();
        $workers = $daemon->addWorkers(3);
        Hilos::$sr->subscribeToGroup(self::GROUP, $this->joinFrame(self::GROUP), 0);
        Hilos::$sr->subscribeToGroup('hilos_notifications:3', $this->joinFrame('hilos_notifications:3', 'ak-other'), 0);

        $workers->client(1)->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData([self::ACCEPT_KEY], throughMembershipGeneration: 0)));

        $this->assertNull(Hilos::$sr->groupSubscriptionName(self::ACCEPT_KEY, 'hilos_notifications'));
        $this->assertSame('hilos_notifications:3', Hilos::$sr->groupSubscriptionName('ak-other', 'hilos_notifications'));
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame(SignalTypeConstants::GROUP_LEAVE_ALL, $signal->signalType->getType());
        $this->assertInstanceOf(GroupLeaveAllSignalData::class, $signal->data);
        $this->assertSame([self::ACCEPT_KEY], $signal->data->acceptKeys);
        $this->assertSame(1, $signal->data->exceptWorkerIndex);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testTheFanOutReachesEveryOtherWorkerAndEveryNodeButNotTheSender(): void
    {
        $daemon = new GroupLeaveAllTestManager();
        $workers = $daemon->addWorkers(3);
        $workers->client(1)->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData([self::ACCEPT_KEY], throughMembershipGeneration: 0)));

        $daemon->dispatch();

        $frames = $workers->framesPerWorker();
        $this->assertSame([], $frames[1], 'the sender cleared its own mirror and may have joined again since');
        foreach ([0, 2] as $index) {
            $this->assertCount(1, $frames[$index]);
            $frame = WorkerDTO::factoryWorkerDTO($frames[$index][0]);
            $this->assertInstanceOf(WorkerGroupLeaveAllDTO::class, $frame);
            $this->assertSame([self::ACCEPT_KEY], $frame->data->acceptKeys);
            $this->assertNull($frame->data->exceptWorkerIndex);
        }
        $this->assertSame([[self::ACCEPT_KEY]], $daemon->announced);
    }

    /**
     * The block notice's export group joins right after the leave, from the same worker: the two
     * have to take effect in the order they were sent, and the fan-out must not undo the join.
     */
    public function testAJoinSentRightAfterTheLeaveSurvivesItAndItsFanOut(): void
    {
        $daemon = new GroupLeaveAllTestManager();
        $workers = $daemon->addWorkers(2);
        Hilos::$sr->subscribeToGroup(self::GROUP, $this->joinFrame(self::GROUP), 0);

        $workers->client(0)->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData([self::ACCEPT_KEY], throughMembershipGeneration: 0)));
        $workers->client(0)->receive(new WorkerGroupJoinDTO(new GroupJoinSignalData(self::CARD_GROUP, self::ACCEPT_KEY, membershipGeneration: 1)));
        $daemon->dispatch();

        $this->assertNull(Hilos::$sr->groupSubscriptionName(self::ACCEPT_KEY, 'hilos_notifications'));
        $this->assertSame(self::CARD_GROUP, Hilos::$sr->groupSubscriptionName(self::ACCEPT_KEY, 'hilos_data_export'));
    }

    public function testANodeReceivingTheFanOutDropsTheGroupsAndTellsEveryWorkerWithoutAnEcho(): void
    {
        $daemon = new GroupLeaveAllTestManager();
        $workers = $daemon->addWorkers(2);
        Hilos::$sr->subscribeToGroup(self::GROUP, $this->joinFrame(self::GROUP), 0);

        $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::LeaveGroups,
            self::ACCEPT_KEY, throughMembershipGeneration: 0);
        self::assertSame(ConnectionOrderResult::Deferred, $this->applyLeave($daemon, $order));
        self::assertSame(ConnectionOrderResult::Applied, $this->applyLeave($daemon, $order));

        $this->assertNull(Hilos::$sr->groupSubscriptionName(self::ACCEPT_KEY, 'hilos_notifications'));
        foreach ($workers->framesPerWorker() as $frames) {
            $this->assertCount(1, $frames);
            $frame = WorkerDTO::factoryWorkerDTO($frames[0]);
            $this->assertInstanceOf(WorkerGroupLeaveAllDTO::class, $frame);
            $this->assertSame([self::ACCEPT_KEY], $frame->data->acceptKeys);
        }
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->assertSame([], $daemon->announced);
    }

    public function testAnEmptyWorkerRosterStillDropsTheGroupsOfItsRegistry(): void
    {
        $daemon = new GroupLeaveAllTestManager();
        Hilos::$sr->subscribeToGroup(self::GROUP, $this->joinFrame(self::GROUP), 0);

        $order = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::LeaveGroups,
            self::ACCEPT_KEY, throughMembershipGeneration: 0);
        self::assertSame(ConnectionOrderResult::Deferred, $this->applyLeave($daemon, $order));
        self::assertSame(self::GROUP, Hilos::$sr->groupSubscriptionName(self::ACCEPT_KEY, 'hilos_notifications'));

        $daemon->addWorkers(0);
        self::assertSame(ConnectionOrderResult::Applied, $this->applyLeave($daemon, $order));

        $this->assertNull(Hilos::$sr->groupSubscriptionName(self::ACCEPT_KEY, 'hilos_notifications'));
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param GroupLeaveAllTestManager $daemon Master that holds the membership
     * @param ConnectionsOrder $order Group removal delivered to this master
     * @return ConnectionOrderResult Outcome of the delivery attempt
     */
    private function applyLeave(GroupLeaveAllTestManager $daemon, ConnectionsOrder $order): ConnectionOrderResult
    {
        $source = new ConnectionsApplied('node-b', 'remote-start', $order->id);
        $delivery = $daemon->applyConnectionOrder($order, $source, static fn (): bool => true);
        foreach ($delivery as $_) {
        }
        return $delivery->getReturn();
    }

    public function testTheTopicWaitsForTheOriginalWorkersLastByteAcrossPeerSessions(): void
    {
        $network = new ScriptedPeerNetwork();
        $rt = new BindUserGroupsRtContext();
        $rt->configure();
        $master = new SignalRouter();
        $network->addNode('issuer');
        $network->addNode('recipient', NodeRole::Slave, router: $master, rt: $rt);
        $source = 'connection-owner';
        $firstMirror = new SignalRouter();
        $secondMirror = new SignalRouter();
        $frame = new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData([self::ACCEPT_KEY], throughMembershipGeneration: 0));
        $line = $frame->toJson() . "\n";
        $first = new ScriptedPeerPipe('recipient', 'first-worker');
        $second = new ScriptedPeerPipe('recipient', 'second-worker', strlen($line) - 1);

        try {
            [$daemon, $workers] = $network->within('recipient', static function () use ($master): array {
                $daemon = new GroupLeaveAllTestManager();
                Hilos::$sr = $master;
                return [$daemon, $daemon->addWorkers(0)];
            });
            $network->registerMaster('recipient', $daemon);
            $workers->setAgentHoldWake($daemon->noteSignalWorkerFact(...));
            [$one, $two] = $network->within('recipient', static fn (): array => [
                $workers->attachScriptedWorker($first, 1),
                $workers->attachScriptedWorker($second, 2),
            ]);
            $network->within('recipient', static function () use ($daemon, $rt, $source): void {
                Hilos::$cluster->registerClientConnections(new ClusterClientLocation('recipient'));
                Hilos::$cluster->registerClientSignalSink($daemon);
                Hilos::$sr->subscribeToGroup(self::GROUP, new WebSocketGroupSubscribeSignalDTO(self::ACCEPT_KEY, self::GROUP), 0);
                RtTruthSourceRegistry::register(BindUserGroupsRtContext::connections, TruthSourceKeys::all(), $source);
                ExecutionContext::setCurrentAgentId($source);
                $rt->connectionsRegistry()->actions->register(self::ACCEPT_KEY, 7);
            });
            foreach ([$firstMirror, $secondMirror] as $mirror) {
                $mirror->subscribeToGroup(self::GROUP, new WebSocketGroupSubscribeSignalDTO(self::ACCEPT_KEY, self::GROUP), 0);
            }
            $network->within('issuer', static fn () => Hilos::$cluster->registerClientConnections(new ClusterClientLocation('issuer')));
            $peer = $network->link('issuer', 'recipient');
            $network->run();
            $network->within('issuer', static fn () => $network->server('issuer')->broadcastGroupLeaveAll([self::ACCEPT_KEY], 0));
            $network->run();

            $network->within('recipient', static function () use ($one, $two): void {
                $one->write();
                $two->write();
            });
            self::assertSame($line, $first->acceptorEnd()->read(strlen($line)));
            self::assertSame(substr($line, 0, -1), $second->acceptorEnd()->read(strlen($line)));
            self::assertSame([], $second->acceptorEnd()->deliveredFrames);
            $this->receiveWorkerLeave($first->acceptorEnd()->deliveredFrames[0], $firstMirror);
            self::assertNull($master->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            self::assertNull($firstMirror->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            self::assertSame(self::GROUP, $secondMirror->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            $network->run();
            self::assertSame([], $this->topicChanges($peer, 'recipient'));

            $network->within('recipient', static function () use ($rt, $source, $master, $secondMirror, $second, $two): void {
                Hilos::$sr = new SignalRouter();
                ExecutionContext::setCurrentAgentId($source);
                $rt->connectionsRegistry()[self::ACCEPT_KEY]->actions->bindUser(8);
                Hilos::$sr = $secondMirror;
                GroupMembership::join(self::ACCEPT_KEY, self::GROUP, new SignalSource(SignalSource::RT));
                $join = $secondMirror->getNextQueuedSignal()?->data;
                self::assertInstanceOf(GroupJoinSignalData::class, $join);
                self::assertSame(1, $join->membershipGeneration);
                Hilos::$sr = $master;
                $joinBytes = (new WorkerGroupJoinDTO($join))->toJson() . "\n";
                while ($joinBytes !== '') {
                    $written = $second->acceptorEnd()->write($joinBytes);
                    self::assertGreaterThan(0, $written);
                    $two->read();
                    $joinBytes = substr($joinBytes, $written);
                }
            });
            self::assertSame(self::GROUP, $master->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));

            $peer->cut();
            $network->run();
            $network->outlast('issuer', 'recipient');
            $fresh = $network->link('issuer', 'recipient');
            $network->run();
            $snapshot = $this->topicFrames($fresh, 'issuer')[0];
            self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
            self::assertCount(1, $snapshot->picture->orders);
            $id = $snapshot->picture->orders[0]->id;
            self::assertSame([], $this->topicChanges($fresh, 'recipient'));
            self::assertFalse($one->hasPendingWrite());

            $network->within('recipient', static fn () => $two->write());
            self::assertSame("\n", $second->acceptorEnd()->read(strlen($line)));
            self::assertSame([rtrim($line, "\n")], $first->acceptorEnd()->deliveredFrames);
            self::assertSame($first->acceptorEnd()->deliveredFrames, $second->acceptorEnd()->deliveredFrames);
            $this->receiveWorkerLeave($second->acceptorEnd()->deliveredFrames[0], $secondMirror);
            $network->run();

            $outcome = $this->topicChanges($fresh, 'recipient')[0];
            self::assertSame([$id], array_column($outcome->change->putApplied, 'id'));
            self::assertSame([$id], $this->topicChanges($fresh, 'issuer')[0]->change->removeOrders);

            $network->within('recipient', static function () use ($one, $first): void {
                foreach ([self::GROUP, self::CARD_GROUP] as $group) {
                    $oldJoin = new WorkerGroupJoinDTO(new GroupJoinSignalData($group, self::ACCEPT_KEY, membershipGeneration: 0));
                    $first->acceptorEnd()->write($oldJoin->toJson() . "\n");
                    $one->read();
                }
            });
            $registry = new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue($master);
            self::assertInstanceOf(SubscriptionRegistry::class, $registry);
            self::assertSame(1, $registry->groupMembershipGeneration(self::ACCEPT_KEY, self::GROUP));
            self::assertNull($master->groupSubscriptionName(self::ACCEPT_KEY, self::CARD_GROUP));
            self::assertSame(self::GROUP, $master->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            self::assertSame(self::GROUP, $secondMirror->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            self::assertNull($firstMirror->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            self::assertFalse($one->hasPendingWrite());
            self::assertFalse($two->hasPendingWrite());
        } finally {
            RtTruthSourceRegistry::unregisterAgent($source);
            ExecutionContext::setCurrentAgentId(null);
            $network->close();
        }
    }

    public function testTheTopicKeepsDebtWithoutThePortAndAppliesWithAnEmptyWorkerRoster(): void
    {
        $network = new ScriptedPeerNetwork();
        $router = new SignalRouter();
        $network->addNode('issuer');
        $network->addNode('recipient', NodeRole::Slave, router: $router);
        $router->subscribeToGroup(self::GROUP, $this->joinFrame(self::GROUP), 2);

        try {
            foreach (['issuer', 'recipient'] as $node) {
                $network->within($node, static function () use ($node, $network): void {
                    Hilos::$cluster->registerClientConnections(new ClusterClientLocation($node));
                    Hilos::$cluster->registerPeerSessionInspector($network->server($node));
                });
            }
            $peer = $network->link('issuer', 'recipient');
            $network->run();
            $network->within('issuer', static fn () => $network->server('issuer')->broadcastGroupLeaveAll([self::ACCEPT_KEY], 2));
            $network->run();

            $order = $this->topicChanges($peer, 'issuer')[0]->change->putOrders[0];
            self::assertSame([], $this->topicChanges($peer, 'recipient'));
            self::assertSame(self::GROUP, $router->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));

            $network->within('recipient', static function () use ($router): void {
                $daemon = new GroupLeaveAllTestManager();
                Hilos::$sr = $router;
                $daemon->addWorkers(0);
                Hilos::$cluster->registerClientSignalSink($daemon);
            });
            $network->run();

            self::assertNull($router->groupSubscriptionName(self::ACCEPT_KEY, self::GROUP));
            self::assertSame([$order->id], array_column($this->topicChanges($peer, 'recipient')[0]->change->putApplied, 'id'));
            self::assertSame([$order->id], $this->topicChanges($peer, 'issuer')[1]->change->removeOrders);
        } finally {
            $network->close();
        }
    }

    public function testAReplacementWorkerIndexCannotFinishTheOriginalLine(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $daemon = new GroupLeaveAllTestManager();
            $workers = $daemon->addWorkers(0);
            $frame = new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData([self::ACCEPT_KEY], throughMembershipGeneration: 2));
            $line = $frame->toJson() . "\n";
            $original = new ScriptedPeerPipe('recipient', 'original-worker', strlen($line) - 1);
            $one = $workers->attachScriptedWorker($original, 1);
            $order = new ConnectionsOrder(1, 'recipient', 'first-start', ConnectionsOrderKind::LeaveGroups, self::ACCEPT_KEY,
                throughMembershipGeneration: 2);
            $identity = new ConnectionsApplied('issuer', 'issuer-start', $order->id);
            $apply = static function () use ($daemon, $order, $identity): ConnectionOrderResult {
                $work = $daemon->applyConnectionOrder($order, $identity, static fn (): bool => true);
                iterator_to_array($work);
                return $work->getReturn();
            };

            self::assertSame(ConnectionOrderResult::Deferred, $apply());
            $one->write();
            self::assertSame(substr($line, 0, -1), $original->acceptorEnd()->read(strlen($line)));
            $original->cut();
            $one->markShouldClose();
            $replacement = new ScriptedPeerPipe('recipient', 'replacement-worker');
            $two = $workers->attachScriptedWorker($replacement, 1);
            self::assertSame(ConnectionOrderResult::Deferred, $apply());
            self::assertFalse($two->hasPendingWrite());

            new ReflectionProperty(AbstractServer::class, 'clientSocketDetacher')->setValue($workers, null);
            $workers->dropClient($one);
            self::assertSame(ConnectionOrderResult::Applied, $apply());
            self::assertFalse($two->hasPendingWrite());
            self::assertSame([], $original->acceptorEnd()->deliveredFrames);
        } finally {
            $network->close();
        }
    }

    private function receiveWorkerLeave(string $line, SignalRouter $mirror): void
    {
        $frame = WorkerDTO::factoryWorkerDTO($line);
        self::assertInstanceOf(WorkerGroupLeaveAllDTO::class, $frame);
        $previous = Hilos::$sr;
        Hilos::$sr = $mirror;
        try {
            $worker = new ReflectionClass(GroupAuthorityConsumer::class)->newInstanceWithoutConstructor();
            $worker->handleDaemonMessage($frame);
        } finally {
            Hilos::$sr = $previous;
        }
    }

    /** @return list<PeerTopicSnapshotDTO|PeerTopicChangeDTO> Browser connection state sent by one node */
    private function topicFrames(ScriptedPeerPipe $pipe, string $sender): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($sender)),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::BrowserConnections));
    }

    /** @return list<PeerTopicChangeDTO> Browser connection deltas sent by one node */
    private function topicChanges(ScriptedPeerPipe $pipe, string $sender): array
    {
        return array_values(array_filter(
            $this->topicFrames($pipe, $sender),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO,
        ));
    }

    /**
     * @param string $group Full group name
     * @param string $acceptKey Joining connection
     * @return WebSocketGroupSubscribeSignalDTO Join as the registry records it
     */
    private function joinFrame(string $group, string $acceptKey = self::ACCEPT_KEY): WebSocketGroupSubscribeSignalDTO
    {
        return new WebSocketGroupSubscribeSignalDTO(
            acceptKey: $acceptKey,
            group: $group,
            params: [],
        );
    }
}

/**
 * Daemon with socketless worker links that records what it announces to other nodes.
 */
final class GroupLeaveAllTestManager extends DaemonManager
{
    /** @var list<list<string>> Accept keys announced to the other nodes, once per announcement */
    public array $announced = [];

    /**
     * @param int $count Worker links to open
     * @return GroupLeaveAllTestWorkerServer Registered worker server
     */
    public function addWorkers(int $count): GroupLeaveAllTestWorkerServer
    {
        $server = new GroupLeaveAllTestWorkerServer();
        for ($index = 0; $index < $count; $index++) {
            $server->addWorker();
        }
        $this->registerServer($server);

        return $server;
    }

    /**
     * Runs the loop step that dispatches whatever is queued.
     */
    public function dispatch(): void
    {
        $drain = Closure::bind(
            static function (DaemonManager $daemon): void {
                $daemon->dispatchSignals();
            },
            null,
            DaemonManager::class,
        );

        $drain($this);
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new GroupLeaveAllTestAgentManagerDaemon();
    }

    /**
     * @param ?ClientMesh $mesh Peer server of this node, null in these cases
     * @param list<string> $acceptKeys Connections leaving every group
     */
    protected function announceGroupLeaveAllToPeers(?ClientMesh $mesh, array $acceptKeys, int $throughMembershipGeneration): void
    {
        $this->announced[] = $acceptKeys;
    }
}

/**
 * No agent starts in the leave-all tests.
 */
final class GroupLeaveAllTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type to start
     * @param ?string $agentIndex Agent index to start
     * @return AgentDaemonInterface Never returned
     * @throws AgentDaemonCreationFailedException Always
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('the leave-all test starts no agent');
    }
}

/**
 * Worker pool of socketless links that record each outgoing frame.
 */
final class GroupLeaveAllTestWorkerServer extends WorkerServer
{
    public function __construct()
    {
    }

    public function addWorker(): void
    {
        $client = new GroupLeaveAllTestWorkerClient();
        $client->setWorkerIndex(count($this->clients));
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue(
            $client,
            new GroupLeaveAllTestAgentManagerDaemon(),
        );
        $this->addClient($client);
    }

    public function attachScriptedWorker(ScriptedPeerPipe $pipe, int $index): WorkerClient
    {
        $end = $pipe->dialerEnd();
        $client = new WorkerClient($end, new GroupLeaveAllTestAgentManagerDaemon(), $this);
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $end);
        $client->setWorkerIndex($index);
        $this->addClient($client);
        return $client;
    }

    /**
     * @param int $index Worker index
     * @return GroupLeaveAllTestWorkerClient Link of that worker
     */
    public function client(int $index): GroupLeaveAllTestWorkerClient
    {
        $client = $this->clients[$index];
        assert($client instanceof GroupLeaveAllTestWorkerClient);

        return $client;
    }

    /**
     * @return list<list<string>> Frames by worker
     */
    public function framesPerWorker(): array
    {
        $frames = [];
        foreach ($this->clients as $client) {
            assert($client instanceof GroupLeaveAllTestWorkerClient);
            $frames[] = $client->frames;
        }

        return $frames;
    }

    protected function onStart(): void
    {
    }
}

/**
 * Socketless worker link: frames from the worker are fed through the ordinary parser, frames to it are recorded.
 */
final class GroupLeaveAllTestWorkerClient extends WorkerClient
{
    /** @var list<string> Frames written to this worker */
    public array $frames = [];

    public function __construct()
    {
    }

    /**
     * @param WorkerDTO $frame Frame the worker sent
     * @throws InvalidFormatException When the frame cannot be decoded
     * @throws InvalidArgumentException When handling the frame cannot name a queued signal
     * @throws AgentDaemonCreationFailedException When handling the frame cannot create an agent
     * @throws HilosException When the buffered frame refuses to become a DTO
     */
    public function receive(WorkerDTO $frame): void
    {
        $this->readBuffer .= $frame->toJson() . "\n";
        $this->processReadBuffer();
    }

    /**
     * @param string $message Frame sent to this worker
     */
    public function send(string $message): void
    {
        $this->frames[] = $message;
    }

    /**
     * @param string $message Group removal written to this worker
     * @param ?Closure(): bool $inTurn Authority guard for ordered reassessments
     * @return ConnectionOrderWrite Completed write to this recording connection
     */
    public function sendConnectionOrder(string $message, ?Closure $inTurn = null): ConnectionOrderWrite
    {
        $this->send($message);
        $receipt = new ConnectionOrderWrite();
        $receipt->complete();
        return $receipt;
    }
}
