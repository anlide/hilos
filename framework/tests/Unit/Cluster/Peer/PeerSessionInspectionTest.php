<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Hilos;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Drive the command port at the two ends of a scripted peer connection. */
final class PeerSessionInspectionTest extends TestCase
{
    private ScriptedPeerNetwork $network;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    /**
     * @param string $cutAt Node asking for its working link to be closed
     * @param string $peer Other end of that link
     */
    #[TestWith(['a', 'b'], 'dialer cuts')]
    #[TestWith(['b', 'a'], 'acceptor cuts')]
    public function testCutResumesTheSessionAndDeliversOutstandingFramesOnce(string $cutAt, string $peer): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $sender = $this->network->server('a');
        $receiver = $this->network->server('b');
        $before = $this->liveRow($sender);
        $sessionId = $before[ClusterCommandConstants::FIELD_SESSION_ID];
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $sessionId);
        self::assertSame('b', $before[ClusterCommandConstants::FIELD_NODE_ID]);
        self::assertTrue($before[ClusterCommandConstants::FIELD_SESSION_LINKED]);
        self::assertNull($before[ClusterCommandConstants::FIELD_SESSION_END_REASON]);
        self::assertSame($sessionId, $this->liveRow($receiver)[ClusterCommandConstants::FIELD_SESSION_ID]);

        $coordinator = $this->followLeader($sender);
        $this->network->run();
        $delivered = [];
        $sink = $this->createStub(DbSyncSink::class);
        $sink->method('applyRemoteDbSync')->willReturnCallback(
            static function (string $node, string $type, SignalDTO $signal) use (&$delivered): void {
                $delivered[] = $signal->data->idString;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
        $first->hold('a');
        $bytesBeforeSend = $first->movedBytes();
        $ids = ['one', 'two'];
        $beforeDbSync = $this->liveRow($sender);
        self::assertSame(
            $beforeDbSync[ClusterCommandConstants::FIELD_SESSION_SENT],
            $beforeDbSync[ClusterCommandConstants::FIELD_SESSION_ACKNOWLEDGED],
        );
        $this->network->within('a', static function () use ($sender, $ids): void {
            foreach ($ids as $id) {
                self::assertTrue($sender->sendToNode('b', new PeerDbSyncDTO('a', SignalTypeConstants::DB_SYNC_UPDATED, new SignalDTO(
                    new SignalSource(SignalSource::DAEMON),
                    new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
                    new SignalName(SignalConstants::DB_SYNC_UPDATED),
                    new DbSyncUpdatedSignalData('settings', $id, ['value' => 1]),
                ))));
            }
        });
        $this->network->run();
        $outstanding = $this->liveRow($sender);
        self::assertGreaterThan($bytesBeforeSend, $first->movedBytes());
        self::assertSame(
            $beforeDbSync[ClusterCommandConstants::FIELD_SESSION_SENT] + count($ids),
            $outstanding[ClusterCommandConstants::FIELD_SESSION_SENT],
        );
        self::assertSame(
            $beforeDbSync[ClusterCommandConstants::FIELD_SESSION_ACKNOWLEDGED],
            $outstanding[ClusterCommandConstants::FIELD_SESSION_ACKNOWLEDGED],
        );
        self::assertSame([], $delivered);

        $log = tempnam(sys_get_temp_dir(), 'peer-session-inspection');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $server = $this->network->server($cutAt);
            self::assertSame($sessionId, $this->network->within($cutAt, static fn () => $server->cutPeerLink($peer)));
            self::assertNull($this->network->within($cutAt, static fn () => $server->cutPeerLink($peer)));
            self::assertTrue($this->liveRow($server)[ClusterCommandConstants::FIELD_SESSION_LINKED]);
            $this->network->run();
            self::assertTrue($first->isCut());
            self::assertFalse($this->liveRow($sender)[ClusterCommandConstants::FIELD_SESSION_LINKED]);
            self::assertFalse($this->liveRow($receiver)[ClusterCommandConstants::FIELD_SESSION_LINKED]);
            self::assertNull($server->cutPeerLink($peer));

            $second = $this->network->link('a', 'b');
            $this->network->run();
            self::assertFalse($second->isCut());
            $messages = file_get_contents($log);
            self::assertIsString($messages);
            self::assertStringContainsString('Peer link to b cut; session waits', $messages);
            self::assertStringNotContainsString('Peer left', $messages);
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }

        self::assertNull($this->network->within('a', $coordinator->leaderId(...)), 'Leadership resumes after a new heartbeat');
        self::assertSame(1, $coordinator->term());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(['a'], $this->network->membership('b')->joined);
        $resumed = $this->liveRow($sender);
        self::assertSame($sessionId, $resumed[ClusterCommandConstants::FIELD_SESSION_ID]);
        self::assertSame($sessionId, $this->liveRow($receiver)[ClusterCommandConstants::FIELD_SESSION_ID]);
        self::assertTrue($resumed[ClusterCommandConstants::FIELD_SESSION_LINKED]);
        self::assertSame(
            $before[ClusterCommandConstants::FIELD_SESSION_LINK_LOSSES] + 1,
            $resumed[ClusterCommandConstants::FIELD_SESSION_LINK_LOSSES],
        );
        self::assertSame(
            $outstanding[ClusterCommandConstants::FIELD_SESSION_RESENT] + count($ids),
            $resumed[ClusterCommandConstants::FIELD_SESSION_RESENT],
        );
        self::assertSame($resumed[ClusterCommandConstants::FIELD_SESSION_SENT], $resumed[ClusterCommandConstants::FIELD_SESSION_ACKNOWLEDGED]);
        self::assertSame([], $sender->inspectPeerSessions()[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS]);
        self::assertSame($ids, $delivered);
    }

    public function testCutReturnsNullWhenNoSessionHoldsALink(): void
    {
        $server = $this->network->server('a');
        self::assertNull($server->cutPeerLink('b'));
        self::assertSame([], $server->inspectPeerSessions()[ClusterCommandConstants::FIELD_PEER_SESSIONS]);
    }

    public function testReportsNewStartThenReplacesItWithTheLatestEndedSession(): void
    {
        $server = $this->network->server('a');
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->cut();
        $this->network->run();
        $restarted = $this->liveRow($server);
        $this->network->restart('b');
        $second = $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame(
            [[...$restarted, ClusterCommandConstants::FIELD_SESSION_END_REASON => PeerSessionEndReason::NewStart->value]],
            $server->inspectPeerSessions()[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS],
        );
        $live = $this->liveRow($server);
        self::assertNotSame($restarted[ClusterCommandConstants::FIELD_SESSION_ID], $live[ClusterCommandConstants::FIELD_SESSION_ID]);
        self::assertTrue($live[ClusterCommandConstants::FIELD_SESSION_LINKED]);
        self::assertNull($live[ClusterCommandConstants::FIELD_SESSION_END_REASON]);

        $second->cut();
        $this->network->run();
        $silent = $this->liveRow($server);
        $this->network->outlast('a', 'b');
        $inspection = $server->inspectPeerSessions();
        self::assertSame([], $inspection[ClusterCommandConstants::FIELD_PEER_SESSIONS]);
        self::assertSame(
            [[...$silent, ClusterCommandConstants::FIELD_SESSION_END_REASON => PeerSessionEndReason::Silence->value]],
            $inspection[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS],
        );
    }

    /**
     * @param PeerServer $server Server expected to hold exactly one live session
     * @return array<string, scalar|null> Its live session row
     */
    private function liveRow(PeerServer $server): array
    {
        $rows = $server->inspectPeerSessions()[ClusterCommandConstants::FIELD_PEER_SESSIONS];
        self::assertCount(1, $rows);
        return $rows[0];
    }

    /**
     * @param PeerServer $server Node a's server
     * @return ClusterCoordinator Follower that has heard a heartbeat from b
     */
    private function followLeader(PeerServer $server): ClusterCoordinator
    {
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('a', ['a', 'b', 'c'], 2, 1500, 3000, 500),
            $server,
            new NullLeadershipObserver(),
        );
        $this->network->within('a', static function () use ($server, $coordinator): void {
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        });
        self::assertSame('b', $this->network->within('a', $coordinator->leaderId(...)));
        return $coordinator;
    }
}
