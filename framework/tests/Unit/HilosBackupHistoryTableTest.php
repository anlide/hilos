<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\AdminViewMode\HiddenValue;
use Hilos\AdminViewMode\ViewerFields;
use Hilos\AdminViewMode\WireField;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableProgressScope;
use Hilos\Backup\BackupChecksumState;
use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupJournalArchiveMonthOmission;
use Hilos\Backup\BackupShipState;
use Hilos\Database\Migration;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Pages\Backup\DTO\BackupBulkDeleteActionDTO;
use Hilos\Runtime\State\Collection\BackupHistories as StateBackupHistories;
use Hilos\Runtime\State\Item\BackupHistory;
use Hilos\Runtime\State\Item\BackupRuntime as StateBackupRuntime;
use Hilos\Runtime\State\Item\RestoreRuntime as StateRestoreRuntime;
use Hilos\Runtime\View\Collection\BackupHistories;
use Hilos\Runtime\View\Item\BackupRuntime;
use Hilos\Runtime\View\Item\RestoreRuntime;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tables\Backup\HilosBackupTableRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use RuntimeException;

/**
 * Unit tests for the framework backup list table.
 *
 * The three runtime sources (the stored backup index, the run in flight, and the restore) are
 * bound by a test subclass through the table's seams; the assertions exercise the window, the
 * source-change dispatch, the row projection, and the bar the run is shown as.
 */
final class HilosBackupHistoryTableTest extends TestCase
{
    use LogsRuntimeFixture;

    /** Migration track the fixture files are written under. */
    private const string MIGRATION_TRACK = 'main';

    /**
     * The key the table names its one bar under, spelled out rather than read off the table.
     *
     * It is a wire value a frontend and an e2e both look for, so the test is the place that
     * notices it changing; taking it from the constant would make the assertion agree with
     * whatever the table says today.
     */
    private const string PROGRESS_KEY = 'hilos-backup-run';

