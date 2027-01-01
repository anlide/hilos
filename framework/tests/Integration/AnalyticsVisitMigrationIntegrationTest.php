<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceSegment;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitHoldPlan;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationInstaller;
use Hilos\Database\Migration\FrameworkMigrationOrigin;
use Hilos\Database\Migration\FrameworkMigrationProject;
use Hilos\Database\Migration\FrameworkMigrationProjectRegistry;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\MigrationSqlReader;
use Hilos\Database\Object\Objects;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Utils\Helpers\RandomHelper;

/** Exercise the delivered changes through user traces on disposable primary databases. */
final class AnalyticsVisitMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string PREVIOUS = '20261224175013306969_HIL-2744_page_view';
    private const string VISITS = '20261227022138731023_HIL-2748_visit_publication';
    private const string MASTER = '20261227121505304355_HIL-2748_visit_master';
    private const string EVIDENCE = '20261227184204442335_HIL-2748_visit_evidence';
    private const string USER_TRACES = '20261229184109878189_HIL-2750_visit_user_trace';
    private const string SLICES = '20261231100349422743_HIL-2844_visit_slice';
    private const int PEER = 2;

    /** @var list<string> Tables present before the evidence migration */
    private const array ORIGINAL_TABLES = [
        'hilos_analytics_visit_input',
        'hilos_analytics_visit_head',
        'hilos_analytics_visit_snapshot',
        'hilos_analytics_visit_record',
        'hilos_analytics_visit_event',
        'hilos_analytics_visit_anchor',
    ];

    /** @var list<string> Tables present before the user trace migration */
    private const array EVIDENCE_TABLES = [...self::ORIGINAL_TABLES, 'hilos_analytics_visit_hold'];

    private const array TABLES = [...self::EVIDENCE_TABLES, 'hilos_analytics_visit_user_trace'];

    /** Both upgrade paths reach the clean installation's user trace level twice. */
    public function testUpDownUpKeepsEarlierFactsAndMatchesTheCleanInstallation(): void
    {
        $clean = [];
        $this->onDisposableDatabase(function () use (&$clean): void {
            $schema = new FrameworkSchemaCatalog();
            $this->runScript($schema->unit(FrameworkSchemaCatalog::ANALYTICS)->upPath);
            $slices = new FrameworkMigrationCatalog($schema)->part(self::SLICES, FrameworkSchemaCatalog::ANALYTICS);
            foreach (MigrationSqlReader::statements($slices->downSql) as $statement) {
                Database::sql($statement);
            }
            $clean = $this->visitDefinitions();
            $this->assertMatchesRegularExpression('/CHECK\s*\(`id`\s*=\s*1\)/i', $clean['hilos_analytics_visit_head']);
            $this->assertSeed();
            $this->assertStorageContract();
        });

        foreach ([false, true] as $filled) {
            $this->onDisposableDatabase(function (string $track) use ($clean, $filled): void {
                $indices = $this->prepareTrack($track);
                if ($filled) {
                    $this->insertEarlierFacts();
                }
                $before = $this->tableNames();
                $earlier = array_values(array_filter($before, static fn (string $name): bool => str_starts_with($name, 'hilos_analytics_')));
                $this->assertCount(33, $earlier);
                $facts = $this->rowsOf($earlier);
                $this->assertCount($filled ? 5 : 0, array_filter($facts));

                $this->assertSame(4, Migration::migrateUp($indices[self::USER_TRACES]));
                $this->assertSame($clean, $this->visitDefinitions());
                $this->assertSeed();
                $this->assertSame($facts, $this->rowsOf($earlier));
                if ($filled) {
                    $this->insertPublication();
                    $this->assertVisitStorage();
                }

                $this->assertSame(4, Migration::migrateDown($indices[self::PREVIOUS]));
                $this->assertSame($before, $this->tableNames());
                $this->assertSame($facts, $this->rowsOf($earlier));

                $this->assertSame(4, Migration::migrateUp($indices[self::USER_TRACES]));
                $this->assertSame($clean, $this->visitDefinitions());
                $this->assertSeed();
                $this->assertSame($facts, $this->rowsOf($earlier));
            });
        }
    }

    /** Adding and removing the launch label leaves an existing publication and its number allocation intact. */
    public function testTheLaunchLabelStartsNullOnAnExistingHeadAndRollsBackAlone(): void
    {
        $this->onDisposableDatabase(function (string $track): void {
            $indices = $this->prepareTrack($track);
            $this->insertEarlierFacts();
            $this->assertSame(1, Migration::migrateUp($indices[self::VISITS]));
            $this->insertPublication();
            $before = $this->rowsOf(self::ORIGINAL_TABLES);
            $definitions = $this->visitDefinitions(self::ORIGINAL_TABLES);
            $this->assertArrayNotHasKey('master_start', $before['hilos_analytics_visit_head'][0]);

            $this->assertSame(1, Migration::migrateUp($indices[self::MASTER]));
            $after = $this->rowsOf(self::ORIGINAL_TABLES);
            $this->assertArrayHasKey('master_start', $after['hilos_analytics_visit_head'][0]);
            $this->assertNull($after['hilos_analytics_visit_head'][0]['master_start']);
            unset($after['hilos_analytics_visit_head'][0]['master_start']);
            $this->assertSame($before, $after);

            Database::sql("UPDATE hilos_analytics_visit_head SET master_start = 'abc1234567890def' WHERE id = 1");
            $this->assertSame('abc1234567890def', Database::sql('SELECT master_start FROM hilos_analytics_visit_head')->field('master_start'));
            $this->assertSame(1, Migration::migrateDown($indices[self::VISITS]));
            $this->assertSame($definitions, $this->visitDefinitions(self::ORIGINAL_TABLES));
            $this->assertSame($before, $this->rowsOf(self::ORIGINAL_TABLES));

            $this->assertSame(1, Migration::migrateUp($indices[self::MASTER]));
            $this->assertNull(Database::sql('SELECT master_start FROM hilos_analytics_visit_head')->field('master_start'));
            $this->assertVisitStorage();
        });
    }

    /** The evidence step leaves earlier facts, the launch label and the numbered publication intact in both directions. */
    public function testEvidenceStartsEmptyAndRollsBackWithoutChangingThePublishedVisit(): void
    {
        $this->onDisposableDatabase(function (string $track): void {
            $indices = $this->prepareTrack($track);
            $this->insertEarlierFacts();
            $this->assertSame(2, Migration::migrateUp($indices[self::MASTER]));
            $this->insertPublication();
            Database::sql("UPDATE hilos_analytics_visit_head SET master_start = 'abc1234567890def' WHERE id = 1");
            $definitions = $this->visitDefinitions(self::ORIGINAL_TABLES);
            $tables = array_values(array_filter(
                $this->tableNames(),
                static fn (string $name): bool => str_starts_with($name, 'hilos_analytics_'),
            ));
            $before = $this->rowsOf($tables);
            $expected = $before;
            $expected['hilos_analytics_visit_head'][0] += ['restore_attempt_id' => null, 'restore_freeze_id' => null];
            $expected['hilos_analytics_visit_anchor'][0] += ['started_ts' => null, 'last_present_ts' => null];

            $this->assertSame(1, Migration::migrateUp($indices[self::EVIDENCE]));
            $this->assertSame($expected, $this->rowsOf($tables));
            $this->assertSame([], Database::sql('SELECT * FROM hilos_analytics_visit_hold')->rows());
            $this->assertStorageContract(self::EVIDENCE_TABLES);
            $this->assertIncompleteEvidenceRefused();
            $this->asVisitWriter($this->assertEvidenceStorage(...));

            $this->assertSame(1, Migration::migrateDown($indices[self::MASTER]));
            $this->assertNotContains('hilos_analytics_visit_hold', $this->tableNames());
            $this->assertSame($definitions, $this->visitDefinitions(self::ORIGINAL_TABLES));
            $this->assertSame($before, $this->rowsOf($tables));

            $this->assertSame(1, Migration::migrateUp($indices[self::EVIDENCE]));
            $this->assertSame($expected, $this->rowsOf($tables));
            $this->assertSame([], Database::sql('SELECT * FROM hilos_analytics_visit_hold')->rows());
            $this->assertStorageContract(self::EVIDENCE_TABLES);
        });
    }

    /** The count starts unknown even on an undecided version. The rollback takes back the new table and column alone. */
    public function testUserTracesStartUnknownAndRollBackWithoutChangingThePublication(): void
    {
        $this->onDisposableDatabase(function (string $track): void {
            $indices = $this->prepareTrack($track);
            $this->insertEarlierFacts();
            $this->assertSame(3, Migration::migrateUp($indices[self::EVIDENCE]));
            $this->insertPublication();
            $this->insertUndecidedVersions();
            $definitions = $this->visitDefinitions(self::EVIDENCE_TABLES);
            $names = $this->tableNames();
            $tables = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'hilos_analytics_')));
            $before = $this->rowsOf($tables);
            $expected = $before;
            foreach (array_keys($expected['hilos_analytics_visit_snapshot']) as $position) {
                $expected['hilos_analytics_visit_snapshot'][$position]['user_trace_count'] = null;
            }

            $this->assertSame(1, Migration::migrateUp($indices[self::USER_TRACES]));
            $this->assertSame($expected, $this->rowsOf($tables));
            $this->assertSame([], Database::sql('SELECT * FROM hilos_analytics_visit_user_trace')->rows());
            $this->assertStorageContract();
            $this->asVisitWriter($this->assertUserTraceStorage(...));

            $this->assertSame(1, Migration::migrateDown($indices[self::EVIDENCE]));
            $this->assertSame($names, $this->tableNames());
            $this->assertSame($definitions, $this->visitDefinitions(self::EVIDENCE_TABLES));
            $this->assertSame($before, $this->rowsOf($tables));

            $this->assertSame(1, Migration::migrateUp($indices[self::USER_TRACES]));
            $this->assertSame($expected, $this->rowsOf($tables));
            $this->assertSame([], Database::sql('SELECT * FROM hilos_analytics_visit_user_trace')->rows());
            $this->assertStorageContract();
        });
    }

    /** Verify both directions against the immutable source before asking the installer for a second plan. */
    public function testEveryProjectCarriesFourVerifiedPairsAndARepeatPlansNothing(): void
    {
        $schema = new FrameworkSchemaCatalog();
        $catalog = new FrameworkMigrationCatalog($schema);
        $installer = new FrameworkMigrationInstaller($schema, $catalog);
        $previous = $catalog->part(self::PREVIOUS, FrameworkSchemaCatalog::ANALYTICS);
        $source = $catalog->part(self::VISITS, FrameworkSchemaCatalog::ANALYTICS);
        $this->assertSame([$previous->key()], $source->requires);
        $this->assertFalse($source->introducesUnit);
        $master = $catalog->part(self::MASTER, FrameworkSchemaCatalog::ANALYTICS);
        $this->assertSame([$source->key()], $master->requires);
        $this->assertFalse($master->introducesUnit);
        $evidence = $catalog->part(self::EVIDENCE, FrameworkSchemaCatalog::ANALYTICS);
        $this->assertSame([$master->key()], $evidence->requires);
        $this->assertFalse($evidence->introducesUnit);
        $userTraces = $catalog->part(self::USER_TRACES, FrameworkSchemaCatalog::ANALYTICS);
        $this->assertSame([$evidence->key()], $userTraces->requires);
        $this->assertFalse($userTraces->introducesUnit);
        $catalog->verifyCurrentStubs([FrameworkSchemaCatalog::ANALYTICS]);

        $projects = FrameworkMigrationProjectRegistry::load(dirname(__DIR__, 3) . '/framework-projects.json');
        $this->assertCount(13, $projects);
        foreach ($projects as $project) {
            $this->assertContains(FrameworkSchemaCatalog::ANALYTICS, array_column($schema->selectedUnits($project->facade), 'key'), $project->root);
            $pairs = [];
            $indices = [];
            foreach ($installer->readTrack($project, requireComplete: true) as $entry) {
                foreach ($entry->origin?->parts ?? [] as $part) {
                    $indices[$part->key()] = $entry->index;
                    $pairs[$part->key()][] = $entry;
                }
            }
            $this->assertArrayHasKey($previous->key(), $indices, $project->root);
            $priorIndex = $indices[$previous->key()];
            foreach ([$source, $master, $evidence, $userTraces] as $change) {
                $this->assertCount(1, $pairs[$change->key()] ?? [], $project->root);
                [$pair] = $pairs[$change->key()];
                $this->assertGreaterThan($priorIndex, $pair->index, $project->root);
                $this->assertSame(FrameworkMigrationOrigin::CHANGE, $pair->origin->kind, $project->root);
                $this->assertSame([FrameworkSchemaCatalog::ANALYTICS], $pair->origin->units, $project->root);
                $this->assertSame($change->toArray(), $pair->origin->parts[0]->toArray(), $project->root);
                $this->assertSame($pair->origin->header() . "\n" . $change->upSql, $pair->upSql, $project->root);
                $this->assertSame($pair->origin->header() . "\n" . $change->downSql, $pair->downSql, $project->root);
                $priorIndex = $pair->index;
            }
            $this->assertRepeatPlansNothing($installer, $project);
        }
    }

    /**
     * @param string $track Disposable migration track
     * @return array<string, int> Delivered indices with the schema advanced to the last change before visits
     */
    private function prepareTrack(string $track): array
    {
        $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
        $indices = [];
        foreach ($catalog->partsForUnits([FrameworkSchemaCatalog::ANALYTICS]) as $part) {
            $indices[$part->changeId] = $this->copyDeliveredPair($track, $catalog, $part->changeId);
            if ($part->changeId === self::USER_TRACES) {
                break;
            }
        }
        $this->createOriginalAnalyticsTables();
        $this->assertSame(count($indices) - 4, Migration::migrateUp($indices[self::PREVIOUS]));
        return $indices;
    }

    /** Planning takes a file lock, so give the installer a writable copy of the complete track. */
    private function assertRepeatPlansNothing(FrameworkMigrationInstaller $installer, FrameworkMigrationProject $project): void
    {
        $copy = sys_get_temp_dir() . '/hilos-visit-track-' . RandomHelper::secureHex(6);
        FsPath::ensureDirectory($copy, 0700);
        try {
            foreach (FsPath::entries($project->root) as $file) {
                if (str_ends_with($file, '.sql')) {
                    FsPath::copy($project->root . '/' . $file, $copy . '/' . $file);
                }
            }
            [$plan] = $installer->plan(new FrameworkMigrationProject($copy, $project->facade));
            $this->assertSame([], $plan->publications, $project->root);
        } finally {
            $this->removeFlatDirectory($copy);
        }
    }

    /** @return list<string> All tables including migration bookkeeping */
    private function tableNames(): array
    {
        return array_column(Database::sql(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME',
        )->rows(), 'TABLE_NAME');
    }

    /**
     * @param list<string> $tables Analytics tables under test
     * @return array<string, list<array<string, mixed>>> Rows ordered by primary key
     */
    private function rowsOf(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = Database::sql("SELECT * FROM `{$table}` ORDER BY `id`")->rows();
        }
        return $rows;
    }

    /**
     * @param list<string> $tables Visit tables installed at this migration level
     * @return array<string, string> Server definitions including indexes, foreign keys and next ids
     */
    private function visitDefinitions(array $tables = self::TABLES): array
    {
        $definitions = [];
        foreach ($tables as $table) {
            $definitions[$table] = Database::sql("SHOW CREATE TABLE `{$table}`")->field('Create Table');
        }
        return $definitions;
    }

    /** Only the input guard exists. In particular there is no initial head or publication marker. */
    private function assertSeed(): void
    {
        $rows = $this->rowsOf(self::TABLES);
        $this->assertSame(['hilos_analytics_visit_input'], array_keys(array_filter($rows)));
        $this->assertCount(1, $rows['hilos_analytics_visit_input']);
        [$guard] = $rows['hilos_analytics_visit_input'];
        $guard['id'] = (int) $guard['id'];
        $this->assertSame([
            'id' => 1,
            'kind' => 'guard',
            'file_id' => null,
            'browser_session_id' => null,
            'target_session_id' => null,
            'run_end_id' => null,
        ], $guard);
    }

    /**
     * Verify the physical columns, keys and delete rules independently of the two installation paths.
     *
     * @param list<string> $tables Visit tables installed at this migration level
     */
    private function assertStorageContract(array $tables = self::TABLES): void
    {
        $withUserTraces = in_array('hilos_analytics_visit_user_trace', $tables, true);
        $columns = [];
        $indexes = [];
        foreach ($tables as $table) {
            foreach (Database::sql("SHOW FULL COLUMNS FROM `{$table}`")->rows() as $column) {
                $field = $column['Field'];
                $type = preg_replace('/\A(bigint|int)\(\d+\)/', '$1', $column['Type']);
                $columns[$table][$field] = $type . ($column['Null'] === 'YES' ? ' null' : ' not null');
                $this->assertSame($field === 'id' && $table !== 'hilos_analytics_visit_head', $column['Extra'] === 'auto_increment');
                $this->assertNull($column['Default'], "{$table}.{$field}");
                if ($field === 'master_start' || $field === 'restore_attempt_id' || str_ends_with($field, '_key')) {
                    $this->assertSame('ascii_bin', $column['Collation']);
                }
            }
            foreach (Database::sql("SHOW INDEX FROM `{$table}`")->rows() as $index) {
                $key = $index['Key_name'];
                $indexes[$table][$key][] = $index['Column_name'];
                $this->assertSame($key === 'PRIMARY' || str_starts_with($key, 'uk_'), (int) $index['Non_unique'] === 0, $key);
            }
        }

        $unsigned = 'bigint unsigned not null';
        $optionalUnsigned = 'bigint unsigned null';
        $moment = 'bigint not null';
        $optionalMoment = 'bigint null';
        $flag = 'tinyint(1) not null';
        $kind = 'varchar(24) not null';
        $this->assertSame([
            'hilos_analytics_visit_input' => [
                'id' => $unsigned, 'kind' => $kind, 'file_id' => $optionalUnsigned, 'browser_session_id' => $optionalUnsigned,
                'target_session_id' => $optionalUnsigned, 'run_end_id' => $optionalUnsigned,
            ],
            'hilos_analytics_visit_head' => [
                'id' => $unsigned, 'leader_node_id' => 'varchar(64) null',
                'placement_term' => $optionalUnsigned, 'placement_sequence' => $optionalUnsigned,
                'master_start' => 'char(16) null', 'start_sequence' => $unsigned,
                'owner_epoch' => $unsigned, 'owner_key' => 'char(32) not null', 'attempt' => $unsigned,
                'rule_version' => $unsigned, 'gap_ms' => $unsigned, 'phase' => $kind, 'build_generation' => $unsigned,
                'published_generation' => $optionalUnsigned, 'published_attempt' => $optionalUnsigned,
                'through_input_id' => $optionalUnsigned, 'covered_through_ts' => $optionalMoment, 'next_visit_no' => $unsigned,
                'restore_attempt_id' => 'char(32) null', 'restore_freeze_id' => 'text null',
            ],
            'hilos_analytics_visit_snapshot' => [
                'id' => $unsigned, 'browser_session_id' => $optionalUnsigned, 'from_generation' => $unsigned, 'until_generation' => $optionalUnsigned,
                'observed_input_id' => $unsigned, 'incomplete' => $flag, 'undecided' => $flag, 'needs_liveness' => $flag, 'has_provisional' => $flag,
                ...($withUserTraces ? ['user_trace_count' => $optionalUnsigned] : []),
            ],
            'hilos_analytics_visit_record' => [
                'id' => $unsigned, 'snapshot_id' => $unsigned, 'visit_no' => $unsigned, 'participant_kind' => $kind, 'user_id' => $optionalUnsigned,
                'subject_user_id' => $optionalUnsigned, 'started_ts' => $moment, 'last_present_ts' => $moment, 'ended_by_ts' => $optionalMoment,
                'ended_ts' => $optionalMoment, 'end_kind' => $kind, 'incomplete' => $flag, 'view_count' => $unsigned, 'action_count' => $unsigned,
            ],
            'hilos_analytics_visit_event' => [
                'id' => $unsigned, 'record_id' => $unsigned, 'position' => $unsigned, 'created_ts' => $moment, 'kind' => $kind,
                'action_key' => 'char(32) null', 'action_name' => 'varchar(100) null',
                'page_key' => 'char(32) null', 'view_no' => 'int unsigned null',
                'page_opening_key' => 'char(32) null', 'page_name' => 'varchar(100) null', 'session_id' => $optionalUnsigned,
                'user_id' => $optionalUnsigned, 'subject_user_id' => $optionalUnsigned, 'occurrence' => $optionalUnsigned,
            ],
            'hilos_analytics_visit_anchor' => [
                'id' => $unsigned, 'record_id' => $unsigned, 'connection_id' => $unsigned,
                'started_ts' => $optionalMoment, 'last_present_ts' => $optionalMoment,
            ],
            'hilos_analytics_visit_hold' => [
                'id' => $unsigned, 'snapshot_id' => $unsigned, 'visit_no' => $unsigned, 'participant_kind' => $kind,
                'user_id' => $optionalUnsigned, 'subject_user_id' => $optionalUnsigned, 'connection_id' => $optionalUnsigned,
                'started_ts' => $optionalMoment, 'last_present_ts' => $optionalMoment, 'source_key' => 'varchar(160) null',
            ],
            ...($withUserTraces ? [
                'hilos_analytics_visit_user_trace' => ['id' => $unsigned, 'snapshot_id' => $unsigned, 'user_id' => $unsigned],
            ] : []),
        ], $columns);

        $this->assertEquals([
            'hilos_analytics_visit_input' => [
                'PRIMARY' => ['id'],
                'idx_ha_visit_input_kind' => ['kind', 'id'],
                'idx_ha_visit_input_session' => ['browser_session_id', 'id'],
                'idx_ha_visit_input_target' => ['target_session_id', 'id'],
                'idx_ha_visit_input_file' => ['file_id', 'id'],
            ],
            'hilos_analytics_visit_head' => ['PRIMARY' => ['id']],
            'hilos_analytics_visit_snapshot' => [
                'PRIMARY' => ['id'],
                'uk_ha_visit_snapshot_session' => ['browser_session_id', 'from_generation'],
                'idx_ha_visit_snapshot_from' => ['from_generation', 'browser_session_id'],
                'idx_ha_visit_snapshot_until' => ['until_generation', 'id'],
                'idx_ha_visit_snapshot_liveness' => ['needs_liveness', 'browser_session_id'],
                'idx_ha_visit_snapshot_provisional' => ['has_provisional', 'browser_session_id'],
            ],
            'hilos_analytics_visit_record' => [
                'PRIMARY' => ['id'],
                'uk_ha_visit_record_number' => ['snapshot_id', 'visit_no'],
                'idx_ha_visit_record_number' => ['visit_no', 'snapshot_id'],
                'idx_ha_visit_record_start' => ['started_ts', 'visit_no'],
                'idx_ha_visit_record_user' => ['user_id', 'started_ts', 'visit_no'],
            ],
            'hilos_analytics_visit_event' => [
                'PRIMARY' => ['id'],
                'uk_ha_visit_event_position' => ['record_id', 'position'],
                'idx_ha_visit_event_action' => ['action_key', 'record_id'],
                'idx_ha_visit_event_view' => ['page_key', 'view_no'],
                'idx_ha_visit_event_time' => ['record_id', 'created_ts', 'position'],
            ],
            'hilos_analytics_visit_anchor' => [
                'PRIMARY' => ['id'],
                'uk_ha_visit_anchor_connection' => ['record_id', 'connection_id'],
                'idx_ha_visit_anchor_connection' => ['connection_id', 'record_id'],
            ],
            'hilos_analytics_visit_hold' => [
                'PRIMARY' => ['id'],
                'idx_ha_visit_hold_snapshot' => ['snapshot_id', 'id'],
                'idx_ha_visit_hold_number' => ['visit_no', 'snapshot_id'],
            ],
            ...($withUserTraces ? [
                'hilos_analytics_visit_user_trace' => ['PRIMARY' => ['id'], 'uk_ha_visit_user_trace' => ['snapshot_id', 'user_id']],
            ] : []),
        ], $indexes);

        $this->assertSame([
            ['hilos_analytics_visit_anchor', 'record_id', 'hilos_analytics_visit_record', 'id', 'CASCADE'],
            ['hilos_analytics_visit_event', 'record_id', 'hilos_analytics_visit_record', 'id', 'CASCADE'],
            ['hilos_analytics_visit_hold', 'snapshot_id', 'hilos_analytics_visit_snapshot', 'id', 'CASCADE'],
            ['hilos_analytics_visit_record', 'snapshot_id', 'hilos_analytics_visit_snapshot', 'id', 'CASCADE'],
            ...($withUserTraces ? [
                ['hilos_analytics_visit_user_trace', 'snapshot_id', 'hilos_analytics_visit_snapshot', 'id', 'CASCADE'],
            ] : []),
        ], array_map(array_values(...), Database::sql(
            "SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
             USING (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME)
             WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME LIKE 'hilos\\_analytics\\_visit\\_%'
             ORDER BY k.TABLE_NAME, k.COLUMN_NAME",
        )->rows()));
    }

    /** Facts available before visit storage, including a view, a run end and the file receipt. */
    private function insertEarlierFacts(): void
    {
        Database::sql(
            "INSERT INTO hilos_analytics_browser_session (id, session_token, first_seen_ts, last_seen_ts) VALUES (11, 'browser', -5000, 0)",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_ws_connection (id, browser_session_id, accept_key, opened_ts, closed_ts, node_id, run_key)
             VALUES (21, 11, 'connection', -5000, 0, 'node', UNHEX(REPEAT('ab', 16)))",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_page_view (page_key, view_no, page_opening_key, page_view_kind, created_ts)
             VALUES (UNHEX(REPEAT('12', 16)), 0, UNHEX(REPEAT('34', 16)), 'open', -1000)",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_ws_run_end (node_id, run_key, ended_by_ts) VALUES ('node', UNHEX(REPEAT('ab', 16)), 1000)",
        );
        Database::sql(
            "INSERT INTO hilos_analytics_journal_file (id, node_id, file_name, record_count, loaded_ts) VALUES (31, 'node', 'file.jsonl', 4, 2000)",
        );
    }

    /** A publication as stored before the master launch was recorded. */
    private function insertPublication(): void
    {
        Database::sql("INSERT INTO hilos_analytics_visit_input (kind, file_id, browser_session_id) VALUES ('session', 31, 11)");
        $input = Database::lastInsertId();
        $this->assertGreaterThan(1, $input);
        Database::sql(
            "INSERT INTO hilos_analytics_visit_head
                (id, start_sequence, owner_epoch, owner_key, attempt, rule_version, gap_ms, phase, build_generation,
                 published_generation, published_attempt, through_input_id, covered_through_ts, next_visit_no)
             VALUES (1, 1, 1, REPEAT('af', 16), 1, 1, 60000, 'ready', 1, 1, 1, ?, 0, 43)",
            [$input],
        );
        Database::sql(
            'INSERT INTO hilos_analytics_visit_snapshot
                (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
             VALUES (41, NULL, 1, ?, 0, 0, 0, 0), (42, 11, 1, ?, 0, 0, 0, 1)',
            [$input, $input],
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_record
                (id, snapshot_id, visit_no, participant_kind, started_ts, last_present_ts, ended_ts, end_kind, incomplete, view_count, action_count)
             VALUES (51, 42, 42, ?, -5000, -1000, 0, 'provisional', 0, 1, 0)",
            [AnalyticsActionActorKind::Guest->value],
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_event
                (id, record_id, `position`, created_ts, kind, page_key, view_no, page_opening_key, page_name)
             VALUES (61, 51, 1, -1000, ?, REPEAT('12', 16), 0, REPEAT('34', 16), 'room')",
            [AnalyticsVisitEventKind::PageOpen->value],
        );
        Database::sql('INSERT INTO hilos_analytics_visit_anchor (id, record_id, connection_id) VALUES (71, 51, 21)');
    }

    /** Two session versions with omitted visits, one still retaining a number, as stored before their people were collected. */
    private function insertUndecidedVersions(): void
    {
        Database::sql(
            'INSERT INTO hilos_analytics_visit_snapshot
                (id, browser_session_id, from_generation, observed_input_id, incomplete, undecided, needs_liveness, has_provisional)
             VALUES (43, 12, 1, 0, 1, 1, 0, 0), (44, 13, 1, 0, 1, 1, 0, 0)',
        );
        Database::sql(
            "INSERT INTO hilos_analytics_visit_hold (id, snapshot_id, visit_no, participant_kind, connection_id, started_ts, last_present_ts)
             VALUES (81, 43, 38, 'unknown', 22, -5000, 0)",
        );
    }

    /** Incomplete coordinates cannot stand in for the missing part of an interval or event identity. */
    private function assertIncompleteEvidenceRefused(): void
    {
        foreach ([
            [0, new AnalyticsPresenceSegment(21, 0, 0)],
            [42, new AnalyticsPresenceSegment(0, -1, 0)],
            [42, new AnalyticsPresenceSegment(21, 0, -1)],
            [42, 'action:'],
            [42, 'view:' . str_repeat('12', 16)],
            [42, 'boundary:0:sign_in:8:27:'],
        ] as [$number, $evidence]) {
            try {
                new AnalyticsVisitHoldPlan($number, null, $evidence);
                $this->fail('An incomplete witness was accepted for storage.');
            } catch (InvalidArgumentException $failure) {
                $this->assertNotEmpty($failure->getMessage());
            }
        }
    }

    /**
     * Mounts the collections and runs a case in the visit writer's frame, with a second connection to the same database.
     *
     * @param Closure(): void $case Reads and writes under the writer's declared grant
     */
    private function asVisitWriter(Closure $case): void
    {
        $previous = Hilos::appClass();
        $browser = Hilos::$browser;
        $db = Hilos::$db;
        $writer = AnalyticsVisitsAgent::AGENT_TYPE;
        try {
            AnalyticsVisitMigrationHilos::initBrowser();
            Hilos::$db = new class extends HilosDbContext {};
            Hilos::$db->configure();
            OwnershipDeclaration::claimDb(AnalyticsVisitsAgent::class, $writer);
            $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::configure(
                self::PEER,
                $primary->host,
                $primary->user,
                $primary->password,
                $primary->database,
                $primary->port,
                $primary->charset,
                $primary->socket,
            );
            Database::connect(self::PEER);

            ExecutionContext::run(new ExecutionFrame(agentId: $writer), $case);
        } finally {
            TruthSourceRegistry::unregisterAgent($writer);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($writer));
            Hilos::$db = $db;
            $previous::initBrowser($browser);
            if ($browser === null) {
                Hilos::resetBrowser();
            }
        }
    }

    /** Read old and populated fields through the same mounted collections, including after a real commit. */
    private function assertEvidenceStorage(): void
    {
        $head = Hilos::$db->analyticsVisitHeads[1];
        $anchor = Hilos::$db->analyticsVisitAnchors[71];
        $this->assertSame([null, null, null, null], [
            $head->restoreAttemptId, $head->restoreFreezeId, $anchor->startedTs, $anchor->lastPresentTs,
        ]);
        $attempt = str_repeat('af', 16);
        $freeze = 'west/' . str_repeat('A1', 140) . '/42';
        Database::sql(
            'UPDATE hilos_analytics_visit_head SET restore_attempt_id = ?, restore_freeze_id = ? WHERE id = 1',
            [$attempt, $freeze],
            index: self::PEER,
        );
        Database::sql('UPDATE hilos_analytics_visit_anchor SET started_ts = -2000, last_present_ts = 0 WHERE id = 71', index: self::PEER);
        $head = Hilos::$db->analyticsVisitHeads[1];
        $anchor = Hilos::$db->analyticsVisitAnchors[71];
        $this->assertSame(['abc1234567890def', $attempt, $freeze, 43], [
            $head->masterStart, $head->restoreAttemptId, $head->restoreFreezeId, $head->nextVisitNo,
        ]);
        $this->assertSame([21, -2000, 0], [$anchor->connectionId, $anchor->startedTs, $anchor->lastPresentTs]);

        $this->assertHeldNumbers();
    }

    /** The cursor crosses a page inside one visit number and distinguishes a point from an event. */
    private function assertHeldNumbers(): void
    {
        $guest = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null);
        $actor = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Takeover, 9, 11);
        $action = 'action:' . str_repeat('ab', 16);
        $view = 'view:' . str_repeat('12', 16) . ':0';
        $plans = [
            new AnalyticsVisitHoldPlan(38, null, new AnalyticsPresenceSegment(21, 0, 0)),
            new AnalyticsVisitHoldPlan(39, $actor, $action),
            new AnalyticsVisitHoldPlan(40, $guest, $view),
            new AnalyticsVisitHoldPlan(40, $guest, new AnalyticsPresenceSegment(22, -21, -1)),
        ];
        for ($occurrence = 0; $occurrence < 497; ++$occurrence) {
            $plans[] = new AnalyticsVisitHoldPlan(41, $actor, "boundary:-1:takeover_start::9:11:{$occurrence}");
        }
        $count = 'SELECT COUNT(*) AS n FROM hilos_analytics_visit_hold';
        Database::transaction(DatabaseNames::PRIMARY, function () use ($plans, $count): void {
            Hilos::$db->analyticsVisitHolds->actions->stage(42, ...$plans);
            $this->assertSame(0, (int)Database::sql($count, index: self::PEER)->field('n'));
        });
        $this->assertSame(501, (int)Database::sql($count, index: self::PEER)->field('n'));
        $holds = Hilos::$db->analyticsVisitHolds;
        $this->assertSame([], iterator_to_array($holds->forSnapshot(41)));
        $rows = iterator_to_array($holds->forSnapshot(42), false);
        $this->assertCount(501, $rows);
        $this->assertSame([38, 'unknown', null, null, 21, 0, 0, null], [
            $rows[0]->visitNo, $rows[0]->participantKind, $rows[0]->userId, $rows[0]->subjectUserId,
            $rows[0]->connectionId, $rows[0]->startedTs, $rows[0]->lastPresentTs, $rows[0]->sourceKey,
        ]);
        $this->assertSame([39, 'takeover', 9, 11, null, null, null, $action], [
            $rows[1]->visitNo, $rows[1]->participantKind, $rows[1]->userId, $rows[1]->subjectUserId,
            $rows[1]->connectionId, $rows[1]->startedTs, $rows[1]->lastPresentTs, $rows[1]->sourceKey,
        ]);
        $this->assertSame([40, 'guest', $view], [$rows[2]->visitNo, $rows[2]->participantKind, $rows[2]->sourceKey]);
        $this->assertSame([22, -21, -1], [$rows[3]->connectionId, $rows[3]->startedTs, $rows[3]->lastPresentTs]);
        foreach (array_slice($rows, 4) as $occurrence => $row) {
            $this->assertSame([42, 41, "boundary:-1:takeover_start::9:11:{$occurrence}"], [$row->snapshotId, $row->visitNo, $row->sourceKey]);
        }
        $lastId = $rows[500]->id;
        $this->assertSame($rows[500]->toArray(), $holds[$lastId]->toArray());
        $holds[$lastId]->actions->delete();
        $this->assertFalse(isset($holds[$lastId]));
        $this->assertSame(500, (int)Database::sql($count, index: self::PEER)->field('n'));

        // Keep the publication and the remaining witnesses for the independent migration rollback.
        Database::transactionStart();
        try {
            Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE id = 42');
            $this->assertCount(0, $holds);
        } finally {
            Database::transactionRollback();
        }
        $this->assertCount(500, $holds);
    }

    /** A person is stored once per version and leaves with it. An unknown count differs from a proven empty set. */
    private function assertUserTraceStorage(): void
    {
        $traces = Hilos::$db->analyticsVisitUserTraces;
        Database::transaction(DatabaseNames::PRIMARY, static function () use ($traces): void {
            $traces->actions->stage(43, 27, 9);
            $traces->actions->stage(44);
        });
        $stored = 'SELECT id, snapshot_id, user_id FROM hilos_analytics_visit_user_trace ORDER BY snapshot_id, user_id';
        $rows = Database::sql($stored, index: self::PEER)->rows();
        $this->assertSame([[43, 9], [43, 27]], array_map(static fn (array $row): array => [(int)$row['snapshot_id'], (int)$row['user_id']], $rows));
        $id = (int)$rows[0]['id'];
        $this->assertSame(['id' => $id, 'snapshotId' => 43, 'userId' => 9], $traces[$id]->toArray());

        try {
            Database::transaction(DatabaseNames::PRIMARY, static fn () => $traces->actions->stage(43, 27));
            $this->fail('A person was stored twice in one version.');
        } catch (DuplicateEntryException) {
            $this->assertSame($rows, Database::sql($stored, index: self::PEER)->rows());
        }

        Database::transaction(DatabaseNames::PRIMARY, static fn () => $traces->actions->stage(44, 27));
        $neighbor = (int)Database::sql('SELECT id FROM hilos_analytics_visit_user_trace WHERE snapshot_id = 44', index: self::PEER)->field('id');
        $this->assertSame(27, $traces[$neighbor]->userId);
        $traces[$neighbor]->actions->delete();
        $this->assertFalse(isset($traces[$neighbor]));
        $this->assertSame($rows, Database::sql($stored, index: self::PEER)->rows());

        $versions = Hilos::$db->analyticsVisitSnapshots;
        $counts = static fn (): array => array_map(static fn (int $id): ?int => $versions[$id]->userTraceCount, [41, 42, 43, 44]);
        $this->assertSame([null, null, null, null], $counts());
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET user_trace_count = IF(id = 43, 2, 0) WHERE id IN (43, 44)', index: self::PEER);
        $this->assertSame([null, null, 2, 0], $counts());

        // Keep both versions for the independent migration rollback.
        Database::transactionStart();
        try {
            Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE id = 43');
            $this->assertCount(0, $traces);
        } finally {
            Database::transactionRollback();
        }
        $this->assertCount(2, $traces);
    }

    /** Exercise the fresh ORM reads and the physical cascades on a populated version. */
    private function assertVisitStorage(): void
    {
        $previous = Hilos::appClass();
        $browser = Hilos::$browser;
        try {
            AnalyticsVisitMigrationHilos::initBrowser();
            $db = new class extends HilosDbContext {};
            $db->configure();
            foreach ([
                $db->analyticsVisitHeads, $db->analyticsVisitSnapshots, $db->analyticsVisitRecords,
                $db->analyticsVisitEvents, $db->analyticsVisitAnchors, $db->analyticsVisitHolds, $db->analyticsVisitUserTraces,
            ] as $collection) {
                $this->assertSame(Objects::LAZY_STRATEGY_KEY, $collection->getObjectCollection()->getLazyStrategy());
                $this->assertFalse($collection->getObjectCollection()->cachesRows());
                $this->assertNotNull($collection->getActionsClass());
                $this->assertNotNull($collection->getItemActionsClass());
            }
            $this->assertNull($db->analyticsVisitHeads[1]->masterStart);
            $this->assertSame(0, $db->analyticsVisitHeads[1]->coveredThroughTs);
            $this->assertNull($db->analyticsVisitSnapshots[41]->browserSessionId);
            $this->assertTrue($db->analyticsVisitSnapshots[42]->hasProvisional);
            $this->assertSame(-5000, $db->analyticsVisitRecords[51]->startedTs);
            $this->assertSame(0, $db->analyticsVisitRecords[51]->endedTs);
            $this->assertSame(-1000, $db->analyticsVisitEvents[61]->createdTs);
            $this->assertSame(0, $db->analyticsVisitEvents[61]->viewNo);
            $this->assertSame(21, $db->analyticsVisitAnchors[71]->connectionId);

            Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE id = 42');
            $this->assertFalse(isset($db->analyticsVisitRecords[51]));
            $this->assertFalse(isset($db->analyticsVisitEvents[61]));
            $this->assertFalse(isset($db->analyticsVisitAnchors[71]));
            $this->assertCount(1, $db->analyticsVisitSnapshots);
            $this->assertSame(43, $db->analyticsVisitHeads[1]->nextVisitNo);
        } finally {
            $previous::initBrowser($browser);
            if ($browser === null) {
                Hilos::resetBrowser();
            }
        }
    }
}

abstract class AnalyticsVisitMigrationHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}
