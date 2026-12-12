<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Runtime;

use Closure;
use Hilos\Cluster\Peer\Topic\FreezePeerTurn;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use PHPUnit\Framework\TestCase;
use SplQueue;

/**
 * A frame of another kind a host writes to the link of an RT stream goes in its turn among the
 * stream's operations: behind the final part of every operation taken before it, ahead of every
 * operation taken after it, and at once when nothing taken before it is still being sent.
 */
final class RtSyncStreamChannelTurnTest extends TestCase
{
    use UnwritableRtRowFixture;

    private const string COLLECTION = 'streamRows';

    private const string SIGNAL = 'signal';

    /** @var list<string> What reached the link, in order: parts by sequence and part, skips by sequence, and the host's own frames */
    private array $wire = [];

    public function testAFrameWrittenBetweenTheTwoPartsOfAWriteGoesRightBehindItsFinalPartAndAheadOfTheNextWrite(): void
    {
        $channel = $this->channel();
        $channel->send($this->twoPartWrite('row-1'));
        $this->assertSame(['part 1.0'], $this->wire, 'The second part waits for the receiver\'s next');

        $this->signal($channel);
        $channel->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-2', ['owner' => null]));
        $this->assertSame(['part 1.0'], $this->wire, 'Neither the signal nor the later write overtakes the part still owed');

        $channel->receive(RtSyncStreamFrame::ack($channel->streamId, 1, 0, RtSyncStreamStatus::Next));
        $this->assertSame(['part 1.0', 'final part 1.1', self::SIGNAL, 'final part 2.0'], $this->wire);
    }

    public function testAFrameGoesAtOnceWhenEveryWriteTakenBeforeItIsOutWhole(): void
    {
        $channel = $this->channel();
        $this->signal($channel);
        $channel->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
        $this->signal($channel);

        $this->assertSame([self::SIGNAL, 'final part 1.0', self::SIGNAL], $this->wire,
            'A write out whole holds nothing back while it waits for its answer');
    }

    public function testAFrameWrittenBeforeThePassCutTheWriteTakenAheadOfItGoesBehindThatWrite(): void
    {
        $channel = $this->channel(static function (): void {
        });
        $channel->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
        $this->signal($channel);
        $this->assertSame([], $this->wire, 'The pass did not run yet, so the signal waits for the write');

        while ($channel->pump(new RtWorkBudget())) {
        }
        $this->assertSame(['final part 1.0', self::SIGNAL], $this->wire);
    }

    public function testPreparedWorkerNoticesSpendOneStepAtTheirOriginalTurn(): void
    {
        $channel = $this->channel(static function (): void {});
        foreach (['first', 'second', 'third'] as $label) {
            $channel->writeInTurn(function () use ($label): void {
                $this->wire[] = $label;
            }, budgeted: true);
        }
        $channel->send(new RtSyncCreatedSignalData(self::COLLECTION, 'later', ['owner' => null]));
        self::assertSame([], $this->wire);
        self::assertTrue($channel->pump(new RtWorkBudget(1)));
        self::assertSame(['first'], $this->wire);
        self::assertTrue($channel->pump(new RtWorkBudget(1)));
        self::assertSame(['first', 'second'], $this->wire);
        while ($channel->pump(new RtWorkBudget())) {
        }
        self::assertSame(['first', 'second', 'third', 'final part 1.0'], $this->wire);
    }

