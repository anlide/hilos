<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogArchiverAgent;
use Demo\Chat\Database\Database;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchFile;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnFileException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnManifest;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Schema\ChangeLogArchiveTablesWithoutEntity;
use Hilos\Hilos;

/** Uses the archive owner's claim and real journal transactions. */
final class ChangeLogArchiveReturnInfrastructureIntegrationTest extends IntegrationTestCase
{
    private const string OWNER = 'archive-return-test';
    private const string MONTH = '2002-03';
    private const string WIDE_ENTRY = '9223372036854775809';

    protected function setUp(): void
    {
        parent::setUp();
        OwnershipDeclaration::claimDb(DemoHilosChangeLogArchiverAgent::class, self::OWNER);
    }

    protected function tearDown(): void
    {
        try {
            foreach ([ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE, ChangeLogBatch::_table] as $table) {
                Database::sql(
                    'DELETE FROM ' . self::table($table) . ' WHERE `month` = ?',
                    [self::MONTH],
                    index: ChangeLogDatabase::CONNECTION_INDEX,
                );
            }
            // Fixture SQL stages the publication directly in the absence of the return state machine.
            Hilos::$db->forgetLoadedDataForTest();
        } finally {
            TruthSourceRegistry::unregisterAgent(self::OWNER);
            parent::tearDown();
        }
    }

    public function testPhysicalInsertUsesExactKeysKeepsExistingRowsAndRollsBackOnFailure(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $start = $month->startMs();
        $next = $month->endMs();
        $hash = hash('sha256', 'restored record', true);
        $receipt = self::receipt(7, $start);
        $entry = self::entry($next, $hash);
        $change = [
            ChangeLogChange::id => 8,
            ChangeLogChange::created_at => $next,
            ChangeLogChange::log_id => self::WIDE_ENTRY,
            ChangeLogChange::field_id => 1,
            ChangeLogChange::kind => 'long',
            ChangeLogChange::old_present => 0,
            ChangeLogChange::new_present => 1,
        ];
        $value = [
            ChangeLogValue::id => 9,
            ChangeLogValue::created_at => $next,
            ChangeLogValue::change_id => 8,
            ChangeLogValue::new_value => "before the archive\nŁódź",
        ];
        $rows = ChangeLogBatchRows::forJournal();
        $keys = [
            ChangeLogReceipt::_table => [[7, $start], [10, $start]],
            ChangeLogEntry::_table => [[self::WIDE_ENTRY, $start], [self::WIDE_ENTRY, $next]],
            ChangeLogChange::_table => [[8, $next]],
            ChangeLogValue::_table => [[9, $next], [10, $next]],
        ];
        try {
            self::underOwner(fn () => $rows->insertMissing([ChangeLogEntry::_table => [self::entry($start, null)]]));
            $portion = [
                ChangeLogValue::_table => [$value],
                ChangeLogChange::_table => [$change],
                ChangeLogEntry::_table => [$entry],
                ChangeLogReceipt::_table => [$receipt],
            ];
            $counts = array_fill_keys(ChangeLogPartitions::TABLES, 1);
            self::assertSame($counts, self::underOwner(fn () => $rows->insertMissing($portion)));
            $portion[ChangeLogEntry::_table][0][ChangeLogEntry::record_key] = 'different persisted value';
            self::assertSame($counts, self::underOwner(fn () => $rows->insertMissing($portion)));

            $stored = self::row(ChangeLogEntry::_table, self::WIDE_ENTRY, $next);
            self::assertSame(self::WIDE_ENTRY, $stored[ChangeLogEntry::id]);
            self::assertSame($hash, $stored[ChangeLogEntry::record_key_hash]);
            self::assertSame($entry[ChangeLogEntry::record_key], $stored[ChangeLogEntry::record_key]);
            self::assertNull(self::row(ChangeLogEntry::_table, self::WIDE_ENTRY, $start)[ChangeLogEntry::record_key_hash]);
            self::assertSame(self::WIDE_ENTRY, self::row(ChangeLogChange::_table, 8, $next)[ChangeLogChange::log_id]);
            self::assertSame('2', (string)self::row(ChangeLogReceipt::_table, 7, $start)[ChangeLogReceipt::open_handovers]);
            self::assertSame($value[ChangeLogValue::new_value], self::row(ChangeLogValue::_table, 9, $next)[ChangeLogValue::new_value]);

            $value[ChangeLogValue::id] = 10;
            try {
                self::underOwner(fn () => $rows->insertMissing([
                    ChangeLogReceipt::_table => [self::receipt(10, $start)],
                    ChangeLogValue::_table => [$value],
                ]));
                self::fail('A second long value for the same change was accepted');
            } catch (DuplicateEntryException) {
                self::assertNull(self::row(ChangeLogReceipt::_table, 10, $start));
                self::assertNull(self::row(ChangeLogValue::_table, 10, $next));
            }
        } finally {
            self::underOwner(fn () => $rows->delete($keys));
            // The unsigned fixture advanced the journal's live sequence even though its rows are gone.
            Database::sql('ALTER TABLE ' . self::table(ChangeLogEntry::_table) . ' AUTO_INCREMENT = 1', index: ChangeLogDatabase::CONNECTION_INDEX);
        }
    }

