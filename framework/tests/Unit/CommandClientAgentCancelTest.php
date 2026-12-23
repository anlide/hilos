<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\StandaloneLeadership;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Socket;

/**
 * Exercises the master's direct reply to test:cluster:agent:cancel over a real placement coordinator.
 *
 * The cancellation itself is the coordinator's and is covered by ClusterPlacementCancellationTest.
 * What is checked here is which placement the command reaches, what it answers and when it refuses.
 */
final class CommandClientAgentCancelTest extends TestCase
{
    private const string SELF = 'node-a';
    private const string HOST = 'node-b';
    private const string TYPE = 'render';
    private const string INDEX = '7';

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private ClusterContext $cluster;

    private FakePlacementMesh $mesh;

    private ClusterPlacement $placement;

    private string|false $previousAppEnv = false;

    private string|false $previousClusterEnabled = false;

    private string|false $previousReadBufferSize = false;

    /** @var list<Socket> Sockets backing the command parser */
    private array $sockets = [];

    /** @return array<string, array{array<string, mixed>, string}> Unusable request and its refusal */
    public static function invalidRequests(): array
    {
        return [
            'type omitted' => [[CommandConstants::FIELD_AGENT_INDEX => self::INDEX], 'Missing agentType'],
            'type empty' => [
                [CommandConstants::FIELD_AGENT_TYPE => '', CommandConstants::FIELD_AGENT_INDEX => self::INDEX],
                'Missing agentType',
            ],
            'type not a string' => [
                [CommandConstants::FIELD_AGENT_TYPE => 7, CommandConstants::FIELD_AGENT_INDEX => self::INDEX],
                'Missing agentType',
            ],
            'index empty' => [
                [CommandConstants::FIELD_AGENT_TYPE => self::TYPE, CommandConstants::FIELD_AGENT_INDEX => ''],
                'agentIndex must be a non-empty string',
            ],
            'index not a string' => [
                [CommandConstants::FIELD_AGENT_TYPE => self::TYPE, CommandConstants::FIELD_AGENT_INDEX => 7],
                'agentIndex must be a non-empty string',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload Request that names no usable agent
     * @param string $message Refusal naming the unusable field
     */
    #[DataProvider('invalidRequests')]
    public function testAnUnusableRequestIsRefusedAndCancelsNothing(array $payload, string $message): void
    {
        $this->lead();
        $running = $this->start(self::INDEX);

        $this->assertRefused($message, $this->ask($payload));

        self::assertSame($running, $this->placement->registry()->get('render:7'));
        self::assertSame([], $this->mesh->sent);
    }

    /** @param bool $hasClusterContext Whether the daemon has a cluster context without a coordinator */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testANodeWithoutACoordinatorRefuses(bool $hasClusterContext): void
    {
        Hilos::$cluster = $hasClusterContext ? $this->cluster : null;

        $this->assertRefused('No placement coordinator on this node', $this->cancel(self::INDEX));
    }

    /** The node knows the placement and still does not answer for the leader. */
    public function testANodeThatDoesNotLeadRefusesAndCancelsNothing(): void
    {
        $this->placement->registry()->put(
            $known = new PlacementRecord(self::TYPE, self::INDEX, self::HOST, PlacementState::Started),
        );
        $this->cluster->registerPlacement($this->placement);

        $this->assertRefused('Not the leader', $this->cancel(self::INDEX));

        self::assertSame($known, $this->placement->registry()->get('render:7'));
        self::assertSame([], $this->mesh->sent);
    }

    /** Another index of the same type is somebody else's placement. */
    public function testAnUnknownAgentIsRefusedAndItsNeighborKeepsRunning(): void
    {
        $this->lead();
        $neighbor = $this->start('8');

        $this->assertRefused('No placement to cancel', $this->cancel(self::INDEX));

        self::assertNull($this->placement->registry()->get('render:7'));
        self::assertSame($neighbor, $this->placement->registry()->get('render:8'));
        self::assertSame([], $this->mesh->sent);
    }

    /**
     * @param ?string $agentIndex Index the request names, or null for a singleton agent
     * @param string $agentId Address of the canceled placement
     */
    #[TestWith([self::INDEX, 'render:7'])]
    #[TestWith([null, 'render'])]
    public function testARunningAgentIsStoppedOnItsNodeAndTheReplyNamesIt(?string $agentIndex, string $agentId): void
    {
        $this->lead();
        $running = $this->start($agentIndex);
        $neighbor = $this->start('8');

        $reply = $this->cancel($agentIndex);

        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame([
            CommandConstants::FIELD_AGENT_TYPE => self::TYPE,
            CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
            CommandConstants::FIELD_NODE_ID => self::HOST,
        ], $reply->payload);
        self::assertEquals(
            new PlacementRecord(self::TYPE, $agentIndex, self::HOST, PlacementState::Stopped, placementId: $running->placementId),
            $this->placement->registry()->get($agentId),
        );
        self::assertCount(1, $this->mesh->sent);
        [$nodeId, $stop] = $this->mesh->sent[0];
        self::assertSame(self::HOST, $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame($agentIndex, $stop->agentIndex);
        self::assertSame($neighbor, $this->placement->registry()->get('render:8'));
    }

    /** A request that still waits runs nowhere, so there is nobody to send a stop to. */
    public function testAWaitingRequestIsCanceledWithoutAStopFrame(): void
    {
        $this->lead();
        $this->placement->registry()->put(new PlacementRecord(
            self::TYPE, self::INDEX, null, PlacementState::Unplaced, 'no room', [PlacementRefusal::noOnlineNodes()],
        ));

        $reply = $this->cancel(self::INDEX);

        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame([
            CommandConstants::FIELD_AGENT_TYPE => self::TYPE,
            CommandConstants::FIELD_AGENT_INDEX => self::INDEX,
            CommandConstants::FIELD_NODE_ID => null,
        ], $reply->payload);
        self::assertEquals(
            new PlacementRecord(self::TYPE, self::INDEX, null, PlacementState::Stopped),
            $this->placement->registry()->get('render:7'),
        );
        self::assertSame([], $this->mesh->sent);
    }

    /** The coordinator's ports may raise anything, and the master answers it instead of falling. */
    public function testAFailedStopPortIsReturnedAsAnErrorAfterTheCancellation(): void
    {
        $this->lead();
        $this->start(self::INDEX);
        $this->mesh->whenPositioned = static function (): void {
            throw new RuntimeException('Stop port unavailable');
        };

        $this->assertRefused('Stop port unavailable', $this->cancel(self::INDEX));

        self::assertSame(PlacementState::Stopped, $this->placement->registry()->get('render:7')?->state);
    }

    /** Prepares an admitted command environment on a clustered node that does not lead yet. */
    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousClusterEnabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        $this->previousReadBufferSize = getenv('SOCKET_READ_BUFFER_SIZE');
        putenv('APP_ENV=test');
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        Hilos::$env = new EnvAccessor();
        $this->cluster = new ClusterContext();
        Hilos::$cluster = $this->cluster;
        $this->mesh = new FakePlacementMesh(
            [self::SELF => ['slots=10'], self::HOST => ['slots=10']],
            linked: [self::HOST],
            online: [self::SELF, self::HOST],
        );
        $this->placement = new ClusterPlacement(self::SELF, $this->mesh, new FakePlacementExecutor());
    }

    /** Releases the socket pair and restores the process environment. */
    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }

        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
        $this->previousClusterEnabled === false
            ? putenv(EnvConstants::CLUSTER_ENABLED->name)
            : putenv(EnvConstants::CLUSTER_ENABLED->name . '=' . $this->previousClusterEnabled);
        $this->previousReadBufferSize === false
            ? putenv('SOCKET_READ_BUFFER_SIZE')
            : putenv('SOCKET_READ_BUFFER_SIZE=' . $this->previousReadBufferSize);
    }

    /** Makes this node the leader whose coordinator the command finds. */
    private function lead(): void
    {
        $this->cluster->registerLeadership(new StandaloneLeadership());
        $this->cluster->registerPlacement($this->placement);
        PlacementTopicsFixture::forPlacement($this->placement);
        $this->placement->onBecameLeader(1000.0);
    }

    /**
     * @param ?string $agentIndex Index to place, or null for a singleton agent
     * @return PlacementRecord Record of the agent its remote host has confirmed running
     */
    private function start(?string $agentIndex): PlacementRecord
    {
        $this->placement->placeAgentOnNode(self::TYPE, $agentIndex, self::HOST);
        FakePlacementMesh::status($this->placement, self::HOST, PeerAgentStatusDTO::started(self::TYPE, $agentIndex, 1));
        $this->mesh->sent = [];
        $record = $this->placement->registry()->get($agentIndex === null ? self::TYPE : self::TYPE . ':' . $agentIndex);
        self::assertSame(PlacementState::Started, $record?->state);
        self::assertSame(self::HOST, $record->nodeId);

        return $record;
    }

    /** @param string $message Exact refusal expected in the reply */
    private function assertRefused(string $message, CommandReplyDTO $reply): void
    {
        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame($message, $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    /**
     * @param ?string $agentIndex Index to cancel, or null for a singleton agent
     * @return CommandReplyDTO Correlated master reply
     */
    private function cancel(?string $agentIndex): CommandReplyDTO
    {
        return $this->ask([
            CommandConstants::FIELD_AGENT_TYPE => self::TYPE,
            CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
        ]);
    }

    /**
     * @param array<string, mixed> $payload Request payload
     * @return CommandReplyDTO Correlated master reply
     */
    private function ask(array $payload): CommandReplyDTO
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $this->sockets));
        $client = new AgentCancelTestCommandClient($this->sockets[0], new CommandServer('127.0.0.1', 0));
        $request = new CommandRequestDTO('corr-agent-cancel', CliCommands::CLUSTER_TEST_AGENT_CANCEL, $payload);

        $reply = $client->answer($request);

        self::assertSame($request->correlationId, $reply->correlationId);

        return $reply;
    }
}

/** Exposes the buffered command round-trip without running a daemon loop. */
final class AgentCancelTestCommandClient extends CommandClient
{
    /**
     * @param CommandRequestDTO $request Request passed through the command parser
     * @return CommandReplyDTO Reply queued by the master
     */
    public function answer(CommandRequestDTO $request): CommandReplyDTO
    {
        $this->readBuffer .= $request->toJson() . "\n";
        $this->processReadBuffer();

        return CommandReplyDTO::fromJson($this->writeBuffer);
    }
}
