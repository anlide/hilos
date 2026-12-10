<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionCounters;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnd;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionLeftover;
use Hilos\Cluster\Peer\Session\PeerSessionRemainder;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WeakReference;

/** Drives both session owners one read pass at a time over replaceable pipe connections. */
final class PeerSessionTest extends TestCase
{
    private PeerSession $a;
    private PeerSession $b;
    /** @var list<string> Payloads accepted by A's owner */
    private array $atA = [];
    /** @var list<string> Payloads accepted by B's owner */
    private array $atB = [];
    /** Frozen outstanding payloads reported when A ends. */
    private ?PeerSessionRemainder $leftover = null;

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

    /** Both budgets can be exactly full. One further byte returns the entire outstanding suffix once. */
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

        $this->a->send('later');
        self::assertNull($this->a->endReason());
        self::assertSame(3, $this->a->writtenThrough());
        $this->assertTransportRefusal(fn () => $this->a->receive(PeerSessionEnvelope::acknowledgement(4)));
        $this->a->send('!');
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $this->a->endReason());
        self::assertEquals([
            new PeerSessionLeftover(2, 'two', true),
            new PeerSessionLeftover(3, 'é', true),
            new PeerSessionLeftover(4, 'later', false),
            new PeerSessionLeftover(5, '!', false),
        ], $this->leftover->take());
        $this->a->receive(PeerSessionEnvelope::numbered(1, 4, 'late'));
        $this->a->attach($this->writer($pipe->dialerEnd()), 4, self::fail(...));
        $this->a->flushAcknowledgement();
        $this->a->detach();
        self::assertSame([], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertSame([], $this->atA);
        self::assertEquals(new PeerSessionCounters(5, 1, 0, 0), $this->a->counters());
        $this->expectException(LogicException::class);
        $this->a->send('after end');
    }

    public function testOversizedPayloadCannotWaitForAnEmptyWindow(): void
    {
        $this->a = $this->sender(4);
        $this->connect();
        $this->a->send('large');
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $this->a->endReason());
        self::assertSame(0, $this->a->writtenThrough());
        self::assertEquals([new PeerSessionLeftover(1, 'large', false)], $this->leftover->take());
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
        $this->a->send('waited');
        self::assertNull($this->a->endReason());
        $this->a->send('x');

        self::assertSame(PeerSessionEndReason::ResendBufferFull, $this->a->endReason());
        self::assertEquals([
            new PeerSessionLeftover(1, 'one', true),
            new PeerSessionLeftover(2, 'two', false),
            new PeerSessionLeftover(3, 'waited', false),
            new PeerSessionLeftover(4, 'x', false),
        ], $this->leftover->take());
    }

    /** Only a contiguous prefix fits, whether capacity returns through attach or an ordinary receipt. */
    public function testWaitingHeadKeepsItsTurnAcrossCutsAndReceipts(): void
    {
        $this->a = $this->sender(6);
        $first = $this->connect();
        foreach (['ab', 'cde', 'fgh', 'i', 'jk'] as $payload) {
            $this->a->send($payload);
        }
        self::assertSame([[1, 0, 'ab'], [2, 0, 'cde']], $this->readPass($first->acceptorEnd(), $this->b));
        self::assertSame(2, $this->a->writtenThrough());
        $first->cut();
        $this->a->detach();
        $second = $this->connect(0);
        self::assertSame([[1, 0, 'ab'], [2, 0, 'cde']], $this->readPass($second->acceptorEnd(), $this->b));
        $second->cut();
        $this->a->detach();

        $third = $this->connect(1);
        self::assertSame([[2, 0, 'cde'], [3, 0, 'fgh']], $this->readPass($third->acceptorEnd(), $this->b));
        $this->a->receive(PeerSessionEnvelope::acknowledgement(2));
        self::assertSame([[4, 0, 'i'], [5, 0, 'jk']], $this->readPass($third->acceptorEnd(), $this->b));
        $this->readPass($third->dialerEnd(), $this->a);
        self::assertEquals(new PeerSessionCounters(5, 5, 3, 0), $this->a->counters());
        self::assertSame(['ab', 'cde', 'fgh', 'i', 'jk'], $this->atB);
    }

    /** A numbered receipt admits the waiting payload and carries the reverse receipt in that write. */
    public function testWaitingPayloadAcknowledgesTheReplyThatFreedItsWindow(): void
    {
        $this->a = $this->sender(5);
        $this->b = new PeerSession(function (string $payload): void {
            $this->b->send($payload);
        }, $this->unexpectedEnd(...));
        $pipe = $this->connect();
        $this->a->send('first');
        $this->a->send('later');
        self::assertSame([[1, 0, 'first']], $this->readPass($pipe->acceptorEnd(), $this->b));
        self::assertSame([[1, 1, 'first']], $this->readPass($pipe->dialerEnd(), $this->a));
        self::assertSame([[2, 1, 'later']], $this->readPass($pipe->acceptorEnd(), $this->b));
    }

    /** A new start returns the outstanding suffix once, even when the owner calls end again from its callback. */
    public function testNewStartReportsOutstandingPayloadsOnceAndClosesTheSession(): void
    {
        $this->a = new PeerSession(
            self::fail(...),
            function (PeerSessionEndReason $reason, PeerSessionRemainder $leftover): void {
                self::assertSame(PeerSessionEndReason::NewStart, $reason);
                self::assertSame($reason, $this->a->endReason());
                self::assertNull($this->leftover);
                $this->leftover = $leftover;
                $this->a->end(PeerSessionEndReason::PeerEnded);
            },
            resendLimitBytes: strlen('acknowledged'),
        );
        $this->connect();
        $this->a->send('acknowledged');
        $this->a->receive(PeerSessionEnvelope::acknowledgement(1));
        $this->a->send('written');
        $this->a->send('queued');
        self::assertSame(2, $this->a->writtenThrough());

        $this->a->end(PeerSessionEndReason::NewStart);
        $this->a->end(PeerSessionEndReason::Silence);
        self::assertSame(PeerSessionEndReason::NewStart, $this->a->endReason());
        self::assertEquals([
            new PeerSessionLeftover(2, 'written', true),
            new PeerSessionLeftover(3, 'queued', false),
        ], $this->leftover->take());
        self::assertSame([null, 0, 0, null], Closure::bind(
            fn (): array => [$this->outstanding, $this->resendBytes, $this->waitingBytes, $this->write],
            $this->a,
            PeerSession::class,
        )());
        $this->expectException(LogicException::class);
        $this->a->send('after end');
    }

    /**
     * A replay goes to the new writer in runs cut at the marks its owner kept: each frame of the owner's
     * is written behind the positions that went out before it and ahead of those that went out after
     * it. A mark at the acknowledged position puts its frame ahead of the whole replay, one at the last
     * admitted position behind it, and every run is offered with the bytes of its own positions.
     */
    public function testAttachOffersTheReplayInRunsCutAtTheOwnersMarks(): void
    {
        $session = new PeerSession(self::fail(...), self::fail(...));
        foreach (['a', 'bb', 'ccc', 'dddd', 'eeeee'] as $payload) {
            $session->send($payload);
        }
        $write = static function (): void {
        };
        // The first writer carried every position before it was cut.
        $session->attach($write, 0, static fn (PeerSession $owner, int $first, int $last) => $owner->takeNext($last, 0));
        $session->detach();
        $order = [];
        $offer = static function (PeerSession $owner, int $first, int $last, int $bytes) use (&$order): void {
            $order[] = [$first, $last, $bytes];
        };
        $kept = static function (int $index) use (&$order): void {
            $order[] = $index;
        };

        // The peer read position 1; the owner wrote its frames behind positions 1, 3, 3 and 5.
        self::assertTrue($session->attach($write, 1, $offer, [1, 3, 3, 5], $kept));
        self::assertSame([0, [2, 3, 5], 1, 2, [4, 5, 9], 3], $order);

        $session->detach();
        $order = [];
        self::assertTrue($session->attach($write, 1, $offer, [3], $kept));
        self::assertSame([[2, 3, 5], 0, [4, 5, 9]], $order, 'What follows the last mark is offered as the last run');

        $session->detach();
        $order = [];
        self::assertTrue($session->attach($write, 1, $offer));
        self::assertSame([[2, 5, 14]], $order, 'Without marks the replay is one run');
    }

    /** An ended window has an immediate count and gives its owner one ordered portion per read. */
    public function testEndedWindowCanBeReadInPortions(): void
    {
        $remainder = null;
        $session = new PeerSession(self::fail(...), static function (PeerSessionEndReason $reason, $leftover) use (&$remainder): void {
            $remainder = $leftover;
        });
        $session->send('acknowledged');
        $session->attach(self::fail(...), 0, static fn (PeerSession $writer) => $writer->takeNext(1, 0));
        $session->receive(PeerSessionEnvelope::acknowledgement(1));
        $session->detach();
        foreach (['first', 'second', 'third'] as $payload) {
            $session->send($payload);
        }
        $session->end(PeerSessionEndReason::Silence);
        self::assertCount(3, $remainder);
        self::assertIsObject($remainder);
        self::assertEquals([new PeerSessionLeftover(2, 'first', false), new PeerSessionLeftover(3, 'second', false)], $remainder->take(2));
        self::assertEquals([new PeerSessionLeftover(4, 'third', false)], $remainder->take(2));
        self::assertSame([], $remainder->take(2));
        self::assertCount(3, $remainder);
    }

    /** One receipt frees both logical windows before the neighboring ready callback runs. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testReceiptReservesTheWholeWaitingPrefixBeforeRetiredBlocksAreReleased(bool $attach): void
    {
        $frames = PeerPayloadSpan::BLOCK_FRAMES * (PeerCleanup::STEPS_PER_TURN + 2);
        $cleanup = new PeerCleanup();
        $loop = new EventLoop();
        $cleanup->bind($loop);
        $offers = [];
        $session = new PeerSession(function () use (&$session): void {
            $session->send('!');
        }, self::fail(...), $frames, $cleanup);
        $offer = static function (PeerSession $writer, int $first, int $last, int $bytes) use (&$offers): void {
            $offers[] = [$first, $last, $bytes];
        };
        $session->attach(self::fail(...), 0, $offer);
        for ($i = 0; $i < $frames; ++$i) {
            $session->send('x');
            $session->takeNext($frames, 0);
        }
        for ($i = 0; $i < $frames; ++$i) {
            $session->send('y');
        }
        if ($attach) {
            $session->detach();
        }
        $offers = [];
        $loop->createReadyWork(static function () use ($attach, $frames, $offer, $session): void {
            if ($attach) {
                $session->attach(self::fail(...), $frames, $offer);
                $session->send('!');
            } else {
                $session->receive(PeerSessionEnvelope::numbered(1, $frames, 'reply'));
            }
        })->markReady();
        $loop->createReadyWork(static function () use ($session, $frames, $cleanup, &$offers): void {
            self::assertSame($frames, $session->counters()->acknowledged);
            self::assertSame($frames, $session->writtenThrough());
            self::assertSame($frames * 2 + 1, $session->counters()->sent);
            self::assertSame([[$frames + 1, $frames * 2, $frames]], $offers);
            self::assertTrue($cleanup->hasPending());
            self::assertNull($session->endReason());
        })->markReady();
        try {
            $loop->tick();
            $loop->tick();
            self::assertTrue($cleanup->hasPending(), 'A single release portion cannot dispose of this window');
            for ($turn = 0; $turn < $frames && $loop->hasReadyWork(); ++$turn) {
                $loop->tick();
            }
            self::assertFalse($cleanup->hasPending());
            self::assertSame('y', $session->takeNext($frames * 2, $session->receivedThrough())->payload);
        } finally {
            $loop->close();
        }
    }

    public function testSharingAnImmutableSpanDoesNotSpendAnotherSessionsReleaseAllowance(): void
    {
        $cleanup = new PeerCleanup();
        $size = intdiv(PeerSession::RESEND_LIMIT_BYTES, 2 * PeerCleanup::STEPS_PER_TURN);
        $rows = PeerPayloadSpan::BLOCK_FRAMES;
        $empty = new PeerStopAgentDTO('reader', '1', 1, '');
        $stop = (new PeerStopAgentDTO('reader', '1', 1, str_repeat('x', intdiv($size, $rows) - strlen($empty->toJson()))))->toJson();
        $packed = array_fill(0, $rows, $stop);
        $writer = static function (PeerSession $session, int $first, int $last): void {
            while ($session->takeNext($last, 0) !== null) {
            }
        };
        $leaves = [];
        $sessions = [];
        for ($peer = 0; $peer < 2; ++$peer) {
            $session = new PeerSession(self::fail(...), self::fail(...), cleanup: $cleanup);
            $session->attach(self::fail(...), 0, $writer);
            for ($i = 0; $i < intdiv(PeerSession::RESEND_LIMIT_BYTES, $size); ++$i) {
                $leaf = PeerPayloadSpan::block($packed, $size);
                $leaves[] = WeakReference::create($leaf);
                $session->sendSpan($leaf);
            }
            $sessions[] = $session;
        }
        unset($leaf);
        $packed = PeerPayloadSpan::block(array_fill(0, $rows, $stop), $size);
        $loop = new EventLoop();
        try {
            $cleanup->bind($loop);
            $loop->createReadyWork(static function () use ($sessions, $packed, $rows): void {
                foreach ($sessions as $session) {
                    $session->receive(PeerSessionEnvelope::acknowledgement($session->writtenThrough()));
                    self::assertSame($session->counters()->sent, $session->counters()->acknowledged);
                }
                $later = PeerPayloadSpan::join($packed, PeerPayloadSpan::single('next'));
                self::assertSame($rows + 1, $later->frames);
            })->markReady();
            $live = null;
            $loop->createReadyWork(static function () use ($leaves, &$live): void {
                $live = count(array_filter($leaves, static fn (WeakReference $leaf) => $leaf->get() !== null));
            })->markReady();
            $loop->tick();
            self::assertSame(count($leaves), $live, 'Sharing the packed span allocated no new window of payload');
        } finally {
            $cleanup->bind(null);
            $loop->close();
        }
    }

    public function testReuseInsideACleanupStepKeepsCreditForLaterSends(): void
    {
        $cleanup = new PeerCleanup();
        $session = new PeerSession(self::fail(...), self::fail(...), PeerCleanup::STEPS_PER_TURN, $cleanup);
        $session->attach(self::fail(...), 0, static fn (PeerSession $writer, int $first) => $writer->takeNext($first, 0));
        $loop = new EventLoop();
        $cleanup->bind($loop);
        try {
            $leaves = [];
            foreach (['left', 'next'] as $payload) {
                $leaf = PeerPayloadSpan::single($payload);
                $leaves[] = WeakReference::create($leaf);
                $cleanup->retire($leaf);
            }
            unset($leaf);
            $cleanup->start(static function () use ($session, $leaves): bool {
                $session->send('abcdefgh');
                self::assertNotNull($leaves[0]->get());
                self::assertNotNull($leaves[1]->get());
                return false;
            });
            $session->send('x');
            self::assertNull($leaves[0]->get());
            self::assertNotNull($leaves[1]->get());
            self::assertTrue($loop->hasReadyWork());
            $session->send('y');
            self::assertNull($leaves[1]->get());
            self::assertFalse($cleanup->hasPending());
            self::assertFalse($loop->hasReadyWork());
        } finally {
            $cleanup->bind(null);
            $loop->close();
        }
    }

    /** Reusing a full large window pays its previous physical debt even behind many small retired leaves. */
    public function testRepeatedFullWindowRefillsReleaseThePreviousLargeBlock(): void
    {
        $limit = PeerPayloadSpan::BLOCK_FRAMES * (PeerCleanup::STEPS_PER_TURN + 2);
        $cleanup = new PeerCleanup();
        $loop = new EventLoop();
        $cleanup->bind($loop);
        $session = new PeerSession(self::fail(...), self::fail(...), $limit, $cleanup);
        $session->attach(self::fail(...), 0, static fn (PeerSession $writer, int $first, int $last) => $writer->takeNext($last, 0));
        for ($i = 0; $i < $limit; ++$i) {
            $session->send('x');
        }
        $session->receive(PeerSessionEnvelope::acknowledgement($limit));
        $previous = null;
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            if ($i === PeerCleanup::STEPS_PER_TURN) {
                $loop->tick();
            }
            $block = PeerPayloadSpan::single(str_repeat('y', $limit));
            $current = WeakReference::create($block);
            $session->sendSpan($block);
            unset($block);
            self::assertNull($previous?->get());
            $session->receive(PeerSessionEnvelope::acknowledgement($session->writtenThrough()));
            self::assertNotNull($current->get(), 'Physical reclamation follows the logical receipt');
            $previous = $current;
        }
        $cleanup->finish();
        self::assertNull($previous->get());
        self::assertFalse($cleanup->hasPending());
    }

    public function testRefillingAWindowOfIndividuallyAcknowledgedSmallerBlocksBoundsRetainedBytes(): void
    {
        $limit = PeerPayloadSpan::BLOCK_FRAMES * PeerCleanup::STEPS_PER_TURN;
        $bytes = intdiv($limit, PeerCleanup::STEPS_PER_TURN * 2);
        $cleanup = new PeerCleanup();
        $loop = new EventLoop();
        $cleanup->bind($loop);
        $session = new PeerSession(self::fail(...), self::fail(...), $limit, $cleanup);
        $session->attach(self::fail(...), 0, static fn (PeerSession $writer, int $first, int $last) => $writer->takeNext($last, 0));
        $leaves = [];
        $portion = PeerCleanup::STEPS_PER_TURN;
        $window = intdiv($limit, $bytes);
        // Start with a full window and one portion of reuse before the first ticket gets its turn.
        foreach ([$window + $portion, $portion, $portion, $portion] as $count) {
            for ($i = 0; $i < $count; ++$i) {
                $leaf = PeerPayloadSpan::single(str_repeat('x', $bytes));
                $leaves[] = WeakReference::create($leaf);
                $session->sendSpan($leaf);
                $session->receive(PeerSessionEnvelope::acknowledgement($session->writtenThrough()));
            }
            unset($leaf);
            $remaining = count(array_filter($leaves, static fn ($leaf) => $leaf->get() !== null));
            self::assertLessThanOrEqual($limit, $remaining * $bytes);
            $loop->tick();
        }
        $cleanup->finish();
        self::assertNull(end($leaves)->get());
    }

    public function testAlternatingReceiptsKeepPhysicalDebtWithinOneWindow(): void
    {
        $threshold = PeerPayloadSpan::BLOCK_FRAMES;
        $limit = $threshold * PeerCleanup::STEPS_PER_TURN;
        $cleanup = new PeerCleanup();
        $loop = new EventLoop();
        $cleanup->bind($loop);
        $session = new PeerSession(self::fail(...), self::fail(...), $limit, $cleanup);
        $session->attach(self::fail(...), 0, static fn (PeerSession $owner, int $first) => $owner->takeNext($first, 0));
        $leaves = [];
        $portion = PeerCleanup::STEPS_PER_TURN;
        $retained = static function () use (&$leaves): int {
            return array_sum(array_map(static fn ($ref) => $ref->get()?->bytes ?? 0, $leaves));
        };
        for ($i = 0; $i < $portion * 8; ++$i) {
            if ($i >= $portion * 2 && $i % $portion === 0) {
                self::assertLessThanOrEqual($limit + $threshold, $retained());
                $loop->tick();
            }
            $size = $i % 2 === 0 ? $threshold : intdiv($threshold, 2);
            $leaf = PeerPayloadSpan::single(str_repeat('x', $size));
            $leaves[] = WeakReference::create($leaf);
            $session->sendSpan($leaf);
            $session->receive(PeerSessionEnvelope::acknowledgement($i + 1));
        }
        unset($leaf);
        self::assertLessThanOrEqual($limit + $threshold, $retained());
        self::assertSame(count($leaves), $session->counters()->acknowledged);
        self::assertSame(count($leaves), $session->writtenThrough());
        $live = static fn () => count(array_filter($leaves, static fn ($ref) => $ref->get() !== null));
        $before = $live();
        $loop->tick();
        self::assertLessThanOrEqual(PeerCleanup::STEPS_PER_TURN, $before - $live());
        $cleanup->finish();
        self::assertSame(0, $live());
    }

    /** @param string $writer How the writer returns after taking its admitted position */
    #[TestWith(['normal'])]
    #[TestWith(['throw'])]
    #[TestWith(['both throw'])]
    #[TestWith(['end'])]
    public function testRefusedBatchFreezesBothBoundariesAndTheFirstOverflowingPosition(string $writer): void
    {
        $endFailure = $writer === 'both throw' ? new RuntimeException('end observer interrupted') : null;
        $session = $this->sender(4, $endFailure);
        $this->a = $session;
        $failure = new RuntimeException('writer interrupted');
        $session->attach(self::fail(...), 0, static function (PeerSession $owner, int $first) use ($writer, $failure): void {
            $owner->takeNext($first, 0);
            if ($first === 3) {
                if ($writer === 'throw' || $writer === 'both throw') {
                    throw $failure;
                }
                if ($writer === 'end') {
                    $owner->end(PeerSessionEndReason::PeerEnded);
                }
            }
        });
        $session->send('ack');
        $session->receive(PeerSessionEnvelope::acknowledgement(1));
        $session->send('ok');
        $batch = PeerPayloadSpan::single('xy');
        foreach (['ab', 'cd', '!', 'outside'] as $payload) {
            $batch = PeerPayloadSpan::join($batch, PeerPayloadSpan::single($payload));
        }
        $caught = null;
        try {
            $session->sendSpan($batch);
        } catch (RuntimeException $raised) {
            $caught = $raised;
        }
        self::assertSame($writer === 'throw' || $writer === 'both throw' ? $failure : null, $caught);
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $session->endReason());
        self::assertSame([1, 3, 6], [$this->leftover->acknowledged, $this->leftover->writtenThrough, $this->leftover->lastSequence]);
        self::assertCount(5, $this->leftover);
        self::assertEquals([
            new PeerSessionLeftover(2, 'ok', true), new PeerSessionLeftover(3, 'xy', true),
            new PeerSessionLeftover(4, 'ab', false), new PeerSessionLeftover(5, 'cd', false), new PeerSessionLeftover(6, '!', false),
        ], $this->leftover->take());
    }

    public function testOverflowOutcomesKeepOnlyTheTypedSuffixThroughTheFirstExcessPosition(): void
    {
        $cleanup = new PeerCleanup();
        $session = new PeerSession(self::fail(...), function (PeerSessionEndReason $reason, PeerSessionRemainder $leftover): void {
            $this->leftover = $leftover;
        }, 2, $cleanup);
        $session->attach(self::fail(...), 0, static fn (PeerSession $owner, int $first) => $owner->takeNext($first, 0));
        $session->send('a', 'confirmed');
        $session->receive(PeerSessionEnvelope::acknowledgement(1));
        $session->send('b', 'written');
        $batch = PeerPayloadSpan::single('cc', 'waiting');
        $reply = new PeerFrameReply('overflow', self::fail(...));
        $batch = PeerPayloadSpan::join($batch, PeerPayloadSpan::single('d', $reply));
        $batch = PeerPayloadSpan::join($batch, PeerPayloadSpan::single('e', 'outside'));
        $session->sendSpan($batch);
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $session->endReason());
        $payloads = Closure::bind(fn () => WeakReference::create($this->span), $this->leftover, PeerSessionRemainder::class)();
        $cursor = $this->leftover->releaseOutcomes(new PeerSessionEnd('b', 'old', $session->endReason()));
        unset($batch);
        $cleanup->finish();
        self::assertNull($payloads->get());
        self::assertEquals(new PeerFrameOutcome(2, 'written', DeliveryOutcome::Unknown), $cursor->take());
        self::assertEquals(new PeerFrameOutcome(3, 'waiting', DeliveryOutcome::NotDelivered), $cursor->take($record));
        self::assertNull($record);
        self::assertEquals(new PeerFrameOutcome(4, 'overflow', DeliveryOutcome::NotDelivered), $cursor->take($record));
        self::assertSame($reply, $record);
        self::assertFalse($cursor->hasNext());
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

        $this->connect();
        $this->assertTransportRefusal(fn () => $this->a->receive(PeerSessionEnvelope::numbered(2, 1, 'skips one')));
        self::assertSame(0, $this->a->counters()->acknowledged);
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
     * @param ?RuntimeException $endFailure Optional observer failure after recording the remainder
     * @return PeerSession Sender whose owner records deliveries and the single end notification
     */
    private function sender(int $limitBytes, ?RuntimeException $endFailure = null): PeerSession
    {
        return new PeerSession(
            function (string $payload): void {
                $this->atA[] = $payload;
            },
            function (PeerSessionEndReason $reason, PeerSessionRemainder $leftover) use ($endFailure): void {
                self::assertSame($reason, $this->a->endReason());
                self::assertNull($this->leftover);
                $this->leftover = $leftover;
                if ($endFailure !== null) {
                    throw $endFailure;
                }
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
        foreach ([[$this->a, $pipe->dialerEnd(), $receivedByB ?? $this->b->receivedThrough()],
            [$this->b, $pipe->acceptorEnd(), $this->a->receivedThrough()]] as [$session, $end, $cursor]) {
            $write = $this->writer($end);
            $session->attach($write, $cursor, static function (PeerSession $owner, int $first, int $last) use ($write): void {
                while (($next = $owner->takeNext($last, $owner->receivedThrough())) !== null) {
                    $write($next);
                }
            });
        }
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
    public function testAReentrantReplayCannotPublishReceiptBeforeAdmission(): void
    {
        $pipe = $this->connect();
        $this->a->send('waiting for admission');
        $pipe->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
        $incoming = PeerSessionEnvelope::numbered(1, 0, 'waiting for admission');
        $this->b->receive($incoming, function (Closure $accepted) use ($incoming): void {
            $this->b->receive($incoming, static fn () => self::fail('The position is already being admitted'));
            $this->b->flushAcknowledgement();
            $this->b->send('independent');
            self::assertSame(0, $this->b->receivedThrough());
            $accepted();
            $this->b->send('after admission');
        });

        self::assertSame([[1, 0, 'independent'], [2, 1, 'after admission']], $this->readPass($pipe->dialerEnd(), $this->a));
    }

    /** @param bool $end Whether to report a session end or retire locally */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testClosingAWindowReleasesOrderKeysInSeparatePortions(bool $end): void
    {
        $cleanup = new PeerCleanup();
        $session = new PeerSession(null, static function (): void {}, cleanup: $cleanup);
        $keys = [];
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN * 2; ++$i) {
            $keys["reader:{$i}"] = true;
        }
        $session->send('{}', groups: $keys);
        self::assertSame(1, $session->pendingOrderPosition('reader:0'));

        $end ? $session->end(PeerSessionEndReason::Silence) : $session->retire();
        self::assertSame(0, $session->pendingOrderPosition('reader:0'));
        self::assertNull($cleanup->runPortion());
        self::assertTrue($cleanup->hasPending());
        self::assertNull($cleanup->runPortion());
        self::assertTrue($cleanup->hasPending());
        self::assertNull($cleanup->runPortion());
        self::assertFalse($cleanup->hasPending());
    }

    public function testPackedSnapshotChargesCleanupReuseOnlyWhenWindowDiffersOrIndexedBytesRemain(): void
    {
        $window = 1024;
        $cleanup = new PeerCleanup();
        $session = new PeerSession(null, $this->unexpectedEnd(...), resendLimitBytes: $window, cleanup: $cleanup);

        $retired = PeerPayloadSpan::single(str_repeat('r', 100));
        $retiredRef = WeakReference::create($retired);
        $cleanup->retire($retired);
        unset($retired);
        self::assertTrue($cleanup->hasPending());
        self::assertNotNull($retiredRef->get());

        // Matching cleanup and window: pre-charged bytes must not be charged twice.
        $cleanup->reuse(60, $window);
        self::assertNotNull($retiredRef->get());
        $precharged = new PeerPayloadSnapshot(
            PeerPayloadSpan::single(str_repeat('a', 60)),
            $cleanup,
            indexedBytes: 0,
            packedWindowBytes: $window,
        );
        $precharged->sendTo($session);
        self::assertNotNull($retiredRef->get());

        // Matching cleanup and window with indexedBytes > 0: only indexedBytes are charged, not span->bytes.
        $partial = new PeerPayloadSnapshot(
            PeerPayloadSpan::single(str_repeat('b', 80)),
            $cleanup,
            indexedBytes: 20,
            packedWindowBytes: $window,
        );
        $partial->sendTo($session);
        self::assertNotNull($retiredRef->get());

        $completing = new PeerPayloadSnapshot(
            PeerPayloadSpan::single(str_repeat('c', 80)),
            $cleanup,
            indexedBytes: 20,
            packedWindowBytes: $window,
        );
        $completing->sendTo($session);
        self::assertNull($retiredRef->get());
        self::assertFalse($cleanup->hasPending());

        // Mismatched packedWindowBytes charges span->bytes against the session's window.
        $secondRetired = PeerPayloadSpan::single(str_repeat('s', 100));
        $secondRef = WeakReference::create($secondRetired);
        $cleanup->retire($secondRetired);
        unset($secondRetired);
        $mismatched = new PeerPayloadSnapshot(
            PeerPayloadSpan::single(str_repeat('d', 100)),
            $cleanup,
            indexedBytes: 0,
            packedWindowBytes: $window * 2,
        );
        $mismatched->sendTo($session);
        self::assertNull($secondRef->get());
        self::assertFalse($cleanup->hasPending());

        // Omitted (null) packedWindowBytes charges span->bytes against the session's window.
        $thirdRetired = PeerPayloadSpan::single(str_repeat('t', 100));
        $thirdRef = WeakReference::create($thirdRetired);
        $cleanup->retire($thirdRetired);
        unset($thirdRetired);
        $uncharged = new PeerPayloadSnapshot(PeerPayloadSpan::single(str_repeat('e', 100)), $cleanup);
        $uncharged->sendTo($session);
        self::assertNull($thirdRef->get());
        self::assertFalse($cleanup->hasPending());
    }
}
