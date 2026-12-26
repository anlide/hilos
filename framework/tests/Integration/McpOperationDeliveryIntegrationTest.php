<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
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
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\Protocol\McpMetaKey;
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
 * and the rights are read from the stored people. The record is read past the ORM after each call, and
 * the whole journal is compared with what it was before: every receipt, an empty one too, and every entry
 * of the record's table.
 * Analytics is a real collector whose receiver keeps the facts; the project has no analytics section.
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

    /** @var list<array<string, mixed>> Fields of the facts analytics received */
    private array $facts = [];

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
        $created = $this->journaled();
        $change = ['id' => $this->recordId, 'label' => self::NEW_LABEL];
        self::assertSame(self::WRITTEN, $this->ask(McpWriteFixtureHilos::CHANGE, $change));
        self::assertSame([$change], $this->storedRecord($this->recordId));
        $changeFact = self::fact(McpWriteFixtureHilos::CHANGE, McpLevel::CHANGE, AnalyticsMcpOutcome::OK);
        self::assertSame([$changeFact], $this->facts);

        $changeReceiptId = $this->assertWritten($created, 'update', self::USER_ID, 'fixture_record_change', 'tool fixture_record_change');
        $changed = $this->journaled();

        $delete = ['id' => $this->recordId];
        self::assertSame(self::WRITTEN, $this->ask('run_delete', ['operation' => McpWriteFixtureHilos::DELETE, 'arguments' => $delete]));
        self::assertSame([], $this->storedRecord($this->recordId));
        self::assertSame(
            [$changeFact, self::fact(McpWriteFixtureHilos::DELETE, McpLevel::DELETE, AnalyticsMcpOutcome::OK)],
            $this->facts,
        );

        self::assertSame(
            [[McpWriteFixtureHilos::CHANGE, self::USER_ID, $change], [McpWriteFixtureHilos::DELETE, self::USER_ID, $delete]],
            $this->performed(),
        );

        $deleteReceiptId = $this->assertWritten($changed, 'delete', self::USER_ID, 'fixture_record_delete', 'tool run_delete');
        self::assertNotSame($changeReceiptId, $deleteReceiptId);
        self::assertSame([$changeReceiptId, $deleteReceiptId], $this->agent->receiptIds);
    }

    public function testAnotherPersonChangesTheRecordThroughTheRunnerAndTheReadsAroundItLeaveNoTrace(): void
    {
        $created = $this->journaled();
        $this->site->caller = McpCaller::person(McpAddress::SITE, self::ADMIN_USER_ID);
        $found = fn (string $label): mixed => $this->ask('run_read', [
            'operation' => McpWriteFixtureHilos::FIND,
            'arguments' => ['label' => $label],
        ])['value'];
        self::assertSame([['id' => $this->recordId, 'label' => self::INITIAL_LABEL]], $found(self::INITIAL_LABEL));
        $this->assertNothingWritten($created);

        $change = ['id' => $this->recordId, 'label' => self::NEW_LABEL];
        self::assertSame(self::WRITTEN, $this->ask('run_change', ['operation' => McpWriteFixtureHilos::CHANGE, 'arguments' => $change]));
        self::assertSame([$change], $this->storedRecord($this->recordId));
        $receiptId = $this->assertWritten($created, 'update', self::ADMIN_USER_ID, 'fixture_record_change', 'tool run_change');

        $changed = $this->journaled();
        self::assertSame([$change], $found(self::NEW_LABEL));
        $this->assertNothingWritten($changed);
        self::assertSame([null, $receiptId, null], $this->agent->receiptIds);
    }

    /**
     * @return iterable<string, array{?int, string, McpLevel, ?McpLevel, array<string, mixed>, string}>
     *     Person, operation, its level, runner, arguments and outcome
     */
    public static function refusedCalls(): iterable
    {
        yield 'guest changes' => [
            null, McpWriteFixtureHilos::CHANGE, McpLevel::CHANGE, null, ['label' => self::NEW_LABEL], 'sign_in_required',
        ];
        yield 'delete by its own name' => [self::USER_ID, McpWriteFixtureHilos::DELETE, McpLevel::DELETE, null, [], 'wrong_level'];
        yield 'change at the read level' => [
            self::USER_ID, McpWriteFixtureHilos::CHANGE, McpLevel::CHANGE, McpLevel::READ, ['label' => self::NEW_LABEL], 'wrong_level',
        ];
        yield 'mistyped parameter name' => [
            self::USER_ID, McpWriteFixtureHilos::CHANGE, McpLevel::CHANGE, null, ['lable' => self::NEW_LABEL], 'invalid_parameters',
        ];
    }

    /**
     * The server refuses the client's call and hands nothing out. The same call is then given to the executor
     * without the server's check, because the server's verdict is not what protects the record. That one is
     * not a call the server took, so analytics hears of the first one only.
     *
     * @param ?int $userId Person who calls, or null for a guest
     * @param string $operation Operation to call
     * @param McpLevel $level Declared level of that operation
     * @param ?McpLevel $runLevel Level of the runner, or null for a direct call
     * @param array<string, mixed> $arguments Arguments besides the id of the record
     * @param string $outcome Outcome of the refusal
     */
    #[DataProvider('refusedCalls')]
    public function testARefusedCallIsNeverPerformedAndTheRecordStands(
        ?int $userId,
        string $operation,
        McpLevel $level,
        ?McpLevel $runLevel,
        array $arguments,
        string $outcome,
    ): void {
        $created = $this->journaled();
        $arguments = ['id' => $this->recordId] + $arguments;
        $this->site->caller = $userId === null ? McpCaller::guest(McpAddress::SITE) : McpCaller::person(McpAddress::SITE, $userId);

        $answer = self::answer($this->receive($runLevel === null
            ? self::clientLine($operation, $arguments)
            : self::clientLine("run_{$runLevel->value}", ['operation' => $operation, 'arguments' => $arguments])));

        self::assertSame(['refused', $outcome], [$answer['status'], $answer['outcome']]);
        $refused = self::fact($operation, $level, AnalyticsMcpOutcome::from($outcome), $userId);
        self::assertSame([$refused], $this->facts);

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
        $replied = $this->receive(McpDeliveryWorker::masterFrame($handed[0], 1));

        $refusal = self::agentSignal($replied, HilosSignalConstants::HILOS_SITE_MCP_REPLY)->data->toArray();
        self::assertSame(['refused', $outcome, $answer['errors']], [$refusal['status'], $refusal['outcome'], $refusal['errors']]);
        self::assertSame([], $this->performed());
        self::assertSame([['id' => $this->recordId, 'label' => self::INITIAL_LABEL]], $this->storedRecord($this->recordId));
        self::assertSame([], $this->receive(McpDeliveryWorker::masterFrame($replied[0], 2)));
        self::assertSame([$refused], $this->facts);
        $this->assertNothingWritten($created);
    }

    public function testAnEmptySearchIsASuccessAndAMissingRecordIsNotFound(): void
    {
        $created = $this->journaled();
        $missingId = $this->recordId + 1;
        self::assertSame(
            ['status' => 'refused', 'outcome' => 'not_found', 'errors' => ["Record {$missingId} was not found."], 'value' => null],
            $this->ask(McpWriteFixtureHilos::CHANGE, ['id' => $missingId, 'label' => self::NEW_LABEL]),
        );
        $missing = self::fact(McpWriteFixtureHilos::CHANGE, McpLevel::CHANGE, AnalyticsMcpOutcome::NOT_FOUND);
        self::assertSame([$missing], $this->facts);

        // The change had a receipt while it looked for the record, and an empty one is not kept.
        self::assertIsInt($this->agent->receiptIds[0]);
        $this->assertNothingWritten($created);

        $this->site->caller = McpCaller::guest(McpAddress::SITE);
        $found = fn (string $label): array => $this->ask('run_read', [
            'operation' => McpWriteFixtureHilos::FIND,
            'arguments' => ['label' => $label],
        ]);
        self::assertSame(['status' => 'ok', 'outcome' => null, 'errors' => [], 'value' => []], $found(self::NEW_LABEL));
        $searched = self::fact(McpWriteFixtureHilos::FIND, McpLevel::READ, AnalyticsMcpOutcome::OK, null);
        self::assertSame([$missing, $searched], $this->facts);

        $record = ['id' => $this->recordId, 'label' => self::INITIAL_LABEL];
        self::assertSame(['status' => 'ok', 'outcome' => null, 'errors' => [], 'value' => [$record]], $found(self::INITIAL_LABEL));
        self::assertSame([$record], $this->storedRecord($this->recordId));
        self::assertSame([$missing, $searched, $searched], $this->facts);

        self::assertSame([null, null], array_slice($this->agent->receiptIds, 1));
        $this->assertNothingWritten($created);
    }

    public function testAFailureAfterTheWriteIsAnsweredUnknownAndTheWriteIsNotRepeated(): void
    {
        $created = $this->journaled();
        $this->agent->afterWrite = static fn () => throw new DatabaseException('connection text');

        self::assertSame(
            ['status' => 'unknown', 'outcome' => null, 'errors' => [], 'value' => null],
            $this->ask(McpWriteFixtureHilos::CHANGE, ['id' => $this->recordId, 'label' => self::NEW_LABEL]),
        );
        $this->site->nowMs = 60_000;
        $this->reporting($this->site->onTick(...));

        self::assertSame([], self::exchanged($this->worker->flush()));
        self::assertCount(1, $this->performed());
        self::assertSame([['id' => $this->recordId, 'label' => self::NEW_LABEL]], $this->storedRecord($this->recordId));
        self::assertSame(['create', 'update'], array_column($this->journal(), 'mutation_type'));
        self::assertSame([self::fact(McpWriteFixtureHilos::CHANGE, McpLevel::CHANGE, AnalyticsMcpOutcome::ERROR)], $this->facts);

        $this->assertWritten($created, 'update', self::USER_ID, 'fixture_record_change', 'tool fixture_record_change');
    }

    /** The receipt opened here stands for the one of an operation that was handed on: the executor opens no second one. */
    public function testACallThatCarriesItsReceiptIsPerformedUnderThatOne(): void
    {
        $created = $this->journaled();
        [$receiptId, $handed] = JournalReceiptScope::run(
            JournalReceiptData::mcp(self::USER_ID, McpWriteFixtureHilos::CHANGE, $this->agent->getId(), McpWriteFixtureHilos::CHANGE),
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
        self::assertSame([$receiptId], $this->agent->receiptIds);
        self::assertSame(
            $receiptId,
            $this->assertWritten($created, 'update', self::USER_ID, 'fixture_record_change', 'tool fixture_record_change'),
        );
    }

    /**
     * Carries a call from the client's POST through the server and the executor back to the client's answer.
     *
     * Analytics must hear nothing of it before the executor's reply is back at the server.
     *
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @return array{status: string, outcome: ?string, errors: list<string>, value: mixed} What the client is told
     */
    private function ask(string $tool, array $arguments): array
    {
        $earlier = $this->facts;
        $handed = $this->receive(self::clientLine($tool, $arguments));
        self::agentSignal($handed, HilosSignalConstants::HILOS_MCP_OPERATION);
        $replied = $this->receive(McpDeliveryWorker::masterFrame($handed[0], 1));
        self::agentSignal($replied, HilosSignalConstants::HILOS_SITE_MCP_REPLY);
        self::assertSame($earlier, $this->facts);

        return self::answer($this->receive(McpDeliveryWorker::masterFrame($replied[0], 2)));
    }

    /**
     * @param string $line Line written by the master
     * @return list<string> What the worker sends to an agent or a client for it
     */
    private function receive(string $line): array
    {
        return self::exchanged($this->reporting(fn (): array => $this->worker->receive($line)));
    }

    /**
     * Lets the server work while analytics is a collector whose receiver keeps the facts.
     *
     * The collector is mounted for this work alone, because a marked case has no hook that would restore
     * the previous one at its end.
     *
     * @template T
     * @param callable(): T $work Work that may end a call
     * @return T Its result
     */
    private function reporting(callable $work): mixed
    {
        $previous = Hilos::$ac;
        Hilos::$ac = new AnalyticsCollector(function (AnalyticsMcpCall $call): void {
            $this->facts[] = (array)$call;
        });
        try {
            return $work();
        } finally {
            Hilos::$ac = $previous;
        }
    }

    /**
     * @param string $operation Operation the call was about
     * @param McpLevel $level Declared level of that operation
     * @param AnalyticsMcpOutcome $outcome How the call ended
     * @param ?int $userId Person who called, or null for a guest
     * @return array<string, mixed> Fields of the fact about a call outside any visit
     */
    private static function fact(string $operation, McpLevel $level, AnalyticsMcpOutcome $outcome, ?int $userId = self::USER_ID): array
    {
        return (array)new AnalyticsMcpCall($operation, $level, $outcome, 0, 'Example', McpAddress::SITE, null, $userId);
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

    /**
     * Requires the call to have added one entry of the record and one receipt, and nothing else.
     *
     * @param array{receipts: list<array<string, int|string|null>>, entries: list<array<string, int|string|null>>} $before Journal before the call
     * @param string $mutation What happened to the record
     * @param int $userId Person who called
     * @param string $action Operation in the receipt
     * @param string $source Source in the receipt
     * @return int Id of the new receipt
     */
    private function assertWritten(array $before, string $mutation, int $userId, string $action, string $source): int
    {
        $after = $this->journaled();
        $receiptId = array_last($after['receipts'])['id'];
        self::assertSame(
            [
                'receipts' => [...$before['receipts'], [
                    'id' => $receiptId,
                    'actor_user_id' => $userId,
                    'subject_user_id' => null,
                    'session_id' => null,
                    'channel' => 'mcp',
                    'action' => $action,
                    'agent' => 'fixture_record_agent',
                    'source' => $source,
                    'open_handovers' => 0,
                ]],
                'entries' => [...$before['entries'], [
                    'mutation_type' => $mutation,
                    'record_key' => "[{$this->recordId}]",
                    'receipt_id' => $receiptId,
                ]],
            ],
            $after,
        );
        self::assertNoReceiptIsOpen();

        return $receiptId;
    }

    /**
     * @param array{receipts: list<array<string, int|string|null>>, entries: list<array<string, int|string|null>>} $before Journal before the call
     */
    private function assertNothingWritten(array $before): void
    {
        self::assertSame($before, $this->journaled());
        self::assertNoReceiptIsOpen();
    }

    /**
     * @return array{receipts: list<array<string, int|string|null>>, entries: list<array<string, int|string|null>>}
     *     Every receipt, whether it has entries or not, and every entry of the record's table
     */
    private function journaled(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql(
            'SELECT id, actor_user_id, subject_user_id, session_id, channel, action, agent, source, open_handovers'
            . " FROM {$journal}.hilos_change_log_receipt ORDER BY id",
        )->rows();

        return [
            'receipts' => self::withNumbers($receipts, 'id', 'actor_user_id', 'subject_user_id', 'session_id', 'open_handovers'),
            'entries' => $this->journal(),
        ];
    }

    /** @return list<array<string, int|string|null>> Entries of the record's table, with a receipt and without one, oldest first */
    private function journal(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());

        return self::withNumbers(Database::sql(
            'SELECT entry.mutation_type, entry.record_key, entry.receipt_id'
            . " FROM {$journal}.hilos_change_log entry"
            . " JOIN {$journal}.hilos_change_log_table source ON source.id = entry.table_id"
            . ' WHERE source.name = ? ORDER BY entry.id',
            [McpWriteFixtureRecordEntity::_table],
        )->rows(), 'receipt_id');
    }

    /**
     * @param list<array<string, ?string>> $rows Rows as the connection returns them, with numbers as text
     * @param string ...$columns Columns that hold a number or null
     * @return list<array<string, int|string|null>> The same rows with those numbers restored
     */
    private static function withNumbers(array $rows, string ...$columns): array
    {
        return array_map(static function (array $row) use ($columns): array {
            foreach ($columns as $column) {
                $row[$column] = $row[$column] === null ? null : (int)$row[$column];
            }

            return $row;
        }, $rows);
    }

    /** Requires the process and its connection to have left the receipt of the call. */
    private static function assertNoReceiptIsOpen(): void
    {
        self::assertNull(JournalReceiptScope::currentId());
        self::assertSame([['receipt_id' => null]], Database::sql('SELECT @hilos_receipt AS receipt_id')->rows());
    }

    /**
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @return string Line with which the master hands the client's POST to the server's worker
     */
    private static function clientLine(string $tool, array $arguments): string
    {
        $request = SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, [
            'name' => $tool,
            'arguments' => $arguments,
            '_meta' => [...SiteMcpFixtureRequest::meta(), McpMetaKey::CLIENT_INFO => ['name' => 'Example', 'version' => '1.0']],
        ]);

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
        if ($name === HilosSignalConstants::HILOS_SITE_MCP_REPLY) {
            self::assertNull($signal->data->receiptId, 'A reply does not continue the receipt of its call');
        }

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
