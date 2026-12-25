<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\Mcp\McpDeliverySiteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryWorker;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureEnvironment;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureRecordEntity;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A client's call reaches the stored record through the Site MCP server and the record's own agent.
 *
 * The POST, the call, the reply and the client's answer cross one worker as the lines its socket carries,
 * and the rights are read from the stored people. The record is read past the ORM after each call.
 */
#[IntegrationTest]
final class McpOperationDeliveryIntegrationTest extends McpWriteFixtureEnvironment
{
    private const string CORRELATION_ID = '0123456789abcdef0123456789abcdef';
    private const string NEW_LABEL = 'New label';

    /** What a client is told about a write that ran */
    private const array WRITTEN = ['status' => 'ok', 'outcome' => null, 'errors' => [], 'value' => null];

    /** Worker of the server and the executor */
    private McpDeliveryWorker $worker;

    private McpDeliverySiteAgent $site;

    protected function setUpInTransaction(): void
    {
        parent::setUpInTransaction();
        $this->worker = new McpDeliveryWorker(HilosAgentType::HILOS_SITE_MCP);
        $this->worker->place($this->agent);
        $site = $this->worker->agent(HilosAgentType::HILOS_SITE_MCP);
        self::assertInstanceOf(McpDeliverySiteAgent::class, $site);
        $site->nowMs = 0;
        $site->caller = McpCaller::person(McpAddress::SITE, self::USER_ID);
        $this->site = $site;
    }

    public function testAPersonChangesTheRecordByADirectCallAndDeletesItThroughTheRunner(): void
    {
        $change = ['id' => $this->recordId, 'label' => self::NEW_LABEL];
        self::assertSame(self::WRITTEN, $this->ask(McpWriteFixtureHilos::CHANGE, $change));
        self::assertSame([$change], $this->storedRecord($this->recordId));

        $delete = ['id' => $this->recordId];
        self::assertSame(self::WRITTEN, $this->ask('run_delete', ['operation' => McpWriteFixtureHilos::DELETE, 'arguments' => $delete]));
        self::assertSame([], $this->storedRecord($this->recordId));

        self::assertSame(
            [[McpWriteFixtureHilos::CHANGE, self::USER_ID, $change], [McpWriteFixtureHilos::DELETE, self::USER_ID, $delete]],
            $this->performed(),
        );
    }

    /** @return iterable<string, array{?int, string, ?McpLevel, array<string, mixed>, string}> Person, operation, runner, arguments and outcome */
    public static function refusedCalls(): iterable
    {
        yield 'guest changes' => [null, McpWriteFixtureHilos::CHANGE, null, ['label' => self::NEW_LABEL], 'sign_in_required'];
        yield 'delete by its own name' => [self::USER_ID, McpWriteFixtureHilos::DELETE, null, [], 'wrong_level'];
        yield 'change at the read level' => [
            self::USER_ID, McpWriteFixtureHilos::CHANGE, McpLevel::READ, ['label' => self::NEW_LABEL], 'wrong_level',
        ];
        yield 'mistyped parameter name' => [self::USER_ID, McpWriteFixtureHilos::CHANGE, null, ['lable' => self::NEW_LABEL], 'invalid_parameters'];
    }

