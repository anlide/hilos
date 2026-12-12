<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestWorkingDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Socket\DeliveryClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerRequestWorkingFrameTest extends TestCase
{
    public function testWorkingRoundTripsWithoutARequestEnvelope(): void
    {
        $frame = new PeerRequestWorkingDTO(17, 1_800_000_000_000);
        $wire = '{"type":"peer_request_working","requestId":17,"until":1800000000000}';
        self::assertSame($wire, $frame->toJson());
        $parsed = PeerDTO::fromWire($wire);
        self::assertEquals($frame, $parsed);
        self::assertNull(PeerRequestWire::envelopeOf($parsed->toArray()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, false, []), $parsed->frameDelivery());
    }

    /** @param array<string, mixed> $coordinates Working declaration fields received from the sender */
    #[TestWith([['until' => 1]], 'missing requestId')]
    #[TestWith([['requestId' => 1]], 'missing until')]
    #[TestWith([['requestId' => '1', 'until' => 1]], 'text requestId')]
    #[TestWith([['requestId' => 1, 'until' => 1.0]], 'float until')]
    #[TestWith([['requestId' => 0, 'until' => 1]], 'zero requestId')]
    #[TestWith([['requestId' => 1, 'until' => -1]], 'negative until')]
    public function testRequiresTwoPositiveIntegerFields(array $coordinates): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode(['type' => 'peer_request_working'] + $coordinates, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function testWorkingHasNoRequestDeadline(): void
    {
        $frame = new PeerRequestWorkingDTO(17, 1_800_000_000_000);
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf($frame->toArray() + [PeerRequestWire::FIELD_DEADLINE_AT_MS => 1_800_000_000_000]);
    }
}
