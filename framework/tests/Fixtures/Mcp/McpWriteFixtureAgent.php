<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Hilos;

/** Executes the fixture operations as the only writer of the record's table. */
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
        Hilos::$db->mcpFixtureRecords[$id]->actions->relabel($label);
    }

    /** @param int $id Record to delete */
    public function delete(int $id): void
    {
        Hilos::$db->mcpFixtureRecords[$id]->actions->delete();
    }

    /** The fixture holds nothing to release. */
    public function onStop(): void
    {
    }
}
