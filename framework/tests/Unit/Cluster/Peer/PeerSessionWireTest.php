<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Socket\DeliveryOutcome;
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
        self::assertNull(PeerSessionWire::afterOf($frame, $data));
        self::assertSame($line, PeerSessionWire::packAfter($line, $frame->frameDelivery(), 12));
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

    public function testSharedRequestBytesCanCarryDifferentAfterPositions(): void
    {
        $frame = $this->agentSignal();
        $request = new PeerRequestWire(31, 12345);
        $payload = $request->line($frame);
        $delivery = $frame->frameDelivery();
        $first = PeerSessionWire::packAfter($payload, $delivery, 0);
        $second = PeerSessionWire::packAfter($payload, $delivery, 18);

        self::assertSame('{"after":0,' . substr($payload, 1), $first);
        self::assertSame('{"after":18,' . substr($payload, 1), $second);
        self::assertSame(PeerDTO::JSON_ENCODING_FAILURE, PeerSessionWire::packAfter(PeerDTO::JSON_ENCODING_FAILURE, $delivery, 18));

        foreach ([0 => $first, 18 => $second] as $position => $packed) {
            $line = PeerSessionWire::line(PeerSessionEnvelope::numbered(12, 0, $packed));
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            self::assertEquals($request, PeerRequestWire::envelopeOf($data));
            self::assertSame($position, PeerSessionWire::afterOf(PeerDTO::fromWireData($data, $line), $data));
            self::assertSame(strlen($line . "\n"), PeerSessionWire::spanBytes(12, 12, 0, strlen($packed)));
        }
    }

    public function testOutcomeCarriesOneOuterAfterPositionForItsReply(): void
    {
        $reply = PeerAgentStatusDTO::started('reader', '1', 1);
        $frame = new PeerRequestOutcomeDTO(31, DeliveryOutcome::Done, reply: $reply);
        $line = PeerSessionWire::packAfter($frame->toJson(), $frame->frameDelivery(), 18);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $parsed = PeerDTO::fromWireData($data, $line);

        self::assertSame(18, $data['after']);
        self::assertSame($reply->toArray(), $data[PeerRequestOutcomeDTO::FIELD_REPLY]);
        self::assertEquals($frame, $parsed);
        self::assertSame(18, PeerSessionWire::afterOf($parsed, $data));
    }

    public function testUnconfirmedSignalCarriesAfterWithoutSessionOrRequestPositions(): void
    {
        $frame = $this->agentSignal([SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value]);
        $line = PeerSessionWire::packAfter($frame->toJson(), $frame->frameDelivery(), 18);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(18, PeerSessionWire::afterOf(PeerDTO::fromWireData($data, $line), $data));
        self::assertNull(PeerSessionWire::envelopeOf($data, $line));
        self::assertArrayNotHasKey(PeerSessionWire::FIELD_ACKNOWLEDGED, $data);
        self::assertNull(PeerRequestWire::envelopeOf($data));
    }

    /** @param array<string, mixed> $fields Mark fields from an incorrectly serialized signal */
    #[DataProvider('malformedAfterFields')]
    public function testMarkedSignalRequiresANonnegativeIntegerAfterPosition(array $fields): void
    {
        $line = json_encode($fields + $this->agentSignal()->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $frame = PeerDTO::fromWireData($data, $line);

        $this->expectException(PeerTransportException::class);
        PeerSessionWire::afterOf($frame, $data);
    }

    /** @return array<string, array{array<string, mixed>}> Missing or incorrectly typed after positions */
    public static function malformedAfterFields(): array
    {
        return [
            'omitted during packing' => [[]],
            'null revision' => [['after' => null]],
            'revision formatted as text' => [['after' => '18']],
            'fractional revision' => [['after' => 1.5]],
            'revision serialized as a flag' => [['after' => true]],
            'negative revision' => [['after' => -1]],
        ];
    }

    public function testUnmarkedTopicRejectsAnAfterFieldEvenWhenNull(): void
    {
        $frame = PeerTestMembership::snapshot();
        $data = $frame->toArray() + [PeerSessionWire::FIELD_AFTER => null];
        $line = json_encode($data, JSON_THROW_ON_ERROR);

        $this->expectException(PeerTransportException::class);
        PeerSessionWire::afterOf(PeerDTO::fromWireData($data, $line), $data);
    }

    /** @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Publication adding an order that needs RT */
    #[DataProvider('connectionsPublicationsNeedingAfter')]
    public function testConnectionsPublicationsWithAReassessmentRequireTheAfterField(PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): void
    {
        $line = $frame->toJson();
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage(PeerSessionWire::FIELD_AFTER);
        PeerSessionWire::afterOf(PeerDTO::fromWireData($data, $line), $data);
    }

    /** @return iterable<string, array{PeerTopicSnapshotDTO|PeerTopicChangeDTO}> Marked connection publications */
    public static function connectionsPublicationsNeedingAfter(): iterable
    {
        $topic = PeerTopicName::BrowserConnections;
        $user = new ConnectionsOrder(1, 'node-b', 'start-b', ConnectionsOrderKind::ReassessUser, userId: 7);
        $connection = new ConnectionsOrder(2, 'node-b', 'start-b', ConnectionsOrderKind::ReassessConnection, acceptKey: 'tab-a');

        yield 'snapshot' => [new PeerTopicSnapshotDTO($topic, 1, new ConnectionsPicture([], [$user]))];
        yield 'change' => [new PeerTopicChangeDTO($topic, 2, new ConnectionsChange([], [], putOrders: [$connection]))];
    }

    public function testConnectionsChangeOfAppliedRecordsRejectsAnUnusedAfterField(): void
    {
        $applied = new ConnectionsApplied('node-a', 'start-a', 1);
        $frame = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [], putApplied: [$applied]));
        $data = $frame->toArray() + [PeerSessionWire::FIELD_AFTER => 18];
        $line = json_encode($data, JSON_THROW_ON_ERROR);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage(PeerSessionWire::FIELD_AFTER);
        PeerSessionWire::afterOf(PeerDTO::fromWireData($data, $line), $data);
    }

    public function testOutcomeRejectsAnAlreadyMarkedReply(): void
    {
        $reply = PeerAgentStatusDTO::started('reader', '1', 1);
        $frame = new PeerRequestOutcomeDTO(31, DeliveryOutcome::Done, reply: $reply);
        $data = $frame->toArray() + [PeerSessionWire::FIELD_AFTER => 18];
        $data[PeerRequestOutcomeDTO::FIELD_REPLY][PeerSessionWire::FIELD_AFTER] = 18;
        $line = json_encode($data, JSON_THROW_ON_ERROR);

        $this->expectException(PeerTransportException::class);
        PeerSessionWire::afterOf(PeerDTO::fromWireData($data, $line), $data);
    }

    /**
     * @param array<string, string> $meta Declared agent signal delivery
     * @return PeerSignalDTO Signal carried on the peer control lane
     */
    private function agentSignal(array $meta = []): PeerSignalDTO
    {
        return new PeerSignalDTO('node-a', 'node-b', 'reader', '1', new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('progress'),
            new SignalData(),
            $meta,
        ));
    }
}
