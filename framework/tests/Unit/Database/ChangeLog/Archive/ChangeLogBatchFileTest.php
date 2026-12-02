<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog\Archive;

use FilesystemIterator;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Fs\Exception\FileAlreadyExistsException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeLogBatchFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/hilos-change-log-batch-' . uniqid('', true);
        self::assertTrue(mkdir($this->directory));
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->directory) as $file) {
            FsPath::delete($file->getPathname());
        }
        FsPath::removeDirectory($this->directory);
    }

    public function testStreamsSqlRowsAndPreservesTheWireValues(): void
    {
        $path = $this->directory . '/2026-08.v1.jsonl.gz.part';
        $read = ChangeLogBatchFile::read($path);
        $rows = self::rows();
        $counts = ChangeLogBatchFile::write($path, self::header(), self::stream($rows));
        self::assertSame([
            ChangeLogReceipt::_table => 1,
            ChangeLogEntry::_table => 1,
            ChangeLogChange::_table => 1,
            ChangeLogValue::_table => 1,
        ], $counts);
        self::assertSame($rows, iterator_to_array($read));
        ChangeLogBatchFile::verify($path, FsPath::hash('sha256', $path), $counts, self::liveColumns());

        $lines = $this->lines($path);
        self::assertCount(7, $lines);
        self::assertSame('', $lines[6]);
        self::assertSame([
            'format' => 'hilos-change-log-batch',
            'formatVersion' => 1,
            'month' => '2026-08',
            'fileVersion' => 1,
            'writtenAt' => 1788220800000,
        ], json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR));

        $entry = json_decode($lines[2], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(9007199254740993, $entry['row'][ChangeLogEntry::id]);
        self::assertSame(str_repeat('abcd', 16), $entry['row'][ChangeLogEntry::record_key_hash]);
        self::assertSame(['end' => $counts], json_decode($lines[5], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testNamesEachVersionAndExclusivePublicationKeepsTheExistingFile(): void
    {
        $month = ChangeLogMonth::fromString('2026-08');
        self::assertSame('2026-08.v1.jsonl.gz', ChangeLogBatchFile::fileName($month, 1));
        self::assertSame('2026-08.v2.jsonl.gz', ChangeLogBatchFile::fileName($month, 2));

        $path = $this->directory . '/' . ChangeLogBatchFile::fileName($month, 1);
        $partPath = $path . '.part';
        ChangeLogBatchFile::write($partPath, self::header(), self::rows());
        FsPath::publishExclusive($partPath, $path);
        self::assertFileDoesNotExist($partPath);
        $before = FsPath::hash('sha256', $path);

        $emptyCounts = ChangeLogBatchFile::write($partPath, self::header(), []);
        try {
            FsPath::publishExclusive($partPath, $path);
            self::fail('An existing version must survive a second publication');
        } catch (FileAlreadyExistsException) {
            self::assertSame($before, FsPath::hash('sha256', $path));
            self::assertSame([], iterator_to_array(ChangeLogBatchFile::read($partPath)));
            ChangeLogBatchFile::verify($partPath, null, $emptyCounts, self::liveColumns());
        }
    }

    public function testVerifyRefusesAnInterruptedGzipCopyEvenWithCompleteJsonLines(): void
    {
        $path = $this->directory . '/interrupted.jsonl.gz.part';
        $counts = ChangeLogBatchFile::write($path, self::header(), self::rows());
        FsPath::write($path, substr(FsPath::read($path), 0, -1));

        $this->assertVerificationRefused($path, $counts, 'gzip');
    }

    public function testVerifyRefusesACompleteGzipStreamWithoutEndCounts(): void
    {
        $path = $this->directory . '/missing-end.jsonl.gz.part';
        $counts = ChangeLogBatchFile::write($path, self::header(), self::rows());
        $lines = $this->lines($path);
        array_splice($lines, -2, 1);
        FsPath::write($path, gzencode(implode("\n", $lines)));

        $this->assertVerificationRefused($path, $counts, 'missing end counts');
    }

    public function testVerifyRefusesEndCountsCopiedFromAnotherBatch(): void
    {
        $path = $this->directory . '/mixed-batches.jsonl.gz.part';
        $other = $this->directory . '/empty-batch.jsonl.gz.part';
        $counts = ChangeLogBatchFile::write($path, self::header(), self::rows());
        ChangeLogBatchFile::write($other, self::header(), []);
        $lines = $this->lines($path);
        $lines[5] = $this->lines($other)[1];
        FsPath::write($path, gzencode(implode("\n", $lines)));

        $this->assertVerificationRefused($path, $counts, 'end counts differ');
    }

    #[DataProvider('mismatchedColumns')]
    public function testVerifyRefusesARowFromADifferentColumnSet(array $row): void
    {
        $path = $this->directory . '/different-schema.jsonl.gz.part';
        $counts = ChangeLogBatchFile::write($path, self::header(), [['table' => ChangeLogValue::_table, 'row' => $row]]);

        $this->assertVerificationRefused($path, $counts, 'column set differs');
    }

    public static function mismatchedColumns(): iterable
    {
        $row = self::rows()[3]['row'];
        yield 'extra column' => [$row + ['value_note' => '']];
        unset($row[ChangeLogValue::old_value]);
        yield 'missing nullable column' => [$row];
    }

    public function testVerifyRefusesAnExpectedCountFromAnotherBatch(): void
    {
        $path = $this->directory . '/expected-count.jsonl.gz.part';
        $counts = ChangeLogBatchFile::write($path, self::header(), self::rows());
        ++$counts[ChangeLogValue::_table];

        $this->assertVerificationRefused($path, $counts, 'expected counts differ');
    }

    public function testVerifyRefusesTheDigestOfAnotherFile(): void
    {
        $path = $this->directory . '/first.jsonl.gz.part';
        $other = $this->directory . '/second.jsonl.gz.part';
        $counts = ChangeLogBatchFile::write($path, self::header(), self::rows());
        ChangeLogBatchFile::write($other, self::header(), []);

        $this->assertVerificationRefused($path, $counts, 'SHA-256 differs', FsPath::hash('sha256', $other));
    }

    public function testReadReportsTheMissingFileOnIteration(): void
    {
        $path = $this->directory . '/absent.jsonl.gz';
        $rows = ChangeLogBatchFile::read($path);

        $this->expectException(FileReadException::class);
        $this->expectExceptionMessage($path);
        iterator_to_array($rows);
    }

    public function testWriteReportsAPathInAMissingDirectory(): void
    {
        $path = $this->directory . '/absent/2026-08.v1.jsonl.gz.part';
        $this->expectException(FileWriteException::class);
        $this->expectExceptionMessage($path);

        ChangeLogBatchFile::write($path, self::header(), self::rows());
    }

    private function assertVerificationRefused(string $path, array $counts, string $reason, ?string $sha256 = null): void
    {
        try {
            ChangeLogBatchFile::verify($path, $sha256, $counts, self::liveColumns());
            self::fail('Verification accepted the wrong batch');
        } catch (FileReadException $error) {
            self::assertStringContainsString($path, $error->getMessage());
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }

    private function lines(string $path): array
    {
        $jsonl = gzdecode(FsPath::read($path));
        self::assertIsString($jsonl);

        return explode("\n", $jsonl);
    }

    private static function header(): array
    {
        return ['month' => '2026-08', 'fileVersion' => 1, 'writtenAt' => 1788220800000];
    }

    private static function liveColumns(): array
    {
        return [
            ChangeLogReceipt::_table => ChangeLogReceipt::_columns,
            ChangeLogEntry::_table => ChangeLogEntry::_columns,
            ChangeLogChange::_table => ChangeLogChange::_columns,
            ChangeLogValue::_table => ChangeLogValue::_columns,
        ];
    }

    private static function rows(): array
    {
        return [
            ['table' => ChangeLogReceipt::_table, 'row' => [
                ChangeLogReceipt::id => 41,
                ChangeLogReceipt::created_at => 1788220799999,
                ChangeLogReceipt::actor_user_id => null,
                ChangeLogReceipt::subject_user_id => null,
                ChangeLogReceipt::session_id => null,
                ChangeLogReceipt::channel => JournalReceiptData::CHANNEL_MIGRATION,
                ChangeLogReceipt::action => 'migration.up.12',
                ChangeLogReceipt::agent => null,
                ChangeLogReceipt::source => 'update_notes.sql',
                ChangeLogReceipt::open_handovers => 0,
            ]],
            ['table' => ChangeLogEntry::_table, 'row' => [
                ChangeLogEntry::id => 9007199254740993,
                ChangeLogEntry::created_at => 1788220800000,
                ChangeLogEntry::receipt_id => 41,
                ChangeLogEntry::table_id => 7,
                ChangeLogEntry::record_key => '[17]',
                ChangeLogEntry::record_key_hash => str_repeat("\xab\xcd", 16),
                ChangeLogEntry::mutation_type => 'update',
            ]],
            ['table' => ChangeLogChange::_table, 'row' => [
                ChangeLogChange::id => 23,
                ChangeLogChange::created_at => 1788220800000,
                ChangeLogChange::log_id => 9007199254740993,
                ChangeLogChange::field_id => 15,
                ChangeLogChange::kind => 'long',
                ChangeLogChange::old_present => 1,
                ChangeLogChange::new_present => 1,
                ChangeLogChange::old_value => null,
                ChangeLogChange::new_value => null,
            ]],
            ['table' => ChangeLogValue::_table, 'row' => [
                ChangeLogValue::id => 31,
                ChangeLogValue::created_at => 1788220800000,
                ChangeLogValue::change_id => 23,
                ChangeLogValue::old_value => '',
                ChangeLogValue::new_value => str_repeat("Łódź\n東京\r\n", 3000),
            ]],
        ];
    }

    private static function stream(array $rows): iterable
    {
        yield from $rows;
    }
}
