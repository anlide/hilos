<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerRequestOutcomeFrameTest extends TestCase
{
    /** @param array<string, string> $fields Expected fields specific to this outcome */
    #[DataProvider('outcomesWithoutReply')]
    public function testOutcomeWithoutReplyRoundTrips(DeliveryOutcome $outcome, ?DeliveryRefusalReason $reason, array $fields): void
    {
        $frame = new PeerRequestOutcomeDTO(17, $outcome, $reason);
        $this->assertSame(
            ['type' => 'peer_request_outcome', 'requestId' => 17] + $fields,
            json_decode($frame->toJson(), true),
        );
        $parsed = PeerDTO::fromWire($frame->toJson());
        $this->assertEquals($frame, $parsed);
        $this->assertEquals(new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, false, []), $parsed->frameDelivery());
    }

    /** @return iterable<string, array{DeliveryOutcome, ?DeliveryRefusalReason, array<string, string>}> */
    public static function outcomesWithoutReply(): iterable
    {
        yield 'done' => [DeliveryOutcome::Done, null, ['outcome' => 'done']];
        yield 'leader changed' => [DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader, ['outcome' => 'refused', 'reason' => 'not_leader']];
        yield 'handler failed' => [
            DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed, ['outcome' => 'refused', 'reason' => 'handler_failed'],
        ];
        yield 'expired' => [DeliveryOutcome::Expired, null, ['outcome' => 'expired']];
    }

    /** @param DeliveryRefusalReason $reason Common refusal reason outside this frame's contract */
    #[TestWith([DeliveryRefusalReason::Busy])]
    #[TestWith([DeliveryRefusalReason::NoAgent])]
    public function testSenderCannotBuildAnOutcomeWithAnUnsupportedReason(DeliveryRefusalReason $reason): void
    {
        $this->expectException(PeerTransportException::class);
        new PeerRequestOutcomeDTO(17, DeliveryOutcome::Refused, $reason);
    }

    public function testDoneRoundTripsWithThePlacementVerdictAsItsReply(): void
    {
        $request = new PeerPlacementRequestDTO('chat', '7', 8);
        $verdict = PeerPlacementVerdictDTO::placed('chat', '7', 'node-2')->withAuthorityTerm($request->authorityTerm);
        $frame = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $verdict);
        $this->assertSame(
            ['type' => 'peer_request_outcome', 'requestId' => 17, 'outcome' => 'done', 'reply' => $verdict->toArray()],
            json_decode($frame->toJson(), true),
        );
        $parsed = PeerDTO::fromWire($frame->toJson());
        $this->assertInstanceOf(PeerRequestOutcomeDTO::class, $parsed);
        $this->assertEquals($verdict, $parsed->reply);
        $this->assertSame(DeliveryClass::Reliable, $parsed->frameDelivery()->deliveryClass);
        $this->assertSame($verdict->frameDelivery()->orderGroups, $parsed->frameDelivery()->orderGroups);
    }

    public function testOutcomeFollowsTheControlReplyAfterWrites(): void
    {
        $reply = new PeerSourceInterestAnsweredDTO('node-2', 1);
        $delivery = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $reply)->frameDelivery();
        $this->assertSame(DeliveryClass::Reliable, $delivery->deliveryClass);
        $this->assertSame(PeerLane::Control, $delivery->lane);
        $this->assertTrue($delivery->afterWrites);
        $this->assertSame($reply->frameDelivery()->orderGroups, $delivery->orderGroups);
    }

    public function testDataLaneDeclarationCannotServeAsARequestReply(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerUploadGrantedDTO::delivery()->requireControlReply();
    }

    public function testOutcomeFrameRequiresAControlReply(): void
    {
        $this->expectException(PeerTransportException::class);
        new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: new PeerUploadGrantedDTO('reservation', 1));
    }

    public function testPreparingADataReplyFailsAtTheHandler(): void
    {
        $reply = new PeerRequestReply(static fn () => self::fail('Unexpected reply'));
        $this->expectException(PeerTransportException::class);
        $reply->done(new PeerUploadGrantedDTO('reservation', 1));
    }

    /** @param array<string, mixed> $fields Outcome-specific fields */
    #[DataProvider('invalidOutcomes')]
    public function testRejectsMalformedOutcomeFields(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($fields + ['type' => 'peer_request_outcome', 'requestId' => 17], JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidOutcomes(): iterable
    {
        $reply = new PeerUploadGrantedDTO('r', 1)->toArray();
        yield 'reason on done' => [['outcome' => 'done', 'reason' => 'not_leader']];
        yield 'null reason on expired' => [['outcome' => 'expired', 'reason' => null]];
        yield 'refused without reason' => [['outcome' => 'refused']];
        yield 'unknown reason' => [['outcome' => 'refused', 'reason' => 'unavailable']];
        yield 'busy reason outside this frame' => [['outcome' => 'refused', 'reason' => 'busy']];
        yield 'no agent reason outside this frame' => [['outcome' => 'refused', 'reason' => 'no_agent']];
        yield 'refused with reply' => [['outcome' => 'refused', 'reason' => 'handler_failed', 'reply' => $reply]];
        yield 'expired with reply' => [['outcome' => 'expired', 'reply' => $reply]];
        yield 'missing nested type' => [['outcome' => 'done', 'reply' => []]];
        yield 'null reply' => [['outcome' => 'done', 'reply' => null]];
        yield 'unknown outcome' => [['outcome' => 'pending']];
        yield 'sender reports not delivered' => [['outcome' => 'not_delivered']];
        yield 'sender reports unknown' => [['outcome' => 'unknown']];
        yield 'zero id' => [['requestId' => 0, 'outcome' => 'done']];
        yield 'negative id' => [['requestId' => -1, 'outcome' => 'done']];
        yield 'text id' => [['requestId' => '17', 'outcome' => 'done']];
    }

    public function testRequestCoordinatesRoundTripInsideSessionNumbering(): void
    {
        $request = new PeerPlacementRequestDTO('chat', '7', 8);
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(41, 12, $coordinates->line($request)));
        $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            PeerSessionWire::FIELD_SEQUENCE => 41,
            PeerSessionWire::FIELD_ACKNOWLEDGED => 12,
            PeerDTO::TYPE => PeerPlacementRequestDTO::MESSAGE_TYPE,
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
            PeerPlacementRequestDTO::FIELD_AGENT_TYPE => 'chat',
            PeerPlacementRequestDTO::FIELD_AGENT_INDEX => '7',
            PeerPlacementRequestDTO::FIELD_AUTHORITY_TERM => 8,
        ], $fields);
        $this->assertEquals($coordinates, PeerRequestWire::envelopeOf($fields));
        $this->assertNull(PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerPlaceAgentDTO::MESSAGE_TYPE]));
        $this->assertNull(PeerRequestWire::envelopeOf(new PeerRequestOutcomeDTO(17, DeliveryOutcome::Expired)->toArray()));
    }

    public function testAnUnmigratedRequestCannotCarryRequestCoordinates(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerPlaceAgentDTO::MESSAGE_TYPE, 'requestId' => 17, 'deadlineAtMs' => 123]);
    }

    /** @param array<string, mixed> $fields Request coordinates as received */
    #[DataProvider('invalidCoordinates')]
    public function testPlacementRequestRequiresBothPositiveIntegerCoordinates(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerPlacementRequestDTO::MESSAGE_TYPE] + $fields);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidCoordinates(): iterable
    {
        yield 'missing pair' => [[]];
        yield 'missing deadline' => [['requestId' => 17]];
        yield 'missing id' => [['deadlineAtMs' => 123]];
        yield 'zero id' => [['requestId' => 0, 'deadlineAtMs' => 123]];
        yield 'text id' => [['requestId' => '17', 'deadlineAtMs' => 123]];
        yield 'zero deadline' => [['requestId' => 17, 'deadlineAtMs' => 0]];
        yield 'negative deadline' => [['requestId' => 17, 'deadlineAtMs' => -1]];
        yield 'text deadline' => [['requestId' => 17, 'deadlineAtMs' => '123']];
    }
}
