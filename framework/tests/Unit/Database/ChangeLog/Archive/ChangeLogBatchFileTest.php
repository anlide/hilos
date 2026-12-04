<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog\Archive;

use Closure;
use ErrorException;
use FilesystemIterator;
use Hilos\Backup\Exception\AnonymizationConfigException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnFileException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnSnapshotException;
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
use Hilos\Tests\Fixtures\ChangeLogSnapshotIoFault;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/Fixtures/ChangeLogSnapshotIoFault.php';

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

    public function testRewritePreservesHeaderRowOrderAndPreviousColumns(): void
    {
        $source = $this->directory . '/selected.jsonl.gz';
        $prepared = $this->directory . '/prepared.jsonl.gz';
        $header = ['month' => '2026-09', 'fileVersion' => 3, 'writtenAt' => 1791201600000];
        $month = ChangeLogMonth::fromString($header['month']);
        $rows = self::rows();
        unset($rows[2]['row'][ChangeLogChange::custom_trigger_name]);
        $rows[2]['row'] = array_reverse($rows[2]['row'], preserve_keys: true);
        $nextEntry = $rows[1];
        ++$nextEntry['row'][ChangeLogEntry::id];
        $rows[] = $nextEntry;
        $counts = ChangeLogBatchFile::write($source, $header, $rows);
        $digest = FsPath::hash('sha256', $source);

        $seen = [];
        $result = ChangeLogBatchFile::rewrite(
            $source,
            $prepared,
            $month,
            $header['fileVersion'],
            $digest,
            static function (ChangeLogMonth $batchMonth, string $table, array $row) use ($month, &$seen): array {
                self::assertSame($month, $batchMonth);
                $seen[] = [ChangeLogBatchFile::TABLE_KEY => $table, ChangeLogBatchFile::ROW_KEY => $row];
                if ($table === ChangeLogEntry::_table) {
                    $row[ChangeLogEntry::record_key_hash] = null;
                }
                return $row;
            },
        );

        self::assertSame($rows, $seen);
        $rows[1]['row'][ChangeLogEntry::record_key_hash] = null;
        $rows[4]['row'][ChangeLogEntry::record_key_hash] = null;
        self::assertSame($rows, iterator_to_array(ChangeLogBatchFile::read($prepared)));
        self::assertSame($this->lines($source)[0], $this->lines($prepared)[0]);
        self::assertSame($digest, FsPath::hash('sha256', $source));
        self::assertSame($counts, $result[ChangeLogBatchFile::COUNTS_KEY]);
        self::assertSame(FsPath::hash('sha256', $prepared), $result[ChangeLogBatchFile::SHA256_KEY]);
        self::assertSame(FsPath::size($prepared), $result[ChangeLogBatchFile::BYTES_KEY]);
        self::assertFileDoesNotExist($prepared . '.part');
    }

    #[DataProvider('rewriteInputMistakes')]
    public function testRewriteRefusesAnInvalidBatchWithoutFinishingTheOutput(
        string $expectedMonth,
        int $expectedVersion,
        bool $interruptedCopy,
        string $reason,
    ): void {
        $source = $this->directory . '/selected.jsonl.gz';
        $prepared = $this->directory . '/prepared.jsonl.gz';
        ChangeLogBatchFile::write($source, self::header(), self::rows());
        if ($interruptedCopy) {
            FsPath::write($source, substr(FsPath::read($source), 0, -1));
        }

        try {
            ChangeLogBatchFile::rewrite(
                $source,
                $prepared,
                ChangeLogMonth::fromString($expectedMonth),
                $expectedVersion,
                FsPath::hash('sha256', $source),
                static fn (ChangeLogMonth $month, string $table, array $row): array => $row,
            );
            self::fail('Rewrite accepted the wrong batch');
        } catch (FileReadException $failure) {
            self::assertStringContainsString($expectedMonth, $failure->getMessage());
            self::assertStringContainsString($reason, $failure->getPrevious()->getMessage());
            self::assertFileDoesNotExist($prepared);
        }
    }

    public static function rewriteInputMistakes(): iterable
    {
        yield 'different month' => ['2026-07', 1, false, 'header month or version differs'];
        yield 'different version' => ['2026-08', 2, false, 'header month or version differs'];
        yield 'interrupted copy' => ['2026-08', 1, true, 'gzip'];
    }

    public function testRewritePropagatesATransformationRefusalWithoutFinishingTheOutput(): void
    {
        $source = $this->directory . '/selected.jsonl.gz';
        $prepared = $this->directory . '/prepared.jsonl.gz';
        $header = self::header();
        ChangeLogBatchFile::write($source, $header, self::rows());
        $refusal = new AnonymizationConfigException("Journal archive month {$header['month']}: journal value classification is incomplete");

        try {
            ChangeLogBatchFile::rewrite(
                $source,
                $prepared,
                ChangeLogMonth::fromString($header['month']),
                $header['fileVersion'],
                FsPath::hash('sha256', $source),
                static function (ChangeLogMonth $month, string $table, array $row) use ($refusal): array {
                    if ($table === ChangeLogValue::_table) {
                        throw $refusal;
                    }
                    return $row;
                },
            );
            self::fail('Rewrite accepted a refused row');
        } catch (AnonymizationConfigException $failure) {
            self::assertSame($refusal, $failure);
            self::assertFileDoesNotExist($prepared);
        }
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

    public function testResumedDeletionAcceptsThePreviousColumnsAndNewPublicationRequiresTheCurrentColumns(): void
    {
        $path = $this->directory . '/previous-columns.jsonl.gz';
        $rows = self::rows();
        unset($rows[2]['row'][ChangeLogChange::custom_trigger_name]);
        $rows[2]['row'] = array_reverse($rows[2]['row'], preserve_keys: true);
        $counts = ChangeLogBatchFile::write($path, self::header(), $rows);
        $digest = FsPath::hash('sha256', $path);
        $withinPortion = static fn (Closure $work): mixed => $work();

        ChangeLogBatchFile::verifyForDeletion($path, $digest, $counts[ChangeLogEntry::_table], self::liveColumns(), $withinPortion, 1);
        self::assertSame($rows, iterator_to_array(ChangeLogBatchFile::read($path)));

        $this->expectException(FileReadException::class);
        $this->expectExceptionMessage('column set differs for ' . ChangeLogChange::_table);
        ChangeLogBatchFile::verifyAndDigest($path, $counts, self::liveColumns(), $withinPortion, 1);
    }

    #[DataProvider('mixedChangeColumnSets')]
    public function testReturnRefusesDifferentColumnSetsForTheSameTableAcrossPortions(bool $previousFirst): void
    {
        $path = $this->directory . '/mixed-columns.jsonl.gz';
        $rows = self::rows();
        $current = $rows[2];
        $previous = $current;
        unset($previous['row'][ChangeLogChange::custom_trigger_name]);
        $previous['row'][ChangeLogChange::id]++;
        $changes = $previousFirst ? [$previous, $current] : [$current, $previous];
        array_splice($rows, 2, 1, $changes);
        ChangeLogBatchFile::write($path, self::header(), $rows);

        try {
            ChangeLogBatchFile::returnPortions(
                $path,
                ChangeLogMonth::fromString('2026-08'),
                1,
                FsPath::hash('sha256', $path),
                1,
                self::liveColumns(),
                static function (): void {
                },
                portionRows: 1,
            );
            self::fail('Return accepted two column sets for one table');
        } catch (ChangeLogBatchReturnFileException $failure) {
            self::assertSame(ChangeLogBatchReturnRefusal::FileSchema, $failure->refusal);
        }
    }

    public static function mixedChangeColumnSets(): iterable
    {
        yield 'previous columns first' => [true];
        yield 'current columns first' => [false];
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

    public function testReturnKeepsReadingTheVerifiedBytesAfterThePathChanges(): void
    {
        $path = $this->directory . '/active.jsonl.gz';
        $replacement = $this->directory . '/replacement.jsonl.gz';
        $rows = self::rows();
        $bareEntry = $rows[1];
        $bareEntry['row'][ChangeLogEntry::id]++;
        $bareEntry['row'][ChangeLogEntry::receipt_id] = null;
        $counts = ChangeLogBatchFile::write($path, self::header(), [...$rows, $bareEntry]);
        ChangeLogBatchFile::write($replacement, self::header(), [$bareEntry]);
        $portions = [];
        $verified = ChangeLogBatchFile::returnPortions(
            $path,
            ChangeLogMonth::fromString('2026-08'),
            1,
            FsPath::hash('sha256', $path),
            2,
            self::liveColumns(),
            static function (array $portion) use (&$portions, $path, $replacement): void {
                if ($portions === []) {
                    FsPath::publish($replacement, $path);
                }
                $portions[] = $portion;
            },
            portionRows: 3,
        );

        self::assertSame($counts, $verified);
        self::assertSame([
            array_slice($rows, 0, 3),
            [$rows[3], $bareEntry],
        ], $portions);
        self::assertSame([$bareEntry], iterator_to_array(ChangeLogBatchFile::read($path)));
    }

    public function testReturnDetachesAndClosesTheSnapshotInVerificationPortions(): void
    {
        $path = $this->directory . '/active.jsonl.gz';
        ChangeLogBatchFile::write($path, self::header(), self::rows());
        $snapshot = [];
        $closedDuringVerification = false;
        $verify = static function (Closure $work) use (&$snapshot, &$closedDuringVerification): mixed {
            $wasOpen = is_resource($snapshot[0] ?? null);
            $result = $work();
            if (is_array($result) && is_resource($result[0] ?? null)) {
                $snapshot = $result;
                self::assertSame(0, fstat($snapshot[0])['nlink']);
            }
            if ($wasOpen && !is_resource($snapshot[0]) && !is_resource($snapshot[1])) {
                $closedDuringVerification = true;
            }
            return $result;
        };
        ChangeLogBatchFile::returnPortions(
            $path,
            ChangeLogMonth::fromString('2026-08'),
            1,
            FsPath::hash('sha256', $path),
            1,
            self::liveColumns(),
            static function (array $portion): void {
                self::assertSame(self::rows(), $portion);
            },
            $verify,
        );
        self::assertTrue($closedDuringVerification);
    }

    #[DataProvider('snapshotIoFailures')]
    public function testReturnSeparatesLocalSnapshotIoFromArchiveDamage(?int $read, ?string $close, string $diagnostic): void
    {
        $path = $this->directory . '/active.jsonl.gz';
        $counts = ChangeLogBatchFile::write($path, self::header(), self::rows());
        $digest = FsPath::hash('sha256', $path);
        $fault = new ChangeLogSnapshotIoFault($read, $close);
        $accepted = [];

        try {
            $fault->run(static function () use ($path, $digest, $fault, &$accepted): void {
                ChangeLogBatchFile::returnPortions(
                    $path,
                    ChangeLogMonth::fromString('2026-08'),
                    1,
                    $digest,
                    1,
                    self::liveColumns(),
                    static function (array $portion) use (&$accepted): void {
                        $accepted[] = $portion;
                    },
                    $fault->execute(...),
                );
            });
            self::fail('Return verification accepted a failed snapshot operation');
        } catch (FileReadException $failure) {
            self::assertNotInstanceOf(ChangeLogBatchReturnFileException::class, $failure);
            self::assertStringContainsString($diagnostic, $failure->getMessage());
        } finally {
            self::assertCount(2, $fault->handles);
            self::assertFalse(is_resource($fault->handles[0]));
            self::assertFalse(is_resource($fault->handles[1]));
        }

        self::assertSame($read === null ? [self::rows()] : [], $accepted);
        ChangeLogBatchFile::verify($path, $digest, $counts, self::liveColumns());
    }

    public static function snapshotIoFailures(): iterable
    {
        yield 'signature read' => [1, null, 'cannot read the gzip signature'];
        yield 'trailer read' => [2, null, 'cannot read the gzip trailer'];
        yield 'gzip close after successful read' => [null, 'gzip', 'gzip reader'];
        yield 'raw close after successful read' => [null, 'raw', 'raw stream'];
        yield 'primary read error when close also fails' => [1, 'gzip', 'cannot read the gzip signature'];
    }

    #[DataProvider('snapshotGzipReadFailures')]
    public function testReturnReportsSystemGzipReadFailures(
        int $readNumber,
        string|false $result,
        string $diagnostic = ChangeLogSnapshotIoFault::GZIP_READ_NOTICE,
        bool $reportNotice = true,
    ): void {
        $path = $this->directory . '/active.jsonl.gz';
        ChangeLogBatchFile::write($path, self::header(), self::rows());
        $fault = new ChangeLogSnapshotIoFault(gzipReadNumber: $readNumber, gzipRead: static function () use ($result, $diagnostic): string|false {
            ChangeLogSnapshotIoFault::emitGzipNotice($diagnostic);
            return $result;
        });
        $handler = static function (int $severity, string $message, string $file, int $line): bool {
            if (error_reporting() & $severity) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return false;
        };

        $this->expectException(ChangeLogBatchReturnSnapshotException::class);
        $this->expectExceptionMessage($diagnostic);
        $reporting = error_reporting();
        set_error_handler($handler);
        try {
            error_reporting($reportNotice ? $reporting | E_NOTICE : $reporting & ~E_NOTICE);
            $fault->run(static fn () => ChangeLogBatchFile::returnPortions(
                $path,
                ChangeLogMonth::fromString('2026-08'),
                1,
                FsPath::hash('sha256', $path),
                1,
                self::liveColumns(),
                static fn () => self::fail('A failed snapshot read accepted a portion'),
                $fault->execute(...),
            ));
        } finally {
            $restoredHandler = get_error_handler();
            restore_error_handler();
            error_reporting($reporting);
            self::assertSame($handler, $restoredHandler);
        }
    }

    public static function snapshotGzipReadFailures(): iterable
    {
        yield 'failed body read' => [2, false];
        yield 'partial body line' => [2, '{"table"'];
        // The header, four rows and end counts consumed the first six reads.
        yield 'failed read after end counts' => [7, false];
        yield 'failed body read with docref' => [2, false, ChangeLogSnapshotIoFault::GZIP_READ_DOCREF_NOTICE];
        yield 'failed body read with docref and masked notice' => [2, false, ChangeLogSnapshotIoFault::GZIP_READ_DOCREF_NOTICE, false];
    }

    public function testReturnForwardsUnrelatedGzipDiagnosticsAndRestoresTheHandler(): void
    {
        $path = $this->directory . '/active.jsonl.gz';
        ChangeLogBatchFile::write($path, self::header(), self::rows());
        $unrelatedDocref = ChangeLogSnapshotIoFault::GZIP_DOCREF_ORIGIN . 'Unrelated notice';
        $fault = new ChangeLogSnapshotIoFault(gzipReadNumber: 2, gzipRead: static function ($gzip) use ($unrelatedDocref): string|false {
            trigger_error('Unrelated user warning', E_USER_WARNING);
            ChangeLogSnapshotIoFault::emitGzipNotice('gzgets(): Unrelated notice');
            ChangeLogSnapshotIoFault::emitGzipNotice($unrelatedDocref);
            return gzgets($gzip);
        });
        $diagnostics = [];
        $handler = static function (int $severity, string $message) use (&$diagnostics): bool {
            $diagnostics[] = [$severity, $message];
            return true;
        };
        set_error_handler($handler);
        try {
            $fault->run(static fn () => ChangeLogBatchFile::returnPortions(
                $path,
                ChangeLogMonth::fromString('2026-08'),
                1,
                FsPath::hash('sha256', $path),
                1,
                self::liveColumns(),
                static function (array $portion) use ($handler): void {
                    self::assertSame(self::rows(), $portion);
                    self::assertSame($handler, get_error_handler());
                },
                $fault->execute(...),
            ));
            self::assertSame($handler, get_error_handler());
        } finally {
            restore_error_handler();
        }

        self::assertSame([
            [E_USER_WARNING, 'Unrelated user warning'],
            [E_NOTICE, 'gzgets(): Unrelated notice'],
            [E_NOTICE, $unrelatedDocref],
        ], $diagnostics);
    }

    #[DataProvider('malformedArchives')]
    public function testReturnAndScanRejectMalformedArchives(string $compressed, string $diagnostic): void
    {
        $path = $this->directory . '/malformed.jsonl.gz';
        FsPath::write($path, $compressed);
        try {
            ChangeLogBatchFile::returnPortions(
                $path,
                ChangeLogMonth::fromString('2026-08'),
                1,
                FsPath::hash('sha256', $path),
                1,
                self::liveColumns(),
                static fn () => self::fail('A malformed archive was accepted'),
            );
            self::fail('Return verification accepted a malformed archive');
        } catch (ChangeLogBatchReturnFileException $failure) {
            self::assertSame(ChangeLogBatchReturnRefusal::FileDamaged, $failure->refusal);
            self::assertStringContainsString($diagnostic, $failure->getPrevious()->getMessage());
        }

        $this->expectException(FileReadException::class);
        $this->expectExceptionMessage($diagnostic);
        iterator_to_array(ChangeLogBatchFile::read($path));
    }

    public static function malformedArchives(): iterable
    {
        yield 'valid signature but no trailer' => ["\x1f\x8b\x08", 'cannot locate the gzip trailer'];
        $compressed = gzencode("{}\n");
        $compressed[10] = "\xff";
        yield 'corrupted deflate data' => [$compressed, 'cannot read the gzip stream'];
        yield 'complete gzip with an incomplete line' => [gzencode('{"format":"hilos-change-log-batch"}'), 'incomplete JSONL line'];
    }

    public function testReturnKeepsASmallOperationInOnePortion(): void
    {
        $path = $this->directory . '/operations.jsonl.gz';
        $rows = self::rows();
        $firstReceipt = $rows[0];
        $firstReceipt['row'][ChangeLogReceipt::id]--;
        $counts = ChangeLogBatchFile::write($path, self::header(), [$firstReceipt, ...$rows]);
        $portions = [];
        $verified = ChangeLogBatchFile::returnPortions(
            $path,
            ChangeLogMonth::fromString('2026-08'),
            1,
            FsPath::hash('sha256', $path),
            1,
            self::liveColumns(),
            static function (array $portion) use (&$portions): void {
                $portions[] = $portion;
            },
            portionRows: 4,
        );

        self::assertSame($counts, $verified);
        self::assertSame([[$firstReceipt], $rows], $portions);
    }

    #[DataProvider('returnFileMismatches')]
    public function testReturnDiagnosesFileFailures(string $fixture, ChangeLogBatchReturnRefusal $refusal): void
    {
        $path = $this->directory . '/active.jsonl.gz';
        $header = self::header();
        $rows = self::rows();
        $entries = 1;
        switch ($fixture) {
            case 'month':
                $header['month'] = '2026-07';
                break;
            case 'version':
                $header['fileVersion']++;
                break;
            case 'entries':
                $entries++;
                break;
            case 'schema':
            case 'interrupted':
            case 'digest':
                unset($rows[3]['row'][ChangeLogValue::old_value]);
                break;
        }
        $digest = str_repeat('0', 64);
        if ($fixture !== 'missing') {
            ChangeLogBatchFile::write($path, $header, $rows);
            if ($fixture === 'interrupted') {
                FsPath::write($path, substr(FsPath::read($path), 0, -1));
            }
            if ($fixture !== 'digest') {
                $digest = FsPath::hash('sha256', $path);
            }
        }

        try {
            ChangeLogBatchFile::returnPortions(
                $path,
                ChangeLogMonth::fromString('2026-08'),
                1,
                $digest,
                $entries,
                self::liveColumns(),
                static fn () => self::fail('An unverified operation was accepted'),
            );
            self::fail('Return verification accepted a different or incomplete file');
        } catch (ChangeLogBatchReturnFileException $failure) {
            self::assertSame($refusal, $failure->refusal);
        }
    }

    public static function returnFileMismatches(): iterable
    {
        yield 'absent file' => ['missing', ChangeLogBatchReturnRefusal::FileMissing];
        yield 'archive for another month' => ['month', ChangeLogBatchReturnRefusal::FileDamaged];
        yield 'archive for another version' => ['version', ChangeLogBatchReturnRefusal::FileDamaged];
        yield 'metadata for another entry count' => ['entries', ChangeLogBatchReturnRefusal::FileDamaged];
        yield 'confirmed file from a different journal schema' => ['schema', ChangeLogBatchReturnRefusal::FileSchema];
        yield 'interrupted copy from a different journal schema' => ['interrupted', ChangeLogBatchReturnRefusal::FileDamaged];
        yield 'unconfirmed file from a different journal schema' => ['digest', ChangeLogBatchReturnRefusal::FileDamaged];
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
                ChangeLogChange::custom_trigger_name => null,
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
