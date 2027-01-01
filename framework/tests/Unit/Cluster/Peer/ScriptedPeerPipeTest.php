<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises byte and frame boundaries that can fall within a single turn of the peer link. */
final class ScriptedPeerPipeTest extends TestCase
{
    /** The cut falls at the last free byte of the pipe, partway through the offered write. */
    public function testCutAfterCountsFromTheFirstWriteInTheSelectedDirection(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b', 8);
        $dialer = $pipe->dialerEnd();
        $acceptor = $pipe->acceptorEnd();
        $dialer->write("one\n");
        $pipe->cutAfter('a', 2);
        $acceptor->write("back\n");
        self::assertSame("back\n", $dialer->read(8));
        self::assertFalse($pipe->isCut());

        self::assertSame(10, $dialer->write("two\nthree\n"));
        self::assertTrue($pipe->isCut());
        self::assertTrue($dialer->isEndOfStream());
        self::assertFalse($acceptor->isEndOfStream());
        self::assertSame([], $pipe->deliveredFrames('a'));
        self::assertSame("one\ntwo\n", $acceptor->read(8));
        self::assertSame(['one', 'two'], $pipe->deliveredFrames('a'));
        self::assertTrue($acceptor->isEndOfStream());

        $moved = $pipe->movedBytes();
        self::assertSame(5, $dialer->write("lost\n"));
        self::assertSame(5, $acceptor->write("lost\n"));
        self::assertSame('', $dialer->read(8));
        self::assertSame('', $acceptor->read(8));
        self::assertSame($moved, $pipe->movedBytes());
    }

    /** The rule is armed mid-ping and sees a matching pong in the opposite direction first. */
    public function testCutAfterFirstMatchesAFragmentedFrameByType(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $ping = new PeerPingDTO('before')->toJson();
        $pong = new PeerPongDTO('target')->toJson();
        $suffix = new PeerPongDTO('later')->toJson() . "\n";
        $pipe->acceptorEnd()->write(substr($ping, 0, 3));
        $pipe->cutAfterFirst('b', PeerPongDTO::MESSAGE_TYPE);
        $pipe->dialerEnd()->write($pong . "\n");
        $pipe->acceptorEnd()->write(substr($ping, 3) . "\n" . substr($pong, 0, 5));
        self::assertFalse($pipe->isCut());

        $rest = substr($pong, 5) . "\n" . $suffix;
        self::assertSame(strlen($rest), $pipe->acceptorEnd()->write($rest));
        self::assertTrue($pipe->isCut());
        self::assertSame($ping . "\n" . $pong . "\n", $pipe->dialerEnd()->read(1024));
        self::assertSame([$ping, $pong], $pipe->deliveredFrames('b'));
        self::assertTrue($pipe->dialerEnd()->isEndOfStream());
    }

    /** A type cut accepts every byte through its matching frame, including earlier lines with no wire type. */
    public function testCutAfterFirstPreservesUnrecognizedLinesInThePrefix(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $ping = new PeerPingDTO()->toJson();
        $pong = new PeerPongDTO()->toJson();
        $prefix = $ping . "\n\n{}\n" . $pong . "\n";
        $bytes = $prefix . $ping . "\n";
        $pipe->cutAfterFirst('a', PeerPongDTO::MESSAGE_TYPE);
        self::assertSame(strlen($bytes), $pipe->dialerEnd()->write($bytes));

        self::assertTrue($pipe->isCut());
        self::assertSame($prefix, $pipe->acceptorEnd()->read(strlen($bytes)));
        self::assertSame([$ping, '', '{}', $pong], $pipe->deliveredFrames('a'));
        foreach ([$pipe->dialerEnd(), $pipe->acceptorEnd()] as $end) {
            self::assertSame('', $end->read(1));
            self::assertTrue($end->isEndOfStream());
        }
    }

    /** A ping with an array nonce passes through the pipe on the way to the matching pong. */
    public function testCutAfterFirstPreservesAPingWithAnInvalidNonce(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $ping = '{"type":"peer_ping","nonce":[1]}';
        $pong = new PeerPongDTO('target')->toJson();
        $prefix = $ping . "\n" . $pong . "\n";
        $bytes = $prefix . "tail\n";
        $pipe->cutAfterFirst('a', PeerPongDTO::MESSAGE_TYPE);

        self::assertSame(strlen($bytes), $pipe->dialerEnd()->write($bytes));
        self::assertSame($prefix, $pipe->acceptorEnd()->read(strlen($bytes)));
        self::assertSame([$ping, $pong], $pipe->deliveredFrames('a'));
        self::assertTrue($pipe->acceptorEnd()->isEndOfStream());
    }

