<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupJournalArchiveFileStatus;
use Hilos\Backup\BackupJournalArchiveMeta;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchiveOmission;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupShipOutcome;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\BackupVerifyOutcome;
use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the backup metadata sidecar DTO and its enums.
 */
final class BackupMetadataTest extends TestCase
{
    public function testLegacyZonedMomentsNormalizeWithoutInventingOptionalValues(): void
    {
        $metadata = BackupMetadata::fromArray($this->minimalSidecar([
            BackupMetadata::createdAt => '2026-01-01T01:00:00.123456+01:00',
            BackupMetadata::verifiedAt => '2025-12-31T19:00:00.12-05:00',
            BackupMetadata::restoredAt => null,
            BackupMetadata::shippedAt => '2026-01-01T05:45:00+05:45',
        ]));

        $this->assertSame('2026-01-01T00:00:00.123456Z', $metadata->createdAt);
        $this->assertSame('2026-01-01T00:00:00.120000Z', $metadata->verifiedAt);
        $this->assertNull($metadata->restoredAt);
        $this->assertSame('2026-01-01T00:00:00.000000Z', $metadata->shippedAt);
        $this->assertSame($metadata->toArray(), BackupMetadata::fromJson($metadata->toJson())->toArray());
    }

    public function testInvalidMomentsAreRefusedAtTheSidecarBoundaryWithTheirCause(): void
    {
        foreach ([BackupMetadata::createdAt, BackupMetadata::verifiedAt, BackupMetadata::restoredAt, BackupMetadata::shippedAt] as $field) {
            foreach (['2026-01-01 00:00:00', '2026-02-30T00:00:00Z', '1767225600'] as $value) {
                try {
                    BackupMetadata::fromArray($this->minimalSidecar([$field => $value]));
                    $this->fail('Invalid sidecar moment was accepted: ' . $field);
                } catch (BackupMetadataIncompleteException $e) {
                    $this->assertInstanceOf(InvalidFormatException::class, $e->getPrevious());
                }
            }
        }
    }

    public function testArrayRoundTripPreservesAllFields(): void
    {
        $metadata = new BackupMetadata(
            id: '20260718-full-01',
            createdAt: '2026-07-18T10:20:30.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [
                new BackupConnectionMeta(0, 'hilos_demo', 12),
                new BackupConnectionMeta(1, 'hilos_secondary', 3),
            ],
            sizeBytes: 4096,
            durationSeconds: 7,
            keep: true,
            status: BackupStatus::SUCCESS,
        );

        $restored = BackupMetadata::fromArray($metadata->toArray());

