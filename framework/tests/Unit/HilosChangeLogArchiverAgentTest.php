<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use DateTimeImmutable;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupJournalSnapshotOutcome;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Actions\Item\ChangeLogBatchActions;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBusy;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverReturnMonthSignalData;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverSendBackMonthSignalData;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseConnectionPolicy;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Collection\ChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Files\ContentHash;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

final class HilosChangeLogArchiverAgentTest extends TestCase
{
    private const string MONTH = '2001-03';
    private const string TRANSFER_LIST = 'archive change log: list interrupted months';
    private const string DUE_LIST = 'archive change log: list due months';
    private const string RETURN_SCAN = 'return change log: verify';
    private const string RETURN_LIST = 'return change log: list unfinished months';
    private const string RETURN_MONTH = 'return change log ' . self::MONTH . ': verify';
    private const string CLEANUP_FAILURE = 'Cannot clean up unpublished change log return portions: Not connected to database at index '
        . ChangeLogDatabase::CONNECTION_INDEX;
    private const float PORTION_SECONDS = 120.0;
    private const string PREPARE_READ = 'archive change log: read moving batches for a backup';
    private const string REQUEST = '4f2a9c1e';
    private const string BACKUP = '2026-12-02_031500_full';
    private const string DATED_BACKUP = '2026-12-02_03-15-00';
    private const string DATED_BACKUP_START = '2026-12-02 03:15:00 UTC';
    private const int BACKUP_TIMEOUT = 1800;

    private ?HilosDbContext $previousDb;

    private ?EnvAccessor $previousEnv;

    private ?FsContext $previousFs;

    private ?SignalRouter $previousSr;

    /** Real archive directory the boundary's service file lands in. */
    private string $archive;

    /** @var array<int, DatabaseConnectionConfig> Original connection configuration */
    private array $previousConfigurations;

    /** @var array<int, mixed> Original database connections */
    private array $previousConnections;

    /** Give journal readers a schema name, keep startup cleanup away from a live connection, and mount a real archive directory. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousFs = Hilos::$fs;
        $this->previousSr = Hilos::$sr;
        $this->archive = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hilos-archiver-unit-' . uniqid('', true);
        Hilos::$fs = new ArchiverUnitFsContext($this->archive);
        Hilos::$fs->configure();
        Hilos::$sr = new SignalRouter();
        $configurations = new ReflectionProperty(Database::class, 'configurations');
        $connections = new ReflectionProperty(Database::class, 'connections');
        $this->previousConfigurations = $configurations->getValue();
        $this->previousConnections = $connections->getValue();
        $configurations->setValue(null, [DatabaseConnectionDefaults::PRIMARY_INDEX => new DatabaseConnectionConfig(
            DatabaseConnectionDefaults::HOST,
            DatabaseConnectionDefaults::USER,
            DatabaseConnectionDefaults::PASSWORD,
            'archiver_unit',
            DatabaseConnectionDefaults::PORT,
            DatabaseConnectionDefaults::CHARSET,
            null,
            DatabaseConnectionPolicy::DEFAULT_RECONNECT_ATTEMPTS,
            DatabaseConnectionPolicy::DEFAULT_RECONNECT_DELAY_MS,
        )]);
        $connections->setValue(null, []);
    }

    /** Restores the facades and the connection registry for the next test, and removes the archive directory. */
    protected function tearDown(): void
    {
        foreach (is_dir($this->archive) ? scandir($this->archive) : [] as $name) {
            if (is_file($this->archive . DIRECTORY_SEPARATOR . $name)) {
                FsPath::delete($this->archive . DIRECTORY_SEPARATOR . $name);
            }
        }
        if (is_dir($this->archive)) {
            FsPath::removeDirectory($this->archive);
        }
        Hilos::$fs = $this->previousFs;
        Hilos::$sr = $this->previousSr;
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        (new ReflectionProperty(Database::class, 'configurations'))->setValue(null, $this->previousConfigurations);
        (new ReflectionProperty(Database::class, 'connections'))->setValue(null, $this->previousConnections);
        parent::tearDown();
    }