    /**
     * The server refuses the client's call and hands nothing out. The same call is then given to the executor
     * without the server's check, because the server's verdict is not what protects the record.
     *
     * @param ?int $userId Person who calls, or null for a guest
     * @param string $operation Operation to call
     * @param ?McpLevel $runLevel Level of the runner, or null for a direct call
     * @param array<string, mixed> $arguments Arguments besides the id of the record
     * @param string $outcome Outcome of the refusal
     */
    #[DataProvider('refusedCalls')]
    public function testARefusedCallIsNeverPerformedAndTheRecordStands(
        ?int $userId,
        string $operation,
        ?McpLevel $runLevel,
        array $arguments,
        string $outcome,
    ): void {
        $arguments = ['id' => $this->recordId] + $arguments;
        $this->site->caller = $userId === null ? McpCaller::guest(McpAddress::SITE) : McpCaller::person(McpAddress::SITE, $userId);

        $answer = self::answer($this->receive($runLevel === null
            ? self::clientLine($operation, $arguments)
            : self::clientLine("run_{$runLevel->value}", ['operation' => $operation, 'arguments' => $arguments])));

        self::assertSame(['refused', $outcome], [$answer['status'], $answer['outcome']]);

        $this->site->sendToAgent(HilosSignalConstants::HILOS_MCP_OPERATION, new McpOperationRequestSignalData(
            self::CORRELATION_ID,
            $operation,
            McpAddress::SITE,
            $userId,
            $runLevel,
            json_encode($arguments, JSON_THROW_ON_ERROR),
        ));
        $handed = self::exchanged($this->worker->flush());
        self::assertCount(1, $handed);
        $reply = self::agentSignal($this->receive(McpDeliveryWorker::masterFrame($handed[0], 1)), HilosSignalConstants::HILOS_SITE_MCP_REPLY);

        $refusal = $reply->data->toArray();
        self::assertSame(['refused', $outcome, $answer['errors']], [$refusal['status'], $refusal['outcome'], $refusal['errors']]);
        self::assertSame([], $this->performed());
        self::assertSame([['id' => $this->recordId, 'label' => self::INITIAL_LABEL]], $this->storedRecord($this->recordId));
    }

    public function testAnEmptySearchIsASuccessAndAMissingRecordIsNotFound(): void
    {
        $missingId = $this->recordId + 1;
        self::assertSame(
            ['status' => 'refused', 'outcome' => 'not_found', 'errors' => ["Record {$missingId} was not found."], 'value' => null],
            $this->ask(McpWriteFixtureHilos::CHANGE, ['id' => $missingId, 'label' => self::NEW_LABEL]),
        );

        $this->site->caller = McpCaller::guest(McpAddress::SITE);
        $found = fn (string $label): array => $this->ask('run_read', [
            'operation' => McpWriteFixtureHilos::FIND,
            'arguments' => ['label' => $label],
        ]);
        self::assertSame(['status' => 'ok', 'outcome' => null, 'errors' => [], 'value' => []], $found(self::NEW_LABEL));

        $record = ['id' => $this->recordId, 'label' => self::INITIAL_LABEL];
        self::assertSame(['status' => 'ok', 'outcome' => null, 'errors' => [], 'value' => [$record]], $found(self::INITIAL_LABEL));
        self::assertSame([$record], $this->storedRecord($this->recordId));
    }

    public function testAFailureAfterTheWriteIsAnsweredUnknownAndTheWriteIsNotRepeated(): void
    {
        $this->agent->afterWrite = static fn () => throw new DatabaseException('connection text');

        self::assertSame(
            ['status' => 'unknown', 'outcome' => null, 'errors' => [], 'value' => null],
            $this->ask(McpWriteFixtureHilos::CHANGE, ['id' => $this->recordId, 'label' => self::NEW_LABEL]),
        );
        $this->site->nowMs = 60_000;
        $this->site->onTick();

        self::assertSame([], self::exchanged($this->worker->flush()));
        self::assertCount(1, $this->performed());
        self::assertSame([['id' => $this->recordId, 'label' => self::NEW_LABEL]], $this->storedRecord($this->recordId));
        self::assertSame(['create', 'update'], array_column($this->journal(), 'mutation_type'));
    }

    public function testTheWriteStandsUnderTheReceiptOfTheCallAndTheReplyClosesIt(): void
    {
        [$receiptId, $handed] = JournalReceiptScope::run(
            JournalReceiptData::agent('fixture-call', $this->site->getId()),
            fn (): array => [
                JournalReceiptScope::currentId(),
                $this->receive(self::clientLine(McpWriteFixtureHilos::CHANGE, ['id' => $this->recordId, 'label' => self::NEW_LABEL])),
            ],
        );
        self::assertIsInt($receiptId);
        self::assertSame($receiptId, self::agentSignal($handed, HilosSignalConstants::HILOS_MCP_OPERATION)->receiptId);

        $replied = $this->receive(McpDeliveryWorker::masterFrame($handed[0], 1));

        self::assertNull(self::agentSignal($replied, HilosSignalConstants::HILOS_SITE_MCP_REPLY)->receiptId);
        self::assertSame(self::WRITTEN, self::answer($this->receive(McpDeliveryWorker::masterFrame($replied[0], 2))));
        $written = array_last($this->journal());
        self::assertSame(['update', $receiptId], [$written['mutation_type'], (int)$written['receipt_id']]);
        self::assertSame('fixture-call', $written['action']);
        self::assertSame(0, (int)$written['open_handovers']);
    }

