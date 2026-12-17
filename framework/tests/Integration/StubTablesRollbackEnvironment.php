<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\Database;
use Throwable;

/**
 * A rollback-scoped environment that mounts framework tables beyond the three of its base, from their
 * migration stubs. A subclass creates them after the base is prepared; they are dropped in reverse
 * order before the base is released, which also runs when a drop fails. The first failed drop is
 * rethrown after the base is released.
 */
abstract class StubTablesRollbackEnvironment extends FrameworkRollbackIntegrationTestCase
{
    /** @var list<string> Tables created from their stubs, including a partial setup */
    private array $stubTables = [];

    /** Drops the created tables, newest first, and releases the base even when a drop fails. */
    protected function releaseIntegrationEnvironment(): void
    {
        $failures = [];
        foreach (array_reverse($this->stubTables) as $table) {
            try {
                self::runStub($table, down: true);
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
        }
        $this->stubTables = [];
        parent::releaseIntegrationEnvironment();
        if ($failures !== []) {
            throw $failures[0];
        }
    }

    /** @param string ...$tables Framework tables with a migration stub, in creation order */
    protected function createStubTables(string ...$tables): void
    {
        foreach ($tables as $table) {
            self::runStub($table, down: false);
            $this->stubTables[] = $table;
        }
    }

    /**
     * @param string $table Framework table with a migration stub
     * @param bool $down Whether to drop the table instead of creating it
     */
    private static function runStub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
    }
}
