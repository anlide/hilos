<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WorkerAgentSignalOutcomeFrameTest extends TestCase
{
    /** @param array<string, string> $fields Expected outcome and optional refusal reason on the wire */
    #[TestWith([DeliveryOutcome::Done, null, ['outcome' => 'done']])]
    #[TestWith([DeliveryOutcome::Expired, null, ['outcome' => 'expired']])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed, ['outcome' => 'refused', 'reason' => 'handler_failed']])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::AgentStopped, ['outcome' => 'refused', 'reason' => 'agent_stopped']])]
    #[TestWith([
        DeliveryOutcome::Refused, DeliveryRefusalReason::PageConnectionClosed, ['outcome' => 'refused', 'reason' => 'page_connection_closed'],
    ])]
    public function testOutcomeRoundTripsThroughTheChannelFactory(
        DeliveryOutcome $outcome,
        ?DeliveryRefusalReason $reason,
        array $fields,
    ): void {
        $report = new WorkerAgentSignalOutcomeDTO(7, $outcome, $reason);

        self::assertSame(DeliveryClass::Reliable, $report::delivery());
        self::assertSame(['type' => 'worker_agent_signal_outcome', 'deliveryId' => 7] + $fields, $report->toArray());
        self::assertEquals($report, WorkerDTO::factoryWorkerDTO($report->toJson()));
    }

    public function testDeliveryMetadataRoundTripsOnTheEnvelope(): void
    {
        $signal = $this->signal();
        $frame = new DaemonAgentMessageDTO('posts', $signal, deliveryId: 7, deadlineAtMs: 1_800_000_000_123);
        self::assertSame([
            'type' => 'daemon_agent_message',
            'agentId' => 'posts',
            'signal' => $signal->toArray(),
            'deliveryId' => 7,
            'deadlineAtMs' => 1_800_000_000_123,
        ], $frame->toArray());
        self::assertEquals($frame, WorkerDTO::factoryWorkerDTO($frame->toJson()));
    }

    public function testSenderAgentIdStaysOnTheMaster(): void
    {
        $frame = new DaemonAgentMessageDTO(
            'posts', $this->signal(), deliveryId: 7, deadlineAtMs: 1_800_000_000_123, senderAgentId: 'publisher:24',
        );
        self::assertSame('publisher:24', $frame->senderAgentId);
        $json = $frame->toJson();
        self::assertArrayNotHasKey('senderAgentId', json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $restored = WorkerDTO::factoryWorkerDTO($json);
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $restored);
        self::assertNull($restored->senderAgentId);
    }

    #[TestWith([null])]
    #[TestWith(['receipt-1'])]
    public function testEnvelopeWithoutDeliveryMetadataKeepsItsWireShape(?string $receiptId): void
    {
        $signal = $this->signal();
        $frame = new DaemonAgentMessageDTO('posts', $signal, $receiptId, static fn (): bool => true);
        $wire = ['type' => 'daemon_agent_message', 'agentId' => 'posts', 'signal' => $signal->toArray()];
        if ($receiptId !== null) {
            $wire['uploadReceiptId'] = $receiptId;
        }

        self::assertSame($wire, $frame->toArray());
        $restored = WorkerDTO::factoryWorkerDTO($frame->toJson());
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $restored);
        self::assertNull($restored->deliveryId);
        self::assertNull($restored->deadlineAtMs);
        self::assertNull($restored->writePermitted);
        self::assertSame($wire, $restored->toArray());
    }

    /** @param array<string, mixed> $metadata Delivery fields received with the signal */
    #[TestWith([['deliveryId' => 1]])]
    #[TestWith([['deadlineAtMs' => 1000]])]
    #[TestWith([['deliveryId' => null, 'deadlineAtMs' => null]])]
    #[TestWith([['deliveryId' => null, 'deadlineAtMs' => 1000]])]
    #[TestWith([['deliveryId' => 1, 'deadlineAtMs' => null]])]
    #[TestWith([['deliveryId' => '1', 'deadlineAtMs' => 1000]])]
    #[TestWith([['deliveryId' => 1, 'deadlineAtMs' => '1000']])]
    #[TestWith([['deliveryId' => 0, 'deadlineAtMs' => 1000]])]
    #[TestWith([['deliveryId' => 1, 'deadlineAtMs' => -1]])]
    public function testMalformedDeliveryMetadataIsRefused(array $metadata): void
    {
        $wire = ['type' => 'daemon_agent_message', 'agentId' => 'posts', 'signal' => $this->signal()->toArray()];
        $this->expectException(InvalidFormatException::class);
        WorkerDTO::factoryWorkerDTO(json_encode($wire + $metadata, JSON_THROW_ON_ERROR));
    }

    #[TestWith([1, null])]
    #[TestWith([null, 1000])]
    public function testSenderCannotBuildAnEnvelopeWithHalfThePair(?int $deliveryId, ?int $deadlineAtMs): void
    {
        $this->expectException(InvalidFormatException::class);
        new DaemonAgentMessageDTO('posts', $this->signal(), deliveryId: $deliveryId, deadlineAtMs: $deadlineAtMs);
    }

    /** @param array<string, mixed> $fields Incoming report fields */
    #[TestWith([['outcome' => 'done']])]
    #[TestWith([['deliveryId' => null, 'outcome' => 'done']])]
    #[TestWith([['deliveryId' => '1', 'outcome' => 'done']])]
    #[TestWith([['deliveryId' => 0, 'outcome' => 'done']])]
    #[TestWith([['deliveryId' => 1]])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 1]])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'pending']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'done', 'reason' => null]])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'done', 'reason' => 'handler_failed']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'expired', 'reason' => 'agent_stopped']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'refused']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'refused', 'reason' => 1]])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'refused', 'reason' => 'expired']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'refused', 'reason' => 'not_leader']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'unknown']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'not_delivered']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'done', 'reason' => 'page_connection_closed']])]
    #[TestWith([['deliveryId' => 1, 'outcome' => 'expired', 'reason' => 'page_connection_closed']])]
    public function testMalformedWorkerReportsAreRefused(array $fields): void
    {
        $wire = ['type' => 'worker_agent_signal_outcome'] + $fields;
        $this->expectException(InvalidFormatException::class);
        WorkerDTO::factoryWorkerDTO(json_encode($wire, JSON_THROW_ON_ERROR));
    }

    /** @return SignalDTO Project signal with its own payload */
    private function signal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'posts'),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('post_saved'),
            new SignalData(['postId' => 24]),
        );
    }
}
