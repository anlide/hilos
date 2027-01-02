<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationInstaller;
use Hilos\Database\Migration\FrameworkMigrationOrigin;
use Hilos\Database\Migration\FrameworkMigrationProject;
use Hilos\Database\Migration\FrameworkMigrationProjectRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Utils\Helpers\RandomHelper;

/** Journal progress starts empty beside receipts, losses and a publication that were stored before it existed. */
final class AnalyticsJournalProgressMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string SLICES = '20261231100349422743_HIL-2844_visit_slice';
    private const string PROGRESS = '20270101111806495239_HIL-2845_journal_progress';
    private const string TABLE = 'hilos_analytics_journal_progress';
    private const string HEAD = 'hilos_analytics_visit_head';

    public function testUpDownUpInventsNoCoverageAndMatchesTheCleanSchema(): void
    {
        $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
        $clean = [];
        $cleanBefore = [];
        $this->onDisposableDatabase(function () use ($catalog, &$clean, &$cleanBefore): void {
            $this->createCleanTablesThrough($catalog, self::PROGRESS);
            $clean = $this->definitions();
            $this->assertStorageContract($clean);
            $this->runSql($catalog->part(self::PROGRESS, FrameworkSchemaCatalog::ANALYTICS)->downSql);
            $cleanBefore = $this->definitions();
        });
        self::assertSame([self::TABLE], array_keys(array_diff_key($clean, $cleanBefore)));
        self::assertStringNotContainsString('through_loss_id', $cleanBefore[self::HEAD]);

        foreach ([false, true] as $filled) {
            $this->onDisposableDatabase(function (string $track) use ($catalog, $cleanBefore, $clean, $filled): void {
                $indices = [];
                foreach ($catalog->partsForUnits([FrameworkSchemaCatalog::ANALYTICS]) as $part) {
                    $indices[$part->changeId] = $this->copyDeliveredPair($track, $catalog, $part->changeId);
                    if ($part->changeId === self::PROGRESS) {
                        break;
                    }
                }
                $this->createOriginalAnalyticsTables();
                self::assertSame(count($indices) - 1, Migration::migrateUp($indices[self::SLICES]));
                $previous = array_values(array_slice($indices, 0, -1));
                if ($filled) {
                    $this->insertEarlierRows();
                }
                $before = $this->rows();
                self::assertCount($filled ? 6 : 1, array_filter($before));
                self::assertSame($cleanBefore, $this->definitions());

                self::assertSame(1, Migration::migrateUp($indices[self::PROGRESS]));
                self::assertSame([...$previous, $indices[self::PROGRESS]], Migration::appliedIndices());
                self::assertSame($clean, $this->definitions());
                $this->assertNothingConfirmed($before);
                if ($filled) {
                    $this->assertStoredProgress();
                    $this->asVisitWriter($this->assertStoredLossBoundary(...));
                }

                self::assertSame(1, Migration::migrateDown($indices[self::SLICES]));
                self::assertSame($previous, Migration::appliedIndices());
                self::assertSame($cleanBefore, $this->definitions());
                self::assertSame($before, $this->rows());

                self::assertSame(1, Migration::migrateUp($indices[self::PROGRESS]));
                self::assertSame($clean, $this->definitions());
                $this->assertNothingConfirmed($before);
            });
        }
    }

    public function testEveryProjectCarriesOneVerifiedPairAfterSlicesAndARepeatPlansNothing(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $installer = new FrameworkMigrationInstaller($schema, $catalog);
        $previous = $catalog->part(self::SLICES, FrameworkSchemaCatalog::ANALYTICS);
        $source = $catalog->part(self::PROGRESS, FrameworkSchemaCatalog::ANALYTICS);
        self::assertSame([$previous->key()], $source->requires);
        self::assertFalse($source->introducesUnit);
        $catalog->verifyCurrentStubs([FrameworkSchemaCatalog::ANALYTICS]);

        $projects = FrameworkMigrationProjectRegistry::load(dirname(__DIR__, 3) . '/framework-projects.json');
        self::assertCount(13, $projects);
        foreach ($projects as $project) {
            self::assertContains(FrameworkSchemaCatalog::ANALYTICS, array_column($schema->selectedUnits($project->facade), 'key'), $project->root);
            $pairs = [];
            foreach ($installer->readTrack($project, requireComplete: true) as $entry) {
                foreach ($entry->origin?->parts ?? [] as $part) {
                    $pairs[$part->key()][] = $entry;
                }
            }
            self::assertCount(1, $pairs[$previous->key()] ?? [], $project->root);
            self::assertCount(1, $pairs[$source->key()] ?? [], $project->root);
            [$pair] = $pairs[$source->key()];
            self::assertGreaterThan($pairs[$previous->key()][0]->index, $pair->index, $project->root);
            self::assertSame(FrameworkMigrationOrigin::CHANGE, $pair->origin->kind, $project->root);
            self::assertSame([FrameworkSchemaCatalog::ANALYTICS], $pair->origin->units, $project->root);
            self::assertCount(1, $pair->origin->parts, $project->root);
            self::assertSame($source->toArray(), $pair->origin->parts[0]->toArray(), $project->root);
            self::assertSame($pair->origin->header() . "\n" . $source->upSql, $pair->upSql, $project->root);
            self::assertSame($pair->origin->header() . "\n" . $source->downSql, $pair->downSql, $project->root);
            $this->assertRepeatPlansNothing($installer, $project);
        }
    }

    /** Planning takes a file lock, so give the installer a writable copy of the complete track. */
    private function assertRepeatPlansNothing(FrameworkMigrationInstaller $installer, FrameworkMigrationProject $project): void
    {
        $copy = sys_get_temp_dir() . '/hilos-progress-track-' . RandomHelper::secureHex(6);
        FsPath::ensureDirectory($copy, 0700);
        try {
            foreach (FsPath::entries($project->root) as $file) {
                if (str_ends_with($file, '.sql')) {
                    FsPath::copy($project->root . '/' . $file, $copy . '/' . $file);
                }
            }
            [$plan] = $installer->plan(new FrameworkMigrationProject($copy, $project->facade));
            self::assertSame([], $plan->publications, $project->root);
        } finally {
            $this->removeFlatDirectory($copy);
        }
    }

    /** @return array<string, string> Definitions of the visit tables and of journal progress, excluding allocation counters */
    private function definitions(): array
    {
        $definitions = [];
        foreach ($this->tables() as $table) {
            if ($table === self::TABLE || str_starts_with($table, 'hilos_analytics_visit_')) {
                $definition = Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');
                $definitions[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
            }
        }
        return $definitions;
    }

    /** @return array<string, list<array<string, mixed>>> Every analytics row, ordered by primary key */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->tables() as $table) {
            $rows[$table] = Database::sql("SELECT * FROM `{$table}` ORDER BY 1")->rows();
        }
        return $rows;
    }

    /** @return list<string> Analytics tables present at this level, sorted */
    private function tables(): array
    {
        return array_column(Database::sql(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'hilos\\_analytics\\_%' ORDER BY TABLE_NAME",
        )->rows(), 'TABLE_NAME');
    }

    /**
     * Check the agreed columns and key independently of the two installation paths.
     *
     * @param array<string, string> $definitions Definitions of the clean installation
     */
    private function assertStorageContract(array $definitions): void
    {
        $columns = [];
        foreach (Database::sql('SHOW FULL COLUMNS FROM ' . self::TABLE)->rows() as $column) {
            $field = $column['Field'];
            $type = preg_replace('/^bigint\(\d+\)/', 'bigint', $column['Type']);
            $columns[$field] = $type . ($column['Null'] === 'YES' ? ' null' : ' not null');
            self::assertNull($column['Default'], $field);
            self::assertSame('', $column['Extra'], $field);
            if ($field === 'watch_key') {
                self::assertSame('ascii_bin', $column['Collation']);
            }
        }
        self::assertSame([
            'node_id' => 'varchar(64) not null',
            'watch_key' => 'char(32) not null',
            'covered_through_ts' => 'bigint null',
            'confirmed_ts' => 'bigint null',
            'quiet' => 'tinyint(1) null',
            'gap_file' => 'varchar(100) null',
        ], $columns);
        self::assertSame([['PRIMARY', 'node_id']], array_map(
            static fn (array $index): array => [$index['Key_name'], $index['Column_name']],
            Database::sql('SHOW INDEX FROM ' . self::TABLE)->rows(),
        ));
        self::assertStringNotContainsString('FOREIGN KEY', $definitions[self::TABLE]);
        self::assertStringContainsString('ENGINE=InnoDB', $definitions[self::TABLE]);
        self::assertMatchesRegularExpression(
            '/`covered_through_ts` bigint(?:\(\d+\))? DEFAULT NULL,\s+'
            . '`through_loss_id` bigint(?:\(\d+\))? unsigned DEFAULT NULL,\s+`next_visit_no`/i',
            $definitions[self::HEAD],
        );
    }

    /** Two accepted files, one settled loss and a publication over both files: everything a guess could be drawn from. */
    private function insertEarlierRows(): void
    {
        Database::sql(
            "INSERT INTO hilos_analytics_journal_file (id, node_id, file_name, record_count, loaded_ts)
             VALUES (31, 'east', 'first.jsonl', 4, 2000), (32, 'west', 'second.jsonl', 2, 3000)",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_loss (id, node_id, reason, event_count, from_ts, to_ts)
             VALUES (43, 'west', 'journal_full', 2, -5000, -4000)",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_input (id, kind, file_id, browser_session_id) VALUES (8, 'session', 31, 11), (9, 'session', 32, 11)",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_head
                (id, master_start, start_sequence, owner_epoch, owner_key, attempt, rule_version, gap_ms, phase, build_generation,
                 published_generation, published_attempt, through_input_id, covered_through_ts, next_visit_no)
             VALUES (1, 'abc1234567890def', 2, 3, REPEAT('af', 16), 4, 1, 60000, 'ready', 7, 7, 4, 9, 0, 105)",
        );
        Database::sql(
            'INSERT INTO hilos_analytics_visit_snapshot
                (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional,
                 user_trace_count, cube_slice_count)
             VALUES (41, NULL, 7, 9, 0, 0, 0, 0, NULL, 0), (42, 11, 7, 9, 0, 0, 0, 0, 0, 0)',
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_record
                (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, ended_ts, end_kind, incomplete, view_count, action_count)
             VALUES (51, 42, 104, 'guest', -5000, -4000, 0, 'closed', 0, 1, 0)",
        );
    }

    /** @param array<string, list<array<string, mixed>>> $before Every analytics row at the preceding level */
    private function assertNothingConfirmed(array $before): void
    {
        $after = $this->rows();
        self::assertSame([], $after[self::TABLE]);
        unset($after[self::TABLE]);
        foreach ($after[self::HEAD] as &$head) {
            self::assertArrayHasKey('through_loss_id', $head);
            self::assertNull($head['through_loss_id']);
            unset($head['through_loss_id']);
        }
        unset($head);
        self::assertSame($before, $after);
    }

    /** A node still to answer differs from one confirmed through the epoch itself. The rows leave with their table. */
    private function assertStoredProgress(): void
    {
        Database::sql(
            'INSERT INTO ' . self::TABLE . " (node_id, watch_key, covered_through_ts, confirmed_ts, quiet, gap_file)
             VALUES ('east', REPEAT('aF', 16), 0, 1700000000123, 0, 'third.jsonl'), ('west', REPEAT('12', 16), -5, 0, 1, NULL)",
        );
        Database::sql('INSERT INTO ' . self::TABLE . " (node_id, watch_key) VALUES ('north', REPEAT('34', 16))");
        self::assertSame([
            ['east', str_repeat('aF', 16), '0', '1700000000123', '0', 'third.jsonl'],
            ['north', str_repeat('34', 16), null, null, null, null],
            ['west', str_repeat('12', 16), '-5', '0', '1', null],
        ], array_map(
            static fn (array $row): array => array_map(
                static fn (mixed $value): ?string => $value === null ? null : (string)$value,
                array_values($row),
            ),
            Database::sql('SELECT * FROM ' . self::TABLE . ' ORDER BY node_id')->rows(),
        ));
    }

    /** No losses, a loss and a head from before its first publication with losses are three different answers of the one row. */
    private function assertStoredLossBoundary(): void
    {
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->throughLossId);
        Database::transactionStart();
        try {
            foreach ([0, 43] as $lossId) {
                Hilos::$db->analyticsVisitHeads[1]->actions->publish(9, 0, $lossId);
                $head = Hilos::$db->analyticsVisitHeads[1];
                self::assertSame([9, 0, $lossId, 105], [$head->throughInputId, $head->coveredThroughTs, $head->throughLossId, $head->nextVisitNo]);
                self::assertSame($lossId, $head->toArray()['throughLossId']);
                $stored = Database::sql('SELECT through_loss_id FROM ' . self::HEAD)->field('through_loss_id');
                self::assertSame((string)$lossId, (string)$stored);
            }
        } finally {
            Database::transactionRollback();
        }
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->throughLossId);
    }

    /** @param Closure(): void $case Reads and writes under the visit writer's declared grant */
    private function asVisitWriter(Closure $case): void
    {
        $facade = Hilos::appClass();
        $browser = Hilos::$browser;
        $db = Hilos::$db;
        $writer = AnalyticsVisitsAgent::AGENT_TYPE;
        try {
            AnalyticsJournalProgressMigrationHilos::initBrowser();
            Hilos::$db = new class extends HilosDbContext {};
            Hilos::$db->configure();
            OwnershipDeclaration::claimDb(AnalyticsVisitsAgent::class, $writer);
            ExecutionContext::run(new ExecutionFrame(agentId: $writer), $case);
        } finally {
            TruthSourceRegistry::unregisterAgent($writer);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($writer));
            Hilos::$db = $db;
            $facade::initBrowser($browser);
            if ($browser === null) {
                Hilos::resetBrowser();
            }
        }
    }
}

abstract class AnalyticsJournalProgressMigrationHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}
