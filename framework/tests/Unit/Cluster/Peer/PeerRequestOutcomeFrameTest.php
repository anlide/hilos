<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerRequestOutcomeFrameTest extends TestCase
{
    /** @param array<string, string|int> $fields Expected fields specific to this outcome */
    #[DataProvider('outcomesWithoutReply')]
    public function testOutcomeWithoutReplyRoundTrips(
        DeliveryOutcome $outcome, ?DeliveryRefusalReason $reason, array $fields, ?int $until = null,
    ): void {
        $frame = new PeerRequestOutcomeDTO(17, $outcome, $reason, until: $until);
        $this->assertSame(
            ['type' => 'peer_request_outcome', 'requestId' => 17] + $fields,
            json_decode($frame->toJson(), true),
        );
        $parsed = PeerDTO::fromWire($frame->toJson());
        $this->assertEquals($frame, $parsed);
        $this->assertEquals(new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, false, []), $parsed->frameDelivery());
    }

    /** @return iterable<string, array{DeliveryOutcome, ?DeliveryRefusalReason, array<string, string|int>, 3?: int}> */
    public static function outcomesWithoutReply(): iterable
    {
        yield 'done' => [DeliveryOutcome::Done, null, ['outcome' => 'done']];
        yield 'expired' => [DeliveryOutcome::Expired, null, ['outcome' => 'expired']];
        yield 'not delivered' => [DeliveryOutcome::NotDelivered, null, ['outcome' => 'not_delivered']];
        yield 'unknown' => [DeliveryOutcome::Unknown, null, ['outcome' => 'unknown']];
        foreach ([
            'handler_failed' => DeliveryRefusalReason::HandlerFailed,
            'not_leader' => DeliveryRefusalReason::NotLeader,
            'no_agent' => DeliveryRefusalReason::NoAgent,
            'agent_stopped' => DeliveryRefusalReason::AgentStopped,
            'start_refused' => DeliveryRefusalReason::StartRefused,
            'hold_full' => DeliveryRefusalReason::HoldFull,
            'page_connection_closed' => DeliveryRefusalReason::PageConnectionClosed,
            'too_large' => DeliveryRefusalReason::TooLarge,
        ] as $wire => $reason) {
            yield $wire => [DeliveryOutcome::Refused, $reason, ['outcome' => 'refused', 'reason' => $wire]];
        }
        yield 'busy' => [
            DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, ['outcome' => 'refused', 'reason' => 'busy', 'until' => 1_764_600_030_000],
            1_764_600_030_000,
        ];
    }

    #[TestWith([DeliveryRefusalReason::Busy, null])]
    #[TestWith([DeliveryRefusalReason::NoAgent, 1_764_600_030_000])]
    public function testSenderRequiresUntilExactlyForBusy(DeliveryRefusalReason $reason, ?int $until): void
    {
        $this->expectException(PeerTransportException::class);
        new PeerRequestOutcomeDTO(17, DeliveryOutcome::Refused, $reason, until: $until);
    }

    #[TestWith([DeliveryOutcome::Done])]
    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Expired])]
    #[TestWith([DeliveryOutcome::Refused])]
    public function testDeferredHandlePublishesTheSignalOutcomeOnce(DeliveryOutcome $outcome): void
    {
        $received = [];
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $answer) use (&$received): void {
            $received[] = $answer;
        });
        $reply->defer();
        $reply->returned();
        match ($outcome) {
            DeliveryOutcome::Done => $reply->done(),
            DeliveryOutcome::NotDelivered => $reply->notDelivered(),
            DeliveryOutcome::Unknown => $reply->unknown(),
            DeliveryOutcome::Expired => $reply->expired(),
            DeliveryOutcome::Refused => $reply->refuse(DeliveryRefusalReason::Busy, 1_764_600_030_000),
        };
        $reply->done();
        $busy = $outcome === DeliveryOutcome::Refused;
        $this->assertEquals([new PeerRequestOutcome(
            $outcome, $busy ? DeliveryRefusalReason::Busy : null, until: $busy ? 1_764_600_030_000 : null,
        )], $received);
    }

    public function testHandlerOmittingTheBusyEndReturnsHandlerFailed(): void
    {
        $received = [];
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $answer) use (&$received): void {
            $received[] = $answer;
        });
        $reply->refuse(DeliveryRefusalReason::Busy);
        $reply->returned();
        $this->assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $received);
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
        $reply = PeerSourceInterestAnsweredDTO::forVersion('node-2', 1, []);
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
        yield 'busy without until' => [['outcome' => 'refused', 'reason' => 'busy']];
        yield 'busy with text until' => [['outcome' => 'refused', 'reason' => 'busy', 'until' => '123']];
        yield 'until on another refusal' => [['outcome' => 'refused', 'reason' => 'no_agent', 'until' => 123]];
        yield 'null until on done' => [['outcome' => 'done', 'until' => null]];
        yield 'refused with reply' => [['outcome' => 'refused', 'reason' => 'handler_failed', 'reply' => $reply]];
        yield 'expired with reply' => [['outcome' => 'expired', 'reply' => $reply]];
        yield 'missing nested type' => [['outcome' => 'done', 'reply' => []]];
        yield 'null reply' => [['outcome' => 'done', 'reply' => null]];
        yield 'unknown outcome' => [['outcome' => 'pending']];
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
        $this->assertNull(PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerStopAgentDTO::MESSAGE_TYPE]));
        $this->assertNull(PeerRequestWire::envelopeOf(new PeerRequestOutcomeDTO(17, DeliveryOutcome::Expired)->toArray()));
    }

    public function testStopCoordinatesRoundTripAlongsideThePrefixForm(): void
    {
        $stop = new PeerStopAgentDTO('chat', '7', 8, 'stop');
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $fields = json_decode($coordinates->line($stop), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($stop, PeerDTO::fromWire($coordinates->line($stop)));
        self::assertEquals($coordinates, PeerRequestWire::envelopeOf($fields));
        self::assertNull(PeerRequestWire::envelopeOf($stop->toArray()));
    }

    #[TestWith([PeerRequestWire::FIELD_REQUEST_ID])]
    #[TestWith([PeerRequestWire::FIELD_DEADLINE_AT_MS])]
    public function testAStopRequestWithAnOmittedCoordinateIsIncomplete(string $omitted): void
    {
        $stop = new PeerStopAgentDTO('chat', '7', 8, 'stop');
        $fields = json_decode(new PeerRequestWire(17, 1_764_600_030_000)->line($stop), true, flags: JSON_THROW_ON_ERROR);
        unset($fields[$omitted]);

        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf($fields);
    }

    public function testRestartCoordinatesRoundTripInsideSessionNumbering(): void
    {
        $frame = new PeerAgentRestartDTO('command-7', 'origin', 'chat', '42', 'host', true);
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(41, 12, $coordinates->line($frame)));
        $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            PeerSessionWire::FIELD_SEQUENCE => 41,
            PeerSessionWire::FIELD_ACKNOWLEDGED => 12,
            PeerDTO::TYPE => PeerAgentRestartDTO::MESSAGE_TYPE,
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
        ] + $frame->toArray(), $fields);
        $this->assertEquals($coordinates, PeerRequestWire::envelopeOf($fields));
        $this->assertEquals($frame, PeerDTO::fromWire($line));
    }

    public function testPlaceCoordinatesRoundTripInsideSessionNumbering(): void
    {
        $frame = new PeerPlaceAgentDTO('chat', '7', new PlacementId('leader', 8, 1));
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(41, 12, $coordinates->line($frame)));
        $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            PeerSessionWire::FIELD_SEQUENCE => 41,
            PeerSessionWire::FIELD_ACKNOWLEDGED => 12,
            PeerDTO::TYPE => PeerPlaceAgentDTO::MESSAGE_TYPE,
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
        ] + $frame->toArray(), $fields);
        self::assertEquals($coordinates, PeerRequestWire::envelopeOf($fields));
        self::assertEquals($frame, PeerDTO::fromWire($line));
    }

    /** @param array<string, int> $coordinates Coordinates supplied by the sender */
    #[TestWith([[]])]
    #[TestWith([['requestId' => 17]])]
    #[TestWith([['deadlineAtMs' => 123]])]
    public function testPlaceRequiresBothRequestCoordinates(array $coordinates): void
    {
        $frame = new PeerPlaceAgentDTO('chat', '7', new PlacementId('leader', 8, 1));
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf($frame->toArray() + $coordinates);
    }

    public function testAPlacementQueryCannotCarryRequestCoordinates(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerPlacementQueryDTO::MESSAGE_TYPE, 'requestId' => 17, 'deadlineAtMs' => 123]);
    }

    /** @param array<string, mixed> $fields Partial request coordinates */
    #[TestWith([['requestId' => 17]])]
    #[TestWith([['deadlineAtMs' => 123]])]
    #[TestWith([['requestId' => null]])]
    #[TestWith([['deadlineAtMs' => null]])]
    public function testSignalRejectsAnIncompleteEnvelope(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerSignalDTO::MESSAGE_TYPE] + $fields);
    }

    /** @param array<string, mixed> $fields Request coordinates as received */
    #[DataProvider('invalidCoordinates')]
    public function testPlacementRequestRequiresBothPositiveIntegerCoordinates(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerPlacementRequestDTO::MESSAGE_TYPE] + $fields);
    }

    /** @param array<string, mixed> $fields Request coordinates as received */
    #[DataProvider('invalidCoordinates')]
    public function testRestartRequiresBothPositiveIntegerCoordinates(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf([PeerDTO::TYPE => PeerAgentRestartDTO::MESSAGE_TYPE] + $fields);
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
