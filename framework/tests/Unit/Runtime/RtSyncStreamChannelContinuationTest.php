<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Runtime;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamKeptFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

/**
 * What an RT stream owes so that it can go on past the writer it began on. An operation goes out in the
 * position of the revision it was taken under, and one dropped before its first part leaves a skip there,
 * so the receiving end hears of every position; a skip closes its position and is answered `skipped` in
 * its turn. The sending end keeps what went out unanswered, cuts nothing while it has no writer, and hands
 * the kept frames over for the next one without beginning anything again. The receiving end writes no
 * answer into nothing and answers a repeat instead: `next` for the part it read last, the closing answer
 * of a position it closed, nothing for one it has not answered yet.
 */
final class RtSyncStreamChannelContinuationTest extends TestCase
{
    use UnwritableRtRowFixture;

    private const string COLLECTION = 'streamRows';

    /** @var list<RtSyncStreamFrame> Frames the sending end wrote and the case has not carried yet */
    private array $toReceiver = [];

    /** @var list<RtSyncStreamFrame> Frames the receiving end wrote and the case has not carried yet */
    private array $toSender = [];

    /** @var list<array{int, int}> Position of every part the sending end cut, in order: sequence and part */
    private array $cut = [];

    /** @var list<RtSyncStreamOperation> Operations handed to the receiving host, in order */
    private array $delivered = [];

    /** @var list<int> Revision of everything handed to the receiving host, writes and snapshots, in order */
    private array $revisions = [];

    /** @var list<int> Incoming terminal prefixes seen when the host is asked to schedule a pass */
    private array $incomingAdvances = [];

    /** Whether an apply the receiving host runs in portions may end */
    private bool $applyMayEnd = true;

    /** Whether the receiving host refuses what it is handed */
    private bool $refuses = false;

    /** Whether the sending end's host has a writer */
    private bool $senderHasWriter = true;

    /** Whether the receiving end's host has a writer */
    private bool $receiverHasWriter = true;

    /** What the sending end's host says of its own writing when asked for a mark */
    private int $mark = 0;

