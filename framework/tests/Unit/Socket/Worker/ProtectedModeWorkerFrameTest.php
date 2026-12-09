<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeDisableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\TestCase;

/**
 * Tests the protected-mode worker->daemon request frames (HIL-267 slice 5d).
 *
 * The initiator agent runs in a worker and cannot emit a peer frame itself, so it asks its own
 * master daemon to start or release the freeze over the worker transport. These frames are thin
 * envelopes: enable wraps the initiator identity, disable is the whole message. Here we lock the
 * wire shape, the malformed-payload error, and that {@see WorkerDTO::factoryWorkerDTO()} dispatches
 * each type back to its class. The daemon-side hand-off to the cluster coordinator is exercised by
 * the cluster e2e slice.
 */
final class ProtectedModeWorkerFrameTest extends TestCase
{
    public function testEnableFrameRoundTripsThroughTheWire(): void
    {
        $frame = new WorkerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 0,
            initiatorNodeId: 'node-a',
            freezeAttemptId: 'attempt-a',
            expectedFreezeId: 'freeze-a',
        ), requestId: 7, deadlineAtMs: 1800000000000);

        $restored = WorkerProtectedModeEnableDTO::fromJson($frame->toJson());

        $this->assertSame(WorkerProtectedModeEnableDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame('restore', $restored->data->operation);
        $this->assertSame('accept-9', $restored->data->initiatorAcceptKey);
        $this->assertSame('backup', $restored->data->initiatorAgentType);
        $this->assertSame(0, $restored->data->initiatorAgentIndex);
        $this->assertSame('node-a', $restored->data->initiatorNodeId);
        $this->assertSame('attempt-a', $restored->data->freezeAttemptId);
        $this->assertSame('freeze-a', $restored->data->expectedFreezeId);
        $this->assertSame(7, $restored->requestId);
        $this->assertSame(1800000000000, $restored->deadlineAtMs);
    }

    public function testEnableFrameKeepsNullAgentIndex(): void
    {
        $frame = new WorkerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: null,
            initiatorNodeId: 'node-a',
        ), requestId: 7, deadlineAtMs: 1800000000000);

        $restored = WorkerProtectedModeEnableDTO::fromArray($frame->toArray());

        $this->assertNull($restored->data->initiatorAgentIndex);
        $this->assertNull($restored->data->expectedFreezeId);
        $this->assertArrayNotHasKey(ProtectedModeEnableSignalData::expectedFreezeId, $frame->toArray()[WorkerProtectedModeEnableDTO::FIELD_PAYLOAD]);
    }

    public function testEnableFrameRefusesABlankExpectedFreezeId(): void
    {
        $data = new ProtectedModeEnableSignalData('restore', null, null, 'backup', null, 'node-a', expectedFreezeId: '');
        $frame = new WorkerProtectedModeEnableDTO($data, requestId: 7, deadlineAtMs: 1800000000000);

        $this->expectException(InvalidFormatException::class);
        WorkerProtectedModeEnableDTO::fromArray($frame->toArray());
    }

    public function testDirectEntryStaysInsideTheExistingWorkerEnvelope(): void
    {
        $frame = new WorkerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            'maintenance', null, null, 'index', null, null,
            ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        ), requestId: 7, deadlineAtMs: 1800000000000);

        $restored = WorkerProtectedModeEnableDTO::fromArray($frame->toArray());
        $this->assertSame(WorkerProtectedModeEnableDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame(ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $restored->data->entryMode);
    }

    public function testEnableFrameRejectsNonObjectPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        WorkerProtectedModeEnableDTO::fromArray([
            WorkerProtectedModeEnableDTO::FIELD_PAYLOAD => 'not-an-object',
        ]);
    }

    public function testDisableFrameRoundTripsThroughTheWire(): void
    {
        $frame = new WorkerProtectedModeDisableDTO(new ProtectedModeDisableSignalData(
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 2,
            expectedFreezeAttemptId: 'attempt-b',
            expectedFreezeId: 'freeze-b',
            releaseMode: ProtectedModeDisableSignalData::RELEASE_ATTEMPT,
        ), requestId: 7, deadlineAtMs: 1800000000000);

        $restored = WorkerProtectedModeDisableDTO::fromJson($frame->toJson());

        $this->assertSame(WorkerProtectedModeDisableDTO::MESSAGE_TYPE, $restored->getType());
        $this->assertSame('backup', $restored->data->initiatorAgentType);
        $this->assertSame(2, $restored->data->initiatorAgentIndex);
        $this->assertSame(7, $restored->requestId);
        $this->assertSame(1800000000000, $restored->deadlineAtMs);
        $this->assertSame(ProtectedModeDisableSignalData::RELEASE_ATTEMPT, $restored->data->releaseMode);
        $this->assertSame('attempt-b', $restored->data->expectedFreezeAttemptId);
        $this->assertSame('freeze-b', $restored->data->expectedFreezeId);
    }

    public function testDisableFrameRejectsNonObjectPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        WorkerProtectedModeDisableDTO::fromArray([
            WorkerProtectedModeDisableDTO::FIELD_PAYLOAD => 'not-an-object',
        ]);
    }

    public function testFactoryDispatchesEnableFrame(): void
    {
        $frame = new WorkerProtectedModeEnableDTO(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: 'backup',
            initiatorAgentIndex: 2,
            initiatorNodeId: 'node-a',
        ), requestId: 7, deadlineAtMs: 1800000000000);

        $parsed = WorkerDTO::factoryWorkerDTO($frame->toJson());

        $this->assertInstanceOf(WorkerProtectedModeEnableDTO::class, $parsed);
        $this->assertSame('restore', $parsed->data->operation);
        $this->assertSame(2, $parsed->data->initiatorAgentIndex);
    }

    public function testFactoryDispatchesDisableFrame(): void
    {
        $frame = new WorkerProtectedModeDisableDTO(new ProtectedModeDisableSignalData(
            initiatorAgentType: 'backup',
            initiatorAgentIndex: null,
        ), requestId: 7, deadlineAtMs: 1800000000000);

        $parsed = WorkerDTO::factoryWorkerDTO($frame->toJson());

        $this->assertInstanceOf(WorkerProtectedModeDisableDTO::class, $parsed);
        $this->assertSame('backup', $parsed->data->initiatorAgentType);
        $this->assertNull($parsed->data->initiatorAgentIndex);
    }
}
