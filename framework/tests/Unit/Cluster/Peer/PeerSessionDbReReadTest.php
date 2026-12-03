<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Each end of a new node session re-reads its database copies once. */
final class PeerSessionDbReReadTest extends TestCase
{
    private ScriptedPeerNetwork $network;

    /** @var array<string, list<string>> Hand-overs and database re-reads observed at each node, in order */
    private array $events = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->recordReReads('a');
        $this->recordReReads('b');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testBothNodesReReadWhenTheirSessionStarts(): void
    {
        foreach (['a', 'b'] as $node) {
            $this->onHandOver($node, function (string $peer) use ($node): void {
                $this->events[$node][] = "handover:$peer";
            });
        }
        $this->connect();

        self::assertSame(['handover:b', 'reread:b'], $this->events['a']);
        self::assertSame(['handover:a', 'reread:a'], $this->events['b']);
    }

    public function testResumeReReadsOnceAfterTheFirstHandOverFailed(): void
    {
        $held = null;
        $this->onHandOver('a', function (string $peer) use (&$held): void {
            if ($held === null) {
                $held = $this->session('a', $peer);
                throw new RuntimeException('Connection hand-over interrupted');
            }
        });
        // Node b completes its hand-overs before a reads the welcome and loses its writer.
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->link());
        self::assertSame([], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);

        $pipe = $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->link());
        self::assertSame(['reread:b'], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);

        $pipe->cut();
        $this->network->run();
        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b'], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);
    }

    public function testResumeReReadsOnceWhenTheFirstHandOverClosesItsWriter(): void
    {
        $held = null;
        $this->onHandOver('a', function (string $peer) use (&$held): void {
            if ($held === null) {
                $held = $this->session('a', $peer);
                $this->network->server('a')->cutPeerLink($peer);
            }
        });
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->link());
        self::assertSame([], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);

        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertSame(['reread:b'], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);
    }

    public function testASessionThatEndsDuringItsFirstHandOverNeverReReads(): void
    {
        $held = null;
        $this->onHandOver('a', function (string $peer) use (&$held): void {
            if ($held === null) {
                $held = $this->session('a', $peer);
                $held->session->end(PeerSessionEndReason::ResendBufferFull);
            }
        });
        $this->connect();
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
        self::assertSame([], $this->events['a']);

        $this->connect();
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b'], $this->events['a']);
    }

    public function testReconnectingWithinTheSessionWindowKeepsTheCopies(): void
    {
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        self::assertNull($held->link());

        $this->connect();

        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->link());
        self::assertSame(['reread:b'], $this->events['a']);
    }

    public function testReplacingTheWorkingLinkKeepsTheCopies(): void
    {
        $previous = $this->connect();
        $held = $this->session('a', 'b');

        $replacement = $this->connect();

        self::assertTrue($previous->isCut());
        self::assertFalse($replacement->isCut());
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b'], $this->events['a']);
    }

    public function testReReadAfterSilenceWaitsForTheNextSession(): void
    {
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();

        $this->disconnectCheck($held)($held->disconnectDeadline);
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame(['reread:b'], $this->events['a']);

        $this->connect();
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b', 'reread:b'], $this->events['a']);
    }

    public function testPeerRestartInsideTheWindowTriggersOneMoreReRead(): void
    {
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        self::assertNull($held->session->endReason());
        self::assertSame(['reread:b'], $this->events['a']);

        $this->network->restart('b');
        $this->connect();

        self::assertSame(PeerSessionEndReason::NewStart, $held->session->endReason());
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b', 'reread:b'], $this->events['a']);
    }

    /** @param string $node Node whose DB sink records each re-read */
    private function recordReReads(string $node): void
    {
        $this->events[$node] = [];
        $sink = $this->createStub(DbSyncSink::class);
        $sink->method('reReadOnNewSession')->willReturnCallback(function (string $peer) use ($node): void {
            $this->events[$node][] = "reread:$peer";
        });
        $this->network->within($node, static fn () => Hilos::$cluster->registerDbSyncSink($sink));
    }

    /**
     * @param string $node Node handing over its connections
     * @param Closure(string): void $handOver Receives the peer at the last hand-over of the handshake
     */
    private function onHandOver(string $node, Closure $handOver): void
    {
        $sink = $this->createStub(ClientSignalSink::class);
        $sink->method('handOverConnections')->willReturnCallback($handOver);
        $this->network->within($node, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
    }

    /** @return ScriptedPeerPipe Link dialed by node 'b' after both sides have processed the handshake */
    private function connect(): ScriptedPeerPipe
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        return $pipe;
    }

    /**
     * @param string $node Node holding the session
     * @param string $peer Node the session is with
     * @return PeerNodeSession Session the node holds with its peer
     */
    private function session(string $node, string $peer): PeerNodeSession
    {
        return Closure::bind(fn (): PeerNodeSession => $this->sessions[$peer], $this->network->server($node), PeerServer::class)();
    }

    /**
     * @param PeerNodeSession $held Session whose current cut to capture
     * @return Closure(float): void Same deadline check used by the native timer, at the supplied monotonic instant
     */
    private function disconnectCheck(PeerNodeSession $held): Closure
    {
        $generation = $held->disconnectGeneration;
        $check = Closure::bind(fn (float $now) => $this->expireSession($held, $generation, $now), $this->network->server('a'), PeerServer::class);
        return fn (float $now) => $this->network->within('a', fn () => $check($now));
    }
}