    /** The receiver records applied, refused and skipped positions at their terminal outcomes, whatever the writer. */
    public function testTheIncomingPrefixAdvancesOnlyOnTerminalOutcomesEvenWithoutAWriter(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1', 1));
        $this->sendEmptySnapshot($sender);
        $this->drain($sender);
        [$firstPart] = array_splice($this->toReceiver, 0);

        $receiver->receive($firstPart);
        $this->drain($receiver);
        $receiver->receive($firstPart);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Next], [1, 0, RtSyncStreamStatus::Next]], $this->answers($this->toSender));
        $this->assertSame(0, $receiver->incomingCompletedThrough());
        $this->assertSame([], $this->incomingAdvances);
        $this->answer($sender);
        $this->drain($sender);
        [$final, $snapshot] = $this->toReceiver;
        $skip = RtSyncStreamFrame::skip($sender->streamId, 3);

        $this->receiverHasWriter = false;
        $this->applyMayEnd = false;
        $receiver->receive($final);
        $this->assertTrue($receiver->pump(new RtWorkBudget()));
        $receiver->receive($final);
        $this->assertSame(0, $receiver->incomingCompletedThrough(), 'The final part was accepted and its apply is still open');
        $this->assertSame([], $this->incomingAdvances);
        $this->applyMayEnd = true;
        $this->drain($receiver);
        $this->assertSame([1], $this->incomingAdvances);

        $this->refuses = true;
        $receiver->receive($snapshot);
        $this->assertSame(1, $receiver->incomingCompletedThrough(), 'The snapshot final part is waiting to be processed');
        $this->drain($receiver);
        $this->assertSame([1, 2], $this->incomingAdvances);
        $receiver->receive($skip);
        $this->assertSame(2, $receiver->incomingCompletedThrough(), 'The skip still waits for its turn');
        $this->drain($receiver);
        $this->assertSame([1, 2, 3], $this->incomingAdvances);
        $this->assertSame([], $this->toSender, 'The terminal outcomes were recorded without a reverse writer');

        $this->receiverHasWriter = true;
        $this->assertSame([], $this->resume($receiver));
        $receiver->receive($final);
        $receiver->receive($snapshot);
        $receiver->receive($skip);
        $this->assertSame([
            [1, 1, RtSyncStreamStatus::Applied],
            [2, 0, RtSyncStreamStatus::Refused],
            [3, 0, RtSyncStreamStatus::Skipped],
        ], $this->answers($this->toSender));
        $this->assertSame([1, 2], $this->revisions, 'The host processes the write and snapshot once each');
        $this->assertSame(3, $receiver->incomingCompletedThrough());
        $this->assertSame([1, 2, 3], $this->incomingAdvances, 'A change of writer and repeats schedule no new pass');
    }

    /** A host may settle accepted writes on its own turn, in a different order from their reception. */
    public function testTheIncomingPrefixStopsAtEachOpenPositionAndIncludesClosuresBehindIt(): void
    {
        $settlements = [];
        [$sender, $receiver] = $this->pair(static function (RtSyncStreamOperation $operation, Closure $settled) use (&$settlements): null {
            $settlements[$operation->revision] = $settled;

            return null;
        });
        foreach (['w1', 'w2', 'w3', 'w4'] as $row) {
            $sender->send($this->write($row));
        }
        $this->drain($sender);
        [, $second] = $this->toReceiver;
        $receiver->receive($second);
        $this->assertSame([[2, 0, RtSyncStreamStatus::Gap]], $this->answers($this->toSender));
        $this->assertSame(0, $receiver->incomingCompletedThrough(), 'A gap closes no position');
        $this->carry($sender, $receiver);
        $this->assertSame([1, 2, 3, 4], array_keys($settlements));

        $settlements[2](true);
        $settlements[4](true);
        $receiver->receive($second);
        $this->assertSame(0, $receiver->incomingCompletedThrough());
        $this->assertSame([], $this->incomingAdvances, 'Closures and repeats behind the first open position wake nothing');

        $settlements[1](true);
        $this->assertSame(2, $receiver->incomingCompletedThrough());
        $this->assertSame([2], $this->incomingAdvances);
        $settlements[3](true);
        $this->assertSame(4, $receiver->incomingCompletedThrough());
        $this->assertSame([2, 4], $this->incomingAdvances);
    }

    public function testASkipInTheExpectedPositionIsAnsweredSkippedAndTheOperationBehindItIsApplied(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1'));
        $this->drain($sender);
        [$write] = $this->toReceiver;

        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 1));
        $receiver->receive(RtSyncStreamFrame::part($write->streamId, 2, $write->part, $write->final, $write->data));
        $this->assertTrue($receiver->isReading(), 'A skip accepted waits for its turn as a part does');
        $this->drain($receiver);

        $this->assertSame(['w1'], $this->deliveredRows(), 'The skip hands the host nothing, and the stream goes on behind it');
        $this->assertSame([[1, 0, RtSyncStreamStatus::Skipped], [2, 0, RtSyncStreamStatus::Applied]], $this->answers($this->toSender));
        $this->assertTrue($receiver->isIdle());
    }

    public function testASkipIsNotAnsweredAheadOfTheOperationReadBeforeIt(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1'));
        $this->drain($sender);
        $this->applyMayEnd = false;

        $receiver->receive($this->toReceiver[0]);
        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 2));
        $this->assertTrue($receiver->pump(new RtWorkBudget()), 'The apply of the write is not over within one allowance');
        $this->assertSame([], $this->toSender, 'The skip behind a write still being applied is not answered yet');

        $this->applyMayEnd = true;
        $this->drain($receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Applied], [2, 0, RtSyncStreamStatus::Skipped]], $this->answers($this->toSender));
    }

    public function testASkipFromAheadIsAnsweredGapAndLeavesThePositionWhereItIs(): void
    {
        [$sender, $receiver] = $this->pair();

        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 2));
        $this->assertSame([[2, 0, RtSyncStreamStatus::Gap]], $this->answers($this->toSender), 'A stream opens at its first position');

        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 1));
        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 3));
        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 2));
        $this->drain($receiver);
        $this->assertSame([
            [2, 0, RtSyncStreamStatus::Gap],
            [3, 0, RtSyncStreamStatus::Gap],
            [1, 0, RtSyncStreamStatus::Skipped],
            [2, 0, RtSyncStreamStatus::Skipped],
        ], $this->answers($this->toSender), 'A skip from ahead moves nothing, and the expected one is still taken after it');
    }

    public function testASkippedAnswerClosesWhatTheSenderWaitsFor(): void
    {
        [$sender] = $this->pair();
        $told = false;
        $sender->send($this->write('w1'));
        $this->drain($sender);
        $sender->afterAnswered(static function () use (&$told): void {
            $told = true;
        });
        $this->assertFalse($sender->isIdle());

        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Skipped));
        $this->assertTrue($told, 'A position answered skipped is answered');
        $this->assertTrue($sender->isIdle());
    }

    public function testAWriteDroppedBeforeItsFirstPartLeavesASkipInItsPosition(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1'));
        $sender->send($this->unwritable('w2'));
        $sender->send($this->write('w3'));
        $this->drain($sender);
        $this->assertSame(
            [[RtSyncStreamFrame::KIND_PART, 1], [RtSyncStreamFrame::KIND_SKIP, 2], [RtSyncStreamFrame::KIND_PART, 3]],
            array_map(static fn (RtSyncStreamFrame $frame) => [$frame->kind, $frame->sequence], $this->toReceiver),
            'The dropped write keeps its position, and the write behind it its own',
        );

        $this->carry($sender, $receiver);
        $this->assertSame(['w1', 'w3'], $this->deliveredRows());
        $this->assertSame([1, 3], $this->revisions, 'Each write is read under the revision whose position it went out in');
        $this->assertSame(
            [[1, 0, RtSyncStreamStatus::Applied], [2, 0, RtSyncStreamStatus::Skipped], [3, 0, RtSyncStreamStatus::Applied]],
            $this->answers($this->toSender),
            'The receiving end hears of every position in turn: no gap follows the dropped write',
        );
        $this->answer($sender);
        $this->assertTrue($sender->isIdle());
        $this->assertTrue($receiver->isIdle());
    }

    public function testAnOperationGoesOutInThePositionOfItsRevisionWhateverItsKindAndARefusedTakeSpendsNone(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1'));
        try {
            $sender->send(new RtSyncCreatedSignalData(self::COLLECTION, 'w0', ['ratio' => NAN]));
            $this->fail('A float that is not finite is refused before its write is taken');
        } catch (InvalidFormatException) {
            $this->assertSame([], $this->cut, 'The pass did not run yet');
        }
        $this->sendEmptySnapshot($sender);
        $sender->send($this->write('w3'));
        $this->carry($sender, $receiver);

        $this->assertSame([[1, 0], [2, 0], [3, 0]], $this->cut);
        $this->assertSame([1, 2, 3], $this->revisions,
            'Writes and snapshots share one count, the refused take spent none of it, and each is read in the position of its revision');
        $this->assertSame(
            [[1, 0, RtSyncStreamStatus::Applied], [2, 0, RtSyncStreamStatus::Applied], [3, 0, RtSyncStreamStatus::Applied]],
            $this->answers($this->toSender),
        );
    }

    public function testASkipIsKeptWithTheHostsMarkAndWrittenAgainOnTheNextWriterUntilItIsAnswered(): void
    {
        [$sender, $receiver] = $this->pair();
        $this->mark = 5;
        $sender->send($this->unwritable('w1'));
        $this->drain($sender);
        $this->assertSame([[1, 0, false, 5]], $this->kept($sender), 'A skip out unanswered is kept, marked as it went out');
        $this->assertFalse($sender->isIdle());

        // The writer is cut with the skip on its way: the skip never arrives.
        $this->toReceiver = [];
        $this->mark = 8;
        $this->assertSame([[1, 0, false, 5]], $this->resume($sender));
        $this->assertTrue($this->toReceiver[0]->isSkip(), 'What is written again is the skip as it went out');
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Skipped]], $this->answers($this->toSender));

        // The next writer is cut with the answer on its way back: the skip is sent once more.
        $this->toSender = [];
        $this->assertSame([[1, 0, false, 5]], $this->resume($sender), 'A skip not answered yet is handed over at every change of writer');
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Skipped]], $this->answers($this->toSender),
            'The repeat of a skip is given the answer its position closed with');
        $this->answer($sender);

        $this->assertSame([], $this->kept($sender), 'The answer frees the skip');
        $this->assertSame([[1, 0]], $this->cut, 'The channel wrote the skip once: the rest were its host writing it again');
        $this->assertSame([], $this->delivered);
        $this->assertTrue($sender->isIdle());
        $this->assertTrue($receiver->isIdle());
    }

    public function testASkipTakesAPlaceOfTheWindowUntilItIsAnswered(): void
    {
        [$sender] = $this->pair();
        for ($index = 1; $index <= 64; ++$index) {
            $sender->send($this->unwritable('w' . $index));
        }
        $sender->send($this->write('w65'));
        $this->drain($sender);
        $this->assertCount(64, $this->toReceiver, 'The skips fill the window, and the write behind them waits');
        $this->assertCount(64, $this->kept($sender));

        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Skipped));
        $this->drain($sender);
        $this->assertSame([65, 0, true, 0], $this->kept($sender)[63], 'A skip answered makes room for exactly one more position');
        $this->assertCount(65, $this->toReceiver);
    }

    public function testWhatWentOutUnansweredIsKeptWithTheHostsMarkUntilItsAnswerFreesIt(): void
    {
        [$sender] = $this->pair();
        $sender->send($this->write('w1', 1));
        $sender->send($this->write('w2'));
        $this->mark = 7;
        $this->drain($sender);
        $this->assertSame([[1, 0, false, 7]], $this->kept($sender), 'The part waiting for its next is kept, marked as it went out');

        $this->mark = 9;
        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Next));
        $this->assertSame([], $this->kept($sender), 'A credited part is let go of at once');
        $this->drain($sender);
        $this->assertSame([[1, 1, true, 9], [2, 0, true, 9]], $this->kept($sender),
            'The credited part is let go of, and the last part of each operation waiting for its answer is kept, in ascending position');

        $this->mark = 12;
        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 2, 0, RtSyncStreamStatus::Applied));
        $this->assertSame([[1, 1, true, 9]], $this->kept($sender),
            'A closing answer frees its frame, and a kept frame keeps the mark it went out under');

        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 1, 1, RtSyncStreamStatus::Refused));
        $this->assertSame([], $this->kept($sender));
        $this->assertTrue($sender->isIdle());
    }

    public function testNoMoreIsKeptThanTheOperationsThatMayWaitForTheirAnswers(): void
    {
        [$sender] = $this->pair();
        for ($index = 1; $index <= 70; ++$index) {
            $sender->send($this->write('w' . $index));
        }
        $this->drain($sender);
        $this->assertCount(64, $this->toReceiver, 'The window lets no more operations out unanswered');
        $this->assertCount(64, $this->kept($sender));

        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Applied));
        $this->drain($sender);
        $kept = $this->kept($sender);
        $this->assertCount(64, $kept, 'An answered frame makes room for exactly one more');
        $this->assertSame([2, 65], [$kept[0][0], $kept[63][0]]);
    }

    public function testWithoutAWriterNoPartIsCutAndTheStreamGoesOnOnceThereIsOne(): void
    {
        [$sender, $receiver] = $this->pair();
        $this->senderHasWriter = false;
        $sender->send($this->write('w1'));
        $this->assertFalse($sender->pump(new RtWorkBudget()), 'No allowance advances a stream that has no writer');
        $this->assertSame([], $this->cut);
        $this->assertTrue($sender->isWriting(), 'The write was not cut into nothing: it waits where it was');
        $this->assertSame([], $this->kept($sender));

        $this->senderHasWriter = true;
        $this->assertSame([], $this->resume($sender), 'Nothing went out, so nothing is sent again');
        $this->carry($sender, $receiver);
        $this->assertSame(['w1'], $this->deliveredRows());
        $this->assertSame([[1, 0, RtSyncStreamStatus::Applied]], $this->answers($this->toSender));
    }

    public function testWithoutAWriterNoAnswerIsWrittenAndTheRepeatOnTheNextWriterIsAnswered(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1', 1));
        $this->receiverHasWriter = false;
        $this->carry($sender, $receiver);
        $this->assertSame([], $this->toSender, 'The credit for the next part is not written into nothing');

        $this->receiverHasWriter = true;
        $this->assertSame([[1, 0, false, 0]], $this->resume($sender));
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Next]], $this->answers($this->toSender), 'The repeat of the part read is answered next');
        $this->answer($sender);

        $this->receiverHasWriter = false;
        $this->carry($sender, $receiver);
        $this->assertSame(['w1'], $this->deliveredRows(), 'The write is applied while its answer has nowhere to go');
        $this->assertSame([], $this->toSender);

        $this->receiverHasWriter = true;
        $this->assertSame([[1, 1, true, 0]], $this->resume($sender));
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 1, RtSyncStreamStatus::Applied]], $this->answers($this->toSender),
            'The repeat of the final part is given the answer its position closed with');
        $this->assertSame(['w1'], $this->deliveredRows(), 'and the write is not applied again');
        $this->answer($sender);
        $this->assertTrue($sender->isIdle());
        $this->assertTrue($receiver->isIdle());
    }

    public function testAWriteBegunOnOneWriterGoesOnOnAnotherFromWhereItStood(): void
    {
        [$sender, $receiver] = $this->pair();
        $row = ['blob' => str_repeat('x', 2 * RtSyncStreamFrame::MAX_PART_BYTES), 'tail' => 'end'];
        $sender->send(new RtSyncCreatedSignalData(self::COLLECTION, 'w1', $row));
        $this->carry($sender, $receiver);
        $this->answer($sender);
        $this->mark = 4;
        $this->drain($sender);
        $this->assertSame([[1, 0], [1, 1]], $this->cut);

        // The writer is cut with the second part on its way: the part never arrives.
        $this->toReceiver = [];
        $this->senderHasWriter = false;
        $this->assertFalse($sender->pump(new RtWorkBudget()));
        $this->senderHasWriter = true;
        $this->mark = 6;
        $this->assertSame([[1, 1, false, 4]], $this->resume($sender), 'Only the part that may not have arrived is sent again, as it was cut');
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 1, RtSyncStreamStatus::Next]], $this->answers($this->toSender));

        // The next writer is cut with the answer on its way back: the part is sent once more.
        $this->toSender = [];
        $this->assertSame([[1, 1, false, 4]], $this->resume($sender), 'A part not answered yet is handed over at every change of writer');
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 1, RtSyncStreamStatus::Next]], $this->answers($this->toSender), 'The part read once is answered next again');
        $this->answer($sender);
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 2, RtSyncStreamStatus::Applied]], $this->answers($this->toSender));
        $this->answer($sender);

        $this->assertSame([[1, 0], [1, 1], [1, 2]], $this->cut, 'Every part was cut once: the write did not begin again');
        $this->assertCount(1, $this->delivered);
        $data = $this->delivered[0]->signalData();
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $data);
        $this->assertSame($row, $data->row, 'The copy on the receiving end is the write as it was taken');
        $this->assertTrue($sender->isIdle());
        $this->assertTrue($receiver->isIdle());
    }

    public function testARepeatOfAClosedPositionIsGivenItsClosingAnswerAgainAndNothingIsAppliedAgain(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1'));
        $sender->send($this->write('w2'));
        $this->drain($sender);
        [$first, $second] = $this->toReceiver;
        $skip = RtSyncStreamFrame::skip($sender->streamId, 3);
        $receiver->receive($first);
        $this->drain($receiver);
        $this->refuses = true;
        $receiver->receive($second);
        $receiver->receive($skip);
        $this->drain($receiver);
        $this->assertSame(
            [[1, 0, RtSyncStreamStatus::Applied], [2, 0, RtSyncStreamStatus::Refused], [3, 0, RtSyncStreamStatus::Skipped]],
            $this->answers($this->toSender),
        );
        $this->toSender = [];

        $receiver->receive($skip);
        $receiver->receive($second);
        $receiver->receive($first);
        $receiver->receive(RtSyncStreamFrame::part($sender->streamId, 3, 0, true, $first->data));
        $this->assertFalse($receiver->isReading(), 'A repeat is not read');
        $this->assertSame([
            [3, 0, RtSyncStreamStatus::Skipped],
            [2, 0, RtSyncStreamStatus::Refused],
            [1, 0, RtSyncStreamStatus::Applied],
            [3, 0, RtSyncStreamStatus::Skipped],
        ], $this->answers($this->toSender), 'Each repeat is given what its position closed with, whatever frame repeats it');
        $this->assertSame(['w1', 'w2'], $this->deliveredRows(), 'The host is handed nothing twice');
    }

    public function testARepeatOfThePartLastTakenIsAnsweredNextOnceThePartIsRead(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1', 1));
        $this->drain($sender);
        [$part] = $this->toReceiver;

        $receiver->receive($part);
        $receiver->receive($part);
        $this->assertSame([], $this->toSender, 'A part not read yet is answered when it is read, and its repeat not at all');
        $this->drain($receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Next]], $this->answers($this->toSender));

        $receiver->receive($part);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Next], [1, 0, RtSyncStreamStatus::Next]], $this->answers($this->toSender),
            'The repeat of a part read is answered next again');
        $this->assertSame([], $this->delivered);
    }

    public function testARepeatOfAPositionAcceptedAndNotAnsweredYetIsLeftToItsAnswer(): void
    {
        [$sender, $receiver] = $this->pair();
        $sender->send($this->write('w1'));
        $this->drain($sender);
        [$final] = $this->toReceiver;
        $skip = RtSyncStreamFrame::skip($sender->streamId, 2);
        $this->applyMayEnd = false;

        $receiver->receive($final);
        $receiver->receive($skip);
        $this->assertTrue($receiver->pump(new RtWorkBudget()), 'The apply of the write is not over within one allowance');
        $receiver->receive($final);
        $receiver->receive($skip);
        $this->assertTrue($receiver->pump(new RtWorkBudget()));
        $this->assertSame([], $this->toSender, 'Neither repeat is answered ahead of the answer its position still owes');

        $this->applyMayEnd = true;
        $this->drain($receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Applied], [2, 0, RtSyncStreamStatus::Skipped]], $this->answers($this->toSender),
            'Each position is answered once, when it is due');
        $this->assertSame(['w1'], $this->deliveredRows());
    }

    public function testTheClosingAnswersOfTheLast64PositionsAreRemembered(): void
    {
        [$sender, $receiver] = $this->pair();
        for ($position = 1; $position <= 65; ++$position) {
            $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, $position));
        }
        $this->drain($receiver);
        $this->assertCount(65, $this->toSender);
        $this->toSender = [];

        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 1));
        $this->assertSame([], $this->toSender, 'The 65th position closed pushed the first one out');
        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 2));
        $receiver->receive(RtSyncStreamFrame::skip($sender->streamId, 65));
        $this->assertSame([[2, 0, RtSyncStreamStatus::Skipped], [65, 0, RtSyncStreamStatus::Skipped]], $this->answers($this->toSender));
    }

    public function testTheEarliestPositionWaitingHoldsTheWindowHoweverFewWaitBesideIt(): void
    {
        [$sender] = $this->pair();
        for ($index = 1; $index <= 70; ++$index) {
            $sender->send($this->write('w' . $index));
        }
        $this->drain($sender);
        for ($position = 2; $position <= 64; ++$position) {
            $sender->receive(RtSyncStreamFrame::ack($sender->streamId, $position, 0, RtSyncStreamStatus::Applied));
        }
        $this->drain($sender);
        $this->assertSame([[1, 0, true, 0]], $this->kept($sender), 'One position waits for its answer');
        $this->assertCount(64, $this->toReceiver, 'and no position 64 or more past it is cut, though the others are answered');

        $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Applied));
        $this->drain($sender);
        $this->assertCount(70, $this->toReceiver, 'Its answer lets the rest out');
    }

    public function testAPositionWhoseAnswerWasLostOnTwoWritersRunningIsAnsweredOnTheThird(): void
    {
        [$sender, $receiver] = $this->pair();
        for ($index = 1; $index <= 64; ++$index) {
            $sender->send($this->write('w' . $index));
        }
        $told = 0;
        $sender->afterAnswered(static function () use (&$told): void {
            ++$told;
        });
        $this->drain($sender);
        $others = array_splice($this->toReceiver, 0);
        $first = array_shift($others);

        // The first writer is cut: the first write is applied with nowhere to answer.
        $this->receiverHasWriter = false;
        $receiver->receive($first);
        $this->drain($receiver);
        $this->assertSame([], $this->toSender);

        // On the second writer the others are answered, and the repeat of the first one is answered behind them.
        $this->receiverHasWriter = true;
        foreach ($others as $frame) {
            $receiver->receive($frame);
        }
        $this->drain($receiver);
        $this->resume($sender);
        $this->carry($sender, $receiver);
        // That writer is cut in its turn: the answers of the others arrived, the one given to the repeat did not.
        foreach (array_splice($this->toSender, 0, 63) as $answer) {
            $sender->receive($answer);
        }
        $this->toSender = [];
        $sender->send($this->write('w65'));
        $this->carry($sender, $receiver);
        $this->toSender = [];

        // The third writer: the first write still waits, and its position is still remembered where it was applied.
        $this->assertSame([[1, 0, true, 0]], $this->resume($sender), 'The write behind the window was not cut past the one waiting');
        $this->carry($sender, $receiver);
        $this->assertSame([[1, 0, RtSyncStreamStatus::Applied]], $this->answers($this->toSender),
            'The repeat is given the answer its position closed with');
        $this->answer($sender);
        $this->assertSame(1, $told, 'The wait for the answers ends');
        $this->carry($sender, $receiver);
        $this->answer($sender);

        $this->assertCount(65, $this->delivered, 'Every write is applied once');
        $this->assertTrue($sender->isIdle());
        $this->assertTrue($receiver->isIdle());
    }

    public function testAnAnswerNobodyAwaitsIsNotLoggedAsAWarning(): void
    {
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-rt-stream-continuation');
        Logger::setLogFile($logFile);
        try {
            [$sender] = $this->pair();
            $sender->send($this->write('w1'));
            $sender->send($this->write('w2'));
            $this->drain($sender);
            $applied = RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Applied);
            $sender->receive($applied);
            $sender->receive($applied);
            $sender->receive(RtSyncStreamFrame::ack($sender->streamId, 2, 0, RtSyncStreamStatus::Refused));
            $this->assertTrue($sender->isIdle());
            $log = (string)file_get_contents($logFile);
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }

        $this->assertStringContainsString('was not applied: refused', $log, 'A loss is logged as a warning');
        $this->assertStringNotContainsString('nobody awaits', $log, 'An answer to a frame sent again is an ordinary thing after a change of writer');
    }

    /**
     * Two channel ends whose frames the case moves by hand: nothing is pumped but by the case. Each host has
     * a writer while the case says so, the sending one gives the mark the case set, and the receiving one
     * applies in portions, its apply ending once the case lets it.
     *
     * @param ?Closure(RtSyncStreamOperation, Closure(bool): void): null $deliver Host that settles writes on its own turn
     * @return list<RtSyncStreamChannel> Sender and receiver
     */
    private function pair(?Closure $deliver = null): array
    {
        $sender = new RtSyncStreamChannel(
            function (RtSyncStreamFrame $frame): void {
                $this->cut[] = [$frame->sequence, $frame->part];
                $this->toReceiver[] = $frame;
            },
            static function (): void {
            },
            static function (): void {
            },
            hasWriter: fn (): bool => $this->senderHasWriter,
            mark: fn (): int => $this->mark,
        );
        $receiver = new RtSyncStreamChannel(
            function (RtSyncStreamFrame $frame): void {
                $this->toSender[] = $frame;
            },
            $deliver ?? fn (RtSyncStreamOperation|RtSyncStreamSnapshot $operation, Closure $settled): Generator =>
                $this->apply($operation, $settled),
            static function (): void {
            },
            hasWriter: fn (): bool => $this->receiverHasWriter,
            wakeAfterIncomingAdvance: function (RtSyncStreamChannel $channel): void {
                $this->incomingAdvances[] = $channel->incomingCompletedThrough();
            },
        );

        return [$sender, $receiver];
    }

    /**
     * Cut where this process holds no RT state, so the snapshot is one empty part.
     *
     * @param RtSyncStreamChannel $sender Sending end taking the snapshot
     */
    private function sendEmptySnapshot(RtSyncStreamChannel $sender): void
    {
        $previous = Hilos::$rt;
        Hilos::$rt = null;
        try {
            $sender->sendSnapshot(self::COLLECTION, RtSnapshotScope::whole());
        } finally {
            Hilos::$rt = $previous;
        }
    }

    /**
     * @param RtSyncStreamOperation|RtSyncStreamSnapshot $operation Write, or snapshot at its head, handed to the receiving host
     * @param Closure(bool): void $settled Answer of the host
     * @return Generator<int, RtWork, int, void> The apply, on the channel's allowance
     */
    private function apply(RtSyncStreamOperation|RtSyncStreamSnapshot $operation, Closure $settled): Generator
    {
        while (!$this->applyMayEnd) {
            yield new RtWork();
        }
        $this->revisions[] = $operation->revision;
        if ($operation instanceof RtSyncStreamOperation) {
            $this->delivered[] = $operation;
        }
        $settled(!$this->refuses);
    }

    /**
     * @param string $stateId Row the write creates
     * @param int $blobParts Whole parts its text alone fills; zero for a create that fits one part
     * @return RtSyncCreatedSignalData The create
     */
    private function write(string $stateId, int $blobParts = 0): RtSyncCreatedSignalData
    {
        return new RtSyncCreatedSignalData(
            self::COLLECTION,
            $stateId,
            $blobParts === 0 ? ['value' => 1] : ['blob' => str_repeat('x', $blobParts * RtSyncStreamFrame::MAX_PART_BYTES)],
        );
    }

    /**
     * @param string $stateId Row the write names
     * @return RtSyncCreatedSignalData A create the stream takes and cannot write: it fails before its first part
     */
    private function unwritable(string $stateId): RtSyncCreatedSignalData
    {
        return new RtSyncCreatedSignalData(self::COLLECTION, $stateId, $this->rowPastTheDoor(''));
    }

    /**
     * @param RtSyncStreamChannel $channel Channel end to advance until only credit, input or a writer can move it
     */
    private function drain(RtSyncStreamChannel $channel): void
    {
        while ($channel->pump(new RtWorkBudget())) {
        }
    }

    /**
     * Moves what the sender has out to the receiver and lets it read and answer; the answers stay.
     *
     * @param RtSyncStreamChannel $sender Sending end
     * @param RtSyncStreamChannel $receiver Receiving end
     */
    private function carry(RtSyncStreamChannel $sender, RtSyncStreamChannel $receiver): void
    {
        $this->drain($sender);
        foreach (array_splice($this->toReceiver, 0) as $frame) {
            $receiver->receive($frame);
        }
        $this->drain($receiver);
    }

    /**
     * @param RtSyncStreamChannel $sender Sending end to hand the answers written so far
     */
    private function answer(RtSyncStreamChannel $sender): void
    {
        foreach (array_splice($this->toSender, 0) as $frame) {
            $sender->receive($frame);
        }
    }

    /**
     * @param RtSyncStreamChannel $sender Sending end to ask
     * @return list<array{int, int, bool, ?int}> Frames it keeps, as its host is handed them: sequence, part, whether
     *     final, mark
     */
    private function kept(RtSyncStreamChannel $sender): array
    {
        $seen = [];
        $sender->resumeOnWriter(static function (array $kept) use (&$seen): void {
            $seen = array_map(
                static fn (RtSyncStreamKeptFrame $one) => [$one->frame->sequence, $one->frame->part, $one->frame->final, $one->mark],
                $kept,
            );
        });

        return $seen;
    }

    /**
     * Goes on with the sending end as its host does on another writer: the frames handed over are written again.
     *
     * @param RtSyncStreamChannel $sender Sending end
     * @return list<array{int, int, bool, ?int}> Frames written again: sequence, part, whether final, mark
     */
    private function resume(RtSyncStreamChannel $sender): array
    {
        $again = [];
        $sender->resumeOnWriter(function (array $kept) use (&$again): void {
            foreach ($kept as $one) {
                $this->toReceiver[] = $one->frame;
                $again[] = [$one->frame->sequence, $one->frame->part, $one->frame->final, $one->mark];
            }
        });

        return $again;
    }

    /** @return list<string> Row of each operation handed to the receiving host, in order */
    private function deliveredRows(): array
    {
        return array_map(static fn (RtSyncStreamOperation $operation) => $operation->stateId, $this->delivered);
    }

    /**
     * @param list<RtSyncStreamFrame> $frames Answers written
     * @return list<array{int, int, ?RtSyncStreamStatus}> Their positions and statuses
     */
    private function answers(array $frames): array
    {
        return array_map(static fn (RtSyncStreamFrame $frame) => [$frame->sequence, $frame->part, $frame->status], $frames);
    }
}