    /** @return array<string, array{string, string}> Typed lines the peer decoder rejects */
    public static function rejectedFrames(): array
    {
        return [
            'missing node' => [PeerTopicChangeDTO::MESSAGE_TYPE, '{"type":"peer_topic_change"}'],
            'unknown type' => ['future_frame', '{"type":"future_frame"}'],
        ];
    }

    /**
     * @param string $frameType Wire type that triggers the cut
     * @param string $line Complete frame without its LF
     */
    #[DataProvider('rejectedFrames')]
    public function testCutAfterFirstMatchesTheTypeOfARejectedFrame(string $frameType, string $line): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $pipe->cutAfterFirst('a', $frameType);
        $bytes = $line . "\ntail\n";
        self::assertSame(strlen($bytes), $pipe->dialerEnd()->write($bytes));
        self::assertTrue($pipe->dialerEnd()->isEndOfStream());
        self::assertSame($line . "\n", $pipe->acceptorEnd()->read(strlen($bytes)));
        self::assertSame([$line], $pipe->deliveredFrames('a'));
        self::assertTrue($pipe->acceptorEnd()->isEndOfStream());
    }

    /** The reader can drain an unterminated tail without reporting it as a frame. */
    public function testCutLetsBothEndsDrainUnreadBytesBeforeEof(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $pipe->dialerEnd()->write("ok\ntail");
        $pipe->acceptorEnd()->write("reply\n");
        $pipe->cut();

        self::assertFalse($pipe->acceptorEnd()->isEndOfStream());
        self::assertSame('ok', $pipe->acceptorEnd()->read(2));
        self::assertSame([], $pipe->deliveredFrames('a'));
        self::assertSame("\ntail", $pipe->acceptorEnd()->read(8));
        self::assertSame(['ok'], $pipe->deliveredFrames('a'));
        self::assertTrue($pipe->acceptorEnd()->isEndOfStream());
        self::assertSame('', $pipe->acceptorEnd()->read(8));
        self::assertFalse($pipe->dialerEnd()->isEndOfStream());
        self::assertSame("reply\n", $pipe->dialerEnd()->read(8));
        self::assertTrue($pipe->dialerEnd()->isEndOfStream());
    }

    /** The survivor drains its readable prefix and can keep writing until an explicit cut. */
    public function testVanishedEndDropsTrafficAndLeavesItsPeerOpen(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b', 12);
        $survivor = $pipe->dialerEnd();
        $lost = $pipe->acceptorEnd();
        $lost->write("keep\npart");
        $pipe->hold('b');
        $lost->write("ial");
        $pipe->hold('a');
        $survivor->write('held');
        $pipe->cutAfter('a', 1);

        $pipe->vanish('b');
        $lost->close();
        $pipe->release('b');
        $pipe->release('a');
        $moved = $pipe->movedBytes();
        $bytes = "lost\nmore than capacity";
        self::assertSame(strlen($bytes), $survivor->write($bytes));
        self::assertSame(1, $lost->write("\n"));
        self::assertSame($moved, $pipe->movedBytes());
        self::assertSame('', $lost->read(12));
        self::assertSame("keep\npart", $survivor->read(12));
        self::assertSame(['keep'], $pipe->deliveredFrames('b'));
        self::assertSame('', $survivor->read(12));
        self::assertFalse($survivor->isEndOfStream());
        self::assertFalse($pipe->isCut());

        $pipe->cut();
        self::assertTrue($survivor->isEndOfStream());
        self::assertTrue($lost->isEndOfStream());
    }

    /** Holding one sender leaves the other direction available for a reply. */
    public function testReleaseMakesHeldWritesReadableInOrder(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $pipe->hold('b');
        $pipe->acceptorEnd()->write("one\n");
        $pipe->hold('b');
        $pipe->acceptorEnd()->write("two\n");
        self::assertSame('', $pipe->dialerEnd()->read(8));
        self::assertFalse($pipe->dialerEnd()->isEndOfStream());
        self::assertSame([], $pipe->deliveredFrames('b'));
        self::assertSame(8, $pipe->movedBytes());

        $pipe->dialerEnd()->write("ok\n");
        self::assertSame("ok\n", $pipe->acceptorEnd()->read(8));
        $pipe->release('b');
        self::assertSame(14, $pipe->movedBytes());
        self::assertSame("one\ntwo\n", $pipe->dialerEnd()->read(8));
        self::assertSame(['one', 'two'], $pipe->deliveredFrames('b'));
        self::assertSame(22, $pipe->movedBytes());
    }

    public function testAHeldLineIsReleasedAloneInOrderOrAheadByItsType(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $first = new PeerPingDTO('first')->toJson();
        $second = new PeerPingDTO('second')->toJson();
        $pong = new PeerPongDTO('ahead')->toJson();
        $pipe->hold('a');
        self::assertNull($pipe->releaseFrame('a'), 'Nothing is held yet');
        $pipe->dialerEnd()->write("{$first}\n{$second}\n{$pong}\n" . substr($first, 0, 5));
        $pipe->acceptorEnd()->write($second . "\n");

        self::assertSame($pong, $pipe->releaseFrame('a', PeerPongDTO::MESSAGE_TYPE));
        self::assertSame($pong . "\n", $pipe->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
        self::assertNull($pipe->releaseFrame('a', PeerPongDTO::MESSAGE_TYPE));
        self::assertSame($first, $pipe->releaseFrame('a'));
        self::assertSame($first . "\n", $pipe->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
        self::assertSame($second, $pipe->releaseFrame('a'));
        self::assertNull($pipe->releaseFrame('a'), 'A line without its end stays in flight');
        $pipe->release('a');
        self::assertSame($second . "\n" . substr($first, 0, 5), $pipe->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
        self::assertSame($second . "\n", $pipe->dialerEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES), 'The other direction was never held');
    }

    /** A short write leaves its suffix with the sender to retry after a read frees space. */
    public function testFullHeldDirectionResumesWritingAsReleasedBytesAreRead(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b', 4);
        $pipe->hold('a');
        self::assertSame(4, $pipe->dialerEnd()->write('abcdef'));
        self::assertSame(0, $pipe->dialerEnd()->write('ef'));
        self::assertSame('', $pipe->acceptorEnd()->read(4));
        self::assertSame(4, $pipe->movedBytes());
        self::assertSame(4, $pipe->acceptorEnd()->write('back'));

        $pipe->release('a');
        self::assertSame(0, $pipe->dialerEnd()->write('ef'));
        self::assertSame('ab', $pipe->acceptorEnd()->read(2));
        self::assertSame(2, $pipe->dialerEnd()->write('ef'));
        self::assertSame('cdef', $pipe->acceptorEnd()->read(4));
        self::assertSame('back', $pipe->dialerEnd()->read(4));
    }

    /** Closing a handle cuts both held streams while the earlier prefix remains readable. */
    public function testCutDiscardsHeldWritesAndPreservesAlreadyReadableBytes(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b');
        $pipe->dialerEnd()->write("keep\n");
        $pipe->hold('a');
        $pipe->hold('b');
        $pipe->dialerEnd()->write("lost\n");
        $pipe->acceptorEnd()->write("lost\n");
        $pipe->dialerEnd()->close();
        $pipe->release('a');
        $pipe->release('b');
        self::assertTrue($pipe->isCut());
        self::assertSame("keep\n", $pipe->acceptorEnd()->read(16));
        self::assertSame('', $pipe->dialerEnd()->read(16));
        self::assertSame(['keep'], $pipe->deliveredFrames('a'));
        self::assertSame([], $pipe->deliveredFrames('b'));
        self::assertTrue($pipe->dialerEnd()->isEndOfStream());
        self::assertTrue($pipe->acceptorEnd()->isEndOfStream());
    }

    /** Reads free capacity in the middle of a frame before the writer reaches its LF. */
    public function testFrameSpanningWritesCountsOnceWhenItsLfIsAccepted(): void
    {
        $pipe = new ScriptedPeerPipe('a', 'b', 4);
        $pipe->cutAfter('a', 2);
        self::assertSame(4, $pipe->dialerEnd()->write("first\n"));
        self::assertSame('firs', $pipe->acceptorEnd()->read(4));
        self::assertSame(3, $pipe->dialerEnd()->write("t\nx"));
        self::assertFalse($pipe->isCut());
        self::assertSame("t\nx", $pipe->acceptorEnd()->read(4));
        self::assertSame(['first'], $pipe->deliveredFrames('a'));

        self::assertSame(2, $pipe->dialerEnd()->write("\ny"));
        self::assertTrue($pipe->isCut());
        self::assertSame(['first'], $pipe->deliveredFrames('a'));
        self::assertSame("\n", $pipe->acceptorEnd()->read(4));
        self::assertSame(['first', 'x'], $pipe->deliveredFrames('a'));
        self::assertSame(16, $pipe->movedBytes());
    }

    /** Each link gets the identity its peer will advertise during the protocol handshake. */
    public function testBothTransportsVouchForTheFarNodeWithoutAHandshake(): void
    {
        $pipe = new ScriptedPeerPipe('dialer', 'acceptor');
        self::assertSame('acceptor', $pipe->dialerEnd()->verifiedPeerName());
        self::assertSame('dialer', $pipe->acceptorEnd()->verifiedPeerName());
        foreach ([$pipe->dialerEnd(), $pipe->acceptorEnd()] as $end) {
            self::assertFalse($end->needsHandshake());
            self::assertTrue($end->advanceHandshake());
        }
    }
}
