<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\Database;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBusy;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnChunk;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnManifest;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnSnapshotException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryFilter;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogField;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogTable;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Database\ResultSet\ResultSetCollection;
use Hilos\Database\Schema\ChangeLogArchiveTablesWithoutEntity;
use Hilos\Database\View\Item\ChangeLogBatch as BatchView;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Tests\Fixtures\ChangeLogSnapshotIoFault;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;

require_once dirname((new ReflectionClass(FsPath::class))->getFileName(), 3) . '/tests/Fixtures/ChangeLogSnapshotIoFault.php';

/** Round trips archive operations across real commits under the archive owner's claim. */
final class ChangeLogArchiveReturnIntegrationTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-return-flow-test';
    private const string MONTH = '2003-03';
    private const string LATER_MONTH = '2003-05';
    private const int ERASED_ACTOR = 940003;
    private const string VERIFY = 'return change log ' . self::MONTH . ': verify';
    private const string INSERT = 'return change log ' . self::MONTH . ': insert';
    private const string UNDO = 'return change log ' . self::MONTH . ': undo';

    /** @var array<string, list<array{int, int}>> */
    private array $keys = [];
    private ?int $tableId = null;
    private ?int $fieldId = null;

    protected function setUp(): void
    {
        parent::setUp();
        OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
    }

    protected function tearDown(): void
    {
        try {
            $rows = ChangeLogBatchRows::forJournal();
            self::underOwner(fn () => $rows->delete($this->keys));
            foreach ([self::MONTH, self::LATER_MONTH] as $month) {
                foreach ([ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE, ChangeLogBatch::_table] as $table) {
                    self::sql('DELETE FROM ' . self::table($table) . ' WHERE month = ?', [$month]);
                }
                foreach ([1, 2] as $version) {
                    $path = self::archivePath($version, $month);
                    FsPath::delete($path);
                    FsPath::delete($path . '.part');
                }
            }
            self::sql('DELETE FROM ' . self::table(ChangeLogField::_table) . ' WHERE id = ?', [$this->fieldId]);
            self::sql('DELETE FROM ' . self::table(ChangeLogTable::_table) . ' WHERE id = ?', [$this->tableId]);
            // Cleanup removes fixture batches outside their ORM actions.
            Hilos::$db->forgetLoadedDataForTest();
        } finally {
            TruthSourceRegistry::unregisterAgent(self::OWNER);
            parent::tearDown();
        }
    }

    public function testRestoresTheWholeOperationAndProtectsTheMonthUntilSentBack(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $triggerName = 'TrackBodyChange';
        [$receipt, $crossMonth, $bare] = $this->createOperation($month, $triggerName);
        $return = new ChangeLogBatchReturn(portionRows: 4);
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->returnMonth($month)),
            'Month ' . self::MONTH . ' is not in the archive',
        );
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->request($month)),
            'Month ' . self::MONTH . ' is not in the archive',
        );
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->sendBack($month)),
            'Only a returned month can be sent back',
        );

        $partitions = self::partitions();
        $archive = $this->archive($month);
        $before = self::storedBatch();
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->sendBack($month)),
            'Only a returned month can be sent back',
        );
        $restored = self::underOwner(fn () => $return->returnMonth($month));
        self::assertSame(ChangeLogBatchState::Returned->value, $restored->state);
        self::assertSame($before[ChangeLogBatch::file_sha256], FsPath::hash('sha256', self::archivePath()));
        self::assertSame($partitions, self::partitions());
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        self::assertSame(0, self::chunkCount());
        foreach ([ChangeLogBatch::file_sha256, ChangeLogBatch::file_version, ChangeLogBatch::file_bytes, ChangeLogBatch::entries,
            ChangeLogBatch::database_bytes, ChangeLogBatch::open_receipts] as $field) {
            self::assertSame($before[$field], self::storedBatch()[$field], $field);
        }
        foreach (ChangeLogBatchFile::read(self::archivePath()) as $item) {
            $table = $item[ChangeLogBatchFile::TABLE_KEY];
            $row = $item[ChangeLogBatchFile::ROW_KEY];
            if ($table === ChangeLogChange::_table) {
                self::assertSame($triggerName, $row[ChangeLogChange::custom_trigger_name]);
                self::assertSame($triggerName, Hilos::$db->changeLogChanges[(int)$row[ChangeLogChange::id]]->custom_trigger_name);
            }
            $live = self::sql(
                'SELECT * FROM ' . self::table($table) . ' WHERE id = ? AND created_at = ?',
                [$row[ChangeLogEntry::id], $row[ChangeLogEntry::created_at]],
            )->rows();
            self::assertCount(1, $live);
            self::assertSame(array_map(static fn ($value) => is_int($value) ? (string)$value : $value, $row), $live[0]);
        }

        $feed = Hilos::$db->changeLogReceipts->feedWindow(
            new ChangeLogFeedFilter(table: self::OWNER), null, TableAnchorDirection::After, 50,
        )->toArray();
        self::assertCount(2, $feed);
        self::assertSame([$receipt], array_values(array_filter(array_map(static fn ($item) => $item->receipt?->id, $feed))));
        self::assertSame([$bare], array_values(array_filter(array_map(static fn ($item) => $item->entry?->id, $feed))));
        $history = Hilos::$db->changeLogEntries->historyWindow(
            self::OWNER, new ChangeLogHistoryFilter(), true, null, TableAnchorDirection::After, 50,
        )->toArray();
        self::assertCount(2, $history);
        $byEntry = [];
        foreach ($history as $item) {
            $byEntry[$item->entry->id] = $item;
        }
        self::assertNull($byEntry[$bare]->receipt);
        self::assertSame($receipt, $byEntry[$crossMonth]->receipt->id);
        self::assertSame($month->endMs(), $byEntry[$crossMonth]->entry->createdAt);
        self::assertSame('Deleted user #' . self::ERASED_ACTOR, $byEntry[$crossMonth]->receipt->actor->label);
        self::assertSame(2, (int)self::sql(
            'SELECT open_handovers FROM ' . self::table(ChangeLogReceipt::_table) . ' WHERE id = ?', [$receipt],
        )->field('open_handovers'));

        self::underOwner(fn () => $return->returnMonth($month));
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        self::underOwner(fn () => $return->sendBack($month));
        $this->assertBatch(ChangeLogBatchState::Returned);
        self::underOwner(fn () => $return->returnMonth($month));
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        self::underOwner(fn () => $return->sendBack($month));

        $version = $archive->fileVersion;
        $archive = $this->archive($month);
        self::assertSame($version + 1, $archive->fileVersion);
        self::assertSame($before[ChangeLogBatch::file_sha256], FsPath::hash('sha256', self::archivePath()));
    }

    public function testFirstTickResumesAfterAWholeOperationCommits(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $this->archive($month);
        $snapshotNames = self::returnSnapshotNames();
        $namesAfterCommit = null;
        self::interruptReturnAfter($month, static function (string $label) use (&$namesAfterCommit): bool {
            if ($label !== self::INSERT) {
                return false;
            }
            $namesAfterCommit = self::returnSnapshotNames();
            return true;
        });

        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        self::assertSame(2, self::chunkCount());
        $this->assertJournalKeys([1, 1, 0, 1, 1]);

        $owner = self::firstOwnerTick();
        self::assertSame([], $owner->errors);
        self::assertCount(2, array_keys($owner->declarations, self::INSERT, true));
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $this->assertJournalKeys([1, 1, 1, 1, 1]);
        self::assertSame(0, self::chunkCount());
        self::assertSame($snapshotNames, $namesAfterCommit, 'The live snapshot must already be unlinked when an operation commits');
    }

    #[DataProvider('localSnapshotReadFailures')]
    public function testLocalSnapshotReadFailureKeepsTheCommittedPortionForRetry(ChangeLogSnapshotIoFault $fault, string $diagnostic): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $this->archive($month);
        self::interruptReturnAfter($month, static fn (string $label): bool => $label === self::INSERT);
        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        $this->assertJournalKeys([1, 1, 0, 1, 1]);
        $digest = self::storedBatch()[ChangeLogBatch::return_manifest_sha256];

        $executor = static fn (string $label, int $seconds, Closure $work): mixed => $fault->execute($work);
        $reported = [];
        $report = static function (HilosException $failure) use (&$reported): void {
            $reported[] = $failure;
        };
        $replay = new ChangeLogBatchReturn($executor, 4);
        try {
            $fault->run(static fn () => self::underOwner(static fn () => $replay->returnMonth($month, $report)));
            self::fail('Expected the local snapshot read to fail');
        } catch (ValidationException $failure) {
            $this->assertBatch(ChangeLogBatchState::Returning, published: true);
            self::assertSame($digest, self::storedBatch()[ChangeLogBatch::return_manifest_sha256]);
            self::assertSame(2, self::chunkCount());
            $this->assertJournalKeys([1, 1, 0, 1, 1]);
            self::assertSame('Month ' . self::MONTH . ' could not finish returning to the database', $failure->getMessage());
            self::assertInstanceOf(ChangeLogBatchReturnSnapshotException::class, $failure->getPrevious());
            self::assertCount(1, $reported);
            self::assertSame($failure->getPrevious(), $reported[0]->getPrevious());
            self::assertStringContainsString($diagnostic, $reported[0]->getMessage());
        }

        $owner = self::firstOwnerTick();
        self::assertSame([], $owner->errors);
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $this->assertJournalKeys([1, 1, 1, 1, 1]);
        self::assertSame(0, self::chunkCount());
    }

    public static function localSnapshotReadFailures(): iterable
    {
        yield 'raw signature' => [new ChangeLogSnapshotIoFault(readNumber: 1), 'cannot read the gzip signature'];
        foreach ([
            'gzip body' => ChangeLogSnapshotIoFault::GZIP_READ_NOTICE,
            'gzip body with docref' => ChangeLogSnapshotIoFault::GZIP_READ_DOCREF_NOTICE,
        ] as $case => $diagnostic) {
            yield $case => [
                new ChangeLogSnapshotIoFault(gzipReadNumber: 2, gzipRead: static function () use ($diagnostic): false {
                    ChangeLogSnapshotIoFault::emitGzipNotice($diagnostic);
                    return false;
                }),
                $diagnostic,
            ];
        }
    }

    public function testResumesAtPublishedBoundariesAfterOneOperationCommits(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $this->archive($month);
        self::interruptReturnAfter($month, static fn (string $label): bool => $label === self::INSERT);
        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        self::assertSame(2, self::chunkCount());
        $this->assertJournalKeys([1, 1, 0, 1, 1]);

        $cleanupFailed = false;
        $executor = static function (string $label, int $seconds, Closure $work) use (&$cleanupFailed): mixed {
            if ($label === self::VERIFY
                && self::storedBatch()[ChangeLogBatch::state] === ChangeLogBatchState::Returned->value) {
                $cleanupFailed = true;
                throw new DatabaseException('Cleanup temporarily unavailable');
            }
            return $work();
        };
        $reported = [];
        $replay = new ChangeLogBatchReturn($executor, 1);
        $report = static function (HilosException $failure) use (&$reported): void {
            $reported[] = $failure->getMessage();
        };
        $completed = self::underOwner(fn () => $replay->resumeInterrupted($report));
        self::assertSame([self::MONTH], $completed);
        self::assertTrue($cleanupFailed);
        self::assertSame(['Cannot clean up change log return portions for ' . self::MONTH . ': Cleanup temporarily unavailable'], $reported);
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $this->assertJournalKeys([1, 1, 1, 1, 1]);
        self::assertSame(2, self::chunkCount());

        self::assertSame([], self::underOwner((new ChangeLogBatchReturn())->resumeInterrupted(...)));
        self::assertSame(0, self::chunkCount());
    }

    public function testResumesPublishedReturnOfAnArchiveWithoutTriggerNames(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $archive = $this->archive($month);
        $path = self::archivePath();
        $rows = self::rewriteArchiveWithoutColumn($month, $archive->fileVersion, ChangeLogChange::_table, ChangeLogChange::custom_trigger_name);
        $fileDigest = FsPath::hash('sha256', $path);
        self::interruptReturnAfter($month, static fn (string $label): bool => $label === self::INSERT);

        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        $this->assertJournalKeys([1, 1, 0, 1, 1]);
        $manifestDigest = self::storedBatch()[ChangeLogBatch::return_manifest_sha256];
        $manifest = ChangeLogBatchReturnManifest::forJournal($month, $archive->fileVersion, $fileDigest);
        self::assertSame(2, $manifest->verifyPublished($manifestDigest));
        self::assertSame(ChangeLogBatchReturnChunk::fromRows(1, array_slice($rows, 0, 4))->rowsSha256, $manifest->read(1)->rowsSha256);

        $executor = static function (string $label, int $seconds, Closure $work) use ($manifestDigest): mixed {
            if ($label === self::INSERT) {
                self::assertSame($manifestDigest, self::storedBatch()[ChangeLogBatch::return_manifest_sha256]);
            }
            return $work();
        };
        $replay = new ChangeLogBatchReturn($executor, 1);
        self::assertSame([self::MONTH], self::underOwner($replay->resumeInterrupted(...)));
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $this->assertJournalKeys([1, 1, 1, 1, 1]);
        $row = self::sql(
            'SELECT * FROM ' . self::table(ChangeLogChange::_table) . ' WHERE id = ? AND created_at = ?',
            $this->keys[ChangeLogChange::_table][0],
        )->rows()[0];
        self::assertNull($row[ChangeLogChange::custom_trigger_name]);
        self::assertSame($fileDigest, FsPath::hash('sha256', $path));
        self::assertSame(0, self::chunkCount());
    }

    public function testDatabaseRefusalAfterOneCommitUndoesEveryArchiveKey(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $this->archive($month);
        $refusal = new DatabaseException('The next insert failed');
        $inserted = false;
        $executor = function (string $label, int $seconds, Closure $work) use ($refusal, &$inserted): mixed {
            if ($label !== self::INSERT) {
                return $work();
            }
            if ($inserted) {
                $this->assertJournalKeys([1, 1, 0, 1, 1]);
                throw $refusal;
            }
            $result = $work();
            $inserted = true;
            return $result;
        };
        $return = new ChangeLogBatchReturn($executor, 4);
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->returnMonth($month)),
            'Month ' . self::MONTH . ' stays in the archive: the journal database did not take its rows',
        );

        $this->assertBatch(ChangeLogBatchState::Archived, refusal: 'database');
        $this->assertJournalKeys([0, 0, 0, 0, 0]);
        self::assertSame(0, self::chunkCount());

        $stop = new RuntimeException('Stopped after publishing the next transfer');
        $beforeDelete = static function (string $label, int $seconds, Closure $work) use ($stop): mixed {
            if ($label === 'archive change log ' . self::MONTH . ': delete'
                && self::storedBatch()[ChangeLogBatch::state] === ChangeLogBatchState::Transferring->value) {
                throw $stop;
            }
            return $work();
        };
        // Finish a fresh return, lift protection and interrupt the next archive version.
        self::underOwner(fn () => (new ChangeLogBatchReturn())->returnMonth($month));
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        self::underOwner(fn () => $return->sendBack($month));
        try {
            self::underOwner(fn () => (new ChangeLogBatchTransfer($beforeDelete))->transfer($month));
            self::fail('The next transfer should remain interrupted');
        } catch (RuntimeException $failure) {
            self::assertSame($stop, $failure);
        }
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->returnMonth($month)),
            'Month ' . self::MONTH . ' is moving to the archive',
        );
        $before = self::storedBatch();
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->request($month)),
            'Month ' . self::MONTH . ' is moving to the archive',
        );
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->sendBack($month)),
            'Only a returned month can be sent back',
        );
        $this->assertBatch(ChangeLogBatchState::Transferring);
        self::assertSame($before, self::storedBatch());

        $later = ChangeLogMonth::fromString(self::LATER_MONTH);
        $this->entry($later->startMs(), null);
        $this->archive($later);
        $laterBefore = self::storedBatch(self::LATER_MONTH);
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->request($later)),
            'Month ' . self::MONTH . ' is still on its way: return another month when it is done',
        );
        self::assertSame($laterBefore, self::storedBatch(self::LATER_MONTH));
    }

    public function testAnAcceptedRequestRefusesDuplicatesAndKeepsAnotherMonthArchived(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $later = ChangeLogMonth::fromString(self::LATER_MONTH);
        $this->createOperation($month);
        $this->archive($month);
        $this->entry($later->startMs(), null);
        $this->archive($later);

        $return = new ChangeLogBatchReturn();
        $before = self::storedBatch();
        $laterBefore = self::storedBatch(self::LATER_MONTH);
        self::assertSame(
            ChangeLogArchiveBusy::BoundaryHeld,
            ChangeLogArchiveBoundary::tryHold(fn () => self::underOwner(fn () => $return->request($month))),
        );
        self::assertSame($before, self::storedBatch());

        $accepted = self::underOwner(fn () => $return->request($month));
        self::assertInstanceOf(BatchView::class, $accepted);
        self::assertSame(ChangeLogBatchState::Returning->value, $accepted->state);
        $this->assertBatch(ChangeLogBatchState::Returning);
        self::assertSame(0, self::chunkCount());

        $before = self::storedBatch();
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->request($month)),
            'Month ' . self::MONTH . ' is already returning to the database',
        );
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->request($later)),
            'Month ' . self::MONTH . ' is still on its way: return another month when it is done',
        );
        self::assertSame($before, self::storedBatch());
        self::assertSame($laterBefore, self::storedBatch(self::LATER_MONTH));

        $owner = self::firstOwnerTick();
        self::assertSame([], $owner->errors);
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $before = self::storedBatch();
        $this->assertRefusal(
            static fn () => self::underOwner(fn () => $return->request($month)),
            'Month ' . self::MONTH . ' is already in the database',
        );
        self::assertSame($before, self::storedBatch());
    }

    /** @return iterable<string, array{bool, string}> File loss or truncation and its persisted code */
    public static function unavailableArchiveFiles(): iterable
    {
        yield 'missing file' => [true, 'file_missing'];
        yield 'damaged file' => [false, 'file_damaged'];
    }

    /**
     * @param bool $missing Whether the active file was lost entirely
     * @param string $code Persisted code for the file refusal
     */
    #[DataProvider('unavailableArchiveFiles')]
    public function testFirstCheckRefusesAnUnavailableFileAndRetryClearsTheRefusal(bool $missing, string $code): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $archive = $this->archive($month);
        $path = self::archivePath();
        $original = FsPath::read($path);
        self::makeArchiveUnavailable($path, $missing);
        $name = ChangeLogBatchFile::fileName($month, $archive->fileVersion);
        $condition = $missing ? 'missing' : 'damaged';

        $this->assertFileRefusedBeforeInsert($month, $code, 'Month ' . self::MONTH . " stays in the archive: its file {$name} is {$condition}");

        FsPath::write($path, $original);
        $this->assertFileRepairAllowsReturn($month);
    }

    public function testFirstCheckRefusesAnIntactFileMissingAnotherColumn(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $archive = $this->archive($month);
        $path = self::archivePath();
        $original = FsPath::read($path);
        self::rewriteArchiveWithoutColumn($month, $archive->fileVersion, ChangeLogValue::_table, ChangeLogValue::old_value);

        $this->assertFileRefusedBeforeInsert(
            $month, 'file_schema', 'Month ' . self::MONTH . ' stays in the archive: its file was written for another form of the journal tables',
        );

        FsPath::write($path, $original);
        self::setFixtureFileMetadata($path);
        $this->assertFileRepairAllowsReturn($month);
    }

    /**
     * @param bool $missing Whether the active file was lost entirely
     * @param string $code Persisted code after undo
     */
    #[DataProvider('unavailableArchiveFiles')]
    public function testFirstTickUndoesOnlyThePublishedArchiveKeys(bool $missing, string $code): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        [$receipt] = $this->createOperation($month);
        $archivedKeys = $this->keys;
        $this->archive($month);
        $this->assertJournalKeys([0, 0, 0, 0, 0], $archivedKeys);

        // The handover appends a live entry to the archived receipt. The next month's own operation is also live.
        $next = $month->endMs();
        $this->entryWithChange($next, $receipt);
        $neighbor = $this->receipt($next + 1);
        $this->entryWithChange($next + 1, $neighbor);
        $liveKeys = [];
        foreach ($this->keys as $table => $keys) {
            $liveKeys[$table] = array_slice($keys, count($archivedKeys[$table]));
        }

        self::interruptReturnAfter($month, static fn (string $label): bool => $label === self::INSERT);
        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        self::assertSame(2, self::chunkCount());
        $this->assertJournalKeys([1, 1, 0, 1, 1], $archivedKeys);
        $this->assertJournalKeys([1, 1, 1, 1, 1, 1, 1], $liveKeys);
        self::makeArchiveUnavailable(self::archivePath(), $missing);

        $owner = self::firstOwnerTick();
        self::assertContains(self::UNDO, $owner->declarations);
        self::assertCount(1, $owner->errors);
        self::assertStringStartsWith('Change log return for ' . self::MONTH . " refused ({$code}):", $owner->errors[0]);
        $this->assertBatch(ChangeLogBatchState::Archived, refusal: $code);
        $this->assertJournalKeys([0, 0, 0, 0, 0], $archivedKeys);
        $this->assertJournalKeys([1, 1, 1, 1, 1, 1, 1], $liveKeys);
        self::assertSame(0, self::chunkCount());
    }

    public function testFirstTickSweepsCandidatePortionsLeftBeforePublication(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $this->archive($month);
        self::interruptReturnAfter($month, static fn (string $label): bool => $label === self::VERIFY && self::chunkCount() === 1);
        $this->assertBatch(ChangeLogBatchState::Returning);
        self::assertSame(1, self::chunkCount());
        $this->assertJournalKeys([0, 0, 0, 0, 0]);

        $owner = self::firstOwnerTick();
        self::assertSame([], $owner->errors);
        self::assertContains(self::INSERT, $owner->declarations);
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $this->assertJournalKeys([1, 1, 1, 1, 1]);
        self::assertSame(0, self::chunkCount());
    }

    public function testFirstTickSweepsAnotherMonthWhenOneVersionIsLocked(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $later = ChangeLogMonth::fromString(self::LATER_MONTH);
        $this->createOperation($month);
        $first = $this->archive($month);
        $this->entry($later->startMs(), null);
        $this->archive($later);
        foreach ([$month, $later] as $candidate) {
            $key = $candidate->toString();
            $verify = "return change log {$key}: verify";
            self::interruptReturnAfter($candidate, static fn (string $label): bool => $label === $verify && self::chunkCount($key) === 1);
            // Leave the portions behind as if refusal was recorded just before the owner stopped.
            $batch = Hilos::$db->changeLogBatches->readForTransfer($key);
            self::assertNotNull($batch);
            self::underOwner(fn () => $batch->actions->refuseReturn(ChangeLogBatchReturnRefusal::Database));
            self::assertSame(1, self::chunkCount($key));
        }

        $config = Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX);
        $locker = new mysqli($config->host, $config->user, $config->password, $config->database, $config->port, $config->socket);
        $timeout = self::sql('SELECT @@SESSION.innodb_lock_wait_timeout AS timeout')->field('timeout');
        try {
            $locker->begin_transaction();
            $locked = $locker->execute_query(
                'SELECT month FROM ' . self::table(ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE)
                . ' WHERE month = ? AND file_version = ? AND chunk_number = ? FOR UPDATE',
                [self::MONTH, $first->fileVersion, 1],
            );
            self::assertSame([self::MONTH], $locked->fetch_row());
            self::sql('SET SESSION innodb_lock_wait_timeout = 0');
            $owner = self::firstOwnerTick();
            self::assertSame(1, self::chunkCount());
            self::assertSame(0, self::chunkCount(self::LATER_MONTH));
            self::assertCount(1, $owner->errors);
            self::assertStringContainsString(self::MONTH . " version {$first->fileVersion}", $owner->errors[0]);
            self::assertStringContainsString('Lock wait timeout exceeded', $owner->errors[0]);
        } finally {
            $locker->close();
            self::sql('SET SESSION innodb_lock_wait_timeout = ?', [(int)$timeout]);
        }
    }

    public function testFirstTickWaitsForTheMissingPublishedPortionBeforeUndoing(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $this->createOperation($month);
        $archive = $this->archive($month);
        self::interruptReturnAfter($month, static fn (string $label): bool => $label === self::INSERT);
        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        $publication = self::storedBatch()[ChangeLogBatch::return_manifest_sha256];
        $this->assertJournalKeys([1, 1, 0, 1, 1]);
        self::assertSame(2, self::chunkCount());

        $table = self::table(ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE);
        $key = [self::MONTH, $archive->fileVersion, 2];
        $where = ' WHERE month = ? AND file_version = ? AND chunk_number = ?';
        $portion = self::sql('SELECT keys_json, rows_sha256 FROM ' . $table . $where, $key)->row();
        self::assertNotNull($portion);
        self::sql('DELETE FROM ' . $table . $where, $key);
        FsPath::delete(self::archivePath());

        $owner = self::firstOwnerTick();
        self::assertCount(1, $owner->errors);
        self::assertSame(
            'Cannot verify the published return manifest for ' . self::MONTH . ': Change log return manifest differs for ' . self::MONTH,
            $owner->errors[0],
        );
        self::assertNotContains(self::UNDO, $owner->declarations);
        $this->assertBatch(ChangeLogBatchState::Returning, published: true);
        self::assertSame($publication, self::storedBatch()[ChangeLogBatch::return_manifest_sha256]);
        $this->assertJournalKeys([1, 1, 0, 1, 1]);
        self::assertSame(1, self::chunkCount());

        self::sql(
            'INSERT INTO ' . $table . ' (month, file_version, chunk_number, keys_json, rows_sha256) VALUES (?, ?, ?, ?, ?)',
            [...$key, $portion['keys_json'], $portion['rows_sha256']],
        );
        $beforeCleanup = false;
        $owner = self::firstOwnerTick(function (string $label) use ($publication, &$beforeCleanup): void {
            if ($label === self::UNDO) {
                $this->assertBatch(ChangeLogBatchState::Returning, published: true);
                self::assertSame($publication, self::storedBatch()[ChangeLogBatch::return_manifest_sha256]);
                self::assertSame(2, self::chunkCount());
            }
            if ($label === self::VERIFY && !$beforeCleanup && self::storedBatch()[ChangeLogBatch::state] === ChangeLogBatchState::Archived->value) {
                $this->assertBatch(ChangeLogBatchState::Archived, refusal: 'file_missing');
                $this->assertJournalKeys([0, 0, 0, 0, 0]);
                self::assertSame(2, self::chunkCount());
                $beforeCleanup = true;
            }
        });
        self::assertContains(self::UNDO, $owner->declarations);
        self::assertTrue($beforeCleanup);
        $this->assertBatch(ChangeLogBatchState::Archived, refusal: 'file_missing');
        self::assertSame(0, self::chunkCount());
    }

    /**
     * @param ChangeLogMonth $month Receipt month
     * @param ?string $triggerName Custom trigger name carried by the field change
     * @return array{int, int, int} Receipt, cross-month entry and bare entry IDs
     */
    private function createOperation(ChangeLogMonth $month, ?string $triggerName = null): array
    {
        self::sql('INSERT INTO ' . self::table(ChangeLogTable::_table) . ' (name) VALUES (?)', [self::OWNER]);
        $this->tableId = Database::lastInsertId(ChangeLogDatabase::CONNECTION_INDEX);
        self::sql('INSERT INTO ' . self::table(ChangeLogField::_table) . ' (table_id, name) VALUES (?, ?)', [$this->tableId, 'body']);
        $this->fieldId = Database::lastInsertId(ChangeLogDatabase::CONNECTION_INDEX);
        $when = $month->startMs();
        $receipt = $this->receipt($when, openHandovers: 2);
        $entry = $this->entryWithChange($month->endMs(), $receipt, $triggerName);
        return [$receipt, $entry, $this->entry($when, null)];
    }

    private function receipt(int $when, int $openHandovers = 0): int
    {
        return $this->insertAt(
            ChangeLogReceipt::_table, $when, 'actor_user_id, channel, action, open_handovers',
            [self::ERASED_ACTOR, 'web', self::OWNER, $openHandovers],
        );
    }

    private function entryWithChange(int $when, int $receipt, ?string $triggerName = null): int
    {
        $entry = $this->entry($when, $receipt);
        $change = $this->insertAt(
            ChangeLogChange::_table,
            $when,
            'log_id, field_id, kind, old_present, new_present, custom_trigger_name',
            [$entry, $this->fieldId, 'long', 1, 1, $triggerName],
        );
        $this->insertAt(ChangeLogValue::_table, $when, 'change_id, old_value, new_value', [$change, 'before', "after\nŁódź"]);
        return $entry;
    }

    private function entry(int $when, ?int $receipt): int
    {
        return $this->insertAt(
            ChangeLogEntry::_table,
            $when,
            'receipt_id, table_id, record_key, record_key_hash, mutation_type',
            [$receipt, $this->tableId, 'restored record', hash('sha256', 'restored record', true), 'update'],
        );
    }

    private function insertAt(string $table, int $when, string $columns, array $values): int
    {
        $params = implode(', ', array_fill(0, count($values), '?'));
        self::sql('INSERT INTO ' . self::table($table) . " (created_at, {$columns}) VALUES (?, {$params})", [$when, ...$values]);
        $id = Database::lastInsertId(ChangeLogDatabase::CONNECTION_INDEX);
        $this->keys[$table][] = [$id, $when];
        return $id;
    }

    private function archive(ChangeLogMonth $month): BatchView
    {
        $batch = self::underOwner(fn () => (new ChangeLogBatchTransfer(portionRows: 4))->transfer($month));
        self::assertNotNull($batch);
        self::assertSame(ChangeLogBatchState::Archived->value, $batch->state);
        return $batch;
    }

    /** @param Closure(string): bool $atBoundary Identify the closed portion after which the invocation should stop */
    private static function interruptReturnAfter(ChangeLogMonth $month, Closure $atBoundary): void
    {
        $stop = new RuntimeException('Stopped after a committed return step');
        $interrupt = static function (string $label, int $seconds, Closure $work) use ($stop, $atBoundary): mixed {
            $result = $work();
            if ($atBoundary($label)) {
                self::assertSame(ChangeLogBatchTransfer::PORTION_SECONDS, $seconds);
                self::assertFalse(Database::hasOpenTransactions());
                throw $stop;
            }
            return $result;
        };
        try {
            self::underOwner(fn () => (new ChangeLogBatchReturn($interrupt, 4))->returnMonth($month));
            self::fail('Expected the return to stop at the committed boundary');
        } catch (RuntimeException $failure) {
            self::assertSame($stop, $failure);
        }
    }

    /**
     * @param ?Closure(string): void $observe Optional observer for the owner's watchdog declarations
     * @return ChangeLogReturnTestOwner Fresh owner after its first tick
     */
    private static function firstOwnerTick(?Closure $observe = null): ChangeLogReturnTestOwner
    {
        $owner = new ChangeLogReturnTestOwner();
        $declarations = [];
        $owner->bindLongOperation(static function (string $label, float $seconds) use (&$declarations, $observe): void {
            self::assertSame((float)ChangeLogBatchTransfer::PORTION_SECONDS, $seconds);
            $declarations[] = $label;
            $observe?->__invoke($label);
        });
        self::underOwner($owner->onStart(...));
        self::assertSame([], $declarations);
        self::underOwner($owner->onTick(...));
        $owner->declarations = $declarations;
        return $owner;
    }

    private static function makeArchiveUnavailable(string $path, bool $missing): void
    {
        if ($missing) {
            FsPath::delete($path);
        } else {
            FsPath::write($path, substr(FsPath::read($path), 0, -1));
        }
    }

    /** @return list<string> Visible names of return snapshots in this process's temporary directory */
    private static function returnSnapshotNames(): array
    {
        return array_values(array_filter(
            FsPath::entries(sys_get_temp_dir()),
            static fn (string $name): bool => str_starts_with($name, 'hilos-change-log-return-'),
        ));
    }

    /**
     * @param ChangeLogMonth $month Month of the archived batch
     * @param int $version Active file version
     * @param string $table Journal table whose archived shape differs
     * @param string $column Column absent from that shape
     * @return list<array{table: string, row: array<string, int|string|null>}> Rows written in file order
     */
    private static function rewriteArchiveWithoutColumn(ChangeLogMonth $month, int $version, string $table, string $column): array
    {
        $path = self::archivePath($version);
        $rows = [];
        foreach (ChangeLogBatchFile::read($path) as $item) {
            if ($item[ChangeLogBatchFile::TABLE_KEY] === $table) {
                unset($item[ChangeLogBatchFile::ROW_KEY][$column]);
            }
            $rows[] = $item;
        }
        ChangeLogBatchFile::write($path, ['month' => self::MONTH, 'fileVersion' => $version, 'writtenAt' => $month->endMs()], $rows);
        self::setFixtureFileMetadata($path);
        return $rows;
    }

    private static function setFixtureFileMetadata(string $path): void
    {
        self::sql(
            'UPDATE ' . self::table(ChangeLogBatch::_table) . ' SET file_sha256 = ?, file_bytes = ? WHERE month = ?',
            [FsPath::hash('sha256', $path), FsPath::size($path), self::MONTH],
        );
    }

    private function assertFileRefusedBeforeInsert(ChangeLogMonth $month, string $code, string $words): void
    {
        $executor = static function (string $label, int $seconds, Closure $work): mixed {
            self::assertNotSame(self::INSERT, $label);
            return $work();
        };
        $return = new ChangeLogBatchReturn($executor, 4);
        self::underOwner(fn () => $return->request($month));
        $this->assertBatch(ChangeLogBatchState::Returning);
        self::assertSame(0, self::chunkCount());
        $this->assertRefusal(static fn () => self::underOwner(fn () => $return->returnMonth($month)), $words);
        $this->assertBatch(ChangeLogBatchState::Archived, refusal: $code);
        $this->assertJournalKeys([0, 0, 0, 0, 0]);
        self::assertSame(0, self::chunkCount());
    }

    private function assertFileRepairAllowsReturn(ChangeLogMonth $month): void
    {
        $executor = function (string $label, int $seconds, Closure $work): mixed {
            if ($label === self::INSERT) {
                $this->assertBatch(ChangeLogBatchState::Returning, published: true);
            }
            return $work();
        };
        $return = new ChangeLogBatchReturn($executor, 4);
        self::underOwner(fn () => $return->request($month));
        $this->assertBatch(ChangeLogBatchState::Returning);
        $this->assertJournalKeys([0, 0, 0, 0, 0]);
        self::assertSame(0, self::chunkCount());

        self::underOwner(fn () => $return->returnMonth($month));
        $this->assertBatch(ChangeLogBatchState::Returned, protected: true);
        $this->assertJournalKeys([1, 1, 1, 1, 1]);
        self::assertSame(0, self::chunkCount());
    }

    private function assertRefusal(Closure $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected the month to be refused');
        } catch (ValidationException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
    }

    private function assertBatch(ChangeLogBatchState $state, bool $protected = false, ?string $refusal = null, bool $published = false): void
    {
        $stored = self::storedBatch();
        self::assertSame($state->value, $stored[ChangeLogBatch::state]);
        self::assertSame((int)$protected, (int)$stored[ChangeLogBatch::protected_from_night]);
        self::assertSame($refusal, $stored[ChangeLogBatch::return_refusal]);
        if ($published) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $stored[ChangeLogBatch::return_manifest_sha256]);
        } else {
            self::assertNull($stored[ChangeLogBatch::return_manifest_sha256]);
        }
    }

    /**
     * @param list<int> $expected Exact counts in fixture table and key order
     * @param ?array<string, list<array{int, int}>> $keys A subset of the fixture's keys, or null for all keys
     */
    private function assertJournalKeys(array $expected, ?array $keys = null): void
    {
        $actual = [];
        foreach ($keys ?? $this->keys as $table => $tableKeys) {
            foreach ($tableKeys as $key) {
                $actual[] = (int)self::sql(
                    'SELECT COUNT(*) AS hits FROM ' . self::table($table) . ' WHERE id = ? AND created_at = ?', $key,
                )->field('hits');
            }
        }
        self::assertSame($expected, $actual);
    }

    private static function storedBatch(string $month = self::MONTH): array
    {
        return self::sql('SELECT * FROM ' . self::table(ChangeLogBatch::_table) . ' WHERE month = ?', [$month])->row();
    }

    private static function chunkCount(string $month = self::MONTH): int
    {
        return (int)self::sql(
            'SELECT COUNT(*) AS total FROM ' . self::table(ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE) . ' WHERE month = ?',
            [$month],
        )->field('total');
    }

    private static function partitions(): array
    {
        return self::sql(
            'SELECT TABLE_NAME, PARTITION_NAME, PARTITION_DESCRIPTION FROM INFORMATION_SCHEMA.PARTITIONS'
            . ' WHERE TABLE_SCHEMA = ? AND PARTITION_NAME IS NOT NULL ORDER BY TABLE_NAME, PARTITION_ORDINAL_POSITION',
            [ChangeLogDatabase::configuredName()],
        )->rows();
    }

    private static function archivePath(int $version = 1, string $month = self::MONTH): string
    {
        $file = ChangeLogBatchFile::fileName(ChangeLogMonth::fromString($month), $version);
        return Hilos::$fs->getDirectory(FsContext::CHANGE_LOG_ARCHIVE)[$file]->getPath();
    }

    private static function table(string $name): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.' . ChangeLogDatabase::identifier($name);
    }

    private static function sql(string $sql, array $params = []): ResultSetCollection
    {
        return Database::sql($sql, $params, index: ChangeLogDatabase::CONNECTION_INDEX);
    }

    private static function underOwner(Closure $work): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(self::OWNER), $work);
    }
}

/** Records watchdog declarations and diagnostics while the inherited owner recovers real batches. */
final class ChangeLogReturnTestOwner extends AbstractHilosChangeLogArchiverAgent
{
    /** @var list<string> */
    public array $declarations = [];

    /** @var list<string> */
    public array $errors = [];

    /** @param string $message Diagnostic emitted by the archive owner */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}
