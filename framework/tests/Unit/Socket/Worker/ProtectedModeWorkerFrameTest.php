<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePartData;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\WorkerCircleInput;
use Hilos\Socket\Worker\WorkerCircleOutput;
use Hilos\Socket\Worker\WorkerCircleWork;
use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\Socket\Client\WorkerWindowFrame;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Utils\Helpers\TimeHelper;
use ReflectionGenerator;
use ReflectionProperty;
use Socket;
use Hilos\Core\Exception\InvalidArgumentException;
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

    public function testOrdinaryWindowRequestsCarryTheOriginalDeadlineAndGeneration(): void
    {
        $deadline = TimeHelper::nowMs() + 1000;
        $contributions = [
            new ProtectedModeVerifySignalData('backup', 2, 'freeze-9', $deadline),
            new ProtectedModeProgressSignalData('backup', 2, 'freeze-9', 'epoch-3', $deadline),
            new ProtectedModePassSignalData('backup', 2, 'hash-1', 'freeze-9', $deadline),
            new ProtectedModeRefreezeSignalData('backup', 2, 'freeze-9', $deadline),
        ];
        foreach ($contributions as $contribution) {
            $request = WorkerProtectedModeWindowRequestDTO::forSignal($contribution, 17);
            $frame = WorkerDTO::factoryWorkerDTO($request->toJson());
            $this->assertInstanceOf($request::class, $frame);
            $this->assertSame(17, $frame->requestId);
            $this->assertSame($deadline, $frame->deadlineAtMs);
            $this->assertSame($contribution->toArray(), $frame->payload()->toArray());

        }
    }

    public function testEmptyAndMultiPartPhotographsKeepTheirCorrelationAndShape(): void
    {
        $work = new WorkerCircleWork();
        $hashes = array_map(ProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 150)));
        foreach ([[], $hashes] as $sessions) {
            $data = new ProtectedModeCircleSignalData('backup', 2, $sessions === [] ? 0 : 1, $sessions, 'freeze-9');
            $output = new WorkerCircleOutput(17, $data);
            $input = new WorkerCircleInput($data->deadlineAtMs, $work->deferRelease);
            $nextPart = 0;
            while (!$output->isFinished()) {
                $part = $output->advance(new RtWorkBudget());
                if ($part === null) {
                    continue;
                }

                $restored = WorkerDTO::factoryWorkerDTO($part->toJson());
                $this->assertInstanceOf(WorkerProtectedModeCircleDTO::class, $restored);
                $this->assertSame(17, $restored->requestId);
                $this->assertSame($data->deadlineAtMs, $restored->deadlineAtMs);
                $this->assertSame($nextPart++, $restored->part);
                $this->assertLessThanOrEqual(4096, strlen(FreezePartData::decode($restored->data)));
                $this->assertNull($input->photo);
                $work->enqueue($input->receive($restored));
                while ($work->hasWork()) {
                    $budget = new RtWorkBudget(steps: 1, bytes: 4096);
                    $work->advance($budget);
                    $this->assertSame(1, $budget->usedSteps());
                    $this->assertLessThanOrEqual(4096, $budget->usedBytes());
                }
                $this->assertSame($restored->last, $input->photo !== null);
            }

            $this->assertSame($sessions === [] ? 1 : 3, $nextPart);
            $this->assertSame('freeze-9', $input->photo->freezeId);
            $this->assertSame('backup', $input->photo->initiatorAgentType);
            $this->assertSame(2, $input->photo->initiatorAgentIndex);
            $this->assertSame($data->namedCount, $input->photo->circle->namedCount);
            $this->assertSame($sessions, $input->photo->circle->sessionTokenHashes);
        }
    }

    public function testPreparedReassessmentKeepsBothSidesOfTheIpcSplitUntilTheyFit(): void
    {
        $keys = array_map(static fn (int $number): string => 'tab-' . str_pad((string) $number, 40, '0', STR_PAD_LEFT), range(1, 220));
        $dto = new WorkerPageAccessReassessConnectionsMessageDTO($keys);
        $encoding = WorkerWindowFrame::prepare($dto, new WorkerCircleWork(new FreezeDispatchBudget()));
        $part = new ReflectionProperty(FreezeJsonWriter::class, 'part');
        $width = FreezePayloadRetirement::BYTES_PER_STEP;
        $splits = [];
        while ($encoding->valid()) {
            $inside = new ReflectionGenerator($encoding)->getExecutingGenerator();
            $writer = new ReflectionGenerator($inside)->getThis();
            if ($writer instanceof FreezeJsonWriter && strlen($source = $part->getValue($writer)) > $width) {
                $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES);
                self::assertNotNull($budget->takeExact(FreezeDispatchBudget::BYTES - $width));
                self::assertNull($budget->takeExact($encoding->current()));
                self::assertSame($source, $part->getValue($writer));
                $budget = new RtWorkBudget();
                self::assertSame(strlen($source), $budget->takeExact($encoding->current()));
                $encoding->next();
                self::assertSame(substr($source, $width), $part->getValue($writer));
                $splits[] = substr($source, 0, $width);
                continue;
            }
            $encoding->next();
        }
        self::assertCount(2, $splits);
        $frame = $encoding->getReturn();
        self::assertSame($splits, [$frame->piece(0), $frame->piece(1)]);
        $wire = '';
        for ($index = 0; ($piece = $frame->piece($index)) !== null; ++$index) {
            $wire .= $piece;
        }
        self::assertSame($dto->toJson() . "\n", $wire);
        self::assertSame(strlen($wire), $frame->bytes);
    }

    public function testTwoPhotographsAndPeerWorkSpendOneDispatchAllowance(): void
    {
        $loop = new EventLoop();
        $shared = new FreezeDispatchBudget();
        $workers = new WorkerCircleWork($shared);
        $topic = new FreezeTopic(static fn (): bool => true, static fn (): bool => true, hasSyncDemand: static fn (): bool => true);
        $topic->shareWorkBudget($shared);
        $topic->bindDeliveryLoop($loop);
        $workers->bind($loop);
        $released = 0;
        $topic->queueRetirement((static function () use (&$released): Generator {
            for ($part = 0; $part < 32; ++$part) {
                yield 4096;
                $released += 4096;
            }
        })());
        $received = [];
        $hashes = array_map(ProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 150)));
        $data = new ProtectedModeCircleSignalData('backup', 2, 1, $hashes, 'freeze-9');
        $output = new WorkerCircleOutput(1, $data);
        do {
            $first = $output->advance(new RtWorkBudget());
        } while ($first === null);
        $this->assertFalse($first->last);
        for ($index = 1; $index <= 2; ++$index) {
            $input = new WorkerCircleInput($first->deadlineAtMs, $workers->deferRelease);
            $workers->enqueue((static function () use ($first, $input, $index, &$received): Generator {
                yield from $input->receive($first);
                $received[] = $index;
            })());
        }

        $turns = 0;
        $sharedTurns = 0;
        try {
            while ($workers->hasWork() || $topic->hasDelivery()) {
                $this->assertLessThan(150, ++$turns);
                $previouslyReleased = $released;
                $loop->tick();
                $peer = $shared->peer($loop);
                $ipc = $shared->worker($loop);
                $reduction = $shared->reduction($loop);
                $reduction->takeExact(1024);

                $this->assertSame($released - $previouslyReleased, $peer->usedBytes());
                if ($ipc->usedSteps() > 0 && $peer->usedSteps() > 0) {
                    ++$sharedTurns;
                }
                $this->assertLessThanOrEqual(32, $peer->usedSteps() + $ipc->usedSteps() + $reduction->usedSteps());
                $this->assertLessThanOrEqual(32768, $peer->usedBytes() + $ipc->usedBytes() + $reduction->usedBytes());
            }
            $this->assertSame(32 * 4096, $released);
            $this->assertSame([1, 2], $received);
            $this->assertGreaterThan(1, $sharedTurns);
        } finally {
            $workers->bind(null);
            $topic->retireDelivery();
            $loop->close();
        }
    }

    public function testLossMidPhotographSettlesTheFirstWrittenByteOnlyOnce(): void
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $client = new class ($sockets[0]) extends WorkerDaemonClient {
            public function __construct(Socket $socket)
            {
                $this->socket = $socket;
                $this->state = DaemonConnectionState::CONNECTED;
            }
        };
        $hashes = array_map(ProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 150)));
        $photo = new ProtectedModeCircleSignalData('backup', 2, 1, $hashes, 'freeze-9');
        try {
            $client->prepareCircle($photo, $client->nextWindowRequestId())($client);
            $client->prepareCircle($photo, $client->nextWindowRequestId())($client);
            $received = null;
            for ($turn = 0; $turn < 128; ++$turn) {
                $client->write();
                $read = [$sockets[1]];
                $write = $except = null;
                if (socket_select($read, $write, $except, 0) === 1) {
                    $received = socket_read($sockets[1], 8192, PHP_BINARY_READ);
                    break;
                }
            }

            $this->assertIsString($received);
            $frame = WorkerDTO::factoryWorkerDTO(trim($received));
            $this->assertInstanceOf(WorkerProtectedModeCircleDTO::class, $frame);
            $this->assertSame(1, $frame->requestId);
            $this->assertSame(0, $frame->part);
            $this->assertFalse($frame->last);
            socket_close($sockets[1]);
            $sockets[1] = null;
            $client->read();

            $this->assertSame(DeliveryOutcome::Unknown, $client->getNextMessage()->outcome);
            $this->assertSame(DeliveryOutcome::NotDelivered, $client->getNextMessage()->outcome);
            $this->assertNull($client->getNextMessage());
        } finally {
            $client->close();
            if ($sockets[1] !== null) {
                socket_close($sockets[1]);
            }
        }
    }

    public function testTheWindowRequestRequiresItsIpcNumber(): void
    {
        $request = WorkerProtectedModeWindowRequestDTO::forSignal(new ProtectedModeProgressSignalData('backup', 2, 'freeze-9'), 17);
        $frame = $request->toArray();
        unset($frame[WorkerProtectedModeWindowRequestDTO::REQUEST_ID]);

        $this->expectException(InvalidFormatException::class);
        WorkerDTO::factoryWorkerDTO(json_encode($frame, JSON_THROW_ON_ERROR));
    }

    public function testBusyOutcomeCarriesTheEndOfTheDeclaration(): void
    {
        $frame = new ProtectedModeWindowOutcomeDTO(1, DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::Busy, 123));
        $parsed = WorkerDTO::factoryWorkerDTO($frame->toJson());

        $this->assertInstanceOf(ProtectedModeWindowOutcomeDTO::class, $parsed);
        $this->assertSame(1, $parsed->requestId);
        $this->assertSame(DeliveryOutcome::Refused, $parsed->outcome);
        $this->assertSame(DeliveryRefusalReason::Busy, $parsed->refusal?->reason);
        $this->assertSame(123, $parsed->refusal?->until);
    }

    public function testTheFinalAnswerWinsOverEofAndUnansweredRequestsKeepTheirWritePosition(): void
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $this->assertTrue(socket_set_nonblock($sockets[0]));
        $this->assertTrue(socket_set_nonblock($sockets[1]));
        $client = new class ($sockets[0]) extends WorkerDaemonClient {
            public function __construct(Socket $socket)
            {
                $this->socket = $socket;
                $this->state = DaemonConnectionState::CONNECTED;
            }
        };
        $peer = $sockets[1];
        try {
            $data = new ProtectedModeProgressSignalData('backup', 2);
            $transmitted = '';
            for ($id = 1; $id <= 4; ++$id) {
                $request = WorkerProtectedModeWindowRequestDTO::forSignal($data, $client->nextWindowRequestId());
                $write = $client->prepareWindowRequest($request);
                $this->assertNotNull($write);
                if ($id < 4) {
                    $write($client);
                }
                if ($id < 3) {
                    $transmitted .= WorkerDaemonClient::encodeLine($request);
                    $client->write();
                }
            }

            $received = '';
            while (strlen($received) < strlen($transmitted)) {
                $part = socket_read($peer, strlen($transmitted) - strlen($received), PHP_BINARY_READ);
                $this->assertIsString($part);
                $this->assertNotSame('', $part);
                $received .= $part;
            }
            $this->assertSame($transmitted, $received);

            $answer = WorkerDaemonClient::encodeLine(new ProtectedModeWindowOutcomeDTO(1, DeliveryOutcome::Done));
            $this->assertSame(strlen($answer . $answer), socket_write($peer, $answer . $answer));
            socket_close($peer);
            $peer = null;
            $client->read();

            $this->assertTrue($client->isConnectionLost());
            foreach ([
                1 => DeliveryOutcome::Done,
                2 => DeliveryOutcome::Unknown,
                3 => DeliveryOutcome::NotDelivered,
                4 => DeliveryOutcome::NotDelivered,
            ] as $id => $expected) {
                $outcome = $client->getNextMessage();
                $this->assertInstanceOf(ProtectedModeWindowOutcomeDTO::class, $outcome);
                $this->assertSame($id, $outcome->requestId);
                $this->assertSame($expected, $outcome->outcome);
            }
            $this->assertNull($client->getNextMessage());
        } finally {
            $client->close();
            if ($peer !== null) {
                socket_close($peer);
            }
        }
    }
}
