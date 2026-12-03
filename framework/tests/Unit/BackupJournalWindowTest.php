<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\BackupJournalArchiveBatch;
use Hilos\Backup\BackupJournalWindow;
use Hilos\Backup\Exception\BackupDumpFailedException;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBusy;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\View\Collection\ChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The window a full copy takes the journal's SQL and the archive batch list in (HIL-2393).
 *
 * The boundary is the real one, over a real archive directory: a case that needs it held by
 * somebody else holds it itself around the window, which is what another process holding it looks
 * like from here - the lock is per open file. The batch list is a mounted stand-in, and the dump is
 * a closure that records being called.
 */
final class BackupJournalWindowTest extends TestCase
{
    /** A deadline that has already passed: the window makes its one attempt and gives up. */
    private const float PAST_DEADLINE = 0.0;

    private ?HilosDbContext $previousDb;

    private ?FsContext $previousFs;

    /** Real archive directory the boundary's service file lands in. */
    private string $archive;

    /** How many times the dump ran. */
    private int $dumps = 0;

    /** Mounts a real archive directory and keeps the facades for tear-down. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousFs = Hilos::$fs;
        $this->archive = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hilos-backup-window-' . uniqid('', true);
        Hilos::$fs = new BackupJournalWindowFsContext($this->archive);
        Hilos::$fs->configure();
    }

    /** Removes the archive directory and restores the facades. */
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
        Hilos::$db = $this->previousDb;
        parent::tearDown();
    }

    public function testASettledArchiveIsListedByMonthAndTheDumpRunsInsideTheBoundary(): void
    {
        $this->mountBatches(
            $this->batch('2026-10', ChangeLogBatchState::Returned, 2, 'b2', 2048),
            $this->batch('2026-08', ChangeLogBatchState::Archived, 1, 'a1', 1024),
        );

        $archive = new BackupJournalWindow(self::PAST_DEADLINE)->take(function (): void {
            ++$this->dumps;
            self::assertSame(ChangeLogArchiveBusy::BoundaryHeld, ChangeLogArchiveBoundary::tryHold(static fn (): bool => true));
        });

        self::assertSame(1, $this->dumps);
        self::assertEquals([
            new BackupJournalArchiveBatch('2026-08', ChangeLogBatchState::Archived, 1, 'a1', 1024),
            new BackupJournalArchiveBatch('2026-10', ChangeLogBatchState::Returned, 2, 'b2', 2048),
        ], $archive->batches);
        self::assertTrue(ChangeLogArchiveBoundary::tryHold(static fn (): bool => true), 'The window kept the boundary');
    }

    public function testABatchStillMovingRefusesTheCopyWithTheEarliestSuchMonthAndDumpsNothing(): void
    {
        $this->mountBatches(
            $this->batch('2026-11', ChangeLogBatchState::Transferring, 1, null, null),
            $this->batch('2026-10', ChangeLogBatchState::Archived, 1, 'a1', 1024),
            $this->batch('2026-09', ChangeLogBatchState::Returning, 1, 'r1', 512),
        );

        try {
            new BackupJournalWindow(self::PAST_DEADLINE)->take(function (): void {
                ++$this->dumps;
            });
            self::fail('A moving batch did not refuse the copy');
        } catch (BackupDumpFailedException $refusal) {
            self::assertStringContainsString('2026-09', $refusal->getMessage());
        }

        self::assertSame(0, $this->dumps);
        self::assertTrue(ChangeLogArchiveBoundary::tryHold(static fn (): bool => true), 'The refusal kept the boundary');
    }

    public function testABoundaryHeldPastTheDeadlineRefusesTheCopyWithoutReadingOrDumping(): void
    {
        $batches = $this->mountBatches();
        $batches->expects(self::never())->method('queryPageItems');

        $refusal = ChangeLogArchiveBoundary::tryHold(function (): ?BackupDumpFailedException {
            try {
                new BackupJournalWindow(self::PAST_DEADLINE)->take(function (): void {
                    ++$this->dumps;
                });
            } catch (BackupDumpFailedException $refusal) {
                return $refusal;
            }

            return null;
        });

        self::assertInstanceOf(BackupDumpFailedException::class, $refusal, 'A held boundary did not refuse the copy');
        self::assertSame(0, $this->dumps);
        self::assertTrue(ChangeLogArchiveBoundary::tryHold(static fn (): bool => true), 'The refused window kept the boundary');
    }

    public function testAFailedDumpLetsTheBoundaryGo(): void
    {
        $this->mountBatches($this->batch('2026-08', ChangeLogBatchState::Archived, 1, 'a1', 1024));
        $failure = new BackupDumpFailedException('mysqldump exited with code 2: connection refused');

        try {
            new BackupJournalWindow(self::PAST_DEADLINE)->take(static function () use ($failure): void {
                throw $failure;
            });
            self::fail('A failed dump did not fail the window');
        } catch (BackupDumpFailedException $thrown) {
            self::assertSame($failure, $thrown);
        }

        self::assertTrue(ChangeLogArchiveBoundary::tryHold(static fn (): bool => true), 'The failed dump kept the boundary');
    }

    /**
     * Mounts the batch collection answering one page that holds the given batches.
     *
     * @param ChangeLogBatch ...$rows Batches the page holds
     * @return ChangeLogBatches&MockObject The mounted collection
     */
    private function mountBatches(ChangeLogBatch ...$rows): ChangeLogBatches&MockObject
    {
        $batches = $this->createMock(ChangeLogBatches::class);
        $batches->method('queryPageItems')->willReturn([TableConstants::RESULT_KEY_ROWS => $rows]);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::changeLogBatches)->willReturn($batches);
        Hilos::$db = $db;

        return $batches;
    }

    /**
     * @param string $month UTC month in YYYY-MM form
     * @param ChangeLogBatchState $state Persisted state
     * @param int $fileVersion Archive file version
     * @param ?string $fileSha256 Archive file digest
     * @param ?int $fileBytes Archive file size
     * @return ChangeLogBatch Batch answering those facts
     */
    private function batch(
        string $month,
        ChangeLogBatchState $state,
        int $fileVersion,
        ?string $fileSha256,
        ?int $fileBytes,
    ): ChangeLogBatch {
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->willReturnMap([
            ['month', $month],
            ['state', $state->value],
            ['fileVersion', $fileVersion],
            ['fileSha256', $fileSha256],
            ['file_bytes', $fileBytes],
        ]);

        return $batch;
    }
}

/**
 * File-system context registering only the archive directory, with its production cluster scope.
 */
final class BackupJournalWindowFsContext extends FsContext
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