    private string $migrationRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->mountLogsRuntime();
        // The row's migration verdict is compared against the level this code lists, and the gate
        // reads that off disk. Pointed at an empty tree by default: no migrations listed, which is
        // what every case in this suite that says nothing about levels runs with.
        $this->migrationRoot = sys_get_temp_dir() . '/hilos-backup-table-migrations-' . uniqid('', true);
        Migration::setMigrationListPath($this->migrationRoot);
        Migration::setMigrationName(self::MIGRATION_TRACK);
    }

    protected function tearDown(): void
    {
        // The path stays set on the static Migration for the rest of the process; removing the
        // tree is what makes it harmless - an unreadable path lists no migrations.
        $this->removeTree($this->migrationRoot);
        $this->restoreLogsRuntime();
        parent::tearDown();
    }

    public function testUnrelatedSourceIsIgnored(): void
    {
        $this->assertNull(
            $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated('other', 'x', [])),
        );
    }

    public function testARunningBackupMakesNoRowAtAll(): void
    {
        $table = $this->table(runtime: $this->runningRuntime());

        $this->assertNull(
            $table->buildMutationForSourceEvent(
                SourceChange::rtUpdated(StateBackupRuntime::RT_ITEM, StateBackupRuntime::ID, []),
            ),
            'A run has a technical id but no stored archive to represent as a row',
        );
    }

    public function testARunningBackupIsDeclaredAsTheBarAboveTheTable(): void
    {
        $table = $this->table(runtime: $this->runningRuntime());

        $progress = $table->buildProgressForSourceEvent(
            SourceChange::rtUpdated(StateBackupRuntime::RT_ITEM, StateBackupRuntime::ID, []),
        );

        $this->assertNotNull($progress);
        $this->assertSame(TableProgressScope::Table, $progress->scope);
        $this->assertSame(self::PROGRESS_KEY, $progress->progressKey);
        $this->assertNull($progress->rowKey, 'A bar above the table is tied to no row');
        $this->assertFalse($progress->ended);
    }

    public function testAnIdleRuntimeTakesTheBarDown(): void
    {
        $progress = $this->table()->buildProgressForSourceEvent(
            SourceChange::rtUpdated(StateBackupRuntime::RT_ITEM, StateBackupRuntime::ID, []),
        );

        $this->assertNotNull($progress);
        $this->assertSame(self::PROGRESS_KEY, $progress->progressKey);
        $this->assertTrue($progress->ended, 'The run is over and its bar has to come down with it');
        $this->assertSame([], $progress->detail);
    }

    public function testAnotherSourceReportsNoWork(): void
    {
        $this->assertNull(
            $this->table(runtime: $this->runningRuntime())->buildProgressForSourceEvent(
                SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'b1', []),
            ),
        );
    }

    public function testStoredBackupChangeProjectsFinishedRow(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::scope => 'full',
                BackupHistory::sizeBytes => 2048,
                BackupHistory::durationSeconds => 7,
                BackupHistory::keep => true,
            ])),
        ));

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'b1', []),
        );

        $this->assertNotNull($mutation);
        $this->assertSame(TableMutationType::Update, $mutation->type);
        $this->assertSame('b1', $mutation->rowKey);
        $this->assertInstanceOf(HilosBackupTableRow::class, $mutation->row);
        $this->assertTrue($mutation->row->finished);
        $this->assertTrue($mutation->row->keep);
        $this->assertSame(2048, $mutation->row->sizeBytes);
    }

    public function testFailedBackupProjectsNullFinished(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b2',
                BackupHistory::status => 'error',
            ])),
        ));

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'b2', []),
        );

        $this->assertNotNull($mutation);
        $this->assertNull($mutation->row?->finished);
    }

    public function testFailedBackupCarriesItsStoredReason(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b3',
                BackupHistory::status => 'error',
                BackupHistory::failureReason => 'timed out after 30s',
            ])),
        ));

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'b3', []),
        );

        $this->assertNotNull($mutation);
        $this->assertSame('timed out after 30s', $mutation->row?->failureReason);
    }

    #[TestWith(['child exited with code 1', 'See the server log for this backup ID.'])]
    #[TestWith(['Could not calculate the backup checksum.', 'See the server log for this backup ID.'])]
    #[TestWith([
        'Last reported phase: calculating the backup checksum. See the server log for this backup ID.',
        'Last reported phase: calculating the backup checksum. See the server log for this backup ID.',
    ])]
    #[TestWith(['Could not start the backup process.', 'Could not start the backup process.'])]
    #[TestWith([
        'change log month 2026-09 is stuck moving to or from the archive',
        'change log month 2026-09 is stuck moving to or from the archive',
    ])]
    #[TestWith([
        'Insufficient free space for full backup: need 450 bytes (estimated from 3 recent runs × 1.50 margin), 200 bytes free',
        'Insufficient free space for full backup: need 450 bytes (estimated from 3 recent runs × 1.50 margin), 200 bytes free',
    ])]
    #[TestWith([
        'Refusing schema-only backup: no prior successful run carries a dump size to estimate from '
        . 'and BACKUP_REFUSE_WITHOUT_ESTIMATE is set (200 bytes free)',
        'Refusing schema-only backup: no prior successful run carries a dump size to estimate from '
        . 'and BACKUP_REFUSE_WITHOUT_ESTIMATE is set (200 bytes free)',
    ])]
    #[TestWith([null, null])]
    public function testTheWindowAndUpdatesShowTheSameCreationFailure(?string $stored, ?string $expected): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b3',
                BackupHistory::status => 'error',
                BackupHistory::failureReason => $stored,
            ])),
        ));

        $window = $table->getPage(new TableQueryDTO());
        $this->assertCount(1, $window->rows);
        $row = $window->rows[0];
        $this->assertInstanceOf(HilosBackupTableRow::class, $row);
        $this->assertSame('b3', $row->rowKey);
        $this->assertSame($expected, $row->failureReason);

        $updated = $this->storedRowOf($table, 'b3');
        $this->assertSame('b3', $updated->rowKey);
        $this->assertSame($expected, $updated->failureReason);
        if ($expected !== null) {
            $this->assertSame(['b3'], $this->windowKeys($table, new TableQueryDTO(search: $expected)));
        }
    }

    public function testMissingStoredBackupDeletesRow(): void
    {
        $mutation = $this->table()->buildMutationForSourceEvent(
            SourceChange::rtDeleted(BackupHistory::RT_COLLECTION, 'gone'),
        );

        $this->assertNotNull($mutation);
        $this->assertSame(TableMutationType::Delete, $mutation->type);
        $this->assertSame('gone', $mutation->rowKey);
    }

    public function testTheWindowCarriesStoredArchivesOnlyWhileARunIsOn(): void
    {
        $table = $this->table(
            histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow()),
            ),
            runtime: $this->runningRuntime(),
        );

        $snapshot = $table->getFullSnapshot();
        $keys = [];
        foreach ($snapshot->rows as $row) {
            $this->assertInstanceOf(HilosBackupTableRow::class, $row);
            $keys[] = $row->getRowKey();
        }

        $this->assertSame(['b1'], $keys, 'A bar does not live among the rows, so it is not counted with them');
        $this->assertSame(1, $snapshot->totalCount);
        $this->assertTrue($table->containsRow('b1', new TableQueryDTO()));
        $this->assertFalse($table->containsRow('b9', new TableQueryDTO()), 'The run cannot enter the selected set');
    }

    public function testTheSnapshotCarriesTheBarWithItsFiguresAndItsPhase(): void
    {
        $table = $this->table(runtime: $this->runningRuntime([
            StateBackupRuntime::phase => 'archiving',
            StateBackupRuntime::phaseStartedAt => '2026-07-20T11:02:00+00:00',
            StateBackupRuntime::estimatedSeconds => 300,
            StateBackupRuntime::percent => 62,
            StateBackupRuntime::remainingSeconds => 40,
        ]));

        $progress = $table->progressSnapshot();

        $this->assertCount(1, $progress);
        $this->assertSame(62, $progress[0]->current);
        $this->assertSame(100, $progress[0]->total, 'The agent already made the share a percentage');
        $this->assertSame(
            [
                HilosBackupHistoryTable::PROGRESS_DETAIL_PHASE => 'archiving',
                HilosBackupHistoryTable::PROGRESS_DETAIL_REMAINING_SECONDS => 40,
                HilosBackupHistoryTable::PROGRESS_DETAIL_BACKUP_ID => 'b9',
                HilosBackupHistoryTable::PROGRESS_DETAIL_ENV => 'prod',
                HilosBackupHistoryTable::PROGRESS_DETAIL_SCOPE => 'full',
            ],
            $progress[0]->detail,
        );

        $live = $table->buildProgressForSourceEvent(
            SourceChange::rtUpdated(StateBackupRuntime::RT_ITEM, StateBackupRuntime::ID, []),
        );
        $this->assertNotNull($live);
        $this->assertSame($progress[0]->toArray(), $live->toArray());
    }

    public function testARunWithNothingToEstimateFromDrawsABarWithNoShare(): void
    {
        $table = $this->table(runtime: $this->runningRuntime([
            StateBackupRuntime::phase => 'dumping',
        ]));

        $progress = $table->progressSnapshot();

        $this->assertCount(1, $progress);
        $this->assertNull($progress[0]->total, 'No total is what says the work has no estimate at all');
        $this->assertSame(0, $progress[0]->current);
        $this->assertSame(
            [
                HilosBackupHistoryTable::PROGRESS_DETAIL_PHASE => 'dumping',
                HilosBackupHistoryTable::PROGRESS_DETAIL_BACKUP_ID => 'b9',
                HilosBackupHistoryTable::PROGRESS_DETAIL_ENV => 'prod',
                HilosBackupHistoryTable::PROGRESS_DETAIL_SCOPE => 'full',
            ],
            $progress[0]->detail,
            'A run with no estimate has no time left to name either',
        );
    }

    public function testAnOverrunKeepsItsIdentityAndNegativeRemainingTime(): void
    {
        $progress = $this->table(runtime: $this->runningRuntime([
            StateBackupRuntime::phase => 'publishing',
            StateBackupRuntime::percent => 99,
            StateBackupRuntime::remainingSeconds => -12,
        ]))->progressSnapshot();

        $this->assertCount(1, $progress);
        $this->assertSame(99, $progress[0]->current);
        $this->assertSame(100, $progress[0]->total);
        $this->assertFalse($progress[0]->ended);
        $this->assertSame([
            'phase' => 'publishing',
            'remainingSeconds' => -12,
            'backupId' => 'b9',
            'env' => 'prod',
            'scope' => 'full',
        ], $progress[0]->detail);
    }

    /**
     * @param ?string $backupId Known runtime backup id
     * @param ?string $scope Known runtime scope
     * @param ?string $env Known installation environment
     * @param array<string, string> $expected Detail containing only known identity fields
     */
    #[DataProvider('unknownIdentityFields')]
    public function testUnknownIdentityFieldsAreOmitted(?string $backupId, ?string $scope, ?string $env, array $expected): void
    {
        $table = $this->table(runtime: $this->runningRuntime([
            StateBackupRuntime::currentBackupId => $backupId,
            StateBackupRuntime::scope => $scope,
        ]), env: $env);

        $progress = $table->progressSnapshot();
        $this->assertCount(1, $progress);
        $this->assertSame($expected, $progress[0]->detail);
        $live = $table->buildProgressForSourceEvent(
            SourceChange::rtUpdated(StateBackupRuntime::RT_ITEM, StateBackupRuntime::ID, []),
        );
        $this->assertNotNull($live);
        $this->assertSame($progress[0]->toArray(), $live->toArray());
    }

    /**
     * @return array<string, array{?string, ?string, ?string, array<string, string>}> Independently unknown identity fields
     */
    public static function unknownIdentityFields(): array
    {
        return [
            'all unknown' => [null, null, null, []],
            'backup id only' => ['b9', null, null, ['backupId' => 'b9']],
            'environment only' => [null, null, 'prod', ['env' => 'prod']],
            'scope only' => [null, 'data', null, ['scope' => 'data']],
        ];
    }

    public function testAnEndedRunDropsItsIdentityEvenWhenRuntimeAndHistoryRetainIt(): void
    {
        $state = StateBackupRuntime::fromRow([
            StateBackupRuntime::running => true,
            StateBackupRuntime::currentBackupId => 'b9',
            StateBackupRuntime::scope => 'full',
        ]);
        $table = $this->table(
            histories: $this->historiesWith(BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b9',
            ]))),
            runtime: new BackupRuntime($state),
        );
        $this->assertSame('b9', $table->progressSnapshot()[0]->detail['backupId']);

        $state->running = false;

        $this->assertSame([], $table->progressSnapshot());
        $ended = $table->buildProgressForSourceEvent(
            SourceChange::rtUpdated(StateBackupRuntime::RT_ITEM, StateBackupRuntime::ID, []),
        );
        $this->assertNotNull($ended);
        $this->assertSame([
            'scope' => 'table',
            'progressKey' => self::PROGRESS_KEY,
            'current' => 0,
            'ended' => true,
        ], $ended->toArray());
        $this->assertSame([], $ended->detail);
    }

    public function testAnIdleSubsystemDeclaresNoBar(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow()),
        ));

        $this->assertSame([], $table->progressSnapshot());
    }

    public function testBrowserRowRidesSingleBackupSlot(): void
    {
        $table = $this->table();
        $row = new HilosBackupTableRow(
            rowKey: 'b1',
            createdAt: '2026-07-20T10:00:00+00:00',
            env: 'prod',
            scope: 'full',
            sizeBytes: 2048,
            durationSeconds: 7,
            keep: false,
            status: 'success',
            finished: true,
            failureReason: null,
            checksumState: BackupChecksumState::VERIFIED,
            verifiedAt: '2026-08-02T06:00:00+00:00',
            shipState: BackupShipState::SHIPPED,
            shippedAt: '2026-08-16T06:00:00+00:00',
            shipError: null,
        );

        $this->assertSame(
            [
                BrowserPageSignalData::rowKey => 'b1',
                BrowserPageSignalData::sources => [
                    'backup' => [
                        HilosBackupTableRow::rowKey => 'b1',
                        HilosBackupTableRow::createdAt => '2026-07-20T10:00:00+00:00',
                        HilosBackupTableRow::env => 'prod',
                        HilosBackupTableRow::scope => 'full',
                        HilosBackupTableRow::sizeBytes => 2048,
                        HilosBackupTableRow::durationSeconds => 7,
                        HilosBackupTableRow::keep => false,
                        HilosBackupTableRow::status => 'success',
                        HilosBackupTableRow::finished => true,
                        HilosBackupTableRow::failureReason => null,
                        HilosBackupTableRow::checksumState => 'verified',
                        HilosBackupTableRow::verifiedAt => '2026-08-02T06:00:00+00:00',
                        HilosBackupTableRow::shipState => 'shipped',
                        HilosBackupTableRow::shippedAt => '2026-08-16T06:00:00+00:00',
                        HilosBackupTableRow::shipError => null,
                        // An archive nobody restored says so in every restore field.
                        HilosBackupTableRow::restorePhase => null,
                        HilosBackupTableRow::restoreOutcome => null,
                        HilosBackupTableRow::restoreFinishedAt => null,
                        HilosBackupTableRow::restoreFailureReason => null,
                        HilosBackupTableRow::restoreDatabaseTouched => false,
                        HilosBackupTableRow::restoreMigrationDecision => null,
                        HilosBackupTableRow::restoreMigrationBehind => null,
                        HilosBackupTableRow::restoreMigrationNotice => null,
                        HilosBackupTableRow::holderNode => null,
                        HilosBackupTableRow::holderNodeName => null,
                        // A copy that left no journal archive month out names none.
                        HilosBackupTableRow::journalArchiveOmissions => [],
                    ],
                ],
            ],
            $table->browserRow($row),
        );
    }

    public function testTheRowSlotCarriesNoIdField(): void
    {
        $row = new HilosBackupTableRow(
            rowKey: 'b1',
            createdAt: '2026-07-20T10:00:00+00:00',
            env: 'prod',
            scope: 'full',
            sizeBytes: 2048,
            durationSeconds: 7,
            keep: false,
            status: 'success',
            finished: true,
            failureReason: null,
            checksumState: BackupChecksumState::VERIFIED,
            verifiedAt: '2026-08-02T06:00:00+00:00',
            shipState: BackupShipState::SHIPPED,
            shippedAt: '2026-08-16T06:00:00+00:00',
            shipError: null,
        );

        // The frontend normalizer ingests any slot payload bearing an `id` as an entity
        // fragment and replaces it with a reference, which strips every other field off the
        // row. The identity rides the fragment's rowKey instead.
        $this->assertArrayNotHasKey('id', $row->toArray());
        $this->assertSame('b1', $row->toArray()[HilosBackupTableRow::rowKey]);
    }

    public function testTheChecksumColumnShowsAllFourStates(): void
    {
        $states = [
            // No digest at all: the sidecar predates checksums, so there is nothing to check.
            'legacy' => [[], BackupChecksumState::NONE],
            // A digest exists but nobody has run a check against it yet.
            'fresh' => [[BackupHistory::sha256 => 'ab'], BackupChecksumState::PRESENT],
            'checked' => [
                [BackupHistory::sha256 => 'ab', BackupHistory::verifyOutcome => 'ok'],
                BackupChecksumState::VERIFIED,
            ],
            'broken' => [
                [BackupHistory::sha256 => 'ab', BackupHistory::verifyOutcome => 'mismatch'],
                BackupChecksumState::MISMATCH,
            ],
        ];

        foreach ($states as $id => [$extra, $expected]) {
            $table = $this->table(histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow([
                    BackupHistory::id => $id,
                    ...$extra,
                ])),
            ));

            $mutation = $table->buildMutationForSourceEvent(
                SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, $id, []),
            );

            $this->assertSame($expected, $mutation->row?->checksumState, "row {$id}");
        }
    }

    public function testWithNoDestinationEveryRowSaysItShipsNowhere(): void
    {
        // The column must never read "pending" on an installation that copies nothing: a copy
        // that is never coming would look like one that is merely late, forever.
        foreach (['never' => [], 'stamped' => [
            BackupHistory::shippedAt => '2026-08-16T06:00:00+00:00',
            BackupHistory::shipOutcome => 'ok',
        ]] as $id => $extra) {
            $table = $this->table(histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow([
                    BackupHistory::id => $id,
                    ...$extra,
                ])),
            ));

            $mutation = $table->buildMutationForSourceEvent(
                SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, $id, []),
            );

            $this->assertSame(BackupShipState::NONE, $mutation->row?->shipState, "row {$id}");
        }
    }

    public function testADestinationNothingCanShipToReadsTheSameAsNoDestination(): void
    {
        // An ssh destination with no pinned receiver parses perfectly and ships nothing: the
        // factory refuses to build a driver for it, so the agent never attempts a copy. Asking
        // only whether the value parsed would leave every row saying "pending" forever - the very
        // thing the column exists to prevent - so the table asks both questions the agent asks.
        $previous = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        putenv('BACKUP_SHIP_TARGET=ssh://backup@receiver.example/srv/backups');

        try {
            $this->assertSame(BackupShipState::NONE, $this->shipStateOfAnUnshippedRow());

            putenv('BACKUP_SHIP_SSH_KNOWN_HOSTS=/etc/hilos/known_hosts');
            $this->assertSame(BackupShipState::PENDING, $this->shipStateOfAnUnshippedRow());
        } finally {
            putenv('BACKUP_SHIP_TARGET');
            putenv('BACKUP_SHIP_SSH_KNOWN_HOSTS');
            Hilos::$env = $previous;
        }
    }

    public function testARunThatLeftNoArchiveIsNotWaitingForACopy(): void
    {
        // A failed run published nothing to send, and the planner only ever picks up a successful
        // row - so "pending" here would promise a transfer that is queued nowhere and never comes.
        // It is the same reading the Checksum column already gives that row.
        $previous = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        putenv('BACKUP_SHIP_TARGET=ssh://backup@receiver.example/srv/backups');
        putenv('BACKUP_SHIP_SSH_KNOWN_HOSTS=/etc/hilos/known_hosts');

        try {
            $this->assertSame(BackupShipState::PENDING, $this->shipStateOfAnUnshippedRow());
            $this->assertSame(BackupShipState::NONE, $this->shipStateOfAnUnshippedRow('error'));
        } finally {
            putenv('BACKUP_SHIP_TARGET');
            putenv('BACKUP_SHIP_SSH_KNOWN_HOSTS');
            Hilos::$env = $previous;
        }
    }

    /**
     * @param string $status Terminal status of the run that made the backup
     * @return ?BackupShipState Copy state a never-shipped row of that status is built with
     */
    private function shipStateOfAnUnshippedRow(string $status = 'success'): ?BackupShipState
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'owed',
                BackupHistory::status => $status,
            ])),
        ));

        return $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'owed', []),
        )->row?->shipState;
    }

    public function testAShippedRowCarriesItsInstantAndAFailedOneItsError(): void
    {
        // The two travel whatever the configured destination is: the state answers "should the
        // operator worry", these answer "when" and "why", and the row is where both are read.
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::shippedAt => '2026-08-16T06:00:00+00:00',
                BackupHistory::shipOutcome => 'failed',
                BackupHistory::shipError => 'ssh: connect timed out',
            ])),
        ));

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'b1', []),
        );

        $this->assertSame('2026-08-16T06:00:00.000000Z', $mutation->row?->shippedAt);
        $this->assertSame('ssh: connect timed out', $mutation->row?->shipError);
    }

    public function testACopyThatLeftJournalMonthsOutCarriesEachMonthWithItsReasonAndNothingElse(): void
    {
        $omissions = [
            [BackupJournalArchiveMonthOmission::month => '2026-03', BackupJournalArchiveMonthOmission::reason => 'missing'],
            [BackupJournalArchiveMonthOmission::month => '2026-07', BackupJournalArchiveMonthOmission::reason => 'damaged'],
        ];
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([BackupHistory::journalArchiveOmissions => $omissions])),
            BackupHistory::fromRow($this->historyRow([BackupHistory::id => 'b2'])),
        ));

        $incomplete = $this->storedRowOf($table, 'b1');
        $complete = $this->storedRowOf($table, 'b2');

        // The status stays the copy's own: the omissions ride beside it.
        $this->assertTrue($incomplete->finished);
        $this->assertSame('success', $incomplete->status);
        $this->assertSame($omissions, $incomplete->toArray()[HilosBackupTableRow::journalArchiveOmissions]);
        $this->assertSame([], $complete->toArray()[HilosBackupTableRow::journalArchiveOmissions]);
        $this->assertSame(
            $incomplete->toArray(),
            HilosBackupTableRow::fromArray($incomplete->toArray())->toArray(),
        );
    }

    public function testAViewerSeesTheJournalMonthsACopyLeftOut(): void
    {
        $omissions = [
            [BackupJournalArchiveMonthOmission::month => '2026-03', BackupJournalArchiveMonthOmission::reason => 'missing'],
        ];
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([BackupHistory::journalArchiveOmissions => $omissions])),
        ));

        $this->assertEquals(
            WireField::notPersonal(),
            $table->wireFields()[HilosBackupTableRow::journalArchiveOmissions],
        );
        $hidden = ViewerFields::hide(
            $this->storedRowOf($table, 'b1')->toArray(),
            $table->wireFields(),
            static fn(string $collection, string $field): bool => false,
        );
        $this->assertSame($omissions, $hidden[HilosBackupTableRow::journalArchiveOmissions]);
    }

    public function testAReachableRowNamesNoNodeAndAnOutOfReachOneNamesItsHolder(): void
    {
        $this->publishLogNode('m1', 'Archive', false);
        // The node is drawn only where it explains a refusal: a healthy cluster stamps every row
        // with the same node, and repeating it on each of them would be noise.
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'here',
                BackupHistory::nodeId => 'm2',
            ])),
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'there',
                BackupHistory::nodeId => 'm1',
                BackupHistory::reachable => false,
            ])),
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'unknown-holder',
                BackupHistory::nodeId => 'unknown',
                BackupHistory::reachable => false,
            ])),
        ));

        $here = $table->buildMutationForSourceEvent(SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'here', []));
        $there = $table->buildMutationForSourceEvent(SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'there', []));

        $this->assertNull($here->row?->holderNode);
        $this->assertSame('m1', $there->row?->holderNode);
        $this->assertNull($here->row?->holderNodeName);
        $this->assertSame('Archive', $there->row?->holderNodeName);
        $this->assertSame($there->row->toArray(), HilosBackupTableRow::fromArray($there->row->toArray())->toArray());
        $this->publishLogNode('m1', 'Renamed archive', false);
        $renamed = $table->buildMutationForSourceEvent(SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'there', []));
        $this->assertSame('Renamed archive', $renamed->row?->holderNodeName);
        $unknown = $table->buildMutationForSourceEvent(SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'unknown-holder', []));
        $this->assertSame('unknown', $unknown->row?->holderNode);
        $this->assertNull($unknown->row?->holderNodeName);
    }

    public function testAVerifiedRowCarriesWhenItWasChecked(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::sha256 => 'ab',
                BackupHistory::verifyOutcome => 'ok',
                BackupHistory::verifiedAt => '2026-08-02T06:00:00+00:00',
            ])),
        ));

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'b1', []),
        );

        $this->assertSame('2026-08-02T06:00:00.000000Z', $mutation->row?->verifiedAt);
        // The digest itself is not part of the row payload: the browser never needs it.
        $this->assertArrayNotHasKey(BackupHistory::sha256, $mutation->row?->toArray() ?? []);
    }

    public function testAVerifiedOutcomeWithoutADigestStillReadsAsNone(): void
    {
        // Defensive: an index row cannot honestly claim a check it has no digest for.
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'odd',
                BackupHistory::verifyOutcome => 'ok',
            ])),
        ));

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, 'odd', []),
        );

        $this->assertSame(BackupChecksumState::NONE, $mutation->row?->checksumState);
    }

    public function testAnUnmountedIndexLeavesAnEmptyWindowAndStillShowsTheRun(): void
    {
        // A project that never declared the BACKUP feature has no index to walk. Reaching for the
        // absent one is not a step on the way to an empty window, so no warning is raised getting
        // there - and the run in flight is reported all the same, the bar living outside the set.
        $table = $this->table(runtime: $this->runningRuntime());
        set_error_handler(static function (int $severity, string $message): bool {
            throw new RuntimeException("PHP raised: {$message}");
        });

        try {
            $snapshot = $table->getFullSnapshot();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $snapshot->rows);
        $this->assertCount(1, $table->progressSnapshot());
    }

    public function testARestoreUpdatesTheRowOfTheArchiveItReplays(): void
    {
        $table = $this->table(
            histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow()),
                BackupHistory::fromRow($this->historyRow([
                    BackupHistory::id => 'b2',
                ])),
            ),
            restore: $this->restoreRuntime('b2'),
        );

        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(StateRestoreRuntime::RT_ITEM, StateRestoreRuntime::ID, []),
        );

        $this->assertNotNull($mutation);
        $this->assertSame(TableMutationType::Update, $mutation->type);
        $this->assertSame('b2', $mutation->rowKey, 'Only the archive being replayed moves');
        $this->assertSame('importing', $mutation->row?->restorePhase);
    }

    public function testARestoreOfAnArchiveTheIndexDoesNotCarryMovesNothing(): void
    {
        $table = $this->table(
            histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow()),
            ),
            restore: $this->restoreRuntime('gone'),
        );

        $this->assertNull($table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(StateRestoreRuntime::RT_ITEM, StateRestoreRuntime::ID, []),
        ));
    }

    public function testAnIdleRestoreRowMovesNothing(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow()),
        ));

        $this->assertNull($table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(StateRestoreRuntime::RT_ITEM, StateRestoreRuntime::ID, []),
        ));
    }

    public function testTheRestoredArchiveCarriesTheOutcomeAndTheRestIsBlank(): void
    {
        $table = $this->table(
            histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow()),
                BackupHistory::fromRow($this->historyRow([
                    BackupHistory::id => 'b2',
                ])),
            ),
            restore: $this->restoreRuntime('b2', [
                StateRestoreRuntime::running => false,
                StateRestoreRuntime::phase => 'failed',
                StateRestoreRuntime::outcome => 'error',
                StateRestoreRuntime::finishedAt => '2026-08-15T10:34:00+00:00',
                StateRestoreRuntime::failureReason => 'import failed',
                StateRestoreRuntime::databaseTouched => true,
            ]),
        );

        $rows = [];
        foreach ($table->getFullSnapshot()->rows as $row) {
            $this->assertInstanceOf(HilosBackupTableRow::class, $row);
            $rows[$row->requireRowKey()] = $row;
        }

        $this->assertSame('error', $rows['b2']->restoreOutcome);
        $this->assertSame('2026-08-15T10:34:00.000000Z', $rows['b2']->restoreFinishedAt);
        $this->assertSame('import failed', $rows['b2']->restoreFailureReason);
        $this->assertTrue($rows['b2']->restoreDatabaseTouched);

        // The runtime row is a singleton about the LAST run; a neighbour must not read as
        // restored just because it shares the list with the archive that was.
        $this->assertNull($rows['b1']->restoreOutcome);
        $this->assertNull($rows['b1']->restorePhase);
        $this->assertFalse($rows['b1']->restoreDatabaseTouched);
    }

    public function testASucceededRestoreDoesNotReportADamagedDatabase(): void
    {
        // The runtime flag is true after every restore that got past its first destructive
        // step, and a successful one always does. On the row the field answers whether damage
        // was left behind, so a success has to read as false - otherwise the outcome modal
        // warns about a half-replaced database on every restore that worked.
        $table = $this->table(
            histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow()),
            ),
            restore: $this->restoreRuntime('b1', [
                StateRestoreRuntime::running => false,
                StateRestoreRuntime::phase => 'succeeded',
                StateRestoreRuntime::outcome => 'success',
                StateRestoreRuntime::finishedAt => '2026-08-15T10:34:00+00:00',
                StateRestoreRuntime::databaseTouched => true,
            ]),
        );

        $rows = [];
        foreach ($table->getFullSnapshot()->rows as $row) {
            $this->assertInstanceOf(HilosBackupTableRow::class, $row);
            $rows[$row->requireRowKey()] = $row;
        }

        $this->assertSame('success', $rows['b1']->restoreOutcome);
        $this->assertFalse($rows['b1']->restoreDatabaseTouched);
    }

    public function testAnArchiveAheadOfThisCodeIsMarkedIncompatibleAndSaysWhy(): void
    {
        $this->listCodeMigrations(1, 40);

        $row = $this->rowOfArchiveAtLevel('b1', 44);

        $this->assertSame('refuse', $row->restoreMigrationDecision);
        $this->assertNull($row->restoreMigrationBehind, 'An archive ahead of the code is not behind it');
        $this->assertSame(
            'connection 0: archive at migration 44, code expects 40 (4 ahead); there is no downgrade path',
            $row->restoreMigrationNotice,
        );
    }

    public function testAnArchiveBehindThisCodeCarriesTheMigrationsItWillApply(): void
    {
        $this->listCodeMigrations(1, 40);

        $row = $this->rowOfArchiveAtLevel('b1', 32);

        $this->assertSame('allow', $row->restoreMigrationDecision);
        $this->assertSame(8, $row->restoreMigrationBehind);
        $this->assertSame(
            'connection 0: archive at migration 32, code expects 40; 8 migration(s) will be applied after the import',
            $row->restoreMigrationNotice,
        );
    }

    public function testAnArchiveAtThisCodesLevelHasNothingToSay(): void
    {
        $this->listCodeMigrations(1, 40);

        $row = $this->rowOfArchiveAtLevel('b1', 40);

        $this->assertSame('allow', $row->restoreMigrationDecision);
        $this->assertNull($row->restoreMigrationBehind);
        $this->assertNull($row->restoreMigrationNotice, 'A matching archive shows no badge and opens no notice');
    }

    public function testEachConnectionGetsItsOwnLineInTheNotice(): void
    {
        $this->listCodeMigrations(1, 40);
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::connections => [
                    [
                        BackupConnectionMeta::index => 0,
                        BackupConnectionMeta::database => 'primary',
                        BackupConnectionMeta::migrationIndex => 32,
                    ],
                    [
                        BackupConnectionMeta::index => 1,
                        BackupConnectionMeta::database => 'secondary',
                        BackupConnectionMeta::migrationIndex => null,
                    ],
                ],
            ])),
        ));

        $row = $this->storedRowOf($table, 'b1');

        // Newline and not '; ': the semicolon already lives inside the refusal sentence, so
        // splitting on it would cut a line in half.
        $this->assertSame(
            [
                'connection 0: archive at migration 32, code expects 40;'
                . ' 8 migration(s) will be applied after the import',
                'connection 1: archive records no migration level (sidecar predates the field);'
                . ' restoring without the compatibility check',
            ],
            explode("\n", (string)$row->restoreMigrationNotice),
        );
    }

    public function testTheScopeFilterNarrowsTheListToOneScope(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $keys = $this->windowKeys($table, new TableQueryDTO(filter: [HilosBackupHistoryTable::FILTER_SCOPE => 'full']));

        $this->assertSame(['b1', 'b3'], $keys);
    }

    public function testAnArchiveOfTheFilteredSetIsInIt(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $this->assertTrue($table->containsRow('b3', new TableQueryDTO(filter: [HilosBackupHistoryTable::FILTER_SCOPE => 'full'])));
    }

    public function testAnArchiveTheFilterLeavesOutIsNotInTheSet(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $this->assertFalse($table->containsRow('b2', new TableQueryDTO(filter: [HilosBackupHistoryTable::FILTER_SCOPE => 'full'])));
    }

    public function testThePeriodKeepsBothOfItsDaysWhole(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $keys = $this->windowKeys($table, new TableQueryDTO(filter: [
            HilosBackupHistoryTable::FILTER_FROM => '2026-07-21',
            HilosBackupHistoryTable::FILTER_TO => '2026-07-22',
        ]));

        $this->assertSame(['b2', 'b3'], $keys, 'A copy taken late on the last day of the period is inside it');
    }

    /**
     * @param array<string, mixed> $filter Period condition carried by both the window and the bulk target
     * @param list<string> $moments UTC archive moments in chronological order
     * @param list<string> $expectedKeys Archives whose local day is in the period
     */
    #[DataProvider('periodCases')]
    public function testTheLocalPeriodDescribesTheSameSetOnEveryRead(array $filter, array $moments, array $expectedKeys): void
    {
        $previousZone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Honolulu');
        try {
            $this->assertSame('timeZone', HilosBackupHistoryTable::FILTER_TIME_ZONE);
            $histories = [];
            foreach ($moments as $index => $moment) {
                $histories[] = BackupHistory::fromRow($this->historyRow([
                    BackupHistory::id => 'b' . ($index + 1),
                    BackupHistory::createdAt => $moment,
                    BackupHistory::scope => 'full',
                ]));
            }
            $table = $this->table(histories: $this->historiesWith(...$histories));
            $query = new TableQueryDTO(filter: $filter);
            $snapshot = $table->getPage($query);

            $this->assertSame($expectedKeys, array_map(
                static fn(HilosBackupTableRow $row): int|string => $row->requireRowKey(),
                $snapshot->rows,
            ));
            $this->assertSame(count($expectedKeys), $snapshot->totalCount);
            foreach ($moments as $index => $moment) {
                $id = 'b' . ($index + 1);
                $expectedMembership = in_array($id, $expectedKeys, true);
                $this->assertSame($expectedMembership, $table->containsRow($id, $query), $id);

                $mutation = $table->buildMutationForSourceEvent(
                    SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, $id, []),
                );
                $this->assertNotNull($mutation);
                $this->assertSame($moment, $mutation->row?->createdAt, 'The row keeps its UTC moment');
                $this->assertSame($expectedMembership, $table->containsRow($mutation->rowKey, $query));
            }

            $facets = $table->facetCounts($query, [HilosBackupHistoryTable::FILTER_SCOPE => ['full', 'schema-only']]);
            $this->assertNotNull($facets);
            $scope = $facets[HilosBackupHistoryTable::FILTER_SCOPE];
            $this->assertSame(count($expectedKeys), $scope[TableConstants::FACET_KEY_ANY]->count);
            $this->assertTrue($scope[TableConstants::FACET_KEY_ANY]->exact);
            $this->assertSame(count($expectedKeys), $scope[TableConstants::FACET_KEY_OPTIONS]['full']->count);
            $this->assertSame(0, $scope[TableConstants::FACET_KEY_OPTIONS]['schema-only']->count);

            $target = BackupBulkDeleteActionDTO::fromArray([
                TableConstants::PAYLOAD_KEY_TABLE_KEY => HilosBackupHistoryTable::TABLE,
                SignalPayloadConstants::FIELD_FILTER => $filter,
            ]);
            $target = BackupBulkDeleteActionDTO::fromArray($target->toArray());
            $this->assertNull($target->rowKeys);
            $this->assertSame($filter, $target->filter);
            $this->assertSame($expectedKeys, $this->windowKeys($table, new TableQueryDTO(filter: $target->filter)));
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, list<string>}> Periods and their exact archive sets
     */
    public static function periodCases(): iterable
    {
        $utc = [
            '2026-07-19T23:59:59.999999Z',
            '2026-07-20T00:00:00.000000Z',
            '2026-07-20T23:59:59.999999Z',
            '2026-07-21T00:00:00.000000Z',
        ];
        $warsaw = [
            '2026-07-19T21:59:59.999999Z',
            '2026-07-19T22:00:00.000000Z',
            '2026-07-20T21:59:59.999999Z',
            '2026-07-20T22:00:00.000000Z',
        ];
        $losAngeles = [
            '2026-07-20T06:59:59.999999Z',
            '2026-07-20T07:00:00.000000Z',
            '2026-07-21T06:59:59.999999Z',
            '2026-07-21T07:00:00.000000Z',
        ];
        foreach (['UTC' => $utc, 'Europe/Warsaw' => $warsaw, 'America/Los_Angeles' => $losAngeles] as $zone => $moments) {
            yield $zone . ' inclusive day' => [[
                'timeZone' => $zone,
                HilosBackupHistoryTable::FILTER_FROM => '2026-07-20',
                HilosBackupHistoryTable::FILTER_TO => '2026-07-20',
            ], $moments, ['b2', 'b3']];
            yield $zone . ' lower bound alone' => [[
                'timeZone' => $zone,
                HilosBackupHistoryTable::FILTER_FROM => '2026-07-20',
            ], $moments, ['b2', 'b3', 'b4']];
            yield $zone . ' upper bound alone' => [[
                'timeZone' => $zone,
                HilosBackupHistoryTable::FILTER_TO => '2026-07-20',
            ], $moments, ['b1', 'b2', 'b3']];
            yield $zone . ' reversed period' => [[
                'timeZone' => $zone,
                HilosBackupHistoryTable::FILTER_FROM => '2026-07-21',
                HilosBackupHistoryTable::FILTER_TO => '2026-07-20',
            ], $moments, []];
        }
        yield 'absent zone keeps UTC' => [[
            HilosBackupHistoryTable::FILTER_FROM => '2026-07-20',
            HilosBackupHistoryTable::FILTER_TO => '2026-07-20',
        ], $utc, ['b2', 'b3']];
        yield 'default window' => [[], $utc, ['b1', 'b2', 'b3', 'b4']];
        yield 'cleared bounds' => [[
            'timeZone' => 'Europe/Warsaw',
            HilosBackupHistoryTable::FILTER_FROM => '',
            HilosBackupHistoryTable::FILTER_TO => null,
        ], $warsaw, ['b1', 'b2', 'b3', 'b4']];
        yield 'leap day' => [[
            'timeZone' => 'UTC',
            HilosBackupHistoryTable::FILTER_FROM => '2024-02-29',
            HilosBackupHistoryTable::FILTER_TO => '2024-02-29',
        ], ['2024-02-29T12:00:00.000000Z'], ['b1']];
        yield 'Warsaw spring day has 23 hours' => [[
            'timeZone' => 'Europe/Warsaw',
            HilosBackupHistoryTable::FILTER_FROM => '2026-03-29',
            HilosBackupHistoryTable::FILTER_TO => '2026-03-29',
        ], [
            '2026-03-28T22:59:59.999999Z',
            '2026-03-28T23:00:00.000000Z',
            '2026-03-29T00:59:59.999999Z',
            '2026-03-29T01:00:00.000000Z',
            '2026-03-29T21:59:59.999999Z',
            '2026-03-29T22:00:00.000000Z',
        ], ['b2', 'b3', 'b4', 'b5']];
        yield 'Warsaw autumn day has 25 hours and two 02:30s' => [[
            'timeZone' => 'Europe/Warsaw',
            HilosBackupHistoryTable::FILTER_FROM => '2026-10-25',
            HilosBackupHistoryTable::FILTER_TO => '2026-10-25',
        ], [
            '2026-10-24T21:59:59.999999Z',
            '2026-10-24T22:00:00.000000Z',
            '2026-10-25T00:30:00.000000Z',
            '2026-10-25T01:30:00.000000Z',
            '2026-10-25T22:59:59.999999Z',
            '2026-10-25T23:00:00.000000Z',
        ], ['b2', 'b3', 'b4', 'b5']];
        yield 'Los Angeles spring day has 23 hours' => [[
            'timeZone' => 'America/Los_Angeles',
            HilosBackupHistoryTable::FILTER_FROM => '2026-03-08',
            HilosBackupHistoryTable::FILTER_TO => '2026-03-08',
        ], [
            '2026-03-08T07:59:59.999999Z',
            '2026-03-08T08:00:00.000000Z',
            '2026-03-08T09:59:59.999999Z',
            '2026-03-08T10:00:00.000000Z',
            '2026-03-09T06:59:59.999999Z',
            '2026-03-09T07:00:00.000000Z',
        ], ['b2', 'b3', 'b4', 'b5']];
        yield 'Los Angeles autumn day has 25 hours and two 01:30s' => [[
            'timeZone' => 'America/Los_Angeles',
            HilosBackupHistoryTable::FILTER_FROM => '2026-11-01',
            HilosBackupHistoryTable::FILTER_TO => '2026-11-01',
        ], [
            '2026-11-01T06:59:59.999999Z',
            '2026-11-01T07:00:00.000000Z',
            '2026-11-01T08:30:00.000000Z',
            '2026-11-01T09:30:00.000000Z',
            '2026-11-02T07:59:59.999999Z',
            '2026-11-02T08:00:00.000000Z',
        ], ['b2', 'b3', 'b4', 'b5']];
    }

    /**
     * @param array<string, mixed> $filter Invalid zone or bound, even with no rows to filter
     * @param string $reason Exact domain refusal
     */
    #[DataProvider('invalidPeriodCases')]
    public function testEveryPeriodReadRefusesMalformedInput(array $filter, string $reason): void
    {
        $table = $this->table();
        $query = new TableQueryDTO(filter: $filter);
        $target = BackupBulkDeleteActionDTO::fromArray([
            TableConstants::PAYLOAD_KEY_TABLE_KEY => HilosBackupHistoryTable::TABLE,
            SignalPayloadConstants::FIELD_FILTER => $filter,
        ]);
        foreach ([
            fn() => $table->getPage($query),
            fn() => $table->containsRow('missing', $query),
            fn() => $table->facetCounts($query, [HilosBackupHistoryTable::FILTER_SCOPE => ['full']]),
            fn() => $table->getPage(new TableQueryDTO(filter: $target->filter)),
        ] as $read) {
            try {
                $read();
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($reason, $exception->getMessage());
                continue;
            }
            $this->fail('The period read must refuse malformed input even when the set is empty');
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}> Malformed periods and their exact refusal words
     */
    public static function invalidPeriodCases(): iterable
    {
        foreach ([null, '', ' UTC', 'UTC ', '+02:00', '-0500', 'Europe/Unknown', 'europe/warsaw', 0, 1.5, false, []] as $index => $zone) {
            yield 'invalid zone ' . $index => [
                ['timeZone' => $zone],
                'Choose a valid time zone for the backup period.',
            ];
        }
        foreach ([HilosBackupHistoryTable::FILTER_FROM, HilosBackupHistoryTable::FILTER_TO] as $bound) {
            foreach ([
                '2026-02-29', '2026-02-30', '2026-13-01', '2026-00-01', '2026-01-00', '2026-04-31', '0000-01-01',
                '2026-7-20', '2026-07-2', '2026-07-20T00:00:00Z', '2026-07-20extra', ' 2026-07-20', '2026-07-20 ',
                ' ', "2026-07-20\n", 20260720, 1.5, false, [],
            ] as $index => $day) {
                yield $bound . ' invalid date ' . $index => [
                    [$bound => $day],
                    'Choose a valid date for the backup period.',
                ];
            }
        }
    }

    public function testTheRepeatedLocalHourStillSortsByTheUtcMoment(): void
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'earlier',
                BackupHistory::createdAt => '2026-10-25T00:50:00Z',
            ])),
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'later',
                BackupHistory::createdAt => '2026-10-25T01:10:00Z',
            ])),
        ));
        $filter = [
            HilosBackupHistoryTable::FILTER_TIME_ZONE => 'Europe/Warsaw',
            HilosBackupHistoryTable::FILTER_FROM => '2026-10-25',
            HilosBackupHistoryTable::FILTER_TO => '2026-10-25',
        ];

        $this->assertSame(['later', 'earlier'], $this->windowKeys($table, new TableQueryDTO(
            sort: $table->defaultSort(),
            filter: $filter,
        )));
        $this->assertSame(['earlier', 'later'], $this->windowKeys($table, new TableQueryDTO(
            sort: TableSortOrderDTO::of(new TableSortDTO(HilosBackupTableRow::createdAt, TableConstants::ORDER_ASC)),
            filter: $filter,
        )));
    }

    public function testTheScopeCountsAreTheTotalsTheirWindowsWouldShow(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $facets = $table->facetCounts(
            new TableQueryDTO(filter: [HilosBackupHistoryTable::FILTER_FROM => '2026-07-21']),
            [
                HilosBackupHistoryTable::FILTER_SCOPE => ['full', 'schema-only'],
                HilosBackupHistoryTable::FILTER_FROM => ['2026-07-20'],
            ],
        );

        $this->assertNotNull($facets);
        $this->assertSame([HilosBackupHistoryTable::FILTER_SCOPE], array_keys($facets), 'A period has no options to count');
        $scope = $facets[HilosBackupHistoryTable::FILTER_SCOPE];
        $this->assertSame(2, $scope[TableConstants::FACET_KEY_ANY]->count);
        $this->assertSame(1, $scope[TableConstants::FACET_KEY_OPTIONS]['full']->count);
        $this->assertSame(1, $scope[TableConstants::FACET_KEY_OPTIONS]['schema-only']->count);
    }

    public function testADeclaredOrderOfTwoColumnsIsServed(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $keys = $this->windowKeys($table, new TableQueryDTO(sort: TableSortOrderDTO::of(
            new TableSortDTO(HilosBackupTableRow::scope),
            new TableSortDTO(HilosBackupTableRow::createdAt, TableConstants::ORDER_DESC),
        )));

        $this->assertSame(['b3', 'b1', 'b2'], $keys, 'Scope first, and the newest copy of a scope on top');
    }

    public function testAnOrderOfTwoColumnsNobodyDeclaredIsDropped(): void
    {
        $table = $this->table(histories: $this->threeArchives());

        $keys = $this->windowKeys($table, new TableQueryDTO(sort: TableSortOrderDTO::of(
            new TableSortDTO(HilosBackupTableRow::env),
            new TableSortDTO(HilosBackupTableRow::createdAt, TableConstants::ORDER_DESC),
        )));

        $this->assertSame(['b1', 'b2', 'b3'], $keys, 'An order the list does not offer leaves the index in the order it walks');
    }

    /**
     * Binds an index of three archives: two full copies a day and a half apart, a schema-only one between them.
     *
     * @return BackupHistories Stored backup index view, walked b1, b2, b3
     */
    private function threeArchives(): BackupHistories
    {
        return $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b1',
                BackupHistory::createdAt => '2026-07-20T10:00:00+00:00',
                BackupHistory::scope => 'full',
            ])),
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b2',
                BackupHistory::createdAt => '2026-07-21T09:00:00+00:00',
                BackupHistory::scope => 'schema-only',
            ])),
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => 'b3',
                BackupHistory::createdAt => '2026-07-22T23:30:00+00:00',
                BackupHistory::scope => 'full',
            ])),
        );
    }

    /**
     * Runs one window and names its rows by key.
     *
     * @param HilosBackupHistoryTable $table Table bound to the fixture index
     * @param TableQueryDTO $query Window query
     * @return list<int|string> Row keys of that window, in display order
     */
    private function windowKeys(HilosBackupHistoryTable $table, TableQueryDTO $query): array
    {
        return array_map(
            static fn(HilosBackupTableRow $row): int|string => $row->requireRowKey(),
            $table->getPage($query)->rows,
        );
    }

    /**
     * Builds the stored row of an archive whose single connection recorded one level.
     *
     * @param string $id Archive id
     * @param ?int $migrationIndex Level the archive recorded; null when its sidecar predates the field
     * @return HilosBackupTableRow Stored backup row
     */
    private function rowOfArchiveAtLevel(string $id, ?int $migrationIndex): HilosBackupTableRow
    {
        $table = $this->table(histories: $this->historiesWith(
            BackupHistory::fromRow($this->historyRow([
                BackupHistory::id => $id,
                BackupHistory::connections => [
                    [
                        BackupConnectionMeta::index => 0,
                        BackupConnectionMeta::database => 'primary',
                        BackupConnectionMeta::migrationIndex => $migrationIndex,
                    ],
                ],
            ])),
        ));

        return $this->storedRowOf($table, $id);
    }

    /**
     * Pulls one stored archive's row out of the table the way a source change builds it.
     *
     * @param HilosBackupHistoryTable $table Table bound to the fixture index
     * @param string $id Archive id
     * @return HilosBackupTableRow Stored backup row
     */
    private function storedRowOf(HilosBackupHistoryTable $table, string $id): HilosBackupTableRow
    {
        $mutation = $table->buildMutationForSourceEvent(
            SourceChange::rtUpdated(BackupHistory::RT_COLLECTION, $id, []),
        );
        $row = $mutation?->row;
        $this->assertInstanceOf(HilosBackupTableRow::class, $row);

        return $row;
    }

    /**
     * Gives this code a migration level by writing the up-files the gate counts.
     *
     * @param int ...$indices Migration indices the code lists
     */
    private function listCodeMigrations(int ...$indices): void
    {
        $trackDir = $this->migrationRoot . '/' . self::MIGRATION_TRACK;
        if (!is_dir($trackDir)) {
            mkdir($trackDir, 0700, true);
        }
        foreach ($indices as $index) {
            file_put_contents($trackDir . '/' . $index . '_up.sql', "-- fixture\n");
        }
    }

    /**
     * Recursively removes a fixture tree (best effort).
     *
     * @param string $path Directory path
     */
    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }
        rmdir($path);
    }

    /**
     * Builds a restore runtime singleton fixture naming one archive.
     *
     * @param string $backupId Archive the restore names
     * @param array<string, mixed> $overrides Fields replacing the mid-run default
     * @return RestoreRuntime Restore runtime singleton, seen the way the table sees it
     */
    private function restoreRuntime(string $backupId, array $overrides = []): RestoreRuntime
    {
        $state = StateRestoreRuntime::fromRow($overrides + [
            StateRestoreRuntime::running => true,
            StateRestoreRuntime::backupId => $backupId,
            StateRestoreRuntime::scope => 'full',
            StateRestoreRuntime::phase => 'importing',
            StateRestoreRuntime::startedAt => '2026-08-15T10:30:00+00:00',
            StateRestoreRuntime::rehydrateComplete => false,
            StateRestoreRuntime::rehydrateProblems => [],
            StateRestoreRuntime::databaseTouched => false,
        ]);

        return new RestoreRuntime($state);
    }

    /**
     * Builds a backup index the way the table reads one: a view over a seeded state collection.
     *
     * The fixture builds the backing rows because that is what the index is made of; the table
     * itself only ever sees the view, so that is what the seam hands it.
     *
     * @param BackupHistory ...$rows Stored backup index rows
     * @return BackupHistories Seeded backup index view
     */
    private function historiesWith(BackupHistory ...$rows): BackupHistories
    {
        $state = StateBackupHistories::init();
        foreach ($rows as $row) {
            $state->add($row);
        }

        $histories = BackupHistories::init();
        $histories->setStateCollection($state);
        $histories->setCollectionName(BackupHistory::RT_COLLECTION);

        return $histories;
    }

    /**
     * Builds a running backup runtime singleton fixture.
     *
     * @param array<string, mixed> $overrides Fields replacing the mid-run default
     * @return BackupRuntime Running backup runtime singleton, seen the way the table sees it
     */
    private function runningRuntime(array $overrides = []): BackupRuntime
    {
        $state = StateBackupRuntime::fromRow($overrides + [
            StateBackupRuntime::running => true,
            StateBackupRuntime::currentBackupId => 'b9',
            StateBackupRuntime::scope => 'full',
            StateBackupRuntime::startedAt => '2026-07-20T11:00:00+00:00',
        ]);

        return new BackupRuntime($state);
    }

    /**
     * A stored backup row in the shape the runtime index holds one.
     *
     * @param array<string, mixed> $overrides Fields this row differs in
     * @return array<string, mixed> Runtime row carrying every field it cannot be read without
     */
    private function historyRow(array $overrides = []): array
    {
        return $overrides + [
            BackupHistory::id => 'b1',
            BackupHistory::createdAt => '2026-07-20T10:00:00+00:00',
            BackupHistory::env => 'prod',
            BackupHistory::status => 'success',
            BackupHistory::connections => [],
            BackupHistory::sizeBytes => 0,
            BackupHistory::durationSeconds => 0,
            BackupHistory::keep => false,
            BackupHistory::dumpBytes => 0,
            BackupHistory::restoreDurationSeconds => 0,
            BackupHistory::journalArchiveOmissions => [],
            BackupHistory::reachable => true,
        ];
    }

    public function testAViewerReceivesEveryRowFieldExceptTheThreeRefusalTexts(): void
    {
        $table = $this->table(
            histories: $this->historiesWith(
                BackupHistory::fromRow($this->historyRow()),
                BackupHistory::fromRow($this->historyRow([
                    BackupHistory::id => 'b2',
                    BackupHistory::status => 'error',
                    BackupHistory::failureReason => 'pg_dump failed',
                    BackupHistory::shipOutcome => 'failed',
                    BackupHistory::shipError => 'ssh: connect timed out',
                ])),
            ),
            restore: $this->restoreRuntime('b2', [
                StateRestoreRuntime::running => false,
                StateRestoreRuntime::phase => 'failed',
                StateRestoreRuntime::outcome => 'error',
                StateRestoreRuntime::finishedAt => '2026-08-15T10:34:00+00:00',
                StateRestoreRuntime::failureReason => 'import failed',
                StateRestoreRuntime::databaseTouched => true,
            ]),
        );

        $refusalFields = [
            HilosBackupTableRow::failureReason => true,
            HilosBackupTableRow::shipError => true,
            HilosBackupTableRow::restoreFailureReason => true,
        ];
        $rows = $table->getFullSnapshot()->rows;
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertInstanceOf(HilosBackupTableRow::class, $row);
            $wire = $row->toArray();
            $hidden = ViewerFields::hide(
                $wire,
                $table->wireFields(),
                static fn(string $collection, string $field): bool => false,
            );
            $this->assertTrue(HiddenValue::isMark($hidden[HilosBackupTableRow::failureReason]));
            $this->assertTrue(HiddenValue::isMark($hidden[HilosBackupTableRow::shipError]));
            $this->assertTrue(HiddenValue::isMark($hidden[HilosBackupTableRow::restoreFailureReason]));
            $this->assertSame(
                array_diff_key($wire, $refusalFields),
                array_diff_key($hidden, $refusalFields),
            );
        }
    }

    public function testAViewerReceivesEveryDeclaredProgressDetailField(): void
    {
        $table = $this->table(runtime: $this->runningRuntime([
            StateBackupRuntime::phase => 'archiving',
            StateBackupRuntime::phaseStartedAt => '2026-07-20T11:02:00+00:00',
            StateBackupRuntime::estimatedSeconds => 300,
            StateBackupRuntime::percent => 62,
            StateBackupRuntime::remainingSeconds => 40,
        ]));

        $progress = $table->progressSnapshot();

        $this->assertCount(1, $progress);
        $expected = [
            'phase' => 'archiving',
            'remainingSeconds' => 40,
            'backupId' => 'b9',
            'env' => 'prod',
            'scope' => 'full',
        ];
        $this->assertEquals([
            'phase' => WireField::notPersonal(),
            'remainingSeconds' => WireField::notPersonal(),
            'backupId' => WireField::notPersonal(),
            'env' => WireField::notPersonal(),
            'scope' => WireField::notPersonal(),
        ], $table->progressDetailFields());
        $this->assertSame($expected, $progress[0]->detail);
        $this->assertSame(
            $expected,
            ViewerFields::hide(
                $progress[0]->detail,
                $table->progressDetailFields(),
                static fn(string $collection, string $field): bool => false,
            ),
        );
    }

    /**
     * @param string|EnvException|null $source Environment value, failed read, or absent accessor
     * @param ?string $expected Known non-empty environment or null
     */
    #[DataProvider('environmentSources')]
    public function testCurrentEnvironmentUsesTheCatalogAndOmitsUnknownValues(string|EnvException|null $source, ?string $expected): void
    {
        $previous = Hilos::$env;
        Hilos::$env = $source === null ? null : new class($source) extends EnvAccessor {
            /**
             * @param string|EnvException $source Fixed value or read failure
             */
            public function __construct(private readonly string|EnvException $source)
            {
                parent::__construct(EnvCatalogStub::class);
            }

            /**
             * @param string $key Catalog key being read
             * @return mixed Fixed installation environment
             */
            public function effectiveValueFor(string $key): mixed
            {
                TestCase::assertSame(EnvConstants::APP_ENV->name, $key);
                if ($this->source instanceof EnvException) {
                    throw $this->source;
                }

                return $this->source;
            }
        };

        try {
            $table = new class extends HilosBackupHistoryTable {
                /**
                 * @return ?string Framework environment read exposed for the test
                 */
                public function currentEnv(): ?string
                {
                    return parent::currentEnv();
                }
            };

            $this->assertSame($expected, $table->currentEnv());
        } finally {
            Hilos::$env = $previous;
        }
    }

    /**
     * @return array<string, array{string|EnvException|null, ?string}> Known and unavailable installation environments
     */
    public static function environmentSources(): array
    {
        return [
            'known' => ['prod', 'prod'],
            'empty' => ['', null],
            'unmounted' => [null, null],
            'failed read' => [new EnvException('Environment unavailable'), null],
        ];
    }

    /**
     * Builds a backup table bound to in-memory runtime sources.
     *
     * @param ?BackupHistories $histories Stored backup index view, or null when unmounted
     * @param ?BackupRuntime $runtime In-progress runtime singleton, or null when idle
     * @param ?RestoreRuntime $restore Restore runtime singleton, or null when idle
     * @param ?string $env Known installation environment, or null when unknown
     * @return HilosBackupHistoryTable Table over the bound sources
     */
    private function table(
        ?BackupHistories $histories = null,
        ?BackupRuntime $runtime = null,
        ?RestoreRuntime $restore = null,
        ?string $env = 'prod',
    ): HilosBackupHistoryTable {
        return new class($histories, $runtime, $restore, $env) extends HilosBackupHistoryTable {
            /**
             * @param ?BackupHistories $historiesFixture Stored archive index
             * @param ?BackupRuntime $runtimeFixture Current backup run
             * @param ?RestoreRuntime $restoreFixture Current restore
             * @param ?string $envFixture Known installation environment
             */
            public function __construct(
                private readonly ?BackupHistories $historiesFixture,
                private readonly ?BackupRuntime $runtimeFixture,
                private readonly ?RestoreRuntime $restoreFixture,
                private readonly ?string $envFixture,
            ) {
                parent::__construct();
            }

            /**
             * @return ?string Fixed installation environment, or null when unknown
             */
            protected function currentEnv(): ?string
            {
                return $this->envFixture;
            }

            protected function histories(): ?BackupHistories
            {
                return $this->historiesFixture;
            }

            protected function runtimeView(): ?BackupRuntime
            {
                return $this->runtimeFixture;
            }

            protected function restoreRuntimeView(): ?RestoreRuntime
            {
                return $this->restoreFixture;
            }
        };
    }
}
