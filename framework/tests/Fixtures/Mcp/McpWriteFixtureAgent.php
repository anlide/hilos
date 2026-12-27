<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Closure;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Hilos;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationExecutor;
use Hilos\Mcp\McpOperationResult;
use Hilos\Mcp\McpOutcome;

/**
 * Executes the fixture operations as the only writer of the record's table.
 *
 * An operation on a record that is not there is answered NOT_FOUND; a search that matched nothing is
 * answered with an empty list.
 */
final class McpWriteFixtureAgent extends AbstractAgent implements McpOperationExecutor
{
    public const string AGENT_TYPE = 'fixture_record_agent';

    public const array OWNS_DB = [
        McpWriteFixtureRecords::COLLECTION_KEY => [
            TruthSourceOperation::Add,
            TruthSourceOperation::Update,
            TruthSourceOperation::Remove,
        ],
    ];

    /** @var list<McpAdmittedCall> Calls that entered {@see executeMcp()}, oldest first */
    public private(set) array $calls = [];

    /** @var list<?int> Journal receipt open at the entrance of each of those calls, or null where there was none */
    public private(set) array $receiptIds = [];

    /** @var ?Closure(): void What happens inside a call right after it wrote, or null for nothing */
    public ?Closure $afterWrite = null;

    /**
     * @param string $label Label of the new record
     * @return int Id of the new record
     */
    public function create(string $label): int
    {
        return Hilos::$db->mcpFixtureRecords->actions->create($label)->id;
    }

    /**
     * @param int $id Record to change
     * @param string $label New label
     */
    public function change(int $id, string $label): void
    {
        self::record($id)->actions->relabel($label);
    }

    /** @param int $id Record to delete */
    public function delete(int $id): void
    {
        self::record($id)->actions->delete();
    }

    /**
     * @param string $label Label to look for
     * @return list<array{id: int, label: string}> Records with that label
     */
    public function find(string $label): array
    {
        return array_values(
            Hilos::$db->mcpFixtureRecords->whereColumnIs(McpWriteFixtureRecordEntity::label, $label)->map(self::reply(...)),
        );
    }

    /**
     * @param int $id Record to read
     * @return array{id: int, label: string} The record
     */
    public function inspect(int $id): array
    {
        return self::reply(self::record($id));
    }

    /**
     * Performs an operation of the site; the inspection belongs to the admin and has no way here.
     *
     * @param McpAdmittedCall $call Call to perform
     * @return McpOperationResult Matching records or their count for a read, null after a write
     */
    public function executeMcp(McpAdmittedCall $call): McpOperationResult
    {
        $this->calls[] = $call;
        $this->receiptIds[] = JournalReceiptScope::currentId();
        $arguments = $call->arguments;
        $value = match ($call->operation->name) {
            McpWriteFixtureHilos::FIND => $this->find($arguments['label']),
            McpWriteFixtureHilos::COUNT => count($this->find($arguments['label'])),
            McpWriteFixtureHilos::CHANGE => $this->change($arguments['id'], $arguments['label']),
            McpWriteFixtureHilos::DELETE => $this->delete($arguments['id']),
        };
        if ($this->afterWrite !== null && $call->operation->level !== McpLevel::READ) {
            ($this->afterWrite)();
        }

        return new McpOperationResult($value);
    }

    /** The fixture holds nothing to release. */
    public function onStop(): void
    {
    }

    /**
     * @param int $id Record an operation was asked for
     * @return McpWriteFixtureRecordItem Stored record
     * @throws McpCallRefusedException When there is no such record
     */
    private static function record(int $id): McpWriteFixtureRecordItem
    {
        return Hilos::$db->mcpFixtureRecords[$id]
            ?? throw new McpCallRefusedException(McpOutcome::NOT_FOUND, ["Record {$id} was not found."]);
    }

    /**
     * @param McpWriteFixtureRecordItem $record Record to answer with
     * @return array{id: int, label: string} Its columns
     */
    private static function reply(McpWriteFixtureRecordItem $record): array
    {
        return [McpWriteFixtureRecordEntity::id => $record->id, McpWriteFixtureRecordEntity::label => $record->label];
    }
}
