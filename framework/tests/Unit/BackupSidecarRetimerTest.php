<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use DateTimeImmutable;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupJournalArchiveFileStatus;
use Hilos\Backup\BackupJournalArchiveMeta;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchiveOmission;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupShipOutcome;
use Hilos\Backup\BackupSidecarRetimer;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\BackupVerifyOutcome;
use Hilos\Backup\Exception\BackupException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the age fixture primitive - the sidecar createdAt rewrite that lets a test
 * make a backup look old enough to rotate without waiting out real time. Exercises the pure
 * file logic ({@see BackupSidecarRetimer::retime()}) against a temp backup tree.
 *
 * The logic moved out of the CLI command and into the backup agent's own class when HIL-728 made
 * the agent do the rewrite; the scenarios below are unchanged, only their callee is.
 */
final class BackupSidecarRetimerTest extends TestCase
{
    private const string ENV = 'test';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hilos-age-test-' . getmypid() . '-' . uniqid();
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testRetimeWritesUtcWhilePreservingTheSuppliedOffsetInstant(): void
    {
        $id = '2026-07-19_10-30-00';
        $this->writeSidecar($id, BackupScope::FULL, '2026-07-19T10:30:00Z');
        $previousZone = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Honolulu');
            $moment = new DateTimeImmutable('2026-01-01T05:45:00.123456+05:45');
            $path = new BackupSidecarRetimer()->retime($this->root, $id, null, $moment);
            $stored = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('2026-01-01T00:00:00.123456Z', $stored[BackupMetadata::createdAt]);
            $this->assertSame('2026-01-01T05:45:00.123456+05:45', $moment->format('Y-m-d\TH:i:s.uP'));
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    public function testRetimeRewritesOnlyCreatedAt(): void
    {
        $id = '2026-07-19_10-30-00';
        $this->writeSidecar($id, BackupScope::FULL, '2026-07-19T10:30:00.000000Z', keep: true);

        $newInstant = new DateTimeImmutable('2026-01-01T00:00:00.000000Z');
        $path = new BackupSidecarRetimer()->retime($this->root, $id, null, $newInstant);

        $rewritten = $this->readSidecar($path);
        $this->assertSame('2026-01-01T00:00:00.000000Z', $rewritten->createdAt);
        $this->assertSame($id, $rewritten->id);
        $this->assertSame(self::ENV, $rewritten->env);
        $this->assertSame(BackupScope::FULL, $rewritten->scope);
        $this->assertTrue($rewritten->keep);
        $this->assertSame(BackupStatus::SUCCESS, $rewritten->status);
    }

    public function testRetimeCarriesEveryOtherFieldThroughIncludingTheJournalArchive(): void
    {
        $id = '2026-07-19_10-30-00';
        $original = new BackupMetadata(
            id: $id,
            createdAt: '2026-07-19T10:30:00.000000Z',
            env: self::ENV,
            scope: BackupScope::FULL,
            connections: [],
            sizeBytes: 1024,
            durationSeconds: 3,
            keep: true,
            status: BackupStatus::SUCCESS,
            warnings: ['journal archive month 2026-02 not taken into the copy: its archive file is missing'],
            dumpBytes: 4096,
            sha256: str_repeat('ab', 32),
            verifiedAt: '2026-07-19T11:00:00.000000Z',
            verifyOutcome: BackupVerifyOutcome::OK,
            restoredAt: '2026-07-19T12:00:00.000000Z',
            restoreDurationSeconds: 9,
            shippedAt: '2026-07-19T13:00:00.000000Z',
            shipOutcome: BackupShipOutcome::OK,
            shipError: null,
            shipEncryption: 'a1b2c3d4e5f6',
            journalArchive: new BackupJournalArchiveMeta([
                new BackupJournalArchiveMetaBatch(
                    '2026-02',
                    ChangeLogBatchState::Archived,
                    1,
                    str_repeat('cd', 32),
                    BackupJournalArchiveFileStatus::NotTaken,
                    BackupJournalArchiveOmission::Missing,
                ),
            ]),
        );
        $this->writeMetadata($original);

        $path = new BackupSidecarRetimer()->retime($this->root, $id, null, new DateTimeImmutable('2026-01-01T00:00:00Z'));

        $expected = $original->toArray();
        $expected[BackupMetadata::createdAt] = '2026-01-01T00:00:00.000000Z';
        $this->assertSame($expected, $this->readSidecar($path)->toArray());
    }

    public function testRetimeOfASidecarWithoutAJournalArchiveWritesNoKey(): void
    {
        $id = '2026-07-19_10-30-00';
        $this->writeSidecar($id, BackupScope::FULL, '2026-07-19T10:30:00.000000Z');

        $path = new BackupSidecarRetimer()->retime($this->root, $id, null, new DateTimeImmutable('2026-01-01T00:00:00Z'));

        $stored = json_decode((string)file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey(BackupMetadata::journalArchive, $stored);
    }

    public function testAPastInstantMovesTheSidecarBack(): void
    {
        $id = '2026-07-19_10-30-00';
        $this->writeSidecar($id, BackupScope::FULL, '2026-07-19T10:30:00.000000Z');

        // The caller computes createdAt from now minus N days; assert the sidecar moved back.
        $before = new DateTimeImmutable('-40 days');
        new BackupSidecarRetimer()->retime($this->root, $id, BackupScope::FULL, $before);

        $rewritten = $this->readSidecar($this->sidecarPath($id, BackupScope::FULL));
        $this->assertLessThan(
            new DateTimeImmutable('-30 days')->getTimestamp(),
            new DateTimeImmutable($rewritten->createdAt)->getTimestamp(),
        );
    }

    public function testRetimeThrowsWhenNoSidecarMatches(): void
    {
        $this->expectException(BackupException::class);
        new BackupSidecarRetimer()->retime($this->root, 'missing-id', null, new DateTimeImmutable());
    }

    public function testRetimeThrowsWhenIdIsAmbiguousAcrossScopes(): void
    {
        $id = '2026-07-19_10-30-00';
        $this->writeSidecar($id, BackupScope::FULL, '2026-07-19T10:30:00.000000Z');
        $this->writeSidecar($id, BackupScope::SCHEMA_ONLY, '2026-07-19T10:30:00.000000Z');

        $this->expectException(BackupException::class);
        new BackupSidecarRetimer()->retime($this->root, $id, null, new DateTimeImmutable());
    }

    public function testScopeNarrowsAnAmbiguousIdToOneMatch(): void
    {
        $id = '2026-07-19_10-30-00';
        $this->writeSidecar($id, BackupScope::FULL, '2026-07-19T10:30:00.000000Z');
        $this->writeSidecar($id, BackupScope::SCHEMA_ONLY, '2026-07-19T10:30:00.000000Z');

        $newInstant = new DateTimeImmutable('2025-01-01T00:00:00.000000Z');
        $path = new BackupSidecarRetimer()->retime($this->root, $id, BackupScope::SCHEMA_ONLY, $newInstant);

        // Only the schema-only sidecar moved; the full sidecar is untouched.
        $this->assertSame($this->sidecarPath($id, BackupScope::SCHEMA_ONLY), $path);
        $this->assertSame('2025-01-01T00:00:00.000000Z', $this->readSidecar($path)->createdAt);
        $this->assertSame(
            '2026-07-19T10:30:00.000000Z',
            $this->readSidecar($this->sidecarPath($id, BackupScope::FULL))->createdAt,
        );
    }

    /**
     * Writes a minimal success sidecar for the given id/scope with the given createdAt.
     */
    private function writeSidecar(string $id, BackupScope $scope, string $createdAt, bool $keep = false): void
    {
        $this->writeMetadata(new BackupMetadata(
            $id,
            $createdAt,
            self::ENV,
            $scope,
            [],
            1024,
            3,
            $keep,
            BackupStatus::SUCCESS,
        ));
    }

    /**
     * Writes the sidecar of the given metadata where the retimer looks for it.
     */
    private function writeMetadata(BackupMetadata $metadata): void
    {
        $scopeDir = $this->root . '/' . $metadata->scope->value;
        if (!is_dir($scopeDir)) {
            mkdir($scopeDir, 0755, true);
        }

        file_put_contents(
            $this->sidecarPath($metadata->id, $metadata->scope),
            json_encode($metadata->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }

    private function sidecarPath(string $id, BackupScope $scope): string
    {
        $base = BackupCreator::archiveBaseName($id, self::ENV, $scope);

        return $this->root . '/' . $scope->value . '/' . $base . '.json';
    }

    private function readSidecar(string $path): BackupMetadata
    {
        $raw = (string)file_get_contents($path);

        return BackupMetadata::fromArray((array)json_decode($raw, true));
    }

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
            is_dir($child) ? $this->removeTree($child) : @unlink($child);
        }
        @rmdir($path);
    }
}
