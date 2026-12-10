<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerSignalDeadlines;
use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Cluster\Peer\Session\PeerAfterHoldFrame;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Constants\EnvConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use WeakReference;

final class PeerAfterHoldTest extends TestCase
{
    private int $now = 1_764_600_000_000;
    private PeerCleanup $work;
    private PeerSignalDeadlines $deadlines;
    /** @var list<string> Dispatches seen in order */
    private array $seen = [];
    /** @var list<DeliveryOutcome> Answers published by the original replies */
    private array $outcomes = [];
    private int $overflows = 0;

    protected function setUp(): void
    {
        $this->work = new PeerCleanup();
        $this->deadlines = new PeerSignalDeadlines(fn (): int => $this->now);
    }

    public function testTwoGroupsWaitForAllPredecessorsWhileAnIndependentFramePasses(): void
    {
        $hold = $this->hold();
        $hold->accept($this->frame('a1', 1, ['agent:a' => true]));
        $hold->accept($this->frame('a2', null, ['agent:a' => true]));
        $hold->accept($this->frame('b1', 2, ['agent:b' => true]));
        $hold->accept($this->frame('both', null, ['agent:a' => true, 'agent:b' => true]));
        $hold->accept($this->frame('a3', null, ['agent:a' => true]));
        $hold->accept($this->frame('independent', null, ['agent:c' => true]));
        self::assertSame(['independent'], $this->seen);
        self::assertFalse($this->work->hasPending());

        $hold->advanceThrough(1);
        self::assertSame(['independent'], $this->seen);
        $this->work->advance();
        self::assertSame(['independent', 'a1', 'a2'], $this->seen);
        self::assertFalse($this->work->hasPending());

        $hold->advanceThrough(2);
        $this->work->advance();
        self::assertSame(['independent', 'a1', 'a2', 'b1', 'both', 'a3'], $this->seen);
        self::assertFalse($this->work->hasPending());
    }

    #[TestWith([false], 'deadline wakes without RT progress')]
    #[TestWith([true], 'RT release checks the exact deadline before dispatch')]
    public function testExpiryReleasesTwoGroupsAndTheirOriginalByteCharge(bool $rtWakes): void
    {
        $hold = $this->hold(10);
        $hold->accept($this->frame('a1', 2, ['agent:a' => true], bytes: 2));
        $deadline = $this->now + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $reply = $this->reply($deadline);
        $hold->accept(new PeerAfterHoldFrame(6, 1, ['agent:a' => true, 'agent:b' => true],
            static fn () => self::fail('An expired request reached its handler'), $reply));
        $hold->accept($this->frame('b1', null, ['agent:b' => true], bytes: 2));
        self::assertSame([], $this->seen);
        self::assertSame([], $this->outcomes);

        $this->now = $deadline;
        if ($rtWakes) {
            $hold->advanceThrough(2);
            $this->work->advance();
            self::assertSame(['a1', 'b1'], $this->seen);
        } else {
            // Rebinding uses the fake UTC clock to mark the already due deadline ready on the native loop.
            $loop = new EventLoop();
            try {
                $this->deadlines->bind($loop);
                $loop->tick();
            } finally {
                $this->deadlines->bind(null);
                $loop->close();
            }
            self::assertSame([], $this->seen);
            $this->work->advance();
            self::assertSame(['b1'], $this->seen);

            // Exactly fills the space returned by expiry and the release of b1, while a1 is still held.
            $hold->accept($this->frame('a2', null, ['agent:a' => true], bytes: 8));
            $hold->advanceThrough(2);
            $this->work->advance();
            self::assertSame(['b1', 'a1', 'a2'], $this->seen);
        }
        self::assertSame([DeliveryOutcome::Expired], $this->outcomes);
        self::assertSame(0, $this->overflows);
    }

    public function testReleaseHandsTheOriginalReplyToTheHandlerBeforeItsDeadline(): void
    {
        $hold = $this->hold();
        $deadline = $this->now + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $reply = $this->reply($deadline);
        $reference = WeakReference::create($reply);
        $hold->accept(new PeerAfterHoldFrame(1, 1, [], static function (?PeerRequestReply $original) use ($reply): void {
            self::assertSame($reply, $original);
            $original->handle(static function (): void {});
        }, $reply));
        unset($reply);

        $this->now = $deadline - 1;
        $hold->advanceThrough(1);
        $this->work->advance();
        self::assertNull($reference->get(), 'The deadline owner released the dispatched reply');
        $this->now = $deadline;
        $hold->advanceThrough(2);
        $this->work->advance();
        self::assertSame([DeliveryOutcome::Done], $this->outcomes);
    }