    public function testManifestBindsOrderedPortionsToTheActiveVersionAndProtectsASecondPublication(): void
    {
        $month = ChangeLogMonth::fromString(self::MONTH);
        $fileDigest = hash('sha256', 'archive file');
        Database::sql(
            'INSERT INTO ' . self::table(ChangeLogBatch::_table) . ' (`month`, `state`, `file_version`, `file_sha256`) VALUES (?, ?, ?, ?)',
            [self::MONTH, ChangeLogBatchState::Archived->value, 1, $fileDigest],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        );
        $manifest = ChangeLogBatchReturnManifest::forJournal($month, 1, $fileDigest);
        $entry = self::entry($month->endMs(), hash('sha256', 'entry', true));
        $first = [
            [ChangeLogBatchFile::TABLE_KEY => ChangeLogReceipt::_table, ChangeLogBatchFile::ROW_KEY => self::receipt(7, $month->startMs())],
            [ChangeLogBatchFile::TABLE_KEY => ChangeLogEntry::_table, ChangeLogBatchFile::ROW_KEY => $entry],
        ];
        $second = [
            [ChangeLogBatchFile::TABLE_KEY => ChangeLogReceipt::_table, ChangeLogBatchFile::ROW_KEY => self::receipt(8, $month->startMs())],
        ];

        $batch = Hilos::$db->changeLogBatches->readForTransfer(self::MONTH);
        self::assertNotNull($batch);
        self::underOwner($batch->actions->requestReturn(...));
        self::underOwner(fn () => $manifest->writeCandidate(1, $first));
        $this->assertManifestRefused(fn () => $manifest->candidateDigest(2), 'Incomplete');
        self::underOwner(fn () => $manifest->writeCandidate(3, $second));
        $this->assertManifestRefused(fn () => $manifest->read(2), 'Missing');
        $this->assertManifestRefused(fn () => $manifest->candidateDigest(2), 'Gap');
        self::assertSame(2, self::underOwner(fn () => $manifest->deleteUnpublished()));
        self::assertSame(0, self::underOwner(fn () => $manifest->deleteUnpublished()));

        self::underOwner(fn () => $manifest->writeCandidate(2, $second));
        self::underOwner(fn () => $manifest->writeCandidate(1, $first));
        $published = $manifest->candidateDigest(2);
        self::underOwner(fn () => $batch->actions->publishReturnManifest($published));
        self::assertSame(2, $manifest->verifyPublished($published));
        $this->assertManifestRefused(fn () => self::underOwner(fn () => $manifest->writeCandidate(3, $second)), 'no longer admits');
        self::assertSame([[self::WIDE_ENTRY, (string)$month->endMs()]], $manifest->read(1)->keysByTable()[ChangeLogEntry::_table]);
        self::assertSame([$entry], $manifest->verifyPortion(1, $first)[ChangeLogEntry::_table]);
        $different = $first;
        $different[1][ChangeLogBatchFile::ROW_KEY][ChangeLogEntry::record_key] = 'an edited record';
        foreach ([$different, array_reverse($first)] as $other) {
            try {
                $manifest->verifyPortion(1, $other);
                self::fail('A different portion matched the published list');
            } catch (ChangeLogBatchReturnFileException $failure) {
                self::assertSame(ChangeLogBatchReturnRefusal::FileDamaged, $failure->refusal);
            }
        }

        self::setPublication(1, null);
        self::assertSame(2, self::underOwner(fn () => $manifest->deleteUnpublished()));
        self::underOwner(fn () => $manifest->writeCandidate(1, $second));
        self::underOwner(fn () => $manifest->writeCandidate(2, $first));
        $secondPublication = $manifest->candidateDigest(2);
        self::assertNotSame($published, $secondPublication);
        self::setPublication(1, $secondPublication);
        self::assertSame(0, self::underOwner(fn () => $manifest->deleteUnpublished()));
        self::assertSame(2, $manifest->verifyPublished($secondPublication));

        self::setPublication(2, $secondPublication);
        $this->assertManifestRefused(fn () => $manifest->verifyPublished($secondPublication), 'publication differs');
    }

    private static function setPublication(int $version, ?string $digest): void
    {
        Database::sql(
            'UPDATE ' . self::table(ChangeLogBatch::_table) . ' SET `file_version` = ?, `return_manifest_sha256` = ? WHERE `month` = ?',
            [$version, $digest, self::MONTH],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        );
    }

    private function assertManifestRefused(Closure $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('An incomplete or different manifest was accepted');
        } catch (DatabaseException $failure) {
            self::assertStringContainsString($reason, $failure->getMessage());
        }
    }

    private static function receipt(int $id, int $createdAt): array
    {
        $attribution = JournalReceiptData::agent(self::OWNER, self::OWNER);
        return [
            ChangeLogReceipt::id => $id,
            ChangeLogReceipt::created_at => $createdAt,
            ChangeLogReceipt::channel => $attribution->channel,
            ChangeLogReceipt::action => $attribution->action,
            ChangeLogReceipt::open_handovers => 2,
        ];
    }

    private static function entry(int $createdAt, ?string $hash): array
    {
        return [
            ChangeLogEntry::id => self::WIDE_ENTRY,
            ChangeLogEntry::created_at => $createdAt,
            ChangeLogEntry::receipt_id => 7,
            ChangeLogEntry::table_id => 1,
            ChangeLogEntry::record_key => 'restored record',
            ChangeLogEntry::record_key_hash => $hash,
            ChangeLogEntry::mutation_type => 'update',
        ];
    }

    private static function row(string $table, int|string $id, int $createdAt): ?array
    {
        return Database::sql(
            'SELECT * FROM ' . self::table($table) . ' WHERE `id` = CAST(? AS UNSIGNED) AND `created_at` = CAST(? AS SIGNED)',
            [$id, $createdAt],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->row();
    }

    private static function table(string $name): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.' . ChangeLogDatabase::identifier($name);
    }

    private static function underOwner(Closure $work): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(self::OWNER), $work);
    }
}