    public function testTheFirstTickRunsBothRecoveryPassesOncePerStart(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturnCallback(static function () use ($agent): array {
            self::assertSame([self::TRANSFER_LIST, self::PORTION_SECONDS], end($agent->declarations));
            return [];
        });
        $returnReads = 0;
        $batches->expects(self::exactly(4))->method('interruptedReturnMonths')
            ->willReturnCallback(static function () use ($agent, &$returnReads): array {
                $label = ++$returnReads % 2 === 1 ? self::RETURN_SCAN : self::RETURN_LIST;
                self::assertSame([$label, self::PORTION_SECONDS], end($agent->declarations));
                self::assertSame(self::CLEANUP_FAILURE, end($agent->errors));
                return [];
            });

        $agent->onTick();
        $agent->onStart();
        self::assertSame([], $agent->declarations);
        $agent->onTick();
        $agent->onTick();
        $pass = [
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS], // Sweep unpublished portions.
            [self::RETURN_SCAN, self::PORTION_SECONDS], // List returning batches.
            [self::RETURN_LIST, self::PORTION_SECONDS], // Reconcile after recovery.
        ];
        self::assertSame($pass, $agent->declarations);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);

        $agent->onStart();
        $agent->onTick();
        self::assertSame([...$pass, ...$pass], $agent->declarations);
        self::assertSame([self::CLEANUP_FAILURE, self::CLEANUP_FAILURE], $agent->errors);
    }

    public function testTheArchiveOwnerRegistersTheNightlyRule(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $agent->onStart();

        $rules = $agent->registeredCronRules();
        self::assertCount(1, $rules);
        [$rule] = $rules;
        self::assertSame('hilos_change_log_transfer', $rule->name);
        self::assertSame('30 4 * * *', $rule->expression);
    }

    public function testTheNightlyPassTransfersOneMonthPerTickOldestFirstAndClosesWhenDone(): void
    {
        $this->mountBatches()->expects(self::exactly(2))->method('interruptedMonths')->willReturn([]);
        $agent = $this->startNightlyAgent();
        $nextMonth = '2001-04';
        $agent->monthsDue = [self::MONTH, $nextMonth];
        $agent->transferResults[self::MONTH] = self::batch(self::MONTH, ChangeLogBatchState::Archived, false, 1, entries: 2);

        $this->fireNightlyRule($agent);
        self::assertSame([], $agent->attemptedMonths);
        self::assertSame([self::TRANSFER_LIST, self::PORTION_SECONDS], end($agent->declarations));

        $agent->onTick();
        self::assertSame([self::MONTH], $agent->attemptedMonths);
        self::assertSame([self::DUE_LIST, self::PORTION_SECONDS], end($agent->declarations));

        $agent->monthsDue = [$nextMonth];
        $this->fireNightlyRule($agent);
        self::assertSame([self::MONTH, $nextMonth], $agent->attemptedMonths);
        self::assertSame(['Change log month ' . self::MONTH . ' moved to the archive: 2 entries'], $agent->infos);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);

        $agent->monthsDue = [];
        $agent->onTick();
        $agent->monthsDue = ['2001-05'];
        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth], $agent->attemptedMonths);
    }

    public function testForeverStillResumesAnInterruptedTransferBeforeClosingTheNightlyPass(): void
    {
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturnOnConsecutiveCalls([], [self::MONTH]);
        $batch = self::batch(self::MONTH, ChangeLogBatchState::Archived, false, 1);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willReturn($batch);
        $agent = $this->startNightlyAgent();
        $agent->retention = ChangeLogRetention::FOREVER;
        $agent->monthsDue = [self::MONTH];

        $this->fireNightlyRule($agent);
        self::assertSame(['archive change log ' . self::MONTH . ': write', self::PORTION_SECONDS], end($agent->declarations));
        $afterRecovery = $agent->declarations;
        $agent->onTick();

        self::assertSame($afterRecovery, $agent->declarations);
        self::assertSame([], $agent->attemptedMonths);
    }

    public function testTheNightlyPassLogsAFailedMonthAndRetriesItOnlyOnTheNextRun(): void
    {
        $this->mountBatches();
        $agent = $this->startNightlyAgent();
        $nextMonth = '2001-04';
        $agent->monthsDue = [self::MONTH, $nextMonth];
        $agent->transferResults[self::MONTH] = new DatabaseException('journal unavailable');
        $agent->transferResults[$nextMonth] = self::batch($nextMonth, ChangeLogBatchState::Archived, false, 1);

        $this->fireNightlyRule($agent);
        $agent->onTick();
        self::assertSame([self::MONTH], $agent->attemptedMonths);
        self::assertSame([
            self::CLEANUP_FAILURE,
            'Nightly change log transfer of ' . self::MONTH . ' failed: journal unavailable',
        ], $agent->errors);

        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth], $agent->attemptedMonths);

        $agent->monthsDue = [self::MONTH];
        $agent->onTick();
        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth], $agent->attemptedMonths);

        $this->fireNightlyRule($agent);
        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth, self::MONTH], $agent->attemptedMonths);
    }

    public function testANightlyMonthBehindAHeldBoundaryIsNotAFailureAndClosesThePassUntilTheNextNight(): void
    {
        $this->mountBatches();
        $agent = $this->startNightlyAgent();
        $nextMonth = '2001-04';
        $agent->monthsDue = [self::MONTH, $nextMonth];
        $agent->transferResults[self::MONTH] = ChangeLogArchiveBusy::BoundaryHeld;
        $held = 'Change log month ' . self::MONTH . ' waits for the archive boundary, retried by the next nightly pass';

        $this->fireNightlyRule($agent);
        $agent->onTick();
        self::assertSame([self::MONTH], $agent->attemptedMonths);
        self::assertSame([$held], $agent->warnings);
        self::assertSame([], $agent->infos);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);

        // The boundary is free again, yet the closed pass neither lists due months nor attempts one.
        $agent->transferResults[self::MONTH] = self::batch(self::MONTH, ChangeLogBatchState::Archived, false, 1, entries: 2);
        $afterHeld = $agent->declarations;
        $agent->onTick();
        self::assertSame($afterHeld, $agent->declarations);
        self::assertSame([self::MONTH], $agent->attemptedMonths);
        self::assertSame([$held], $agent->warnings);
        self::assertSame([], $agent->infos);

        $this->fireNightlyRule($agent);
        $agent->onTick();
        self::assertSame([self::MONTH, self::MONTH], $agent->attemptedMonths);
        self::assertSame(['Change log month ' . self::MONTH . ' moved to the archive: 2 entries'], $agent->infos);
        self::assertSame([$held], $agent->warnings);

        $agent->monthsDue = [$nextMonth];
        $agent->onTick();
        self::assertSame([self::MONTH, self::MONTH, $nextMonth], $agent->attemptedMonths);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
    }

    public function testChangingRetentionToForeverBetweenMonthsClosesTheNightlyPass(): void
    {
        $this->mountBatches();
        $agent = $this->startNightlyAgent();
        $nextMonth = '2001-04';
        $agent->monthsDue = [self::MONTH, $nextMonth];
        $agent->transferResults[self::MONTH] = self::batch(self::MONTH, ChangeLogBatchState::Archived, false, 1);
        $retention = $agent->retention;

        $this->fireNightlyRule($agent);
        $agent->onTick();
        self::assertSame([self::MONTH], $agent->attemptedMonths);

        $agent->monthsDue = [$nextMonth];
        $agent->retention = ChangeLogRetention::FOREVER;
        $agent->onTick();
        self::assertSame([self::MONTH], $agent->attemptedMonths);

        $agent->retention = $retention;
        $agent->onTick();
        self::assertSame([self::MONTH], $agent->attemptedMonths);
    }

    public function testStartupListFailuresAreLoggedAndDelayTheNextRead(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('interruptedMonths')->willThrowException(new DatabaseException('journal unavailable'));
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')
            ->willThrowException(new DatabaseException('returning batches unavailable'));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_LIST, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([
            'Cannot resume interrupted change log archives: journal unavailable',
            self::CLEANUP_FAILURE,
            'Cannot resume interrupted change log returns: returning batches unavailable',
            'Cannot list unfinished change log returns: returning batches unavailable',
        ], $agent->errors);
    }

    public function testTheFirstTickReportsTheFileFailureUnderTheAgent(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $message = 'Cannot finish change log archive for ' . self::MONTH . ': file is absent';
        $batches->expects(self::once())->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willThrowException(new FileReadException($message));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            ['archive change log ' . self::MONTH . ': write', self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_LIST, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([$message, self::CLEANUP_FAILURE], $agent->errors);
    }

    public function testNightlyRecoveryReportsOneBatchFailureAndContinuesToTheNextBatch(): void
    {
        $batches = $this->mountBatches();
        $nextMonth = '2001-04';
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturnOnConsecutiveCalls([], [self::MONTH, $nextMonth]);
        $batches->expects(self::exactly(2))->method('readForTransfer')
            ->willReturnCallback(static function (string $month) use ($nextMonth): ChangeLogBatch {
                if ($month === self::MONTH) {
                    throw new DatabaseException('journal unavailable');
                }
                self::assertSame($nextMonth, $month);
                return self::batch($month, ChangeLogBatchState::Archived, false, 1);
            });
        $agent = $this->startNightlyAgent();
        $agent->retention = ChangeLogRetention::FOREVER;

        $this->fireNightlyRule($agent);

        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot resume nightly change log archive for ' . self::MONTH . ': journal unavailable',
        ], $agent->errors);
        self::assertSame([], $agent->attemptedMonths);
    }

    public function testNightlyRecoveryReportsAListFailureAtThePassLevel(): void
    {
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')
            ->willReturnCallback(static function (): array {
                throw new DatabaseException('batch list unavailable');
            });
        $batches->expects(self::never())->method('readForTransfer');
        $agent = $this->startNightlyAgent();

        $this->fireNightlyRule($agent);

        self::assertSame([
            'Cannot resume interrupted change log archives: batch list unavailable',
            self::CLEANUP_FAILURE,
            'Cannot resume interrupted change log archives for the nightly pass: batch list unavailable',
        ], $agent->errors);
    }

    public function testRecoveryLeavesMonthsBehindAHeldBoundaryUnfailedUntilTheNextRecovery(): void
    {
        $nextMonth = '2001-04';
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(3))->method('interruptedMonths')->willReturn([self::MONTH, $nextMonth]);
        $read = [];
        $batches->expects(self::exactly(2))->method('readForTransfer')
            ->willReturnCallback(static function (string $month) use (&$read): ChangeLogBatch {
                $read[] = $month;
                return self::batch($month, ChangeLogBatchState::Archived, false, 1);
            });
        $agent = ChangeLogArchiveBoundary::tryHold(fn (): RecordingChangeLogArchiverAgent => $this->startNightlyAgent());
        self::assertInstanceOf(RecordingChangeLogArchiverAgent::class, $agent);

        self::assertNull(ChangeLogArchiveBoundary::tryHold(fn () => $this->fireNightlyRule($agent)));
        self::assertSame([], $read);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
        self::assertSame([], $agent->attemptedMonths);

        // The real selection never names a month in transfer: the later tick finds nothing due and closes the pass.
        $agent->onTick();
        $agent->monthsDue = ['2001-05'];
        $agent->onTick();
        self::assertSame([], $agent->attemptedMonths);
        self::assertSame([], $read);

        $this->fireNightlyRule($agent);
        self::assertSame([self::MONTH, $nextMonth], $read);
        self::assertSame([], $agent->attemptedMonths);
        self::assertSame([], $agent->infos);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
    }

    /** @return iterable<string, array{bool}> Whether the interrupted batch list itself is refused */
    public static function nightlyRecoveryRefusalSources(): iterable
    {
        yield 'list read' => [true];
        yield 'batch read' => [false];
    }

    #[DataProvider('nightlyRecoveryRefusalSources')]
    public function testNightlyRecoveryPropagatesTheSameWiringRefusal(bool $refuseList): void
    {
        $refusal = new DbCollectionNotReadableException('archive batch read was refused');
        $batches = $this->mountBatches();
        $list = $batches->expects(self::exactly(2))->method('interruptedMonths');
        if ($refuseList) {
            $list->willReturnOnConsecutiveCalls([], self::throwException($refusal));
            $batches->expects(self::never())->method('readForTransfer');
        } else {
            $list->willReturnOnConsecutiveCalls([], [self::MONTH, '2001-04']);
            $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willThrowException($refusal);
        }
        $agent = $this->startNightlyAgent();

        try {
            $this->fireNightlyRule($agent);
            self::fail('Nightly recovery should propagate the refusal');
        } catch (DbCollectionNotReadableException $caught) {
            self::assertSame($refusal, $caught);
        }
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
    }

    /** A non-file failure stops the pass and identifies the affected month. */
    public function testTheFirstTickNamesTheMonthWhenItsReadFails(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willThrowException(new DatabaseException('batch unavailable'));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            'Cannot resume interrupted change log archives: Month ' . self::MONTH . ': batch unavailable',
            self::CLEANUP_FAILURE,
        ], $agent->errors);
    }

    public function testTransferMonthDeclaresTheWorkBeforeReadingTheBatch(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $failure = new DatabaseException('batch unavailable');
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback(static function () use ($agent, $failure): never {
                self::assertSame([['archive change log ' . self::MONTH . ': write', self::PORTION_SECONDS]], $agent->declarations);
                throw $failure;
            });

        try {
            $agent->transfer(self::MONTH);
            self::fail('The requested transfer should propagate the persistence failure');
        } catch (DatabaseException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testAnInterruptedReturnRefusalIsLoggedAndTheNextMonthIsAttempted(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $nextMonth = '2001-04';
        $readPublished = $this->publishedReturnWithReadFailure();
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')
            ->willReturnOnConsecutiveCalls([self::MONTH, $nextMonth], [self::MONTH]);
        $batches->expects(self::exactly(3))->method('readForTransfer')
            ->willReturnCallback(static fn (string $month): ?ChangeLogBatch => $month === self::MONTH ? $readPublished() : null);

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            ['return change log ' . self::MONTH . ': verify', self::PORTION_SECONDS],
            ['return change log ' . self::MONTH . ': verify', self::PORTION_SECONDS],
            ["return change log {$nextMonth}: verify", self::PORTION_SECONDS],
            [self::RETURN_LIST, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot verify the published return manifest for ' . self::MONTH . ': Cannot read the published return batch',
            "Cannot resume change log return for {$nextMonth}: Month {$nextMonth} is not in the archive",
        ], $agent->errors);
    }

    public function testDirectReturnPreservesThePublicRefusalAndLogsItsCauseOnce(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $readPublished = $this->publishedReturnWithReadFailure();
        $reads = 0;
        $batches->expects(self::exactly(2))->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback(static function () use ($agent, $readPublished, &$reads): ChangeLogBatch {
                self::assertSame(
                    array_fill(0, ++$reads, ['return change log ' . self::MONTH . ': verify', self::PORTION_SECONDS]),
                    $agent->declarations,
                );
                return $readPublished();
            });

        try {
            $agent->restore(self::MONTH);
            self::fail('A returning month with an unreadable publication should be refused');
        } catch (ValidationException $failure) {
            self::assertSame('Month ' . self::MONTH . ' could not finish returning to the database', $failure->getMessage());
            self::assertInstanceOf(DatabaseException::class, $failure->getPrevious());
        }

        self::assertSame([
            'Cannot verify the published return manifest for ' . self::MONTH . ': Cannot read the published return batch',
        ], $agent->errors);
    }

    public function testSendBackCallsTheBatchActionWithoutAWatchdogDeclaration(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $actions = $this->createMock(ChangeLogBatchActions::class);
        $actions->expects(self::once())->method('sendBack');
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->with('actions')->willReturn($actions);
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willReturn($batch);

        self::assertSame($batch, $agent->sendBack(self::MONTH));
        self::assertSame([], $agent->declarations);
        self::assertSame([], $agent->errors);
    }

    #[DataProvider('settledReturnStates')]
    public function testAcceptedReturnGetsATurnBeforeNightlyRecoveryAndLeavesSettledBatchesAlone(ChangeLogBatchState $state): void
    {
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('readForTransfer')->with(self::MONTH)->willReturnOnConsecutiveCalls(
            $this->archivedBatchWithRequest(),
            self::batch(self::MONTH, $state, false, 1),
        );
        $agent = $this->startNightlyAgent();
        $agent->declarations = [];

        $answer = $this->askForReturn($agent);
        self::assertNull($answer->error);
        self::assertSame('Month ' . self::MONTH . ' is returning to the database', $answer->successMessage);
        self::assertSame([[self::RETURN_MONTH, self::PORTION_SECONDS]], $agent->declarations);

        $this->fireNightlyRule($agent);
        self::assertSame([[self::RETURN_MONTH, self::PORTION_SECONDS]], $agent->declarations);
        $agent->onTick();

        self::assertSame([
            [self::RETURN_MONTH, self::PORTION_SECONDS],
            [self::RETURN_MONTH, self::PORTION_SECONDS],
            [self::RETURN_LIST, self::PORTION_SECONDS],
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
    }

    /** @return iterable<string, array{ChangeLogBatchState}> A batch already settled by another archive operation */
    public static function settledReturnStates(): iterable
    {
        yield 'refused' => [ChangeLogBatchState::Archived];
        yield 'returned' => [ChangeLogBatchState::Returned];
    }

    public function testTheNightlyPassRunsOnceAfterAReturnCrossesTheScheduledMinute(): void
    {
        $env = $this->createPartialMock(EnvAccessor::class, ['effectiveValueFor']);
        $env->method('effectiveValueFor')->with(EnvConstants::HILOS_PROJECT_TIME_ZONE->name)->willReturn('Europe/Warsaw');
        Hilos::$env = $env;
        $rule = new class ('nightly-test', ChangeLogNightlyTransfer::SCHEDULE) extends CronRule {
            public int $now;

            protected function currentTimestamp(): int
            {
                return $this->now;
            }
        };
        $rule->lastRun = 0.0;
        $rule->now = (new DateTimeImmutable('2026-03-19 03:29:50 UTC'))->getTimestamp();
        $returnFinishedAt = (new DateTimeImmutable('2026-03-19 03:31:10 UTC'))->getTimestamp();
        $batches = $this->mountBatches();
        $started = false;
        $batches->expects(self::exactly(2))->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback(function () use ($rule, $returnFinishedAt, &$started): ChangeLogBatch {
                if (!$started) {
                    $started = true;
                    return $this->archivedBatchWithRequest();
                }

                $rule->now = $returnFinishedAt;
                return self::batch(self::MONTH, ChangeLogBatchState::Returned, false, 1);
            });
        $agent = $this->startNightlyAgent();
        (new ReflectionProperty(AbstractHilosChangeLogArchiverAgent::class, 'transferRule'))->setValue($agent, $rule);
        $agent->retention = ChangeLogRetention::FOREVER;
        $agent->declarations = [];

        $this->askForReturn($agent);
        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::RETURN_MONTH, self::PORTION_SECONDS],
            [self::RETURN_MONTH, self::PORTION_SECONDS],
            [self::RETURN_LIST, self::PORTION_SECONDS],
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame($returnFinishedAt, $rule->lastFiredAt);
        self::assertSame(floor((new DateTimeImmutable('2026-03-19 03:30:00 UTC'))->getTimestamp() / 60), $rule->lastRun);
    }

    public function testAnUnavailableMonthGetsARefusalInTheWritersWords(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willReturn(null);

        self::assertSame('Month ' . self::MONTH . ' is not in the archive', $this->askForReturn($agent)->error);
        self::assertSame([], $agent->errors);
    }

    public function testARequestBehindTheBackupBoundaryDoesNotReadTheBatch(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $this->mountBatches()->expects(self::never())->method('readForTransfer');

        $answer = ChangeLogArchiveBoundary::tryHold(fn (): HandoverAnswerSignalData => $this->askForReturn($agent));

        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        self::assertSame('The archive is being backed up: return month ' . self::MONTH . ' when the backup is done', $answer->error);
        self::assertSame([], $agent->errors);
    }

    public function testAFailedAcceptanceWriteReturnsSafeWordsAndLogsTheCause(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $failure = new DatabaseException('batch write unavailable');
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturn($this->archivedBatchWithRequest($failure));

        $answer = $this->askForReturn($agent);

        self::assertSame('Month ' . self::MONTH . ' could not start returning to the database: try again', $answer->error);
        self::assertNull($answer->errorDetail);
        self::assertSame(['Cannot accept change log return for ' . self::MONTH . ': batch write unavailable'], $agent->errors);
    }

    public function testTheOwnerAnswersAfterLiftingNightProtection(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturn($this->batchWithSendBack());

        $answer = $this->askForSendBack($agent);

        self::assertNull($answer->error);
        self::assertSame('Month ' . self::MONTH . ' leaves for the archive tonight', $answer->successMessage);
        self::assertSame([], $agent->declarations);
        self::assertSame([], $agent->errors);
    }

    public function testTheOwnerRelaysTheSendBackValidationRefusal(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $failure = new ValidationException('Only a returned month can be sent back');
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturn($this->batchWithSendBack($failure));

        self::assertSame('Only a returned month can be sent back', $this->askForSendBack($agent)->error);
        self::assertSame([], $agent->errors);
    }

    public function testTheOwnerRefusesSendBackWhileTheBackupHoldsTheBoundary(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $this->mountBatches()->expects(self::never())->method('readForTransfer');

        $answer = ChangeLogArchiveBoundary::tryHold(fn (): HandoverAnswerSignalData => $this->askForSendBack($agent));

        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        self::assertSame('The archive is being backed up: send month ' . self::MONTH . ' back when the backup is done', $answer->error);
        self::assertSame([], $agent->errors);
    }

    public function testAFailedSendBackWriteReturnsSafeWordsAndLogsTheCause(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $failure = new DatabaseException('batch write unavailable');
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturn($this->batchWithSendBack($failure));

        $answer = $this->askForSendBack($agent);

        self::assertSame('Month ' . self::MONTH . ' could not be sent back: try again', $answer->error);
        self::assertNull($answer->errorDetail);
        self::assertSame(['Cannot send change log month ' . self::MONTH . ' back: batch write unavailable'], $agent->errors);
    }

    public function testTheScheduledReturnRetriesAHitBoundaryAfterOneMinute(): void
    {
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('readForTransfer')->with(self::MONTH)->willReturnOnConsecutiveCalls(
            $this->archivedBatchWithRequest(),
            self::batch(self::MONTH, ChangeLogBatchState::Returned, false, 1),
        );
        $batches->expects(self::exactly(5))->method('interruptedReturnMonths')
            ->willReturnOnConsecutiveCalls([], [], [], [self::MONTH], []);
        $agent = $this->startNightlyAgent();
        $this->askForReturn($agent);
        $agent->onTick();

        self::assertNull(ChangeLogArchiveBoundary::tryHold($agent->onTick(...)));
        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot continue change log return for ' . self::MONTH . ': the archive boundary is held',
        ], $agent->errors);
        $beforeRetry = $agent->declarations;
        $agent->returnCheckMoment += 59;
        $agent->onTick();
        self::assertSame($beforeRetry, $agent->declarations);

        ++$agent->returnCheckMoment;
        $agent->onTick();
        $afterRetry = [
            ...$beforeRetry,
            [self::RETURN_MONTH, self::PORTION_SECONDS],
            [self::RETURN_LIST, self::PORTION_SECONDS],
        ];
        self::assertSame($afterRetry, $agent->declarations);
        $agent->returnCheckMoment += 60;
        $agent->onTick();
        self::assertSame($afterRetry, $agent->declarations);
    }

    public function testStartupRetriesPersistedReturnsAndGivesTheOtherMonthATurn(): void
    {
        $nextMonth = '2001-04';
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(4))->method('interruptedReturnMonths')->willReturn([self::MONTH, $nextMonth]);
        $reads = [];
        $batches->expects(self::exactly(4))->method('readForTransfer')
            ->willReturnCallback(static function (string $month) use (&$reads): never {
                $reads[] = $month;
                throw new DatabaseException('batch read unavailable');
            });
        $agent = $this->startNightlyAgent();
        self::assertSame([self::MONTH, $nextMonth], $reads);

        $agent->returnCheckMoment += 59;
        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth], $reads);

        ++$agent->returnCheckMoment;
        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth, self::MONTH], $reads);
        $agent->onTick();
        self::assertSame([self::MONTH, $nextMonth, self::MONTH, $nextMonth], $reads);
        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot resume change log return for ' . self::MONTH . ': batch read unavailable',
            "Cannot resume change log return for {$nextMonth}: batch read unavailable",
            'Cannot continue change log return for ' . self::MONTH . ': batch read unavailable',
            "Cannot continue change log return for {$nextMonth}: batch read unavailable",
        ], $agent->errors);
    }

    public function testBackupPreparationWaitsForDispatchOrNamesTheAcceptedMonthAtItsDeadline(): void
    {
        $this->mountBackupTimeout();
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturn($this->archivedBatchWithRequest());
        $agent = $this->startNightlyAgent();
        $agent->declarations = [];
        $this->askForReturn($agent);

        $agent->deadlineCheckMoment = self::momentWithSecondsLeft(2 * BackupAgent::JOURNAL_SNAPSHOT_REASK_SECONDS);
        $this->prepare($agent, self::DATED_BACKUP);
        self::assertNull($this->nextAnswer());

        ++$agent->deadlineCheckMoment;
        $this->prepare($agent, self::DATED_BACKUP);
        $answer = $this->nextAnswer();
        self::assertNotNull($answer);
        self::assertSame(BackupJournalSnapshotOutcome::Stuck, $answer->outcome);
        self::assertSame(self::MONTH, $answer->month);
        self::assertSame([[self::RETURN_MONTH, self::PORTION_SECONDS]], $agent->declarations);
    }

    public function testABackupIsToldReadyWhenNoBatchIsLeftMoving(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturn([]);
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')->willReturn([]);

        $this->prepare($agent);

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::PREPARE_READ, self::PORTION_SECONDS],
        ], $agent->declarations);
        $answer = $this->nextAnswer();
        self::assertSame(self::REQUEST, $answer->requestId);
        self::assertSame(self::BACKUP, $answer->backupId);
        self::assertSame(BackupJournalSnapshotOutcome::Ready, $answer->outcome);
        self::assertNull($answer->month);
        self::assertNull($this->nextAnswer());
    }

    public function testABackupIsToldStuckOnTheMonthWhoseRecoveryCannotReadItsFile(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $message = 'Cannot finish change log archive for ' . self::MONTH . ': file is absent';
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')->willReturn([]);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willThrowException(new FileReadException($message));

        $this->prepare($agent);

        self::assertSame([$message, self::CLEANUP_FAILURE], $agent->errors);
        $answer = $this->nextAnswer();
        self::assertSame(self::REQUEST, $answer->requestId);
        self::assertSame(self::BACKUP, $answer->backupId);
        self::assertSame(BackupJournalSnapshotOutcome::Stuck, $answer->outcome);
        self::assertSame(self::MONTH, $answer->month);
    }

    public function testAStuckAnswerNamesTheEarliestMonthWhoseFileCannotBeReadAndNotAMonthStillSettling(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->method('interruptedMonths')->willReturn(['2001-05', '2001-04']);
        $batches->method('interruptedReturnMonths')->willReturn([self::MONTH]);
        $readPublished = $this->publishedReturnWithReadFailure();
        $batches->method('readForTransfer')->willReturnCallback(static function (string $month) use ($readPublished): ChangeLogBatch {
            if ($month === self::MONTH) {
                return $readPublished();
            }
            throw new FileReadException("Cannot finish change log archive for {$month}: file is absent");
        });

        $this->prepare($agent);

        $answer = $this->nextAnswer();
        self::assertSame(BackupJournalSnapshotOutcome::Stuck, $answer->outcome);
        self::assertSame('2001-04', $answer->month);
        self::assertNull($this->nextAnswer());
    }

    public function testAMonthWhoseFileFailedButThatTheFreshReadFindsSettledIsNotStuck(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->method('interruptedMonths')->willReturnOnConsecutiveCalls([self::MONTH], []);
        $batches->method('interruptedReturnMonths')->willReturn([]);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willThrowException(new FileReadException('Cannot finish change log archive for ' . self::MONTH . ': file is absent'));

        $this->prepare($agent);

        $answer = $this->nextAnswer();
        self::assertSame(BackupJournalSnapshotOutcome::Ready, $answer->outcome);
        self::assertNull($answer->month);
    }

    public function testAHeldBoundaryStartsNoRecoveryAndLeavesTheBackupWithoutAnAnswerWhileItsDeadlineIsFar(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')->willReturn([]);
        $batches->expects(self::never())->method('readForTransfer');
        $this->mountBackupTimeout();
        $agent->deadlineCheckMoment = self::momentWithSecondsLeft(1800);

        self::assertNull(ChangeLogArchiveBoundary::tryHold(fn () => $this->prepare($agent, self::DATED_BACKUP)));

        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
        self::assertSame(['Change log months still moving for backup ' . self::DATED_BACKUP . ', no answer yet: ' . self::MONTH], $agent->warnings);
        self::assertNull($this->nextAnswer());
    }

    public function testAReturnToRetryLaterLeavesTheBackupWithoutAnAnswerWhileItsDeadlineIsFar(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturn([]);
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')->willReturn([self::MONTH]);
        $batches->expects(self::exactly(2))->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback($this->publishedReturnWithReadFailure());
        $this->mountBackupTimeout();
        $agent->deadlineCheckMoment = self::momentWithSecondsLeft(1800);

        $this->prepare($agent, self::DATED_BACKUP);

        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot verify the published return manifest for ' . self::MONTH . ': Cannot read the published return batch',
        ], $agent->errors);
        self::assertSame(['Change log months still moving for backup ' . self::DATED_BACKUP . ', no answer yet: ' . self::MONTH], $agent->warnings);
        self::assertNull($this->nextAnswer());
    }

    public function testAMonthStillMovingWithTwoReaskIntervalsLeftBeforeTheDeadlineGetsNoAnswerYet(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->method('interruptedReturnMonths')->willReturn([]);
        $this->mountBackupTimeout();
        $agent->deadlineCheckMoment = self::momentWithSecondsLeft(60);

        self::assertNull(ChangeLogArchiveBoundary::tryHold(fn () => $this->prepare($agent, self::DATED_BACKUP)));

        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);
        self::assertSame(['Change log months still moving for backup ' . self::DATED_BACKUP . ', no answer yet: ' . self::MONTH], $agent->warnings);
        self::assertNull($this->nextAnswer());
    }

    public function testAMonthStillMovingWithLessThanTwoReaskIntervalsLeftBeforeTheDeadlineIsStuckOnTheEarliest(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->method('interruptedMonths')->willReturn(['2001-05']);
        $batches->method('interruptedReturnMonths')->willReturn([self::MONTH]);
        $batches->expects(self::never())->method('readForTransfer');
        $this->mountBackupTimeout();
        $agent->deadlineCheckMoment = self::momentWithSecondsLeft(45);

        self::assertNull(ChangeLogArchiveBoundary::tryHold(fn () => $this->prepare($agent, self::DATED_BACKUP)));

        $answer = $this->nextAnswer();
        self::assertSame(self::REQUEST, $answer->requestId);
        self::assertSame(self::DATED_BACKUP, $answer->backupId);
        self::assertSame(BackupJournalSnapshotOutcome::Stuck, $answer->outcome);
        self::assertSame(self::MONTH, $answer->month);
        self::assertSame([], $agent->warnings);
        self::assertNull($this->nextAnswer());
    }

    public function testAMonthStillMovingForABackupIdThatDatesNoAttemptGetsNoAnswer(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->method('interruptedReturnMonths')->willReturn([]);
        $this->mountBackupTimeout();

        self::assertNull(ChangeLogArchiveBoundary::tryHold(fn () => $this->prepare($agent)));

        self::assertSame([
            self::CLEANUP_FAILURE,
            'Backup id ' . self::BACKUP . ' dates no attempt, no answer yet for ' . self::MONTH,
        ], $agent->errors);
        self::assertSame([], $agent->warnings);
        self::assertNull($this->nextAnswer());
    }

    public function testAMonthStillMovingWhenTheBackupTimeoutCannotBeReadGetsNoAnswer(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->method('interruptedReturnMonths')->willReturn([]);
        Hilos::$env = new EnvAccessor();

        self::assertNull(ChangeLogArchiveBoundary::tryHold(fn () => $this->prepare($agent, self::DATED_BACKUP)));

        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot read the deadline of backup ' . self::DATED_BACKUP . ', no answer yet for ' . self::MONTH
                . ": Environment variable '" . EnvConstants::BACKUP_TIMEOUT->name . "' is not in catalog",
        ], $agent->errors);
        self::assertSame([], $agent->warnings);
        self::assertNull($this->nextAnswer());
    }

    public function testAFailedFreshReadLeavesTheBackupWithoutAnAnswer(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $reads = 0;
        $batches->method('interruptedMonths')->willReturnCallback(static function () use (&$reads): array {
            if (++$reads > 1) {
                throw new DatabaseException('journal unavailable');
            }
            return [];
        });
        $batches->method('interruptedReturnMonths')->willReturn([]);

        $this->prepare($agent);

        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot read change log batches for backup ' . self::BACKUP . ': journal unavailable',
        ], $agent->errors);
        self::assertNull($this->nextAnswer());
    }

    public function testEveryStateChangeBehindAHeldBoundaryIsNotStartedAndNotAFailure(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $this->mountBatches()->expects(self::never())->method('readForTransfer');

        $outcomes = ChangeLogArchiveBoundary::tryHold(static fn (): array => [
            $agent->transfer(self::MONTH),
            $agent->restore(self::MONTH),
            $agent->sendBack(self::MONTH),
        ]);

        self::assertSame(array_fill(0, 3, ChangeLogArchiveBusy::BoundaryHeld), $outcomes);
        self::assertSame([], $agent->declarations);
        self::assertSame([], $agent->errors);
    }

    public function testAnUnknownCommandIsAnError(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::never())->method('queryPageItems');

        $agent->onSignalCommand(new CommandRequestDTO('cid', CliCommands::BACKUP_TEST_AGE), 'command', CliCommands::BACKUP_TEST_AGE);

        self::assertCount(1, $agent->replies);
        self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        self::assertSame(
            'Unknown command: ' . CliCommands::BACKUP_TEST_AGE,
            $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    public function testBatchesCommandRepliesWithSortedReportPayload(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $agent->liveMonths = ['2026-07', '2026-09'];
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('queryPageItems')
            ->with(self::callback(static fn (TableQueryDTO $query): bool => $query->limit === TableConstants::NO_LIMIT))
            ->willReturn([
                TableConstants::RESULT_KEY_ROWS => [
                    self::batch('2026-09', ChangeLogBatchState::Returned, true, 1),
                    self::batch('2026-08', ChangeLogBatchState::Archived, false, 1),
                ],
            ]);

        $agent->onSignalCommand(
            new CommandRequestDTO('cid', CliCommands::CHANGE_LOG_TEST_BATCHES),
            'command',
            CliCommands::CHANGE_LOG_TEST_BATCHES,
        );

        self::assertCount(1, $agent->replies);
        self::assertTrue($agent->replies[0]->isOk());
        self::assertSame([
            ChangeLogBatchReport::batches => [
                [
                    ChangeLogBatchReport::month => '2026-08',
                    ChangeLogBatchReport::state => ChangeLogBatchState::Archived->value,
                    ChangeLogBatchReport::protectedFromNight => false,
                    ChangeLogBatchReport::file => '2026-08.v1.jsonl.gz',
                ],
                [
                    ChangeLogBatchReport::month => '2026-09',
                    ChangeLogBatchReport::state => ChangeLogBatchState::Returned->value,
                    ChangeLogBatchReport::protectedFromNight => true,
                    ChangeLogBatchReport::file => '2026-09.v1.jsonl.gz',
                ],
            ],
            ChangeLogBatchReport::liveMonths => ['2026-07', '2026-09'],
        ], $agent->replies[0]->payload);
    }

    public function testBatchesCommandRepliesWithErrorWhenReadFails(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('queryPageItems')->willThrowException(new DatabaseException('batches unavailable'));

        $agent->onSignalCommand(
            new CommandRequestDTO('cid', CliCommands::CHANGE_LOG_TEST_BATCHES),
            'command',
            CliCommands::CHANGE_LOG_TEST_BATCHES,
        );

        self::assertCount(1, $agent->replies);
        self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        self::assertSame('batches unavailable', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testForgetCommandPassesTheParsedMonthToTheOwner(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $command = self::forgetCommand(self::MONTH);

        $agent->onSignalCommand($command, 'command', $command->command);

        self::assertSame([self::MONTH], $agent->forgottenMonths);
        self::assertCount(1, $agent->replies);
        self::assertTrue($agent->replies[0]->isOk());
        self::assertSame(['month' => self::MONTH, 'entries' => 3, 'files' => 2, 'batch' => true], $agent->replies[0]->payload);
    }

    public function testForgetCommandRepliesWithTheValidationReason(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $agent->forgetFailure = new ValidationException('Change log forgetting is test-only');
        $command = self::forgetCommand(self::MONTH);

        $agent->onSignalCommand($command, 'command', $command->command);

        self::assertSame([self::MONTH], $agent->forgottenMonths);
        self::assertCount(1, $agent->replies);
        self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        self::assertSame('Change log forgetting is test-only', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testForgetCommandRefusesAMonthThatCannotBeParsed(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $command = self::forgetCommand('2001-3');

        $agent->onSignalCommand($command, 'command', $command->command);

        self::assertSame([], $agent->forgottenMonths);
        self::assertCount(1, $agent->replies);
        self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        self::assertSame('Expected a change log month in YYYY-MM form', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
    }

    private static function forgetCommand(string $month): CommandRequestDTO
    {
        $payload = new ChangeLogForgetCommandData($month)->toArray();
        return new CommandRequestDTO(
            'cid',
            CliCommands::CHANGE_LOG_TEST_FORGET,
            $payload,
            parsedPayload: ChangeLogForgetCommandData::fromArray($payload),
        );
    }

    private static function batch(
        string $month,
        ChangeLogBatchState $state,
        bool $protectedFromNight,
        int $fileVersion,
        int $entries = 0,
    ): ChangeLogBatch {
        $entity = new EntityChangeLogBatch();
        $entity->month = $month;
        $entity->state = $state->value;
        $entity->protected_from_night = $protectedFromNight;
        $entity->entries = $entries;
        $entity->database_bytes = 0;
        $entity->file_bytes = null;
        $entity->file_version = $fileVersion;
        $entity->file_sha256 = null;
        $entity->open_receipts = '[]';

        return new ChangeLogBatch(ObjectChangeLogBatch::fromEntity($entity));
    }

    /**
     * @param int $secondsLeft Seconds the attempt {@see self::DATED_BACKUP} has left before its timeout closes it
     * @return float Unix seconds of the moment at which exactly that much is left
     */
    private static function momentWithSecondsLeft(int $secondsLeft): float
    {
        return (float)((new DateTimeImmutable(self::DATED_BACKUP_START))->getTimestamp() + self::BACKUP_TIMEOUT - $secondsLeft);
    }

    /** Lets the owner read the backup timeout the attempts of a case are dated against. */
    private function mountBackupTimeout(): void
    {
        Hilos::$env = new ArchiverUnitEnvAccessor(self::BACKUP_TIMEOUT);
    }

    /**
     * @param RecordingChangeLogArchiverAgent $agent Owner asked to prepare the test attempt
     * @param string $backupId Id of the attempt the owner is asked for
     */
    private function prepare(RecordingChangeLogArchiverAgent $agent, string $backupId = self::BACKUP): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(data: new ChangeLogArchiverPrepareBackupSignalData(self::REQUEST, $backupId)),
            'agent',
            HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP,
        );
    }

    /** @return ?BackupJournalSnapshotPreparedSignalData The next answer the owner queued, or null when there is none */
    private function nextAnswer(): ?BackupJournalSnapshotPreparedSignalData
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED) {
                $answer = $signal->data;
                self::assertInstanceOf(AgentSignalData::class, $answer);
                self::assertInstanceOf(BackupJournalSnapshotPreparedSignalData::class, $answer->data);

                return $answer->data;
            }
        }

        return null;
    }

    private function startNightlyAgent(): RecordingChangeLogArchiverAgent
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $agent->onStart();
        $agent->registeredCronRules()[0]->pauseSchedule('unit');
        $agent->onTick();
        return $agent;
    }

    private function askForReturn(RecordingChangeLogArchiverAgent $agent): HandoverAnswerSignalData
    {
        $ask = new ChangeLogArchiverReturnMonthSignalData(
            month: ChangeLogMonth::fromString(self::MONTH),
            replySignal: HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE,
            acceptKey: 'return-action-tab',
            requestId: self::REQUEST,
            action: HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN,
            successMessage: 'Month ' . self::MONTH . ' is returning to the database',
        );
        $agent->onSignalAgent(new AgentSignalData($ask), 'agent', HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($ask->replySignal, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $answer = $signal->data->data;
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        self::assertSame($ask->acceptKey, $answer->acceptKey);
        self::assertSame($ask->requestId, $answer->requestId);
        self::assertSame($ask->action, $answer->action);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $answer;
    }

    private function askForSendBack(RecordingChangeLogArchiverAgent $agent): HandoverAnswerSignalData
    {
        $ask = new ChangeLogArchiverSendBackMonthSignalData(
            month: ChangeLogMonth::fromString(self::MONTH),
            replySignal: HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE,
            acceptKey: 'send-back-action-tab',
            requestId: self::REQUEST,
            action: HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK,
            successMessage: 'Month ' . self::MONTH . ' leaves for the archive tonight',
        );
        $agent->onSignalAgent(new AgentSignalData($ask), 'agent', HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($ask->replySignal, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $answer = $signal->data->data;
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        self::assertSame($ask->acceptKey, $answer->acceptKey);
        self::assertSame($ask->requestId, $answer->requestId);
        self::assertSame($ask->action, $answer->action);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $answer;
    }

    private function batchWithSendBack(?Throwable $failure = null): ChangeLogBatch
    {
        $actions = $this->createMock(ChangeLogBatchActions::class);
        $sendBack = $actions->expects(self::once())->method('sendBack');
        if ($failure !== null) {
            $sendBack->willThrowException($failure);
        }
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->with('actions')->willReturn($actions);

        return $batch;
    }

    private function archivedBatchWithRequest(?DatabaseException $failure = null): ChangeLogBatch
    {
        $actions = $this->createMock(ChangeLogBatchActions::class);
        $request = $actions->expects(self::once())->method('requestReturn');
        if ($failure !== null) {
            $request->willThrowException($failure);
        }
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->willReturnMap([
            ['state', ChangeLogBatchState::Archived->value],
            ['actions', $actions],
        ]);

        return $batch;
    }

    private function fireNightlyRule(RecordingChangeLogArchiverAgent $agent): void
    {
        self::assertNotNull($agent->armCronRuleForTest(ChangeLogNightlyTransfer::RULE_NAME));
        $agent->onTick();
    }

    /** @return ChangeLogBatches&MockObject Double mounted at the normal View entrance */
    private function mountBatches(): ChangeLogBatches&MockObject
    {
        $batches = $this->createMock(ChangeLogBatches::class);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::changeLogBatches)->willReturn($batches);
        Hilos::$db = $db;

        return $batches;
    }

    /** @return Closure(): ChangeLogBatch Reads the published batch, then fails on the verification read */
    private function publishedReturnWithReadFailure(): Closure
    {
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->willReturnMap([
            ['state', ChangeLogBatchState::Returning->value],
            ['fileVersion', 1],
            ['fileSha256', hash(ContentHash::ALGORITHM, 'published archive')],
            ['returnManifestSha256', hash(ContentHash::ALGORITHM, 'published return manifest')],
        ]);
        $read = false;
        return static function () use ($batch, &$read): ChangeLogBatch {
            if ($read) {
                throw new DatabaseException('Cannot read the published return batch');
            }
            $read = true;
            return $batch;
        };
    }
}

final class RecordingChangeLogArchiverAgent extends AbstractHilosChangeLogArchiverAgent
{
    /** @var list<array{string, float}> Watchdog declarations in call order */
    public array $declarations = [];

    /** @var list<string> Diagnostics emitted by the archive owner */
    public array $errors = [];

    /** @var list<string> Successful transfers and held-boundary waits logged by the archive owner */
    public array $infos = [];

    /** @var list<string> Warnings emitted by the archive owner */
    public array $warnings = [];

    /** @var list<CommandReplyDTO> Replies the command handler sent */
    public array $replies = [];

    /** Unix seconds the owner checks a backup's deadline at; a case that reaches the check sets it. */
    public float $deadlineCheckMoment;

    public float $returnCheckMoment = 100.0;

    public int $retention = 12;

    /** @var list<string> Due UTC months, oldest first */
    public array $monthsDue = [];

    /** @var list<string> Live past UTC months, oldest first */
    public array $liveMonths = [];

    /** @var array<string, ChangeLogBatch|ChangeLogArchiveBusy|Throwable> Transfer results by month; a missing result is an empty snapshot */
    public array $transferResults = [];

    /** @var list<string> UTC months attempted by the nightly pass */
    public array $attemptedMonths = [];

    /** @var list<string> UTC months passed to the forget operation */
    public array $forgottenMonths = [];

    public ?ValidationException $forgetFailure = null;

    /** Observe the declaration the real long operation sends before running its work. */
    public function __construct()
    {
        $this->bindLongOperation(function (string $what, float $seconds): void {
            $this->declarations[] = [$what, $seconds];
        });
    }

    /**
     * @param string $month Past UTC month
     * @return ChangeLogBatch|ChangeLogArchiveBusy|null Result returned through the real transfer entry point
     */
    public function transfer(string $month): ChangeLogBatch|ChangeLogArchiveBusy|null
    {
        return parent::transferMonth($month);
    }

    public function restore(string $month): ChangeLogBatch|ChangeLogArchiveBusy
    {
        return $this->returnMonth($month);
    }

    public function sendBack(string $month): ChangeLogBatch|ChangeLogArchiveBusy
    {
        return $this->sendMonthBack($month);
    }

    /** @param CommandReplyDTO $reply Reply the handler built */
    public function replyToCommand(CommandReplyDTO $reply): void
    {
        $this->replies[] = $reply;
    }

    /** @return list<CronRule> Rules returned to the worker after each tick */
    public function registeredCronRules(): array
    {
        return $this->cronRules();
    }

    /** @return float The moment the case set, in place of the wall clock */
    protected function deadlineCheckTime(): float
    {
        return $this->deadlineCheckMoment;
    }

    protected function returnCheckTime(): float
    {
        return $this->returnCheckMoment;
    }

    protected function retentionMonths(): int
    {
        return $this->retention;
    }

    /** @param array<string, true> $unmovedMonths Months the owner has tried in this pass */
    protected function firstDueMonth(int $retentionMonths, array $unmovedMonths): ?ChangeLogMonth
    {
        foreach ($this->monthsDue as $month) {
            if (!isset($unmovedMonths[$month])) {
                return ChangeLogMonth::fromString($month);
            }
        }
        return null;
    }

    /** @return list<string> Live past UTC months supplied by the test */
    protected function liveMonths(): array
    {
        return $this->liveMonths;
    }

    protected function transferMonth(string $month): ChangeLogBatch|ChangeLogArchiveBusy|null
    {
        $this->attemptedMonths[] = $month;
        $result = $this->transferResults[$month] ?? null;
        if ($result instanceof Throwable) {
            throw $result;
        }
        return $result;
    }

    /** @return array{entries: int, files: int, batch: bool} Canned cleanup counts */
    protected function forgetMonth(ChangeLogMonth $month): array
    {
        $this->forgottenMonths[] = $month->toString();
        if ($this->forgetFailure !== null) {
            throw $this->forgetFailure;
        }

        return [
            ChangeLogForgetCommandData::entries => 3,
            ChangeLogForgetCommandData::files => 2,
            ChangeLogForgetCommandData::batch => true,
        ];
    }

    /** @param string $message Information reported under the agent */
    protected function logAgentInfo(string $message): void
    {
        $this->infos[] = $message;
    }

    /** @param string $message Error reported under the agent */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }

    /** @param string $message Warning reported under the agent */
    protected function logAgentWarning(string $message): void
    {
        $this->warnings[] = $message;
    }
}

final class ArchiverUnitFsContext extends FsContext
{
    /** @param string $archive Temporary archive directory */
    public function __construct(private readonly string $archive)
    {
    }

    /** Registers the archive directory with its production cluster scope. */
    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->archive, DirectoryScope::CLUSTER);
    }
}

final class ArchiverUnitEnvAccessor extends EnvAccessor
{
    /** @param int $backupTimeout Seconds an attempt may take, as a project declares them */
    public function __construct(private readonly int $backupTimeout)
    {
        parent::__construct();
    }

    /**
     * @param string $key Environment variable name
     * @return mixed The backup timeout for its key, else the catalog answer
     */
    public function effectiveValueFor(string $key): mixed
    {
        return $key === EnvConstants::BACKUP_TIMEOUT->name ? $this->backupTimeout : parent::effectiveValueFor($key);
    }

    /** @return array<string, array<string, mixed>> Framework catalog plus the backup timeout a project declares */
    protected function getCatalog(): array
    {
        return [
            ...parent::getCatalog(),
            EnvConstants::BACKUP_TIMEOUT->name => [EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_INTEGER],
        ];
    }
}
