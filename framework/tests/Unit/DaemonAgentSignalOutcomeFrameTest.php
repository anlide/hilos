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
    /** @param array<string, mixed> $fields Outcome and its optional fields */
    #[DataProvider('outcomeFields')]
    public function testTheReliableFrameRoundTrips(array $fields): void
    {
        $wire = [
            'type' => WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME,
            'agentId' => 'sender:5',
            'sendId' => 17,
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

    /** @return iterable<string, array{array<string, int|string>}> Terminal outcomes before and after address resolution */
    public static function outcomeFields(): iterable
    {
        foreach (['done', 'expired', 'not_delivered', 'unknown'] as $outcome) {
            yield $outcome => [['outcome' => $outcome, 'addressee' => 'recipient:1']];
        }
        yield 'interrupted before routing' => [['outcome' => 'not_delivered']];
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
            'sendId' => 17,
            'signalName' => 'note',
            'outcome' => 'refused',
            ...$fields,
        ]);
    }

    /** @return iterable<string, array{array<string, int|string>}> Mistakes in constructing a refusal */
    public static function inconsistentFields(): iterable
    {
        foreach (['done', 'expired', 'unknown'] as $outcome) {
            yield "missing address for {$outcome}" => [['outcome' => $outcome]];
        }
        yield 'blank address' => [['outcome' => 'not_delivered', 'addressee' => '']];
        yield 'missing address' => [['reason' => 'start_refused']];
        yield 'missing end of busy' => [['addressee' => 'recipient:1', 'reason' => 'busy']];
        yield 'unexpected end of busy' => [['addressee' => 'recipient:1', 'reason' => 'start_refused', 'until' => 1700000000123]];
        yield 'zero send number' => [['sendId' => 0, 'reason' => 'no_agent']];
        yield 'reason on a successful outcome' => [['outcome' => 'done', 'addressee' => 'recipient:1', 'reason' => 'start_refused']];
    }
}
