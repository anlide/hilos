<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\BackupJournalArchive;
use Hilos\Backup\BackupJournalArchiveBatch;
use Hilos\Backup\BackupJournalArchiveMeta;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchiveOmission;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the journal archive list a full copy carries in its metadata: building it from
 * the batch list the run fixed and the placement of the archived files, and the warnings it
 * names for the batches the copy did not take.
 */
final class BackupJournalArchiveMetaTest extends TestCase
{
    public function testTheListFollowsTheWindowAndThePlacementOfEachArchivedFile(): void
    {
        $list = BackupJournalArchiveMeta::fromWindow($this->window(), [
            '2026-01' => null,
            '2026-02' => BackupJournalArchiveOmission::Missing,
            '2026-04' => BackupJournalArchiveOmission::Damaged,
        ]);

        $this->assertSame(
            [
                [
                    'month' => '2026-01',
                    'state' => 'archived',
                    'fileVersion' => 2,
                    'sha256' => str_repeat('a1', 32),
                    'fileStatus' => 'included',
                    'omissionReason' => null,
                ],
                [
                    'month' => '2026-02',
                    'state' => 'archived',
                    'fileVersion' => 1,
                    'sha256' => null,
                    'fileStatus' => 'not_taken',
                    'omissionReason' => 'missing',
                ],
                [
                    'month' => '2026-03',
                    'state' => 'returned',
                    'fileVersion' => 4,
                    'sha256' => str_repeat('c3', 32),
                    'fileStatus' => 'in_sql',
                    'omissionReason' => null,
                ],
                [
                    'month' => '2026-04',
                    'state' => 'archived',
                    'fileVersion' => 3,
                    'sha256' => str_repeat('d4', 32),
                    'fileStatus' => 'not_taken',
                    'omissionReason' => 'damaged',
                ],
            ],
            $list->toArray()[BackupJournalArchiveMeta::batches],
        );
    }

    public function testAnEmptyWindowBuildsAnEmptyListOfVersionOne(): void
    {
        $list = BackupJournalArchiveMeta::fromWindow(new BackupJournalArchive([]), []);

        $this->assertSame([], $list->batches);
        $this->assertSame(['version' => 1, 'batches' => []], $list->toArray());
        $this->assertSame([], $list->warnings());
    }

    public function testAnArchivedMonthWithoutAPlacementIsAProgramError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('2026-04');
        BackupJournalArchiveMeta::fromWindow($this->window(), [
            '2026-01' => null,
            '2026-02' => BackupJournalArchiveOmission::Damaged,
        ]);
    }

    public function testAPlacementForAReturnedMonthIsAProgramError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('2026-03');
        BackupJournalArchiveMeta::fromWindow($this->window(), [
            '2026-01' => null,
            '2026-02' => BackupJournalArchiveOmission::Damaged,
            '2026-03' => null,
            '2026-04' => null,
        ]);
    }

    public function testAPlacementForAMonthOutsideTheWindowIsAProgramError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('2025-12');
        BackupJournalArchiveMeta::fromWindow($this->window(), [
            '2025-12' => null,
            '2026-01' => null,
            '2026-02' => BackupJournalArchiveOmission::Damaged,
            '2026-04' => null,
        ]);
    }

    public function testWarningsNameTheMonthAndTheReasonOfEachBatchNotTaken(): void
    {
        $list = BackupJournalArchiveMeta::fromWindow($this->window(), [
            '2026-04' => BackupJournalArchiveOmission::Missing,
            '2026-02' => BackupJournalArchiveOmission::Damaged,
            '2026-01' => null,
        ]);

        $this->assertSame(
            [
                'journal archive month 2026-02 not taken into the copy: its archive file does not match the digest'
                    . ' the journal names for it',
                'journal archive month 2026-04 not taken into the copy: its archive file is missing',
            ],
            $list->warnings(),
        );
    }

    public function testATakenOrReturnedBatchNamesNoWarning(): void
    {
        // Every archived batch here names its file: one that names no digest is never taken.
        $window = new BackupJournalArchive([
            new BackupJournalArchiveBatch('2026-01', ChangeLogBatchState::Archived, 2, str_repeat('a1', 32), 2048),
            new BackupJournalArchiveBatch('2026-02', ChangeLogBatchState::Archived, 1, str_repeat('b2', 32), 1024),
            new BackupJournalArchiveBatch('2026-03', ChangeLogBatchState::Returned, 4, str_repeat('c3', 32), 512),
            new BackupJournalArchiveBatch('2026-04', ChangeLogBatchState::Archived, 3, str_repeat('d4', 32), 4096),
        ]);
        $list = BackupJournalArchiveMeta::fromWindow($window, [
            '2026-01' => null,
            '2026-02' => null,
            '2026-04' => null,
        ]);

        $this->assertSame([], $list->warnings());
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04'], array_map(
            static fn(BackupJournalArchiveMetaBatch $batch): string => $batch->month,
            $list->batches,
        ));
    }

    /**
     * Three archived batches around a returned one; the second archived names no digest in the SQL.
     */
    private function window(): BackupJournalArchive
    {
        return new BackupJournalArchive([
            new BackupJournalArchiveBatch('2026-01', ChangeLogBatchState::Archived, 2, str_repeat('a1', 32), 2048),
            new BackupJournalArchiveBatch('2026-02', ChangeLogBatchState::Archived, 1, null, null),
            new BackupJournalArchiveBatch('2026-03', ChangeLogBatchState::Returned, 4, str_repeat('c3', 32), 512),
            new BackupJournalArchiveBatch('2026-04', ChangeLogBatchState::Archived, 3, str_repeat('d4', 32), 4096),
        ]);
    }
}
