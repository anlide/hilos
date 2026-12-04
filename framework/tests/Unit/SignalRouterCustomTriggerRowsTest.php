<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class SignalRouterCustomTriggerRowsTest extends TestCase
{
    /** @return iterable<string, array{string, list<AgentDestination>}> A collection and its possible recipient */
    public static function recipients(): iterable
    {
        yield 'whole table' => [CustomTriggerRowsRoutingAgent::WHOLE, [new AgentDestination(CustomTriggerRowsRoutingAgent::AGENT_TYPE)]];
        yield 'row claim' => [CustomTriggerRowsRoutingAgent::ROWS, []];
        yield 'shared table' => [CustomTriggerRowsRoutingAgent::SHARED, []];
        yield 'no claim' => ['unclaimed', []];
    }

    /**
     * @param string $collectionKey Collection affected by a trigger
     * @param list<AgentDestination> $expected Route recipients
     */
    #[DataProvider('recipients')]
    public function testOnlyASingleWholeOwnerReceivesLooseRows(string $collectionKey, array $expected): void
    {
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousDb = Hilos::$db;
        $app->setValue(null, CustomTriggerRowsRoutingApp::class);
        Hilos::$db = null;
        try {
            $rows = new CustomTriggerRowsSignalData($collectionKey, ['recount'], [], [[7, '001']], []);
            $signal = new SignalDTO(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS),
                new AgentSignalData(new SignalData($rows->toArray())),
            );
            self::assertEquals($expected, new SignalRouter()->getDestinations($signal));
        } finally {
            Hilos::$db = $previousDb;
            $app->setValue(null, $previousApp);
        }
    }

    public function testTheWorkerHydratesLooseRowsWithAllMutationLists(): void
    {
        $rows = new CustomTriggerRowsSignalData(
            CustomTriggerRowsRoutingAgent::WHOLE,
            ['recount'],
            [[7, 'floor:2']],
            [[7, 'floor:2']],
            [['9223372036854775808', '002']],
        );
        $parsed = new SignalRouter()->createAgentSignalPayloadDTO(
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
            new AgentSignalData(new SignalData($rows->toArray())),
        );

        self::assertInstanceOf(CustomTriggerRowsSignalData::class, $parsed->data);
        self::assertSame($rows->toArray(), $parsed->data->toArray());
        self::assertNull($parsed->receiptId);
    }

    public function testBothNotificationsCrossTheWireWithoutAddingAReceiptHandover(): void
    {
        $fired = new CustomTriggerFiredSignalData(
            'invoice_lines',
            '27:002',
            CustomTriggerFiredSignalData::UPDATE,
            41,
            'invoice_writer',
        );
        $rows = new CustomTriggerRowsSignalData(CustomTriggerRowsRoutingAgent::WHOLE, ['recount'], [[7, '001']], [[7, '001']], [[8, '002']]);
        $scopes = new ReflectionProperty(JournalReceiptScope::class, 'ids');
        $previous = $scopes->getValue();
        $active = [['id' => $fired->receiptId, 'handovers' => 0, 'receipt' => null]];
        $scopes->setValue(null, $active);
        try {
            $router = new SignalRouter();
            foreach ([
                HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED => $fired,
                HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS => $rows,
            ] as $name => $payload) {
                $router->queueSignal(
                    new SignalSource(SignalSource::WORKER),
                    new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName($name),
                    new AgentSignalData($payload),
                );
                $queued = $router->getNextQueuedSignal()?->data;
                self::assertInstanceOf(AgentSignalData::class, $queued);
                $decoded = AgentSignalData::fromArray($queued->toArray());
                self::assertNull($decoded->receiptId);
                self::assertEquals($payload, $decoded->data);
            }
            self::assertSame($active, $scopes->getValue());
        } finally {
            $scopes->setValue(null, $previous);
        }
    }
}

abstract class CustomTriggerRowsRoutingApp extends Hilos
{
    public const array AGENTS = [CustomTriggerRowsRoutingAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => CustomTriggerRowsRoutingAgent::class]];
    public const array SHARED_DB_OWNERS = [CustomTriggerRowsRoutingAgent::SHARED => ['change_log']];
}

abstract class CustomTriggerRowsRoutingAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'invoice_owner';
    public const string WHOLE = 'invoices';
    public const string ROWS = 'invoice_lines';
    public const string SHARED = 'shared_invoices';

    public const array OWNS_DB = [
        self::WHOLE => [TruthSourceOperation::Update],
        self::SHARED => [TruthSourceOperation::Update],
    ];
    public const array OWNS_DB_ROWS = [self::ROWS => [TruthSourceOperation::Update]];
}
