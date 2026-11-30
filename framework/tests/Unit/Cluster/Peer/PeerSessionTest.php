<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionCounters;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionLeftover;
use Hilos\Core\Exception\LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Drives both session owners one read pass at a time over replaceable pipe connections. */
final class PeerSessionTest extends TestCase
{
    private PeerSession $a;
    private PeerSession $b;
    /** @var list<string> Payloads accepted by A's owner */
    private array $atA = [];
    /** @var list<string> Payloads accepted by B's owner */
    private array $atB = [];
    /** @var ?list<PeerSessionLeftover> Outstanding payloads reported when A ends */
    private ?array $leftover = null;

    protected function setUp(): void
    {
        $this->a = $this->sender(PeerSession::RESEND_LIMIT_BYTES);
        $this->b = new PeerSession(function (string $payload): void {
            $this->atB[] = $payload;
        }, $this->unexpectedEnd(...));
    }

    /** A single standalone receipt covers the read pass and frees the whole acknowledged prefix. */
    public function testOneWayTrafficIsDeliveredInOrderAndAcknowledgedOnce(): void
    {
        $pipe = $this->connect();
        $this->a->send('first');
        $this->a->send('');
        $this->a->send("last\nline");

        self::assertSame([[1, 0, 'first'], [2, 0, ''], [3, 0, "last\nline"]], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertSame(['first', '', "last\nline"], $this->atB);
        $this->b->flushAcknowledgement();
        self::assertSame([[null, 3, null]], $this->readPass($pipe->dialerEnd(), $this->a));
        self::assertSame([], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertEquals(new PeerSessionCounters(3, 3, 0, 0), $this->a->counters());

        $replacement = $this->connect(0);
        self::assertSame([], $this->readPass($replacement->acceptorEnd(), $this->b));
    }

    /** Each reply already acknowledges the payload that prompted it. */
    public function testDuplexTrafficCarriesReceiptsOnNumberedWrites(): void
    {
        $this->a = new PeerSession(function (string $payload): void {
            $this->a->send('ping');
        }, $this->unexpectedEnd(...));
        $this->b = new PeerSession(function (string $payload): void {
            $this->b->send('pong');
        }, $this->unexpectedEnd(...));
        $pipe = $this->connect();
        $this->a->send('ping');

        self::assertSame([[1, 0, 'ping']], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertSame([[1, 1, 'pong']], $this->readPass($pipe->dialerEnd(), $this->a));
        self::assertSame([[2, 1, 'ping']], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertSame([[2, 2, 'pong']], $this->readPass($pipe->dialerEnd(), $this->a));
    }

    /** The replacement handshake selects exactly the lost suffix, with a fresh reverse receipt. */
    public function testCutAfterTwoFramesReplaysOnlyTheMissingFrames(): void
    {
        $pipe = $this->connect();
        $this->b->send('reverse');
        $pipe->cutAfter('a', 2);
        foreach (['one', 'two', 'three', 'four'] as $payload) {
            $this->a->send($payload);
        }
        self::assertTrue($pipe->isCut());
        $this->a->detach();
        $this->b->detach();
        $this->readPass($pipe->dialerEnd(), $this->a);
        $this->readPass($pipe->acceptorEnd(), $this->b);
        self::assertSame(['one', 'two'], $this->atB);

        $replacement = $this->connect();
        self::assertSame([[3, 1, 'three'], [4, 1, 'four']], $this->readPass($replacement->acceptorEnd(), $this->b));
        self::assertSame(['one', 'two', 'three', 'four'], $this->atB);
        self::assertEquals(new PeerSessionCounters(4, 2, 2, 0), $this->a->counters());
    }

    /** Losing receipts can cause duplicate writes on the new pipe, while delivery remains once per sequence. */
    public function testReconnectWithAStalePositionDropsDuplicates(): void
    {
        $pipe = $this->connect();
        $pipe->hold('b');
        $this->a->send('one');
        $this->a->send('two');
        $this->readPass($pipe->acceptorEnd(), $this->b);
        self::assertSame([], $this->readPass($pipe->dialerEnd(), $this->a));
        $pipe->cut();
        $this->a->detach();
        $this->b->detach();
        $this->a->send('three');

        $replacement = $this->connect(0);
        self::assertSame([[1, 0, 'one'], [2, 0, 'two'], [3, 0, 'three']], $this->readPass($replacement->acceptorEnd(), $this->b));
        self::assertSame(['one', 'two', 'three'], $this->atB);
        self::assertSame(2, $this->b->counters()->duplicatesDropped);
        self::assertSame(2, $this->a->counters()->resent);
    }

    /** A duplicate on the replacement connection needs a fresh receipt when the old one was lost. */
    public function testReconnectAcknowledgesAnAlreadyDeliveredPayload(): void
    {
        $pipe = $this->connect();
        $pipe->hold('b');
        $this->a->send('one');
        $this->readPass($pipe->acceptorEnd(), $this->b);
        self::assertSame(['one'], $this->atB);
        $pipe->cut();

        $replacement = $this->connect(0);
        self::assertSame([], $this->readPass($replacement->dialerEnd(), $this->a));
        self::assertSame([[1, 0, 'one']], $this->readPass($replacement->acceptorEnd(), $this->b));
        self::assertSame(['one'], $this->atB);
        self::assertSame([[null, 1, null]], $this->readPass($replacement->dialerEnd(), $this->a));
        self::assertEquals(new PeerSessionCounters(1, 1, 1, 0), $this->a->counters());
    }

    /** A detached session drains its old reader and saves both pending writes for the new writer. */
    public function testDetachedSendsWaitForTheNextConnection(): void
    {
        $old = $this->connect();
        $this->b->send('in flight');
        $this->a->detach();
        $this->a->send('one');
        $this->a->send('two');
        $this->readPass($old->dialerEnd(), $this->a);
        self::assertSame(['in flight'], $this->atA);
        self::assertSame([], $this->readPass($old->acceptorEnd(), $this->b));

        $replacement = $this->connect();
        self::assertSame([[1, 1, 'one'], [2, 1, 'two']], $this->readPass($replacement->acceptorEnd(), $this->b));
        self::assertSame(['one', 'two'], $this->atB);
    }

    /** Receipts release capacity. The first byte over the limit ends A before the writer receives that payload. */
    public function testResendBufferOverflowReturnsOnlyOutstandingPayloadsAndEndsTheSession(): void
    {
        $this->a = $this->sender(5);
        $pipe = $this->connect();
        $this->a->send('first');
        $this->readPass($pipe->acceptorEnd(), $this->b);
        $this->readPass($pipe->dialerEnd(), $this->a);
        $pipe->hold('b');
        $this->a->send('two');
        $this->a->send('é');
        self::assertNull($this->a->endReason());
        self::assertSame([[2, 0, 'two'], [3, 0, 'é']], $this->readPass($pipe->acceptorEnd(), $this->b));

        $this->a->send('!');
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $this->a->endReason());
        self::assertEquals([
            new PeerSessionLeftover(2, 'two', true),
            new PeerSessionLeftover(3, 'é', true),
            new PeerSessionLeftover(4, '!', false),
        ], $this->leftover);
        $this->a->receive(PeerSessionEnvelope::numbered(1, 4, 'late'));
        $this->a->attach($this->writer($pipe->dialerEnd()), 4);
        $this->a->flushAcknowledgement();
        $this->a->detach();
        self::assertSame([], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertSame([], $this->atA);
        self::assertEquals(new PeerSessionCounters(4, 1, 0, 0), $this->a->counters());
        $this->expectException(LogicException::class);
        $this->a->send('after end');
    }

    /** The old writer's position survives a cut, alongside queued payloads that never reached a writer. */
    public function testOverflowWhileDetachedRemembersWhichPayloadWasWritten(): void
    {
        $this->a = $this->sender(6);
        $pipe = $this->connect();
        $this->a->send('one');
        $pipe->cut();
        $this->a->detach();
        $this->b->detach();
        $this->a->send('two');
        $this->a->send('x');

        self::assertSame(PeerSessionEndReason::ResendBufferFull, $this->a->endReason());
        self::assertEquals([
            new PeerSessionLeftover(1, 'one', true),
            new PeerSessionLeftover(2, 'two', false),
            new PeerSessionLeftover(3, 'x', false),
        ], $this->leftover);
    }

    /** Neither a skipped incoming sequence nor an impossible receipt can advance or end the session. */
    public function testProtocolViolationsLeaveTheSessionAvailableForReconnect(): void
    {
        $this->a->send('queued');
        $this->assertTransportRefusal(fn () => $this->a->receive(PeerSessionEnvelope::numbered(2, 0, 'skips one')));
        $this->assertTransportRefusal(fn () => $this->a->receive(PeerSessionEnvelope::numbered(1, 1, 'premature receipt')));
        $this->assertTransportRefusal(fn () => $this->connect(1));
        self::assertSame(0, $this->a->receivedThrough());
        self::assertSame([], $this->atA);

        $pipe = $this->connect();
        $this->b->send('valid');
        self::assertSame([[1, 0, 'queued']], $this->readPass($pipe->acceptorEnd(), $this->b));
        $this->readPass($pipe->dialerEnd(), $this->a);
        self::assertSame(['valid'], $this->atA);
    }

    /** A duplicate carries a new receipt, which a later stale receipt cannot undo. */
    public function testReceiptInDuplicateFreesFramesAndOlderReceiptIsIgnored(): void
    {
        $old = $this->connect();
        $this->b->send('reverse');
        $this->a->send('one');
        $this->a->send('two');
        $this->a->send('three');
        $this->readPass($old->dialerEnd(), $this->a);
        $this->readPass($old->acceptorEnd(), $this->b);
        $this->a->receive(PeerSessionEnvelope::numbered(1, 2, 'reverse'));
        $this->a->receive(PeerSessionEnvelope::acknowledgement(1));

        $replacement = $this->connect(0);
        $this->a->send('four');
        self::assertSame([[3, 1, 'three'], [4, 1, 'four']], $this->readPass($replacement->acceptorEnd(), $this->b));
        self::assertSame([], $this->readPass($old->acceptorEnd(), $this->b));
        self::assertSame(['reverse'], $this->atA);
        self::assertSame(['one', 'two', 'three', 'four'], $this->atB);
    }

    /** Acceptance precedes both a reentrant reply and an exception from the owner. */
    public function testThrowingDeliveryKeepsItsPositionAndItsReplyReceipt(): void
    {
        $failure = new RuntimeException('Owner failed during delivery');
        $this->b = new PeerSession(function (string $payload) use ($failure): void {
            $this->atB[] = $payload;
            $this->b->send('reply');
            throw $failure;
        }, $this->unexpectedEnd(...));
        $pipe = $this->connect();
        $this->a->send('request');
        try {
            $this->readPass($pipe->acceptorEnd(), $this->b);
            self::fail('Expected the delivery exception');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(1, $this->b->receivedThrough());
        $pipe->cut();
        $this->a->detach();
        $this->b->detach();
        self::assertSame([[1, 1, 'reply']], $this->readPass($pipe->dialerEnd(), $this->a));

        $replacement = $this->connect();
        self::assertSame([], $this->readPass($replacement->acceptorEnd(), $this->b));
        self::assertSame(['request'], $this->atB);
    }

    /**
     * @param int $limitBytes Resend capacity for A
     * @return PeerSession Sender whose owner records deliveries and the single end notification
     */
    private function sender(int $limitBytes): PeerSession
    {
        return new PeerSession(
            function (string $payload): void {
                $this->atA[] = $payload;
            },
            function (PeerSessionEndReason $reason, array $leftover): void {
                self::assertSame($reason, $this->a->endReason());
                self::assertNull($this->leftover);
                $this->leftover = $leftover;
            },
            $limitBytes,
        );
    }

    /** @param PeerSessionEndReason $reason Unexpected cause of termination during a live exchange */
    private function unexpectedEnd(PeerSessionEndReason $reason): never
    {
        self::fail("Peer session ended during a live exchange: {$reason->value}");
    }

    /**
     * @param ?int $receivedByB Overrides B's handshake position to simulate a stale report
     * @return ScriptedPeerPipe New connection between the same session owners
     */
    private function connect(?int $receivedByB = null): ScriptedPeerPipe
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $this->a->attach($this->writer($pipe->dialerEnd()), $receivedByB ?? $this->b->receivedThrough());
        $this->b->attach($this->writer($pipe->acceptorEnd()), $this->a->receivedThrough());
        return $pipe;
    }

    /**
     * @param ScriptedPeerTransport $end Pipe end used by the sender
     * @return Closure(PeerSessionEnvelope): void Writes a line in the test's tuple format
     */
    private function writer(ScriptedPeerTransport $end): Closure
    {
        return static function (PeerSessionEnvelope $envelope) use ($end): void {
            $line = json_encode([$envelope->sequence, $envelope->acknowledged, $envelope->payload], JSON_THROW_ON_ERROR) . "\n";
            self::assertSame(strlen($line), $end->write($line));
        };
    }

    /**
     * @param ScriptedPeerTransport $end Pipe end used by the receiver
     * @param PeerSession $session Session consuming this read pass
     * @return list<array{?int, int, ?string}> Tuples observed on the pipe, in read order
     */
    private function readPass(ScriptedPeerTransport $end, PeerSession $session): array
    {
        $lines = explode("\n", $end->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
        self::assertSame('', array_pop($lines));
        $frames = [];
        foreach ($lines as $line) {
            $frame = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            [$sequence, $acknowledged, $payload] = $frame;
            $session->receive($sequence === null
                ? PeerSessionEnvelope::acknowledgement($acknowledged)
                : PeerSessionEnvelope::numbered($sequence, $acknowledged, $payload));
            $frames[] = $frame;
        }
        $session->flushAcknowledgement();
        return $frames;
    }

    /** @param Closure(): void $attempt Operation that violates peer session ordering */
    private function assertTransportRefusal(Closure $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected a peer transport exception');
        } catch (PeerTransportException) {
            // The same session must still accept the next valid connection.
        }
    }
}
