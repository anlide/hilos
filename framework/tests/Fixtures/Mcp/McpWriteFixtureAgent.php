<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Hilos;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpOutcome;

/**
 * Executes the fixture operations as the only writer of the record's table.
 *
 * An operation on a record that is not there is answered NOT_FOUND; a search that matched nothing is
 * answered with an empty list.
 */
final class McpWriteFixtureAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'fixture_record_agent';

    public const array OWNS_DB = [
        McpWriteFixtureRecords::COLLECTION_KEY => [
            TruthSourceOperation::Add,
            TruthSourceOperation::Update,
            TruthSourceOperation::Remove,
        ],
    ];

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
