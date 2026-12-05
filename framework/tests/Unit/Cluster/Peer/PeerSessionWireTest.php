<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the wire shared by the frame parser and the session reader. */
final class PeerSessionWireTest extends TestCase
{
    public function testNumberedLinePreservesTheFrameAndBothPositions(): void
    {
        $frame = PeerTestMembership::change(2, new MembershipLeaving('node-b'));
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(12, 0, $frame->toJson()));

        self::assertStringStartsWith('{"seq":12,"ack":0,', $line);
        self::assertEquals($frame, PeerDTO::fromWire($line));

        $envelope = PeerSessionWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR), $line);
        self::assertNotNull($envelope);
        self::assertSame(12, $envelope->sequence);
        self::assertSame(0, $envelope->acknowledged);
        self::assertSame($line, $envelope->payload);
    }

    public function testStandaloneReceiptRoundTripsWithoutASequence(): void
    {
        $line = PeerSessionWire::line(PeerSessionEnvelope::acknowledgement(7));
        self::assertSame('{"type":"peer_session_ack","ack":7}', $line);

        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        self::assertNull(PeerSessionWire::envelopeOf($data, $line));
        $frame = PeerDTO::fromWireData($data, $line);
        self::assertInstanceOf(PeerSessionAckDTO::class, $frame);
        self::assertSame(7, $frame->acknowledged);
    }

    /** @param string $line A numbered frame with an invalid position */
    #[DataProvider('malformedPositions')]
    public function testMalformedPositionsRaiseATransportException(string $line): void
    {
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $this->expectException(PeerTransportException::class);
        PeerSessionWire::envelopeOf($data, $line);
    }

    /** @return array<string, array{string}> Numbered frames that violate the wire contract */
    public static function malformedPositions(): array
    {
        return [
            'missing acknowledgment' => ['{"seq":1}'],
            'null sequence' => ['{"seq":null,"ack":0}'],
            'numeric string sequence' => ['{"seq":"1","ack":0}'],
            'fractional acknowledgment' => ['{"seq":1,"ack":0.5}'],
            'zero sequence' => ['{"seq":0,"ack":0}'],
            'negative acknowledgment' => ['{"seq":1,"ack":-1}'],
        ];
    }

    public function testOrdinaryFrameWithoutASequenceHasNoEnvelope(): void
    {
        $frame = PeerTestMembership::change(2, new MembershipLeaving(null));
        self::assertNull(PeerSessionWire::envelopeOf($frame->toArray(), $frame->toJson()));
    }
}