    public function testReverseCreditUsesItsOwnSlotWhilePeerFollowersWaitForOrdinaryBudget(): void
    {
        $answers = [];
        $slot = false;
        $channel = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$answers): void {
                $answers[] = $frame;
            },
            static fn (): null => null,
            static fn () => null,
            hasWriteSlot: static function () use (&$slot): bool {
                return $slot;
            },
        );
        $turn = new FreezePeerTurn(static fn () => null);
        $channel->reservePeerFreezeTurn($turn, $turn->canVisit(...), static function () use ($turn): bool {
            $turn->open();
            return false;
        });
        $followers = new SplQueue();
        foreach (['stop', 'signal'] as $label) {
            $followers->enqueue([function () use ($label): void {
                $this->wire[] = $label;
            }, null]);
        }
        $channel->writePeerFreezeFollower($followers);

        $peer = new RtSyncStreamChannel($channel->receive(...), static fn (): null => null);
        $peer->send($this->twoPartWrite('reverse'));
        while ($channel->pump(new RtWorkBudget())) {
        }
        self::assertTrue($channel->hasPendingAnswer());
        $slot = true;
        $zero = new RtWorkBudget(0);
        self::assertFalse($channel->pump($zero));
        self::assertFalse($channel->hasPendingAnswer());
        self::assertEquals([RtSyncStreamFrame::ack($peer->streamId, 1, 0, RtSyncStreamStatus::Next)], $answers);
        self::assertSame([], $this->wire);

        $turn->close();
        $channel->releasePeerFreezeTurn($turn);
        self::assertTrue($channel->pump($zero));
        self::assertSame([], $this->wire);
        $one = new RtWorkBudget(1);
        self::assertTrue($channel->pump($one));
        self::assertSame(1, $one->usedSteps());
        self::assertSame(['stop'], $this->wire);
        self::assertFalse($channel->pump(new RtWorkBudget(1)));
        self::assertFalse($channel->hasPeerFreezeFollowers());
        self::assertSame(['stop', 'signal'], $this->wire);
    }

    /**
     * A snapshot is an operation of the stream like a write: a frame the host writes after the
     * snapshot was taken - the thaw of a row, a signal to an agent - goes behind its final part.
     */
    public function testAFrameWrittenAfterASnapshotWasTakenGoesBehindItsFinalPart(): void
    {
        $channel = $this->channel(static function (): void {
        });
        // Cut where this process holds no RT state, so the snapshot is one empty part.
        $previous = Hilos::$rt;
        Hilos::$rt = null;
        try {
            $channel->sendSnapshot(self::COLLECTION, RtSnapshotScope::whole());
        } finally {
            Hilos::$rt = $previous;
        }
        $this->signal($channel);
        $this->assertSame([], $this->wire, 'The pass did not cut the snapshot yet, so the signal waits for it');

        while ($channel->pump(new RtWorkBudget())) {
        }
        $this->assertSame(['final part 1.0', self::SIGNAL], $this->wire);
    }

    public function testAFrameBehindAWriteDroppedBeforeItsFirstPartGoesRightBehindItsSkip(): void
    {
        $channel = $this->channel(static function (): void {
        });
        $channel->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', $this->rowPastTheDoor('')));
        $this->signal($channel);
        $channel->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-2', ['owner' => null]));
        $this->assertSame([], $this->wire, 'The pass did not run yet, so the signal waits for the write');

        while ($channel->pump(new RtWorkBudget())) {
        }
        $this->assertSame(['skip 1', self::SIGNAL, 'final part 2.0'], $this->wire,
            'The signal keeps its turn: behind the place of the write taken before it, ahead of the write taken after it');
    }

    public function testAFrameBehindAWriteAnsweredBeforeItsEndGoesOnceTheWriteIsGivenUp(): void
    {
        $channel = $this->channel();
        $channel->send($this->twoPartWrite('row-1'));
        $this->signal($channel);

        $channel->receive(RtSyncStreamFrame::ack($channel->streamId, 1, 0, RtSyncStreamStatus::Refused));
        $this->assertSame(['part 1.0', self::SIGNAL], $this->wire, 'A write given up does not hold the signal');
        $this->assertTrue($channel->isIdle());
    }

    public function testWriteInTurnCallsUnwrittenSynchronouslyAfterWorkerOutgoingRetires(): void
    {
        $channel = $this->channel();
        $channel->retireWorkerOutgoing();

        $unwritten = 0;
        $channel->writeInTurn(
            function (): void {
                $this->wire[] = self::SIGNAL;
            },
            unwritten: static function () use (&$unwritten): void {
                ++$unwritten;
            },
        );

        self::assertSame([], $this->wire);
        self::assertSame(1, $unwritten);
    }

    public function testBehindWritesCallUnwrittenWhenDiscardedOnWorkerOutgoingRetirement(): void
    {
        $channel = $this->channel();
        $channel->send($this->twoPartWrite('row-1'));
        self::assertSame(['part 1.0'], $this->wire);

        $unwritten = [];
        $channel->writeInTurn(
            function (): void {
                $this->wire[] = 'ordinary';
            },
            unwritten: static function () use (&$unwritten): void {
                $unwritten[] = 'ordinary';
            },
        );
        $channel->writeInTurn(
            function (): void {
                $this->wire[] = 'budgeted';
            },
            budgeted: true,
            unwritten: static function () use (&$unwritten): void {
                $unwritten[] = 'budgeted';
            },
        );
        self::assertSame(['part 1.0'], $this->wire);
        self::assertSame([], $unwritten);

        try {
            $channel->retireWorkerOutgoing();
            while (RtNativeRetirement::hasPending()) {
                RtNativeRetirement::advance(new RtWorkBudget());
            }
            self::assertSame(['part 1.0'], $this->wire);
            self::assertSame(['ordinary', 'budgeted'], $unwritten);
        } finally {
            while (RtNativeRetirement::hasPending()) {
                RtNativeRetirement::advance(new RtWorkBudget());
            }
        }
    }

    public function testBehindWriteWithUnwrittenRunsWriteAndSkipsUnwrittenWhenTurnCompletes(): void
    {
        $channel = $this->channel();
        $channel->send($this->twoPartWrite('row-1'));

        $unwritten = 0;
        $channel->writeInTurn(
            function (): void {
                $this->wire[] = self::SIGNAL;
            },
            unwritten: static function () use (&$unwritten): void {
                ++$unwritten;
            },
        );

        $channel->receive(RtSyncStreamFrame::ack($channel->streamId, 1, 0, RtSyncStreamStatus::Next));
        self::assertSame(['part 1.0', 'final part 1.1', self::SIGNAL], $this->wire);
        self::assertSame(0, $unwritten);
    }

    /**
     * @param ?Closure(RtSyncStreamChannel): void $wake Host pass the channel is pumped on; null pumps at once
     * @param ?Closure(RtSyncStreamFrame): void $sent Observes the actual frames for delivery to another channel
     * @return RtSyncStreamChannel Sending end whose frames go to the wire log
     */
    private function channel(?Closure $wake = null, ?Closure $sent = null): RtSyncStreamChannel
    {
        return new RtSyncStreamChannel(
            function (RtSyncStreamFrame $frame) use ($sent): void {
                $part = "part {$frame->sequence}.{$frame->part}";
                $this->wire[] = match (true) {
                    $frame->isSkip() => "skip {$frame->sequence}",
                    $frame->final => "final {$part}",
                    default => $part,
                };
                if ($sent !== null) {
                    $sent($frame);
                }
            },
            static fn (): null => null,
            $wake,
        );
    }

    /**
     * @param RtSyncStreamChannel $channel Channel the host writes its frame through
     */
    private function signal(RtSyncStreamChannel $channel): void
    {
        $channel->writeInTurn(function (): void {
            $this->wire[] = self::SIGNAL;
        });
    }

    /**
     * @param string $stateId Row the write creates
     * @return RtSyncCreatedSignalData A create whose row does not fit one part
     */
    private function twoPartWrite(string $stateId): RtSyncCreatedSignalData
    {
        return new RtSyncCreatedSignalData(self::COLLECTION, $stateId, ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]);
    }
}
