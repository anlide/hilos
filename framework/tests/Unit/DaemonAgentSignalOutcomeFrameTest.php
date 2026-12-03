<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DaemonAgentSignalOutcomeFrameTest extends TestCase
{
    /** @param array<string, mixed> $fields Refusal and its optional fields */
    #[DataProvider('refusalFields')]
    public function testTheReliableFrameRoundTrips(array $fields): void
    {
        $wire = [
            'type' => WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME,
            'agentId' => 'sender:5',
            'signalName' => 'note',
            'outcome' => 'refused',
            ...$fields,
        ];
        $frame = WorkerDTO::factoryWorkerDTO(json_encode($wire, JSON_THROW_ON_ERROR));

        self::assertInstanceOf(DaemonAgentSignalOutcomeDTO::class, $frame);
        self::assertSame(DeliveryClass::Reliable, $frame::delivery());
        $serialized = $frame->toArray();
        self::assertSame($serialized, json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR));
        ksort($wire);
        ksort($serialized);
        self::assertSame($wire, $serialized);
    }

    /** @return iterable<string, array{array<string, int|string>}> Addressed, unrouted and busy refusals */
    public static function refusalFields(): iterable
    {
        yield 'stopped' => [['addressee' => 'recipient:1', 'reason' => 'agent_stopped']];
        yield 'unplaced' => [['addressee' => 'recipient:1', 'reason' => 'no_agent']];
        yield 'unrouted' => [['reason' => 'no_agent']];
        yield 'busy' => [['addressee' => 'recipient:1', 'reason' => 'busy', 'until' => 1700000000123]];
    }

    /** @param array<string, mixed> $fields Inconsistent refusal fields */
    #[DataProvider('inconsistentFields')]
    public function testTheFrameRequiresConsistentRefusalFields(array $fields): void
    {
        $this->expectException(InvalidFormatException::class);
        DaemonAgentSignalOutcomeDTO::fromArray([
            'agentId' => 'sender:5',
            'signalName' => 'note',
            'outcome' => 'refused',
            ...$fields,
        ]);
    }

    /** @return iterable<string, array{array<string, int|string>}> Mistakes in constructing a refusal */
    public static function inconsistentFields(): iterable
    {
        yield 'missing address' => [['reason' => 'start_refused']];
        yield 'missing end of busy' => [['addressee' => 'recipient:1', 'reason' => 'busy']];
        yield 'unexpected end of busy' => [['addressee' => 'recipient:1', 'reason' => 'start_refused', 'until' => 1700000000123]];
        yield 'an outcome the frame does not carry' => [['outcome' => 'done', 'addressee' => 'recipient:1', 'reason' => 'start_refused']];
    }
}
