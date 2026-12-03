<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use PHPUnit\Framework\TestCase;

/**
 * The peer frame of the ordinary RT stream - a part, a skip or an answer - crosses the wire whole,
 * and a frame outside its form or its domain is refused before anything reads it.
 */
final class PeerRtSyncStreamDTOTest extends TestCase
{
    private const string STREAM_ID = '0123456789abcdef0123456789abcdef';

    public function testPartAndAnswerSurviveTheWire(): void
    {
        $part = new PeerRtSyncStreamDTO(RtSyncStreamFrame::part(self::STREAM_ID, 3, 1, true, "{\"row\":{}}\x00\xff"));
        $parsed = PeerDTO::fromWire($part->toJson());
        $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $parsed);
        $this->assertSame(PeerRtSyncStreamDTO::MESSAGE_TYPE, $parsed->getType());
        $this->assertEquals($part->frame, $parsed->frame);

        $answer = new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack(self::STREAM_ID, 3, 1, RtSyncStreamStatus::Applied));
        $parsedAnswer = PeerDTO::fromWire($answer->toJson());
        $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $parsedAnswer);
        $this->assertEquals($answer->frame, $parsedAnswer->frame);
    }

    public function testASkipAndItsAnswerSurviveTheWire(): void
    {
        $skip = new PeerRtSyncStreamDTO(RtSyncStreamFrame::skip(self::STREAM_ID, 3));
        $this->assertSame([
            PeerDTO::TYPE => PeerRtSyncStreamDTO::MESSAGE_TYPE,
            RtSyncStreamFrame::FIELD_KIND => 'skip',
            RtSyncStreamFrame::FIELD_STREAM_ID => self::STREAM_ID,
            RtSyncStreamFrame::FIELD_SEQUENCE => 3,
        ], $skip->toArray(), 'A skip names its position and nothing else');
        $parsed = PeerDTO::fromWire($skip->toJson());
        $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $parsed);
        $this->assertTrue($parsed->frame->isSkip());
        $this->assertFalse($parsed->frame->isPart());
        $this->assertFalse($parsed->frame->isAnswer());
        $this->assertEquals($skip->frame, $parsed->frame);

        $answer = new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack(self::STREAM_ID, 3, 0, RtSyncStreamStatus::Skipped));
        $this->assertSame('skipped', $answer->toArray()[RtSyncStreamFrame::FIELD_STATUS]);
        $parsedAnswer = PeerDTO::fromWire($answer->toJson());
        $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $parsedAnswer);
        $this->assertTrue($parsedAnswer->frame->isAnswer());
        $this->assertSame(RtSyncStreamStatus::Skipped, $parsedAnswer->frame->status);
        $this->assertEquals($answer->frame, $parsedAnswer->frame);
    }

    public function testASkipWrittenWithAPartAFinalMarkOrBytesIsRefused(): void
    {
        foreach ([
            [RtSyncStreamFrame::FIELD_PART => 0],
            [RtSyncStreamFrame::FIELD_FINAL => true],
            [RtSyncStreamFrame::FIELD_DATA => base64_encode('{}')],
        ] as $extra) {
            try {
                PeerRtSyncStreamDTO::fromArray([
                    RtSyncStreamFrame::FIELD_KIND => RtSyncStreamFrame::KIND_SKIP,
                    RtSyncStreamFrame::FIELD_STREAM_ID => self::STREAM_ID,
                    RtSyncStreamFrame::FIELD_SEQUENCE => 1,
                ] + $extra);
                $this->fail('A skip carrying ' . array_key_first($extra) . ' is outside its form');
            } catch (PeerTransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAPartWrittenWithoutItsPartItsFinalMarkOrItsBytesIsRefused(): void
    {
        $whole = [
            RtSyncStreamFrame::FIELD_KIND => RtSyncStreamFrame::KIND_PART,
            RtSyncStreamFrame::FIELD_STREAM_ID => self::STREAM_ID,
            RtSyncStreamFrame::FIELD_SEQUENCE => 1,
            RtSyncStreamFrame::FIELD_PART => 0,
            RtSyncStreamFrame::FIELD_FINAL => true,
            RtSyncStreamFrame::FIELD_DATA => base64_encode('{}'),
        ];
        $this->assertTrue(PeerRtSyncStreamDTO::fromArray($whole)->frame->isPart(), 'The whole part reads');
        foreach ([RtSyncStreamFrame::FIELD_PART, RtSyncStreamFrame::FIELD_FINAL, RtSyncStreamFrame::FIELD_DATA] as $missing) {
            $fields = $whole;
            unset($fields[$missing]);
            try {
                PeerRtSyncStreamDTO::fromArray($fields);
                $this->fail("A part without {$missing} is outside its form");
            } catch (PeerTransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBytesThatAreNotStrictBase64AreRefused(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRtSyncStreamDTO::fromArray([
            RtSyncStreamFrame::FIELD_KIND => RtSyncStreamFrame::KIND_PART,
            RtSyncStreamFrame::FIELD_STREAM_ID => self::STREAM_ID,
            RtSyncStreamFrame::FIELD_SEQUENCE => 1,
            RtSyncStreamFrame::FIELD_PART => 0,
            RtSyncStreamFrame::FIELD_FINAL => true,
            RtSyncStreamFrame::FIELD_DATA => 'e30',
        ]);
    }

    public function testAPartLargerThanOnePartMayCarryIsRefused(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRtSyncStreamDTO::fromArray([
            RtSyncStreamFrame::FIELD_KIND => RtSyncStreamFrame::KIND_PART,
            RtSyncStreamFrame::FIELD_STREAM_ID => self::STREAM_ID,
            RtSyncStreamFrame::FIELD_SEQUENCE => 1,
            RtSyncStreamFrame::FIELD_PART => 0,
            RtSyncStreamFrame::FIELD_FINAL => false,
            RtSyncStreamFrame::FIELD_DATA => base64_encode(str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES + 1)),
        ]);
    }

    public function testAnUnknownStatusOrAStreamIdOfAnotherShapeIsRefused(): void
    {
        foreach ([[self::STREAM_ID, 'done'], ['0123456789ABCDEF0123456789ABCDEF', 'next']] as [$streamId, $status]) {
            try {
                PeerRtSyncStreamDTO::fromArray([
                    RtSyncStreamFrame::FIELD_KIND => RtSyncStreamFrame::KIND_ACK,
                    RtSyncStreamFrame::FIELD_STREAM_ID => $streamId,
                    RtSyncStreamFrame::FIELD_SEQUENCE => 1,
                    RtSyncStreamFrame::FIELD_PART => 0,
                    RtSyncStreamFrame::FIELD_STATUS => $status,
                ]);
                $this->fail("The answer {$status} on {$streamId} is outside its domain");
            } catch (PeerTransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
