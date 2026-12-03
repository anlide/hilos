<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\Database\ChangeLog\JournalTriggerAttribution;

/** Runs destructive migration ranges on a fresh pair at the current project level. */
abstract class ChatMigrationTestCase extends IntegrationTestCase
{
    private ?ChatDatabasePair $pair = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open($this->rootPassword());
        $this->pair->migrateProject(seed: true);
    }

    /**
     * @param string $sql Current service trigger body or CREATE statement
     * @param string $table Exact journaled table name
     * @param bool $update Whether the trigger journals UPDATE field facts
     * @return string Fixture SQL for the DATETIME journal before field attribution
     */
    protected static function legacyJournalTrigger(string $sql, string $table, bool $update): string
    {
        $sql = str_replace([
            'DECLARE v_created_at BIGINT;',
            "SET v_created_at = TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6)) DIV 1000;",
        ], ['DECLARE v_created_at DATETIME(6);', 'SET v_created_at = UTC_TIMESTAMP(6);'], $sql, $timestamps);
        self::assertSame(2, $timestamps, 'Both timestamp statements must be adapted to the legacy journal');
        if (!$update) {
            return $sql;
        }

        $readContexts = array_map(static fn (string $line): string => '    ' . $line, JournalTriggerAttribution::readContexts($table));
        $sql = str_replace([
            implode("\n", [...JournalTriggerAttribution::declarations(), ...JournalTriggerAttribution::consumeBefore($table)]) . "\n",
            implode("\n", $readContexts) . "\n",
        ], '', $sql, $contexts);
        self::assertSame(2, $contexts, 'Both attribution context blocks belong to the current journal');

        $sql = str_replace(', `custom_trigger_name`)', ')', $sql, $columns);
        $sql = preg_replace('/^( +VALUES .*), COALESCE\(IF\(FIND_IN_SET\(BINARY [^\n]+\)\);$/m', '$1);', $sql, -1, $values);
        self::assertNotNull($sql);
        self::assertGreaterThan(0, $columns);
        self::assertSame($columns, $values, 'Each removed attribution column must have its matching value removed');
        return $sql;
    }

    protected function tearDown(): void
    {
        TriggerFixtureState::cleanUp(
            fn () => $this->pair?->close(),
            fn () => $this->pair?->close(),
            fn () => parent::tearDown(),
        );
    }
}
