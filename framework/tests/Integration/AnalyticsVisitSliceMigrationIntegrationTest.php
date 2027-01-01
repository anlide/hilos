<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsVisitBuildResult;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitGroup;
use Hilos\Core\Analytics\AnalyticsVisitHistory;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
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
use Hilos\Database\DatabaseNames;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationInstaller;
use Hilos\Database\Migration\FrameworkMigrationOrigin;
use Hilos\Database\Migration\FrameworkMigrationProject;
use Hilos\Database\Migration\FrameworkMigrationProjectRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\MigrationSqlReader;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Item\AnalyticsVisitSlice;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Utils\Helpers\RandomHelper;

/** Real schema changes on disposable databases, with and without a published generation. */
final class AnalyticsVisitSliceMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string USER_TRACES = '20261229184109878189_HIL-2750_visit_user_trace';
    private const string SLICES = '20261231100349422743_HIL-2844_visit_slice';

    public function testUpDownUpFromUserTracesPreservesThePublicationAndMatchesTheCleanSchema(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $source = $catalog->part(self::SLICES, FrameworkSchemaCatalog::ANALYTICS);
        $clean = [];
        $cleanBefore = [];
        $this->onDisposableDatabase(function () use ($schema, $source, &$clean, &$cleanBefore): void {
            $this->runScript($schema->unit(FrameworkSchemaCatalog::ANALYTICS)->upPath);
            $clean = $this->definitions();
            $this->assertStorageContract();
            foreach (MigrationSqlReader::statements($source->downSql) as $statement) {
                Database::sql($statement);
            }
            $cleanBefore = $this->definitions();
        });

        foreach ([false, true] as $filled) {
            $this->onDisposableDatabase(function (string $track) use ($catalog, $cleanBefore, $clean, $filled): void {
                $indices = [];
                foreach ($catalog->partsForUnits([FrameworkSchemaCatalog::ANALYTICS]) as $part) {
                    $indices[$part->changeId] = $this->copyDeliveredPair($track, $catalog, $part->changeId);
                    if ($part->changeId === self::SLICES) {
                        break;
                    }
                }
                $this->createOriginalAnalyticsTables();
                self::assertSame(count($indices) - 1, Migration::migrateUp($indices[self::USER_TRACES]));
                $previous = array_values(array_slice($indices, 0, -1));
                self::assertSame($previous, Migration::appliedIndices());
                if ($filled) {
                    $this->insertPublication();
                }
                $this->assertRoundTrip($previous, $indices[self::SLICES], $cleanBefore, $clean, $filled);
            });
        }
    }

    public function testEveryProjectCarriesOneVerifiedPairAfterUserTracesAndRepeatPublishesNothing(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $installer = new FrameworkMigrationInstaller($schema, $catalog);
        $previous = $catalog->part(self::USER_TRACES, FrameworkSchemaCatalog::ANALYTICS);
        $source = $catalog->part(self::SLICES, FrameworkSchemaCatalog::ANALYTICS);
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
            self::assertSame($pairs[$previous->key()][0]->index + 1, $pair->index, $project->root);
            self::assertSame(FrameworkMigrationOrigin::CHANGE, $pair->origin->kind, $project->root);
            self::assertSame([FrameworkSchemaCatalog::ANALYTICS], $pair->origin->units, $project->root);
            self::assertCount(1, $pair->origin->parts);
            self::assertSame($source->toArray(), $pair->origin->parts[0]->toArray(), $project->root);
            self::assertSame($pair->origin->header() . "\n" . $source->upSql, $pair->upSql, $project->root);
            self::assertSame($pair->origin->header() . "\n" . $source->downSql, $pair->downSql, $project->root);
            $this->assertRepeatPublishesNothing($installer, $project);
        }
    }

    /** Exercise the installer's locked execution on a writable copy of the complete track. */
    private function assertRepeatPublishesNothing(FrameworkMigrationInstaller $installer, FrameworkMigrationProject $project): void
    {
        $copy = sys_get_temp_dir() . '/hilos-slice-track-' . RandomHelper::secureHex(6);
        FsPath::ensureDirectory($copy, 0700);
        try {
            foreach (FsPath::entries($project->root) as $file) {
                if (str_ends_with($file, '.sql')) {
                    FsPath::copy($project->root . '/' . $file, $copy . '/' . $file);
                }
            }
            $result = $installer->execute(new FrameworkMigrationProject($copy, $project->facade));
            self::assertFalse($result->hasFailures(), $project->root);
            self::assertTrue($result->projects[0]->attempted, $project->root);
            self::assertSame([], $result->projects[0]->publishedPaths, $project->root);
        } finally {
            $this->removeFlatDirectory($copy);
        }
    }

    /**
     * @param list<int> $previous Applied indices through the user trace level
     * @param int $added Delivered slice level
     * @param array<string, string> $cleanBefore Definitions from a new installation after rolling back slices
     * @param array<string, string> $clean Full definitions from a new installation
     * @param bool $filled Whether to exercise the published reader and staged children
     */
    private function assertRoundTrip(array $previous, int $added, array $cleanBefore, array $clean, bool $filled): void
    {
        $facade = Hilos::appClass();
        $browser = Hilos::$browser;
        $db = Hilos::$db;
        $writer = AnalyticsVisitsAgent::AGENT_TYPE;
        try {
            AnalyticsVisitSliceMigrationHilos::initBrowser();
            Hilos::$db = new class extends HilosDbContext {};
            Hilos::$db->configure();
            OwnershipDeclaration::claimDb(AnalyticsVisitsAgent::class, $writer);
            self::assertSame($cleanBefore, $this->definitions());
            $before = $this->publicationRows();
            $this->assertPublication($filled);

            self::assertSame(1, Migration::migrateUp($added));
            self::assertSame([...$previous, $added], Migration::appliedIndices());
            self::assertSame($clean, $this->definitions());
            $this->assertEmptySlicesAdded($before);
            $this->assertPublication($filled);
            if ($filled) {
                ExecutionContext::run(new ExecutionFrame(agentId: $writer), $this->assertSliceStorage(...));
                $withSlices = $this->publicationRows(withSlices: true);
                self::assertCount(502, $withSlices['slice']);
                self::assertSame(
                    [null, null, null, '502', '0', null, null],
                    array_column($withSlices['snapshot'], 'cube_slice_count'),
                );
                $staged = $this->publicationRows();
                self::assertCount(7, $staged['snapshot']);
                self::assertSame($before['snapshot'], array_slice($staged['snapshot'], 0, 3));
                self::assertCount(4, $staged['user_trace']);
                self::assertSame($before['user_trace'], array_slice($staged['user_trace'], 0, 2));
                $before['snapshot'] = $staged['snapshot'];
                $before['user_trace'] = $staged['user_trace'];
                self::assertSame($before, $staged);
                $this->assertPublication(true);
            }

            self::assertSame(1, Migration::migrateDown($previous[array_key_last($previous)]));
            self::assertSame($previous, Migration::appliedIndices());
            self::assertSame($cleanBefore, $this->definitions());
            self::assertSame([], Database::sql("SHOW TABLES LIKE 'hilos_analytics_visit_slice'")->rows());
            self::assertSame($before, $this->publicationRows());
            $this->assertPublication($filled);

            self::assertSame(1, Migration::migrateUp($added));
            self::assertSame([...$previous, $added], Migration::appliedIndices());
            self::assertSame($clean, $this->definitions());
            $this->assertEmptySlicesAdded($before);
            $this->assertPublication($filled);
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

    /** @return array<string, string> Visit table definitions with keys and delete rules, excluding allocation counters */
    private function definitions(): array
    {
        $definitions = [];
        foreach (Database::sql("SHOW TABLES LIKE 'hilos_analytics_visit_%'")->rows() as $row) {
            $table = reset($row);
            $definition = Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');
            $definitions[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition);
        }
        ksort($definitions);
        return $definitions;
    }

    /** Check the agreed columns and constraints independently of the two installation paths. */
    private function assertStorageContract(): void
    {
        $columns = [];
        foreach (Database::sql('SHOW FULL COLUMNS FROM hilos_analytics_visit_slice')->rows() as $column) {
            $field = $column['Field'];
            $type = preg_replace('/^bigint\(\d+\)/', 'bigint', $column['Type']);
            $columns[$field] = $type . ($column['Null'] === 'YES' ? ' null' : ' not null');
            self::assertNull($column['Default'], $field);
            if ($field === 'id') {
                self::assertSame('auto_increment', $column['Extra']);
            } else {
                self::assertSame('', $column['Extra'], $field);
            }
        }
        self::assertSame([
            'id' => 'bigint unsigned not null',
            'snapshot_id' => 'bigint unsigned not null',
            'visit_seq' => 'bigint unsigned not null',
            'started_ts' => 'bigint not null',
            'valid_from_ts' => 'bigint not null',
            'valid_until_ts' => 'bigint null',
            'participant_group' => 'varchar(16) not null',
            'end_kind' => 'varchar(16) not null',
            'ended_ts' => 'bigint null',
            'last_present_ts' => 'bigint null',
            'ended_by_ts' => 'bigint null',
            'incomplete' => 'tinyint(1) not null',
        ], $columns);
        $definitions = $this->definitions();
        self::assertMatchesRegularExpression(
            '/`user_trace_count` bigint(?:\(\d+\))? unsigned DEFAULT NULL,\s+`cube_slice_count` bigint(?:\(\d+\))? unsigned DEFAULT NULL/i',
            $definitions['hilos_analytics_visit_snapshot'],
        );
        self::assertStringContainsString('ENGINE=InnoDB', $definitions['hilos_analytics_visit_slice']);
        $indexes = [];
        foreach (Database::sql('SHOW INDEX FROM hilos_analytics_visit_slice')->rows() as $index) {
            $key = $index['Key_name'];
            self::assertSame($key === 'idx_ha_visit_slice_read', (int)$index['Non_unique'] === 1, $key);
            $indexes[$key][] = $index['Column_name'];
        }
        self::assertEquals([
            'PRIMARY' => ['id'],
            'uk_ha_visit_slice_from' => ['snapshot_id', 'visit_seq', 'valid_from_ts'],
            'idx_ha_visit_slice_read' => ['valid_from_ts', 'id'],
        ], $indexes);
        self::assertStringContainsString(
            'CONSTRAINT `fk_ha_visit_slice_snapshot` FOREIGN KEY (`snapshot_id`) '
            . 'REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE',
            $definitions['hilos_analytics_visit_slice'],
        );
    }

    /** Two distinct histories make swapped event, record or anchor links observable. */
    private function insertPublication(): void
    {
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (8, 'session', 11), (9, 'session', 12)");
        Database::sql(
            "INSERT INTO hilos_analytics_visit_head
                (id, master_start, start_sequence, owner_epoch, owner_key, attempt, rule_version, gap_ms, phase, build_generation,
                 published_generation, published_attempt, through_input_id, covered_through_ts, next_visit_no)
             VALUES (1, 'abc1234567890def', 2, 3, REPEAT('af', 16), 4, 1, 60000, 'ready', 7, 7, 4, 9, 0, 105)",
        );
        Database::sql(
            'INSERT INTO hilos_analytics_visit_snapshot
                (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional, user_trace_count)
             VALUES (41, NULL, 7, 9, 0, 0, 0, 0, NULL), (42, 11, 6, 8, 0, 0, 0, 0, NULL), (43, 12, 7, 9, 1, 1, 0, 1, 2)',
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_record
                (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, ended_ts, end_kind, incomplete, view_count, action_count)
             VALUES (51, 42, 98, ?, -5000, -4000, -4000, 'closed', 0, 1, 0), (52, 43, 37, ?, -900, -200, 0, 'provisional', 1, 1, 0)",
            [AnalyticsActionActorKind::Guest->value, AnalyticsActionActorKind::Guest->value],
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_event
                (id, record_id, `position`, created_ts, kind, page_key, view_no, page_opening_key, page_name)
             VALUES (61, 51, 1, -4500, ?, REPEAT('12', 16), 0, REPEAT('34', 16), 'room'),
                    (62, 52, 1, -300, ?, REPEAT('56', 16), 0, REPEAT('78', 16), 'lobby')",
            [AnalyticsVisitEventKind::PageOpen->value, AnalyticsVisitEventKind::PageOpen->value],
        );
        Database::sql(
            'INSERT INTO hilos_analytics_visit_anchor (id, record_id, connection_id, started_ts, last_present_ts)
             VALUES (71, 51, 21, -5000, -4000), (72, 52, 22, -900, -200)',
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_hold (snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
             VALUES (42, 86, 'guest', 23, -4900, -4100)",
        );
        Database::sql('INSERT INTO hilos_analytics_visit_user_trace (snapshot_id, user_id) VALUES (43, 27), (43, 9)');
    }

    /**
     * @param bool $withSlices Include the new column and table when comparing the full slice level
     * @return array<string, list<array<string, mixed>>> Stored values and links ordered by primary key
     */
    private function publicationRows(bool $withSlices = false): array
    {
        $rows = [];
        foreach (['input', 'head', 'record', 'event', 'anchor', 'hold', 'user_trace'] as $table) {
            $rows[$table] = Database::sql("SELECT * FROM hilos_analytics_visit_{$table} ORDER BY id")->rows();
        }
        $snapshotColumns = [
            'id', 'browser_session_id', 'from_generation', 'until_generation', 'observed_input_id',
            'incomplete', 'undecided', 'needs_liveness', 'has_provisional', 'user_trace_count',
        ];
        if ($withSlices) {
            $snapshotColumns[] = 'cube_slice_count';
        }
        $rows['snapshot'] = Database::sql(
            'SELECT ' . implode(', ', $snapshotColumns) . ' FROM hilos_analytics_visit_snapshot ORDER BY id',
        )->rows();
        if ($withSlices) {
            $rows['slice'] = Database::sql('SELECT * FROM hilos_analytics_visit_slice ORDER BY id')->rows();
        }
        return $rows;
    }

    /** @param array<string, list<array<string, mixed>>> $before Publication at the user trace level */
    private function assertEmptySlicesAdded(array $before): void
    {
        foreach ($before['snapshot'] as &$snapshot) {
            $snapshot['cube_slice_count'] = null;
        }
        unset($snapshot);
        $before['slice'] = [];
        self::assertSame($before, $this->publicationRows(withSlices: true));
        self::assertCount(0, Hilos::$db->analyticsVisitSlices);
    }

    /** @param bool $filled Whether the two original histories must be available */
    private function assertPublication(bool $filled): void
    {
        $answer = new AnalyticsVisitPublicationReader()->read();
        $head = Hilos::$db->analyticsVisitHeads[1] ?? null;
        if (!$filled) {
            self::assertNull($head);
            self::assertSame(AnalyticsVisitPublication::WAITING, $answer->state);
            self::assertCount(0, Hilos::$db->analyticsVisitSnapshots);
            return;
        }

        self::assertSame([105, 7, 4, 9], [$head->nextVisitNo, $head->publishedGeneration, $head->publishedAttempt, $head->throughInputId]);
        $marker = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
        self::assertSame([41, 7, 9, null, null], [
            $marker->id, $marker->fromGeneration, $marker->observedInputId, $marker->browserSessionId, $marker->cubeSliceCount,
        ]);
        self::assertSame([AnalyticsVisitPublication::READY, 7, 9, 0, null, true, true], [
            $answer->state, $answer->publishedGeneration, $answer->throughInputId, $answer->coveredThroughTs,
            $answer->visitCount, $answer->incomplete, $answer->undecided,
        ]);
        self::assertSame([11, 12], array_keys($answer->snapshots));
        self::assertSame([11, 12], array_keys($answer->records));
        self::assertSame([51, 52], array_keys($answer->events));
        self::assertSame([51, 52], array_keys($answer->anchors));
        self::assertNull($answer->snapshots[11]->userTraceCount);
        self::assertSame(2, $answer->snapshots[12]->userTraceCount);
        self::assertSame([9, 27], iterator_to_array(Hilos::$db->analyticsVisitUserTraces->actorPairs([43]), false));
        foreach ([
            [11, 42, 51, 98, -5000, -4000, 61, -4500, 'room', 71, 21, -4000],
            [12, 43, 52, 37, -900, 0, 62, -300, 'lobby', 72, 22, -200],
        ] as $expected) {
            [$session, , $id] = $expected;
            $version = $answer->snapshots[$session];
            self::assertNull($version->cubeSliceCount);
            self::assertNull($version->toArray()['cubeSliceCount']);
            self::assertCount(1, $answer->records[$session]);
            self::assertCount(1, $answer->events[$id]);
            self::assertCount(1, $answer->anchors[$id]);
            $record = $answer->records[$session][0];
            $event = $answer->events[$id][0];
            $anchor = $answer->anchors[$id][0];
            self::assertSame([$version->id, $id, $id], [$record->snapshotId, $event->recordId, $anchor->recordId]);
            self::assertSame($expected, [
                $version->browserSessionId, $version->id, $record->id, $record->visitNo, $record->startedTs, $record->endedTs,
                $event->id, $event->createdTs, $event->pageName, $anchor->id, $anchor->connectionId, $anchor->lastPresentTs,
            ]);
        }
    }

    /** Stage a future generation without switching the publication. Cross a page boundary inside one sequence. */
    private function assertSliceStorage(): void
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $slices = Hilos::$db->analyticsVisitSlices;
        $traces = Hilos::$db->analyticsVisitUserTraces;
        self::assertSame(Objects::LAZY_STRATEGY_KEY, $slices->getObjectCollection()->getLazyStrategy());
        self::assertFalse($slices->getObjectCollection()->cachesRows());
        $ids = Database::transaction(DatabaseNames::PRIMARY, static function () use ($versions, $slices, $traces): array {
            $histories = [
                31 => new AnalyticsVisitHistory(31, false, true, false, false, [], [], userIds: [9, 27]),
                32 => new AnalyticsVisitHistory(32, false, true, false, false, [], []),
                33 => new AnalyticsVisitHistory(33, false, false, false, false, [], []),
            ];
            $group = new AnalyticsVisitBuildResult(new AnalyticsVisitGroup([31, 32, 33], []), 9, [], $histories, 0);
            $ids = $versions->actions->stage(8, $group, [31 => 502, 32 => 0]);
            $traces->actions->stage($ids[31], ...$histories[31]->userIds);
            $slices->actions->create($ids[31], 501, -4, 0, null, 'signed_in', 'uncertain', null, -1, 0, true);
            $slices->actions->create($ids[31], 500, -10, 0, null, 'guest', 'closed', -3, null, null, false);
            $slices->actions->create($ids[31], 500, -10, -8, 0, 'guest', 'open', null, null, null, false);
            for ($sequence = 499; $sequence > 0; --$sequence) {
                $slices->actions->create($ids[31], $sequence, -20, -20, null, 'unknown', 'undecided', null, null, null, true);
            }
            $versions->actions->markWhole(8, 9);
            return $ids;
        });

        self::assertSame(502, $versions[$ids[31]]->cubeSliceCount);
        self::assertSame(2, $versions[$ids[31]]->toArray()['userTraceCount']);
        self::assertSame([9, 27], iterator_to_array($traces->actorPairs([$ids[31]]), false));
        self::assertSame(0, $versions[$ids[32]]->userTraceCount);
        self::assertSame([], iterator_to_array($traces->actorPairs([$ids[32]]), false));
        self::assertNull($versions[$ids[33]]->userTraceCount);
        self::assertSame(0, $versions->forSession(32, 8)->cubeSliceCount);
        self::assertSame(0, $versions[$ids[32]]->toArray()['cubeSliceCount']);
        self::assertNull($versions[$ids[33]]->cubeSliceCount);
        self::assertNull($versions->marker(8)->cubeSliceCount);
        self::assertSame([], iterator_to_array($slices->forSnapshot($ids[32])));
        $rows = iterator_to_array($slices->forSnapshot($ids[31]), false);
        self::assertCount(502, $rows);
        self::assertSame([...range(1, 500), 500, 501], array_map(static fn (AnalyticsVisitSlice $row): int => $row->visitSeq, $rows));
        foreach ([
            499 => [500, -10, -8, 0, 'guest', 'open', null, null, null, false],
            500 => [500, -10, 0, null, 'guest', 'closed', -3, null, null, false],
            501 => [501, -4, 0, null, 'signed_in', 'uncertain', null, -1, 0, true],
        ] as $offset => $expected) {
            $row = $rows[$offset];
            self::assertGreaterThan(0, $row->id);
            self::assertSame([$ids[31], ...$expected], [
                $row->snapshotId, $row->visitSeq, $row->startedTs, $row->validFromTs, $row->validUntilTs, $row->participantGroup,
                $row->endKind, $row->endedTs, $row->lastPresentTs, $row->endedByTs, $row->incomplete,
            ]);
            self::assertSame($row->toArray(), $slices[$row->id]->toArray());
            self::assertNotSame($row, $slices[$row->id]);
        }

        Database::transactionStart();
        try {
            $versions[$ids[31]]->actions->setUntil(9);
            self::assertSame(502, $versions[$ids[31]]->cubeSliceCount);
            $slices[$rows[500]->id]->actions->delete();
            self::assertFalse(isset($slices[$rows[500]->id]));
            self::assertCount(501, $slices);
            $versions[$ids[31]]->actions->delete();
            self::assertCount(0, $slices);
        } finally {
            Database::transactionRollback();
        }
        self::assertCount(502, $slices);
        self::assertNull($versions[$ids[31]]->untilGeneration);
    }
}

abstract class AnalyticsVisitSliceMigrationHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}