    /**
     * Carries a call from the client's POST through the server and the executor back to the client's answer.
     *
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @return array{status: string, outcome: ?string, errors: list<string>, value: mixed} What the client is told
     */
    private function ask(string $tool, array $arguments): array
    {
        $handed = $this->receive(self::clientLine($tool, $arguments));
        self::agentSignal($handed, HilosSignalConstants::HILOS_MCP_OPERATION);
        $replied = $this->receive(McpDeliveryWorker::masterFrame($handed[0], 1));
        self::agentSignal($replied, HilosSignalConstants::HILOS_SITE_MCP_REPLY);

        return self::answer($this->receive(McpDeliveryWorker::masterFrame($replied[0], 2)));
    }

    /**
     * @param string $line Line written by the master
     * @return list<string> What the worker sends to an agent or a client for it
     */
    private function receive(string $line): array
    {
        return self::exchanged($this->worker->receive($line));
    }

    /** @return list<array{string, ?int, array<string, mixed>}> Operation, person and arguments of each call the executor performed */
    private function performed(): array
    {
        $performed = [];
        foreach ($this->agent->calls as $call) {
            $performed[] = [$call->operation->name, $call->caller->userId, $call->arguments];
        }

        return $performed;
    }

    /** @return list<array<string, mixed>> Entries of the record's table with their receipts, oldest first */
    private function journal(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());

        return Database::sql(
            'SELECT entry.mutation_type, entry.receipt_id, receipt.action, receipt.open_handovers'
            . " FROM {$journal}.hilos_change_log entry"
            . " JOIN {$journal}.hilos_change_log_table source ON source.id = entry.table_id"
            . " LEFT JOIN {$journal}.hilos_change_log_receipt receipt ON receipt.id = entry.receipt_id"
            . ' WHERE source.name = ? ORDER BY entry.id',
            [McpWriteFixtureRecordEntity::_table],
        )->rows();
    }

    /**
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @return string Line with which the master hands the client's POST to the server's worker
     */
    private static function clientLine(string $tool, array $arguments): string
    {
        $request = SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, ['name' => $tool, 'arguments' => $arguments]);

        return WorkerDaemonClient::encodeLine(new DaemonAgentMessageDTO(HilosAgentType::HILOS_SITE_MCP, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::HTTP_REQUEST),
            new SignalName(HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH),
            $request->parked(self::CORRELATION_ID),
        )));
    }

    /**
     * Leaves out the announcements of changed rows and the reports of deliveries.
     *
     * @param list<string> $lines Lines the worker wrote
     * @return list<string> Those that carry an agent signal or an answer to a client
     */
    private static function exchanged(array $lines): array
    {
        return array_values(array_filter($lines, static function (string $line): bool {
            $message = WorkerDTO::factoryWorkerDTO($line);

            return $message instanceof WorkerAgentMessageDTO && in_array(
                $message->signal->signalType->getType(),
                [SignalTypeConstants::AGENT_SIGNAL, SignalTypeConstants::HTTP_REPLY],
                true,
            );
        }));
    }

    /**
     * @param list<string> $lines Lines that must be one agent signal
     * @param string $name Its name
     * @return AgentSignalData What it carries
     */
    private static function agentSignal(array $lines, string $name): AgentSignalData
    {
        $signal = self::onlySignal($lines);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);

        return $signal->data;
    }

    /**
     * @param list<string> $lines Lines that must be one answer to the client
     * @return array{status: string, outcome: ?string, errors: list<string>, value: mixed} What the client is told
     */
    private static function answer(array $lines): array
    {
        $reply = self::onlySignal($lines)->data;
        self::assertInstanceOf(HttpReplyDTO::class, $reply);
        self::assertSame([self::CORRELATION_ID, HttpConstants::HTTP_OK], [$reply->correlationId, $reply->status]);

        return json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR)['result'];
    }

    /** @param list<string> $lines Lines that must be one signal */
    private static function onlySignal(array $lines): SignalDTO
    {
        self::assertCount(1, $lines);
        $message = WorkerDTO::factoryWorkerDTO($lines[0]);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $message);

        return $message->signal;
    }
}