        $this->assertSame('20260718-full-01', $restored->id);
        $this->assertSame('2026-07-18T10:20:30.000000Z', $restored->createdAt);
        $this->assertSame('prod', $restored->env);
        $this->assertSame(BackupScope::FULL, $restored->scope);
        $this->assertSame(BackupStatus::SUCCESS, $restored->status);
        $this->assertSame(4096, $restored->sizeBytes);
        $this->assertSame(7, $restored->durationSeconds);
        $this->assertTrue($restored->keep);
        $this->assertCount(2, $restored->connections);
        $this->assertSame(1, $restored->connections[1]->index);
        $this->assertSame('hilos_secondary', $restored->connections[1]->database);
        $this->assertSame(3, $restored->connections[1]->migrationIndex);
    }

    public function testJsonRoundTripPreservesFields(): void
    {
        $metadata = new BackupMetadata(
            id: 'b1',
            createdAt: '2026-07-18T00:00:00.000000Z',
            env: 'test',
            scope: BackupScope::SCHEMA_SEED,
            connections: [new BackupConnectionMeta(0, 'db', 1)],
            sizeBytes: 10,
            durationSeconds: 1,
            keep: false,
            status: BackupStatus::ERROR,
        );

        $restored = BackupMetadata::fromJson($metadata->toJson());

        $this->assertSame('b1', $restored->id);
        $this->assertSame(BackupScope::SCHEMA_SEED, $restored->scope);
        $this->assertSame(BackupStatus::ERROR, $restored->status);
        $this->assertSame('db', $restored->connections[0]->database);
    }

    public function testWarningsRoundTripAndDefaultEmpty(): void
    {
        $withWarning = new BackupMetadata(
            id: 'w1',
            createdAt: '2026-07-19T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::SCHEMA_SEED,
            connections: [],
            sizeBytes: 0,
            durationSeconds: 0,
            keep: false,
            status: BackupStatus::SUCCESS,
            warnings: ['schema-seed found no reference tables: captured schema only, seed data is empty'],
        );

        $restored = BackupMetadata::fromArray($withWarning->toArray());

        $this->assertSame($withWarning->warnings, $restored->warnings);
        $this->assertSame([], BackupMetadata::fromArray($this->minimalSidecar())->warnings);
    }

    public function testFailureReasonRoundTripsAndDefaultsToNull(): void
    {
        $errorMeta = new BackupMetadata(
            id: 'e1',
            createdAt: '2026-07-20T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 0,
            durationSeconds: 3,
            keep: false,
            status: BackupStatus::ERROR,
            failureReason: 'child exited with code 2: mysqldump: connection refused',
        );

        $restored = BackupMetadata::fromArray($errorMeta->toArray());
        $this->assertSame(
            'child exited with code 2: mysqldump: connection refused',
            $restored->failureReason,
        );

        // The key is always written, even when null, so an error sidecar can key off it.
        $successArray = $errorMeta->toArray();
        $this->assertArrayHasKey(BackupMetadata::failureReason, $successArray);

        // A legacy sidecar written before the field existed carries no key and reads back as null.
        $this->assertNull(BackupMetadata::fromArray($this->minimalSidecar())->failureReason);
    }

    public function testDumpBytesRoundTripsAndLegacySidecarReadsZero(): void
    {
        $metadata = new BackupMetadata(
            id: 'd1',
            createdAt: '2026-08-01T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 3,
            keep: false,
            status: BackupStatus::SUCCESS,
            dumpBytes: 262144,
        );

        $restored = BackupMetadata::fromArray($metadata->toArray());
        $this->assertSame(262144, $restored->dumpBytes);
        $this->assertArrayHasKey(BackupMetadata::dumpBytes, $metadata->toArray());

        // A legacy sidecar written before the field existed carries no key and reads back as 0.
        $this->assertSame(0, BackupMetadata::fromArray($this->minimalSidecar())->dumpBytes);
    }

    public function testVerificationFieldsRoundTripAndLegacySidecarReadsThemAsNull(): void
    {
        $metadata = new BackupMetadata(
            id: 'v1',
            createdAt: '2026-08-02T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 3,
            keep: false,
            status: BackupStatus::SUCCESS,
            sha256: str_repeat('ab', 32),
            verifiedAt: '2026-08-02T04:05:06.000000Z',
            verifyOutcome: BackupVerifyOutcome::OK,
        );

        $restored = BackupMetadata::fromArray($metadata->toArray());
        $this->assertSame(str_repeat('ab', 32), $restored->sha256);
        $this->assertSame('2026-08-02T04:05:06.000000Z', $restored->verifiedAt);
        $this->assertSame(BackupVerifyOutcome::OK, $restored->verifyOutcome);

        // All three keys are always written, so an absent digest is explicit rather than ambiguous.
        $payload = $metadata->toArray();
        $this->assertArrayHasKey(BackupMetadata::sha256, $payload);
        $this->assertArrayHasKey(BackupMetadata::verifiedAt, $payload);
        $this->assertArrayHasKey(BackupMetadata::verifyOutcome, $payload);

        // A sidecar written before this ticket has no digest at all: nothing to check, not corrupt.
        $legacy = BackupMetadata::fromArray($this->minimalSidecar());
        $this->assertNull($legacy->sha256);
        $this->assertNull($legacy->verifiedAt);
        $this->assertNull($legacy->verifyOutcome);
    }

    public function testAnUnknownStoredVerifyOutcomeReadsBackAsNull(): void
    {
        $metadata = BackupMetadata::fromArray(
            $this->minimalSidecar([BackupMetadata::verifyOutcome => 'nonsense']),
        );

        $this->assertNull($metadata->verifyOutcome);
        $this->assertSame(BackupVerifyOutcome::MISMATCH, BackupVerifyOutcome::fromString('mismatch'));
        $this->assertNull(BackupVerifyOutcome::fromString(''));
    }

    public function testShippingFieldsRoundTripAndLegacySidecarReadsThemAsNull(): void
    {
        $metadata = new BackupMetadata(
            id: 's1',
            createdAt: '2026-08-16T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 4096,
            durationSeconds: 3,
            keep: false,
            status: BackupStatus::SUCCESS,
            shippedAt: '2026-08-16T04:05:06.000000Z',
            shipOutcome: BackupShipOutcome::OK,
            shipError: null,
            shipEncryption: 'a1b2c3d4e5f6',
        );

        $restored = BackupMetadata::fromArray($metadata->toArray());
        $this->assertSame('2026-08-16T04:05:06.000000Z', $restored->shippedAt);
        $this->assertSame(BackupShipOutcome::OK, $restored->shipOutcome);
        $this->assertNull($restored->shipError);
        $this->assertSame('a1b2c3d4e5f6', $restored->shipEncryption);

        // All four keys are always written, so "not copied anywhere" is told apart from
        // "written before shipping existed" by the presence of the key alone.
        $payload = $metadata->toArray();
        $this->assertArrayHasKey(BackupMetadata::shippedAt, $payload);
        $this->assertArrayHasKey(BackupMetadata::shipOutcome, $payload);
        $this->assertArrayHasKey(BackupMetadata::shipError, $payload);
        $this->assertArrayHasKey(BackupMetadata::shipEncryption, $payload);

        $legacy = BackupMetadata::fromArray($this->minimalSidecar());
        $this->assertNull($legacy->shippedAt);
        $this->assertNull($legacy->shipOutcome);
        $this->assertNull($legacy->shipError);
        // A sidecar written before encryption existed reads as "that copy left in the clear",
        // which is exactly what it did - so the planner owes it a copy the moment a key appears.
        $this->assertNull($legacy->shipEncryption);
    }

    public function testAnUnknownStoredShipOutcomeReadsBackAsNull(): void
    {
        $metadata = BackupMetadata::fromArray(
            $this->minimalSidecar([BackupMetadata::shipOutcome => 'halfway']),
        );

        $this->assertNull($metadata->shipOutcome);
    }

    public function testWithShippingRecordsTheAttemptAndKeepsEveryOtherField(): void
    {
        $original = new BackupMetadata(
            id: 's2',
            createdAt: '2026-08-16T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::SCHEMA_ONLY,
            connections: [new BackupConnectionMeta(0, 'db', 4)],
            sizeBytes: 8192,
            durationSeconds: 11,
            keep: true,
            status: BackupStatus::SUCCESS,
            warnings: ['note'],
            dumpBytes: 262144,
            sha256: str_repeat('ef', 32),
            verifiedAt: '2026-08-16T01:00:00.000000Z',
            verifyOutcome: BackupVerifyOutcome::OK,
        );

        $failed = $original->withShipping(null, BackupShipOutcome::FAILED, 'ssh: connect timed out', null);
        $this->assertNull($failed->shippedAt);
        $this->assertSame(BackupShipOutcome::FAILED, $failed->shipOutcome);
        $this->assertSame('ssh: connect timed out', $failed->shipError);
        $this->assertNull($failed->shipEncryption);
        $this->assertTrue($failed->keep);
        $this->assertSame($original->sha256, $failed->sha256);
        $this->assertSame($original->verifiedAt, $failed->verifiedAt);
        $this->assertSame($original->warnings, $failed->warnings);
        $this->assertSame($original->connections, $failed->connections);

        // The retry clears the error the same way it sets the instant: one call writes all four.
        $shipped = $failed->withShipping('2026-08-16T06:00:00.000000Z', BackupShipOutcome::OK, null, 'a1b2c3d4e5f6');
        $this->assertSame('2026-08-16T06:00:00.000000Z', $shipped->shippedAt);
        $this->assertSame(BackupShipOutcome::OK, $shipped->shipOutcome);
        $this->assertNull($shipped->shipError);
        $this->assertSame('a1b2c3d4e5f6', $shipped->shipEncryption);
        $this->assertSame(BackupScope::SCHEMA_ONLY, $shipped->scope);
    }

    public function testTheOtherClonesCarryTheShippingRecordThrough(): void
    {
        // Pinning or verifying a backup must not quietly forget that a copy of it exists.
        $shipped = new BackupMetadata(
            id: 's3',
            createdAt: '2026-08-16T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 1,
            durationSeconds: 1,
            keep: false,
            status: BackupStatus::SUCCESS,
            shippedAt: '2026-08-16T02:00:00.000000Z',
            shipOutcome: BackupShipOutcome::OK,
            shipEncryption: 'a1b2c3d4e5f6',
        );

        foreach ([
            $shipped->withKeep(true),
            $shipped->withVerification('2026-08-16T03:00:00.000000Z', BackupVerifyOutcome::OK),
            $shipped->withRestore('2026-08-16T04:00:00.000000Z', 12),
        ] as $clone) {
            $this->assertSame('2026-08-16T02:00:00.000000Z', $clone->shippedAt);
            $this->assertSame(BackupShipOutcome::OK, $clone->shipOutcome);
            // Dropping the shape would make the next pass re-send a copy that is already there.
            $this->assertSame('a1b2c3d4e5f6', $clone->shipEncryption);
        }
    }

    public function testWithKeepAndWithVerificationPreserveEveryOtherField(): void
    {
        $original = new BackupMetadata(
            id: 'v2',
            createdAt: '2026-08-02T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::SCHEMA_SEED,
            connections: [new BackupConnectionMeta(0, 'db', 4)],
            sizeBytes: 8192,
            durationSeconds: 11,
            keep: false,
            status: BackupStatus::SUCCESS,
            warnings: ['note'],
            failureReason: null,
            dumpBytes: 262144,
            sha256: str_repeat('cd', 32),
        );

        $pinned = $original->withKeep(true);
        $this->assertTrue($pinned->keep);
        $this->assertSame($original->sha256, $pinned->sha256);
        $this->assertSame($original->dumpBytes, $pinned->dumpBytes);
        $this->assertSame($original->warnings, $pinned->warnings);
        $this->assertSame($original->connections, $pinned->connections);

        $verified = $pinned->withVerification('2026-08-02T05:00:00.000000Z', BackupVerifyOutcome::MISMATCH);
        $this->assertSame('2026-08-02T05:00:00.000000Z', $verified->verifiedAt);
        $this->assertSame(BackupVerifyOutcome::MISMATCH, $verified->verifyOutcome);
        // The pin taken a moment earlier survives the second clone.
        $this->assertTrue($verified->keep);
        $this->assertSame($original->sha256, $verified->sha256);
        $this->assertSame(BackupScope::SCHEMA_SEED, $verified->scope);
    }

    public function testWithSizeBytesReplacesTheSizeAndPreservesEveryOtherField(): void
    {
        $original = new BackupMetadata(
            id: 'z1',
            createdAt: '2026-08-20T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [new BackupConnectionMeta(0, 'db', 4)],
            sizeBytes: 0,
            durationSeconds: 9,
            keep: true,
            status: BackupStatus::SUCCESS,
            warnings: ['note'],
            failureReason: null,
            dumpBytes: 262144,
            sha256: str_repeat('ef', 32),
            verifiedAt: '2026-08-20T05:00:00.000000Z',
            verifyOutcome: BackupVerifyOutcome::OK,
        );

        $measured = $original->withSizeBytes(4096);

        $this->assertSame(4096, $measured->sizeBytes);
        $this->assertSame($original->id, $measured->id);
        $this->assertSame($original->createdAt, $measured->createdAt);
        $this->assertSame($original->env, $measured->env);
        $this->assertSame($original->scope, $measured->scope);
        $this->assertSame($original->connections, $measured->connections);
        $this->assertSame($original->durationSeconds, $measured->durationSeconds);
        $this->assertSame($original->keep, $measured->keep);
        $this->assertSame($original->status, $measured->status);
        $this->assertSame($original->warnings, $measured->warnings);
        $this->assertSame($original->dumpBytes, $measured->dumpBytes);
        $this->assertSame($original->sha256, $measured->sha256);
        $this->assertSame($original->verifiedAt, $measured->verifiedAt);
        $this->assertSame($original->verifyOutcome, $measured->verifyOutcome);
    }

    public function testLegacyConnectionRecordsNoMigrationLevelWhileAnExplicitZeroSurvives(): void
    {
        // The distinction the restore gate stands on: a sidecar written before the field
        // must not read back as a database that genuinely carries no migrations.
        $legacy = BackupConnectionMeta::fromArray([
            BackupConnectionMeta::index => 0,
            BackupConnectionMeta::database => 'db',
        ]);
        $this->assertNull($legacy->migrationIndex);

        $zero = BackupConnectionMeta::fromArray(new BackupConnectionMeta(1, 'db', 0)->toArray());
        $this->assertSame(0, $zero->migrationIndex);
    }

    public function testUnknownScopeAndStatusFallBackToDefaults(): void
    {
        $metadata = BackupMetadata::fromArray($this->minimalSidecar([
            BackupMetadata::scope => 'nonsense',
            BackupMetadata::status => '',
        ]));

        $this->assertSame(BackupScope::FULL, $metadata->scope);
        $this->assertSame(BackupStatus::SUCCESS, $metadata->status);
        $this->assertSame([], $metadata->connections);
        $this->assertSame(0, $metadata->sizeBytes);
    }

    public function testScopeAndStatusParseKnownValues(): void
    {
        $this->assertSame(BackupScope::SCHEMA_ONLY, BackupScope::fromString('schema-only'));
        $this->assertNull(BackupScope::fromString('unknown'));
        $this->assertNull(BackupScope::fromString(''));
        $this->assertSame(BackupStatus::ERROR, BackupStatus::fromString('error'));
        $this->assertNull(BackupStatus::fromString(null));
    }

    public function testASidecarWithoutAJournalArchiveReadsNoneAndWritesNoKey(): void
    {
        // An older copy, or a copy without the archive: the absence is the whole answer, and a
        // rewrite must not turn it into a null that reads as "this copy carries a list".
        $metadata = BackupMetadata::fromArray($this->minimalSidecar());

        $this->assertNull($metadata->journalArchive);
        $this->assertArrayNotHasKey(BackupMetadata::journalArchive, $metadata->toArray());
        $this->assertArrayNotHasKey(BackupMetadata::journalArchive, $metadata->withKeep(true)->toArray());
        $this->assertNull(BackupMetadata::fromJson($metadata->toJson())->journalArchive);
    }

    public function testAnEmptyJournalArchiveRoundTripsAsVersionOneWithNoBatches(): void
    {
        // A full copy with the journal and no archive batches yet still carries the list.
        $metadata = $this->metadataWithJournalArchive(new BackupJournalArchiveMeta([]));

        $this->assertSame(
            '{"version":1,"batches":[]}',
            json_encode($metadata->toArray()[BackupMetadata::journalArchive], JSON_THROW_ON_ERROR),
        );

        $restored = BackupMetadata::fromJson($metadata->toJson());
        $this->assertNotNull($restored->journalArchive);
        $this->assertSame([], $restored->journalArchive->batches);
    }

    public function testAFullJournalArchiveRoundTripsWithoutLoss(): void
    {
        $metadata = $this->metadataWithJournalArchive($this->fullJournalArchive());

        $this->assertSame(
            [
                'month' => '2026-01',
                'state' => 'archived',
                'fileVersion' => 2,
                'sha256' => str_repeat('a1', 32),
                'fileStatus' => 'included',
                'omissionReason' => null,
            ],
            $metadata->toArray()[BackupMetadata::journalArchive]['batches'][0],
        );

        $restored = BackupMetadata::fromJson($metadata->toJson());

        $this->assertSame($metadata->toArray(), $restored->toArray());
        $batches = $restored->journalArchive?->batches ?? [];
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04'], array_map(
            static fn(BackupJournalArchiveMetaBatch $batch): string => $batch->month,
            $batches,
        ));
        $this->assertSame(BackupJournalArchiveFileStatus::NotTaken, $batches[1]->fileStatus);
        $this->assertSame(BackupJournalArchiveOmission::Missing, $batches[1]->omissionReason);
        $this->assertSame(BackupJournalArchiveOmission::Damaged, $batches[2]->omissionReason);
        $this->assertNull($batches[2]->sha256);
        $this->assertSame(ChangeLogBatchState::Returned, $batches[3]->state);
        $this->assertSame(BackupJournalArchiveFileStatus::InSql, $batches[3]->fileStatus);
    }

    public function testEveryCloneCarriesTheJournalArchiveThrough(): void
    {
        $list = $this->fullJournalArchive();
        $metadata = $this->metadataWithJournalArchive($list);

        foreach ([
            $metadata->withKeep(true),
            $metadata->withSizeBytes(4096),
            $metadata->withVerification('2026-08-16T03:00:00.000000Z', BackupVerifyOutcome::OK),
            $metadata->withRestore('2026-08-16T04:00:00.000000Z', 12),
            $metadata->withShipping('2026-08-16T05:00:00.000000Z', BackupShipOutcome::OK, null, null),
        ] as $clone) {
            $this->assertSame($list, $clone->journalArchive);
            $this->assertSame(
                $metadata->toArray()[BackupMetadata::journalArchive],
                $clone->toArray()[BackupMetadata::journalArchive],
            );
        }
    }

    /**
     * @return array<string, array{0: mixed}> One case per journal archive list the sidecar reader refuses
     */
    public static function unreadableJournalArchiveProvider(): array
    {
        $batch = self::journalArchiveBatchRow(...);
        $list = static fn(array ...$batches): array => [
            BackupJournalArchiveMeta::version => 1,
            BackupJournalArchiveMeta::batches => $batches,
        ];

        return [
            'not an object' => ['archived'],
            'a list from a newer version' => [[BackupJournalArchiveMeta::version => 2, BackupJournalArchiveMeta::batches => []]],
            'no version' => [[BackupJournalArchiveMeta::batches => []]],
            'no batches' => [[BackupJournalArchiveMeta::version => 1]],
            'batches keyed by month' => [[
                BackupJournalArchiveMeta::version => 1,
                BackupJournalArchiveMeta::batches => ['2026-01' => $batch([])],
            ]],
            'a batch that is not an object' => [[
                BackupJournalArchiveMeta::version => 1,
                BackupJournalArchiveMeta::batches => ['2026-01'],
            ]],
            'a batch with no fields' => [$list([])],
            'a batch leaving out its digest' => [$list(array_diff_key($batch([]), [BackupJournalArchiveMetaBatch::sha256 => true]))],
            'an unknown state' => [$list($batch([BackupJournalArchiveMetaBatch::state => 'lost']))],
            'a batch moving to the archive' => [$list($batch([BackupJournalArchiveMetaBatch::state => 'transferring']))],
            'a batch moving back' => [$list($batch([
                BackupJournalArchiveMetaBatch::state => 'returning',
                BackupJournalArchiveMetaBatch::fileStatus => 'in_sql',
            ]))],
            'an unknown file status' => [$list($batch([BackupJournalArchiveMetaBatch::fileStatus => 'copied']))],
            'an unknown omission reason' => [$list($batch([
                BackupJournalArchiveMetaBatch::fileStatus => 'not_taken',
                BackupJournalArchiveMetaBatch::omissionReason => 'late',
            ]))],
            'a month out of calendar' => [$list($batch([BackupJournalArchiveMetaBatch::month => '2026-13']))],
            'a negative file version' => [$list($batch([BackupJournalArchiveMetaBatch::fileVersion => -1]))],
            'months out of order' => [$list(
                $batch([BackupJournalArchiveMetaBatch::month => '2026-02']),
                $batch([BackupJournalArchiveMetaBatch::month => '2026-01']),
            )],
            'a month listed twice' => [$list($batch([]), $batch([]))],
            'an archived batch kept in the SQL' => [$list($batch([BackupJournalArchiveMetaBatch::fileStatus => 'in_sql']))],
            'an included batch with a reason' => [$list($batch([BackupJournalArchiveMetaBatch::omissionReason => 'missing']))],
            'a not taken batch without a reason' => [$list($batch([BackupJournalArchiveMetaBatch::fileStatus => 'not_taken']))],
            'a returned batch with a file taken' => [$list($batch([BackupJournalArchiveMetaBatch::state => 'returned']))],
            'a returned batch with a reason' => [$list($batch([
                BackupJournalArchiveMetaBatch::state => 'returned',
                BackupJournalArchiveMetaBatch::fileStatus => 'in_sql',
                BackupJournalArchiveMetaBatch::omissionReason => 'damaged',
            ]))],
            'an included file before its first version' => [$list($batch([BackupJournalArchiveMetaBatch::fileVersion => 0]))],
            'an included file without a digest' => [$list($batch([BackupJournalArchiveMetaBatch::sha256 => null]))],
        ];
    }

    #[DataProvider('unreadableJournalArchiveProvider')]
    public function testAJournalArchiveListThatDoesNotHoldTogetherIsRefused(mixed $journalArchive): void
    {
        $this->expectException(BackupMetadataIncompleteException::class);
        BackupMetadata::fromArray($this->minimalSidecar([BackupMetadata::journalArchive => $journalArchive]));
    }

    /**
     * @return list<array{0: string}> One case per field the sidecar cannot be read without
     */
    public static function identityFieldProvider(): array
    {
        return [[BackupMetadata::id], [BackupMetadata::createdAt], [BackupMetadata::env]];
    }

    #[DataProvider('identityFieldProvider')]
    public function testASidecarMissingAnIdentityFieldIsRefused(string $field): void
    {
        $payload = $this->minimalSidecar();
        unset($payload[$field]);

        $this->expectException(BackupMetadataIncompleteException::class);
        BackupMetadata::fromArray($payload);
    }

    #[DataProvider('identityFieldProvider')]
    public function testASidecarWithAnEmptyIdentityFieldIsRefused(string $field): void
    {
        $this->expectException(BackupMetadataIncompleteException::class);
        BackupMetadata::fromArray($this->minimalSidecar([$field => '']));
    }

    /**
     * Builds the smallest payload the sidecar reader accepts: the three fields that address the
     * backup, plus whatever the case under test adds.
     *
     * @param array<string, mixed> $extra Fields layered on top of the identity trio
     * @return array<string, mixed> Sidecar payload
     */
    private function minimalSidecar(array $extra = []): array
    {
        return [
            BackupMetadata::id => 'x',
            BackupMetadata::createdAt => '2026-08-09T00:00:00.000000Z',
            BackupMetadata::env => 'prod',
            ...$extra,
        ];
    }

    /**
     * A list naming each outcome once: archived and taken, archived and not taken for either
     * reason (one of them with no digest in the SQL), and returned.
     */
    private function fullJournalArchive(): BackupJournalArchiveMeta
    {
        return new BackupJournalArchiveMeta([
            new BackupJournalArchiveMetaBatch(
                '2026-01',
                ChangeLogBatchState::Archived,
                2,
                str_repeat('a1', 32),
                BackupJournalArchiveFileStatus::Included,
                null,
            ),
            new BackupJournalArchiveMetaBatch(
                '2026-02',
                ChangeLogBatchState::Archived,
                1,
                str_repeat('b2', 32),
                BackupJournalArchiveFileStatus::NotTaken,
                BackupJournalArchiveOmission::Missing,
            ),
            new BackupJournalArchiveMetaBatch(
                '2026-03',
                ChangeLogBatchState::Archived,
                3,
                null,
                BackupJournalArchiveFileStatus::NotTaken,
                BackupJournalArchiveOmission::Damaged,
            ),
            new BackupJournalArchiveMetaBatch(
                '2026-04',
                ChangeLogBatchState::Returned,
                1,
                str_repeat('d4', 32),
                BackupJournalArchiveFileStatus::InSql,
                null,
            ),
        ]);
    }

    private function metadataWithJournalArchive(BackupJournalArchiveMeta $list): BackupMetadata
    {
        return new BackupMetadata(
            id: 'j1',
            createdAt: '2026-08-16T00:00:00.000000Z',
            env: 'prod',
            scope: BackupScope::FULL,
            connections: [new BackupConnectionMeta(0, 'db', 4)],
            sizeBytes: 8192,
            durationSeconds: 11,
            keep: false,
            status: BackupStatus::SUCCESS,
            warnings: ['note'],
            journalArchive: $list,
        );
    }

    /**
     * One archived, taken batch of January as the sidecar stores it, with the fields a case changes.
     *
     * @param array<string, mixed> $overrides Fields replacing the taken batch's own
     * @return array<string, mixed> Sidecar batch payload
     */
    private static function journalArchiveBatchRow(array $overrides): array
    {
        return [
            BackupJournalArchiveMetaBatch::month => '2026-01',
            BackupJournalArchiveMetaBatch::state => 'archived',
            BackupJournalArchiveMetaBatch::fileVersion => 1,
            BackupJournalArchiveMetaBatch::sha256 => str_repeat('a1', 32),
            BackupJournalArchiveMetaBatch::fileStatus => 'included',
            BackupJournalArchiveMetaBatch::omissionReason => null,
            ...$overrides,
        ];
    }
}
