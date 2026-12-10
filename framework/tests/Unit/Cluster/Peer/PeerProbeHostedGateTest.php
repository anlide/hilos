<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Probe\ProbeHostedGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class PeerProbeHostedGateTest extends TestCase
{
    private const string TOKEN = 'hosted-gap';
    private const string SOURCE = 'a';
    private const string READER = 'b';
    private const string OTHER_SOURCE = 'c';
    private const PeerTopicName HOSTED = PeerTopicName::HostedAgents;
    private const PeerTopicName VIEW = PeerTopicName::PlacementView;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private ?ScriptedPeerPipe $otherPipe = null;
    private ProbeHostedGate $gate;
    private float $now;

    /** @var array<string, EventLoop> Manually pumped peer loops */
    private array $loops = [];

    /** @var array<string, PeerPlacementTopic> Hosted topic at each source */
    private array $hosted = [];

    /** @var list<array{int, bool}> Version and freshness observed by the reader for the chosen source */
    private array $observations = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        foreach ([self::SOURCE, self::READER, self::OTHER_SOURCE] as $node) {
            $this->network->addNode($node);
            $this->loops[$node] = new EventLoop();
            $server = $this->network->server($node);
            $this->network->within($node, fn () => $server->attachEventLoop($this->loops[$node]));
            $this->hosted[$node] = $server->registerPlacementTopic(
                self::HOSTED,
                new HostedAgentsPicture([], null),
                function (PeerNodeSession $source, ?HostedAgentsPicture $picture, int $version) use ($node): void {
                    if ($node === self::READER && $source->nodeId === self::SOURCE) {
                        $this->observations[] = [$version, $picture !== null];
                    }
                },
            );
        }

        $reader = $this->network->server(self::READER);
        $this->now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->gate = new ProbeHostedGate(
            new ReflectionMethod($reader, 'hostedGateSession')->getClosure($reader),
            fn (): float => $this->now,
        );
        new ReflectionProperty(PeerServer::class, 'probeHostedGate')->setValue($reader, $this->gate);
        $this->gate->bind($this->loops[self::READER]);
        $this->pipe = $this->network->link(self::SOURCE, self::READER);
        $this->settle();
    }

    protected function tearDown(): void
    {
        foreach ($this->loops as $node => $loop) {
            $this->network->within($node, $this->network->server($node)->detachEventLoop(...));
            $loop->close();
        }
        $this->network->close();
    }

    public function testTheNextRealVersionMakesThePreviouslyFreshHostedCopyStale(): void
    {
        $session = $this->session();
        self::assertSame([
            'phase' => 'idle', ClusterCommandConstants::FIELD_NODE_ID => self::SOURCE, ProbeHostedGate::FIELD_TOKEN => null,
            ClusterCommandConstants::FIELD_SESSION_ID => $session->id, 'remoteStart' => $session->remoteStart, 'fresh' => true,
        ], $this->command('status')->payload);
        self::assertSame('armed', $this->command('arm')->payload['phase']);

        $before = $session->session->receivedThrough();
        $this->publish(self::SOURCE, 'first');
        self::assertGreaterThan($before, $session->session->receivedThrough());
        self::assertSame([[1, true]], $this->observations);
        self::assertSame('armed', $this->command('status')->payload['phase']);
        self::assertTrue($this->command('status')->payload['fresh']);

        $this->publish(self::SOURCE, 'second');
        self::assertSame([[1, true], [1, false]], $this->observations);
        self::assertSame('held', $this->command('status')->payload['phase']);
        self::assertFalse($this->command('status')->payload['fresh']);
        self::assertNull($this->network->server(self::READER)->freshPlacementTopicPicture($session, self::HOSTED));
        self::assertCount(1, $this->wireFrames(self::READER, PeerTopicResyncDTO::MESSAGE_TYPE));
        $snapshots = $this->wireFrames(self::SOURCE, PeerTopicSnapshotDTO::MESSAGE_TYPE);
        self::assertContains(3, array_column($snapshots, PeerTopicSnapshotDTO::FIELD_VERSION));
    }

    public function testAnotherTopicAnotherSourceAndHeartbeatPassDuringTheHold(): void
    {
        $source = $this->network->server(self::SOURCE);
        $reader = $this->network->server(self::READER);
        $view = $source->registerPlacementTopic(self::VIEW, new PlacementViewPicture(null), static function (): void {});
        $reader->registerPlacementTopic(self::VIEW, new PlacementViewPicture(null), static function (): void {});
        $sourceSession = $source->workingFreezeSession(self::READER);
        $this->network->within(self::SOURCE, static fn () => $source->startPlacementTopic($sourceSession, self::VIEW));
        $this->otherPipe = $this->network->link(self::OTHER_SOURCE, self::READER);
        $this->settle();
        self::assertTrue($this->command('arm')->isOk());
        $this->publish(self::SOURCE, 'first');
        $this->publish(self::SOURCE, 'second');

        $nextView = new PlacementViewPicture(new PlacementView(
            self::SOURCE, [], new PlacementSnapshot(self::SOURCE, 1, 2, []),
        ));
        $this->network->within(self::SOURCE, static fn () => $view->publish(new PlacementViewChange($nextView)));
        $heartbeat = new PeerHeartbeatDTO(1, self::SOURCE, true);
        $this->network->within(self::SOURCE, static function () use ($sourceSession, $heartbeat): void {
            $sourceSession->writer()->sendFrame($heartbeat);
            $sourceSession->writer()->sendFrame(new PeerPingDTO(self::TOKEN));
        });
        $this->publish(self::OTHER_SOURCE, 'independent');

        self::assertEquals($nextView, $reader->freshPlacementTopicPicture($this->session(), self::VIEW));
        self::assertSame('independent', $reader->freshPlacementTopicPicture($this->session(self::OTHER_SOURCE), self::HOSTED)->agents[0]->agentIndex);
        self::assertCount(1, $this->wireFrames(self::SOURCE, PeerHeartbeatDTO::MESSAGE_TYPE));
        self::assertSame(self::TOKEN, $this->wireFrames(self::READER, PeerPongDTO::MESSAGE_TYPE)[0][PeerPongDTO::FIELD_NONCE]);
        self::assertSame('held', $this->command('status')->payload['phase']);
    }

    /** @param bool $observedGap Whether the reader already lost freshness and its first repair snapshot */
    #[TestWith([false], 'release after the first missed publication')]
    #[TestWith([true], 'release after the normal gap and suppressed repair')]
    public function testReleaseRepairsTheSameSessionWithoutAnotherPublication(bool $observedGap): void
    {
        $session = $this->session();
        $writer = $session->writer();
        self::assertTrue($this->command('arm')->isOk());
        $this->publish(self::SOURCE, 'first');
        if ($observedGap) {
            $this->publish(self::SOURCE, 'second');
            $this->publish(self::SOURCE, 'third');
        }
        self::assertCount((int)$observedGap, $this->wireFrames(self::READER, PeerTopicResyncDTO::MESSAGE_TYPE));

        $release = $this->command('release')->payload;
        self::assertSame('released', $release['phase']);
        self::assertSame(self::TOKEN, $release[ProbeHostedGate::FIELD_TOKEN]);
        self::assertFalse($release['fresh']);
        $this->settle();

        self::assertSame($session, $this->session());
        self::assertSame($writer, $session->writer());
        self::assertSame($session->remoteStart, $release['remoteStart']);
        self::assertSame($session->id, $release[ClusterCommandConstants::FIELD_SESSION_ID]);
        self::assertCount($observedGap ? 2 : 1, $this->wireFrames(self::READER, PeerTopicResyncDTO::MESSAGE_TYPE));
        self::assertSame($observedGap ? ['first', 'second', 'third'] : ['first'], $this->hostedIndexes());
        self::assertSame('released', $this->command('status')->payload['phase']);
        self::assertTrue($this->command('status')->payload['fresh']);
    }

    public function testSessionReplacementCancelDeadlineAndDetachClearTheSlot(): void
    {
        $old = $this->session();
        $sender = $this->network->server(self::SOURCE)->workingFreezeSession(self::READER);
        self::assertTrue($this->command('arm')->isOk());
        $this->publish(self::SOURCE, 'first');
        $this->pipe->cut();
        $this->network->within(self::READER, static fn () => $old->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->within(self::SOURCE, static fn () => $sender->session->end(PeerSessionEndReason::PeerEnded));
        $this->settle();
        self::assertSame([
            'phase' => 'idle', ClusterCommandConstants::FIELD_NODE_ID => null, ProbeHostedGate::FIELD_TOKEN => null,
            ClusterCommandConstants::FIELD_SESSION_ID => null, 'remoteStart' => null, 'fresh' => false,
        ], $this->command('status')->payload);
        $this->pipe = $this->network->link(self::SOURCE, self::READER);
        $this->settle();
        self::assertNotSame($old, $this->session());
        self::assertSame($old->remoteStart, $this->session()->remoteStart);
        self::assertFalse($this->command('release')->isOk());
        self::assertSame(['first'], $this->hostedIndexes());

        $nextToken = 'new-session';
        self::assertTrue($this->command('arm', $nextToken)->isOk());
        self::assertFalse($this->command('cancel')->isOk());
        self::assertFalse($this->command('release')->isOk());
        $this->publish(self::SOURCE, 'second');
        self::assertSame('idle', $this->command('cancel', $nextToken)->payload['phase']);
        $this->settle();
        self::assertSame(['first', 'second'], $this->hostedIndexes());

        self::assertTrue($this->command('arm', $nextToken)->isOk());
        $this->publish(self::SOURCE, 'third');
        // Move the existing native deadline into the past and let its owner run without a command.
        $timer = new ReflectionProperty(ProbeHostedGate::class, 'timer')->getValue($this->gate);
        self::assertInstanceOf(EventLoopTimer::class, $timer);
        $timer->armAt($this->now - 1.0);
        $this->settle();
        self::assertSame(['first', 'second', 'third'], $this->hostedIndexes());
        self::assertSame('idle', $this->command('status', $nextToken)->payload['phase']);

        self::assertTrue($this->command('arm', $nextToken)->isOk());
        $this->publish(self::SOURCE, 'fourth');
        $server = $this->network->server(self::READER);
        $this->network->within(self::READER, $server->detachEventLoop(...));
        self::assertSame('idle', $this->command('status', $nextToken)->payload['phase']);
        self::assertFalse($this->command('arm', $nextToken)->isOk());
        $this->network->within(self::READER, fn () => $server->attachEventLoop($this->loops[self::READER]));
        $this->settle();
        self::assertSame(['first', 'second', 'third', 'fourth'], $this->hostedIndexes());
    }

    /** @param ?Closure(): bool $completed Publication boundary that must be reached before quiescence */
    private function settle(?Closure $completed = null): void
    {
        for ($turn = 0; $turn < 64; ++$turn) {
            $this->network->run();
            foreach ($this->loops as $node => $loop) {
                $this->network->within($node, $loop->tick(...));
            }
            $this->network->run();
            if (($completed === null || $completed())
                && !array_any($this->loops, static fn (EventLoop $loop): bool => $loop->hasReadyWork())) {
                return;
            }
        }
        self::fail('Peer topic and event work did not settle');
    }

    private function command(string $operation, string $token = self::TOKEN): CommandReplyDTO
    {
        return $this->network->within(self::READER, fn (): CommandReplyDTO => $this->gate->answer(new CommandRequestDTO(
            'gate-command', CliCommands::CLUSTER_TEST_HOSTED_GATE, [
                ProbeHostedGate::FIELD_OPERATION => $operation,
                ClusterCommandConstants::FIELD_NODE_ID => self::SOURCE,
                ProbeHostedGate::FIELD_TOKEN => $token,
            ],
        )));
    }

    private function publish(string $source, string $index): void
    {
        $change = new HostedAgentsChange(new PeerPlacedAgentEntry('probe', $index));
        $frame = $this->network->within($source, fn () => $this->hosted[$source]->publish($change, [$change->agentKey()]));
        $session = $this->session($source);
        $this->settle(function () use ($source, $frame, $session): bool {
            foreach ($this->wireFrames($source, PeerTopicChangeDTO::MESSAGE_TYPE) as $wire) {
                if ($wire[PeerTopicChangeDTO::FIELD_TOPIC] === self::HOSTED->value && $wire[PeerTopicChangeDTO::FIELD_VERSION] === $frame->version) {
                    return $session->session->receivedThrough() >= $wire[PeerSessionWire::FIELD_SEQUENCE];
                }
            }
            return false;
        });
    }

    private function session(string $source = self::SOURCE): PeerNodeSession
    {
        $session = $this->network->server(self::READER)->workingFreezeSession($source);
        self::assertNotNull($session);
        return $session;
    }

    /** @return list<?string> Agent indexes in the reader's usable copy */
    private function hostedIndexes(): array
    {
        $picture = $this->network->server(self::READER)->freshPlacementTopicPicture($this->session(), self::HOSTED);
        self::assertInstanceOf(HostedAgentsPicture::class, $picture);
        return array_column($picture->agents, 'agentIndex');
    }

    /** @return list<array<string, mixed>> Delivered wire frames of the given type */
    private function wireFrames(string $from, string $type): array
    {
        $frames = [];
        $pipe = $from === self::OTHER_SOURCE ? $this->otherPipe : $this->pipe;
        foreach ($pipe->deliveredFrames($from) as $line) {
            if (ScriptedPeerTransport::frameType($line) === $type) {
                $frames[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        return $frames;
    }
}