    #[TestWith([3, 0], 'below the limit')]
    #[TestWith([4, 0], 'exactly the limit')]
    #[TestWith([5, 1], 'one byte above the limit')]
    public function testCapacityCountsOneOriginalLineAcrossTwoGroups(int $secondBytes, int $overflows): void
    {
        $hold = $this->hold(8);
        $hold->accept($this->frame('first', 1, ['agent:a' => true, 'agent:b' => true], bytes: 4));
        $hold->accept($this->frame('second', null, ['agent:b' => true], bytes: $secondBytes));
        self::assertSame($overflows, $this->overflows);
        $hold->advanceThrough(1);
        $this->work->advance();
        self::assertSame($overflows === 0 ? ['first', 'second'] : [], $this->seen);
        self::assertFalse($this->work->hasPending());

        if ($overflows === 0) {
            $hold->accept($this->frame('next', 2, ['agent:a' => true, 'agent:b' => true], bytes: 8));
            $hold->advanceThrough(2);
            $this->work->advance();
            self::assertSame(['first', 'second', 'next'], $this->seen);
            self::assertSame(0, $this->overflows);
        }
    }

    public function testAReadyCohortReleasesInBoundedPortions(): void
    {
        $hold = $this->hold();
        $frames = array_map(strval(...), range(1, 2 * PeerCleanup::STEPS_PER_TURN + 1));
        foreach ($frames as $name) {
            $hold->accept($this->frame($name, 1, ['agent:a' => true, 'agent:b' => true]));
        }
        self::assertFalse($this->work->hasPending());
        $hold->advanceThrough(1);
        $hold->advanceThrough(2);
        self::assertSame([], $this->seen);
        $this->work->advance();
        self::assertSame(array_slice($frames, 0, PeerCleanup::STEPS_PER_TURN), $this->seen);
        self::assertTrue($this->work->hasPending());
        $this->work->advance();
        self::assertSame(array_slice($frames, 0, 2 * PeerCleanup::STEPS_PER_TURN), $this->seen);
        $this->work->advance();
        self::assertSame($frames, $this->seen);
        self::assertFalse($this->work->hasPending());
    }

    public function testCloseRevokesScheduledReleaseAndFreesTheEntriesInPortions(): void
    {
        $hold = $this->hold();
        $deadline = $this->now + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $frames = [];
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $frame = new PeerAfterHoldFrame(1, 1, ['agent:a' => true, 'agent:b' => true],
                static fn () => self::fail('A closed generation dispatched work'), $this->reply($deadline));
            $frames[] = WeakReference::create($frame);
            $hold->accept($frame);
        }
        unset($frame);
        $hold->advanceThrough(1);
        $hold->close();
        self::assertCount(count($frames), array_filter($frames, static fn (WeakReference $frame): bool => $frame->get() !== null));

        // A deadline callback ahead of physical cleanup cannot answer for a closed generation.
        $this->now = $deadline;
        $loop = new EventLoop();
        try {
            $this->deadlines->bind($loop);
            $loop->tick();
        } finally {
            $this->deadlines->bind(null);
            $loop->close();
        }
        self::assertSame([], $this->outcomes);
        $this->work->advance();
        self::assertNotNull($frames[array_key_last($frames)]->get());
        self::assertNull($frames[0]->get());
        $this->work->advance();
        self::assertSame([], array_filter($frames, static fn (WeakReference $frame): bool => $frame->get() !== null));
        self::assertFalse($this->work->hasPending());
    }

    public function testIncomingAfterHoldLimitFromEnvEndsItsExactGeneration(): void
    {
        $limit = 4096;
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=' . $limit);
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $network->link('a', 'b');
            $network->run();
            $server = $network->server('b');
            $held = Closure::bind(fn (): PeerNodeSession => $this->sessions['a'], $server, PeerServer::class)();
            $dispatch = static fn () => self::fail('Neither held frame can dispatch without RT progress');

            $held->acceptIncoming(new PeerAfterHoldFrame($limit, 1, ['agent:reader' => true], $dispatch));
            self::assertNull($held->session->endReason());

            $received = $held->session->receivedThrough();
            $status = PeerAgentStatusDTO::started('reader', null, 1);
            $outcome = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $status);
            self::assertTrue($network->within('a', static fn () => $network->server('a')->sendToNode('b', $outcome)));
            $network->run();

            self::assertSame(PeerSessionEndReason::AfterHoldFull, $held->session->endReason());
            self::assertSame($received, $held->session->receivedThrough(), 'An unadmitted frame earns no receipt');
            self::assertNull($server->sessionClaimFor('a'));
            $ended = $server->inspectPeerSessions()[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS];
            self::assertSame(PeerSessionEndReason::AfterHoldFull->value, $ended[0][ClusterCommandConstants::FIELD_SESSION_END_REASON]);
        } finally {
            $network->close();
        }
    }

    private function hold(int $limit = PeerAfterHold::LIMIT_BYTES): PeerAfterHold
    {
        return new PeerAfterHold($this->work, $this->deadlines, function (): void {
            ++$this->overflows;
        }, completedThrough: 0, limitBytes: $limit);
    }

    /** @param array<string, true> $groups Local order keys for this frame */
    private function frame(string $name, ?int $after, array $groups, int $bytes = 1): PeerAfterHoldFrame
    {
        return new PeerAfterHoldFrame($bytes, $after, $groups, function () use ($name): void {
            $this->seen[] = $name;
        });
    }

    private function reply(int $deadline): PeerRequestReply
    {
        return new PeerRequestReply(function (PeerRequestOutcome $outcome): void {
            $this->outcomes[] = $outcome->outcome;
        }, deadlineAtMs: $deadline);
    }
}
