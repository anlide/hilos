<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupDeletionMarker;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupShipOutcome;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\Ship\BackupArchiveEncryptor;
use Hilos\Backup\Ship\BackupShipEncryption;
use Hilos\Backup\Ship\BackupShipPlanner;
use Hilos\Backup\Ship\BackupShipStep;
use Hilos\Runtime\State\Item\BackupHistory as StateBackupHistory;
use Hilos\Runtime\View\Item\BackupHistory;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the queue behind shipping.
 *
 * There is no persisted queue: the runtime index is it, so every case here is a question about
 * rows and files, and the answer is the single transfer to run next.
 */
final class BackupShipPlannerTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hilos-ship-' . getmypid() . '-' . uniqid();
        foreach (BackupScope::cases() as $scope) {
            mkdir($this->root . '/' . $scope->value, 0o777, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (BackupScope::cases() as $scope) {
            foreach (glob($this->root . '/' . $scope->value . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->root . '/' . $scope->value);
        }
        rmdir($this->root);
    }

    public function testTheNewestBackupOwedACopyGoesFirst(): void
    {
        // On a narrow link a fresh restore point is worth more than an old one.
        $rows = [
            $this->row('old', createdAt: '2026-08-01T00:00:00+00:00'),
            $this->row('new', createdAt: '2026-08-16T00:00:00+00:00'),
            $this->row('middle', createdAt: '2026-08-10T00:00:00+00:00'),
        ];

        $plan = new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off());

        $this->assertNotNull($plan);
        $this->assertSame('new', $plan->backupId);
        $this->assertSame(BackupShipStep::PUSH_ARCHIVE, $plan->step);
        $this->assertSame('full', $plan->scope);
        // The stored name is <id>-<env>-<scope>, not the id alone: the row is addressed on disk
        // the same way rotation and the delete action address it.
        $this->assertSame($this->root . '/full/new-test-full.tar.gz', $plan->localPath);
    }

    public function testABackupAlreadyShippedIsNoLongerACandidate(): void
    {
        $rows = [
            $this->row('done', createdAt: '2026-08-16T00:00:00+00:00', shipOutcome: BackupShipOutcome::OK),
            $this->row('owed', createdAt: '2026-08-15T00:00:00+00:00'),
        ];

        $this->assertSame(
            'owed',
            new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off())?->backupId,
        );
    }

    public function testACopyThatLeftInAShapeNoLongerShippedIsOwedAnother(): void
    {
        // Turning a key on is what this covers, and turning it off and turning it over are the
        // same question asked the other way round: what the receiver holds no longer matches what
        // this installation ships, so the whole store is owed a copy again. No migration command,
        // and no state beyond the mark the last copy left.
        $rows = [$this->row('done', shipOutcome: BackupShipOutcome::OK)];
        $key = $this->ready("age1aaa\n");
        $rotated = $this->ready("age1bbb\n");

        $this->assertNull(new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off()));
        $this->assertSame(
            'done',
            new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, $key)?->backupId,
        );

        $encrypted = [$this->row('done', shipOutcome: BackupShipOutcome::OK, shipEncryption: $key->fingerprint())];
        $this->assertNull(
            new BackupShipPlanner()->plan($encrypted, $this->root, [], 1_000_000.0, $key),
        );
        // A rotated key: the copy over there is ciphertext the new key cannot open, so it goes again.
        $this->assertSame(
            'done',
            new BackupShipPlanner()->plan($encrypted, $this->root, [], 1_000_000.0, $rotated)?->backupId,
        );
        // And a key turned off sends the store back in the clear.
        $this->assertSame(
            'done',
            new BackupShipPlanner()->plan($encrypted, $this->root, [], 1_000_000.0, BackupShipEncryption::off())?->backupId,
        );
    }

    public function testEncryptionPutsItsOwnStepBeforeTheArchiveGoesAcross(): void
    {
        // With no recipients the pass starts where it always did, so an installation that ships
        // in the clear sees byte-for-byte the behavior it had before encryption existed.
        $rows = [$this->row('owed')];

        $this->assertSame(
            BackupShipStep::PUSH_ARCHIVE,
            new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off())?->step,
        );

        $key = $this->ready("age1aaa\n");
        $encrypted = new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, $key);
        $this->assertSame(BackupShipStep::ENCRYPT_ARCHIVE, $encrypted?->step);
        // The plan keeps naming the STORED archive whichever step it is: the staged ciphertext is
        // the agent's business, and the sidecar half is derived from this path.
        $this->assertSame($this->root . '/full/owed-test-full.tar.gz', $encrypted->localPath);

        // Under a key the clear step is never planned, whatever the backup's history: never
        // shipped, failed, shipped in the clear before the key, or shipped to an older key.
        $histories = [
            $this->row('never', createdAt: '2026-08-16T00:00:00+00:00'),
            $this->row('failed', createdAt: '2026-08-15T00:00:00+00:00', shipOutcome: BackupShipOutcome::FAILED),
            $this->row('clear', createdAt: '2026-08-14T00:00:00+00:00', shipOutcome: BackupShipOutcome::OK),
            $this->row(
                'older-key',
                createdAt: '2026-08-13T00:00:00+00:00',
                shipOutcome: BackupShipOutcome::OK,
                shipEncryption: $this->ready("age1zzz\n")->fingerprint(),
            ),
        ];
        $attempts = [];
        $planned = [];
        while (($plan = new BackupShipPlanner()->plan($histories, $this->root, $attempts, 1_000_000.0, $key)) !== null) {
            $this->assertSame(BackupShipStep::ENCRYPT_ARCHIVE, $plan->step, $plan->backupId . ' was planned in the clear');
            $attempts[(string)$plan->backupId] = 1_000_000.0;
            $planned[] = $plan->backupId;
        }
        $this->assertSame(['never', 'failed', 'clear', 'older-key'], $planned);
    }

    public function testARecipientSetThatNamesNoKeyPlansNoCopy(): void
    {
        // The operator asked for encryption and the file names nobody: a backup that is owed a
        // copy gets none at all, rather than the clear one the file was configured against.
        $rows = [$this->row('owed')];

        $this->assertNotNull(new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off()));
        $this->assertNull(new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::unusable()));
    }

    public function testARecipientSetThatNamesNoKeyPlansNoMirrorEither(): void
    {
        // A mirror is part of the same pass, and the pass does not happen.
        BackupDeletionMarker::write($this->root . '/full', 'deleted-one');

        $this->assertSame(
            BackupShipStep::MIRROR,
            new BackupShipPlanner()->plan([], $this->root, [], 1_000_000.0, BackupShipEncryption::off())?->step,
        );
        $this->assertNull(new BackupShipPlanner()->plan([], $this->root, [], 1_000_000.0, BackupShipEncryption::unusable()));
    }

    public function testAFailedAttemptStaysInTheQueue(): void
    {
        // Retries are unbounded while the archive is here: a receiver that was down comes back.
        $rows = [$this->row('retried', shipOutcome: BackupShipOutcome::FAILED)];

        $this->assertSame(
            'retried',
            new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off())?->backupId,
        );
    }

    public function testErrorRowsAreNeverShipped(): void
    {
        // An error record has a sidecar and no archive: there is nothing to copy.
        $rows = [$this->row('failed-run', status: BackupStatus::ERROR, withArchive: false)];

        $this->assertNull(new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off()));
    }

    public function testARowWhoseArchiveIsGoneIsSkipped(): void
    {
        // Rotation deleted the archive while the index row was still catching up: attempts stop
        // by themselves rather than retrying a file that no longer exists.
        $rows = [
            $this->row('rotated', createdAt: '2026-08-16T00:00:00+00:00', withArchive: false),
            $this->row('present', createdAt: '2026-08-15T00:00:00+00:00'),
        ];

        $this->assertSame(
            'present',
            new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off())?->backupId,
        );
    }

    public function testABackupTriedRecentlyWaitsAndTheNextOneGoesInstead(): void
    {
        $rows = [
            $this->row('just-tried', createdAt: '2026-08-16T00:00:00+00:00'),
            $this->row('older', createdAt: '2026-08-15T00:00:00+00:00'),
        ];
        $now = 1_000_000.0;
        $lastAttemptAt = ['just-tried' => $now - (BackupShipPlanner::RETRY_SECONDS - 1)];

        $this->assertSame(
            'older',
            new BackupShipPlanner()->plan($rows, $this->root, $lastAttemptAt, $now, BackupShipEncryption::off())?->backupId,
        );

        // Once the interval has elapsed the newest backup takes the link back.
        $elapsed = ['just-tried' => $now - BackupShipPlanner::RETRY_SECONDS];
        $this->assertSame(
            'just-tried',
            new BackupShipPlanner()->plan($rows, $this->root, $elapsed, $now, BackupShipEncryption::off())?->backupId,
        );
    }

    public function testTheSidecarFollowsTheArchiveOfTheSameBackup(): void
    {
        // The remote publish order mirrors the local one: an interrupted transfer can leave a
        // remote archive without a sidecar, never a sidecar without its archive.
        $planner = new BackupShipPlanner();
        $archive = $planner->plan([$this->row('paired')], $this->root, [], 1_000_000.0, BackupShipEncryption::off());
        $this->assertNotNull($archive);

        $sidecar = $planner->sidecarStep($archive);

        $this->assertSame(BackupShipStep::PUSH_SIDECAR, $sidecar->step);
        $this->assertSame('paired', $sidecar->backupId);
        $this->assertSame('full', $sidecar->scope);
        $this->assertSame($this->root . '/full/paired-test-full.json', $sidecar->localPath);
    }

    public function testARowNamingNoScopeIsNotShippable(): void
    {
        // The stored name is built from all three, so such a row cannot be addressed on disk at
        // all - it predates the field or was hand written, and is not a backup owed a copy. The
        // environment is not checked beside it any more: an index row always names one.
        $state = StateBackupHistory::fromRow([
            StateBackupHistory::id => 'nameless',
            StateBackupHistory::createdAt => '2026-08-16T00:00:00+00:00',
            StateBackupHistory::env => 'test',
            StateBackupHistory::status => 'success',
            StateBackupHistory::connections => [],
            StateBackupHistory::sizeBytes => 0,
            StateBackupHistory::durationSeconds => 0,
            StateBackupHistory::keep => false,
            StateBackupHistory::dumpBytes => 0,
            StateBackupHistory::restoreDurationSeconds => 0,
            StateBackupHistory::journalArchiveOmissions => [],
            StateBackupHistory::reachable => true,
        ]);
        $rows = [new BackupHistory($state)];

        $this->assertNull(new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off()));
    }

    public function testAnIdleQueueWithNothingDeletedPlansNothing(): void
    {
        // Markers on disk are the flag: a scope directory with none does not ask for a mirror.
        $this->assertNull(new BackupShipPlanner()->plan([], $this->root, [], 1_000_000.0, BackupShipEncryption::off()));
    }

    public function testAMirrorRunsOnlyOnceTheQueueIsEmpty(): void
    {
        // A mirror deletes remotely; running it while pushes are outstanding would spend the link
        // removing files in the same pass that is trying to add them.
        $rows = [$this->row('owed')];
        BackupDeletionMarker::write($this->root . '/full', 'deleted-one');

        $withWork = new BackupShipPlanner()->plan($rows, $this->root, [], 1_000_000.0, BackupShipEncryption::off());
        $this->assertSame(BackupShipStep::PUSH_ARCHIVE, $withWork?->step);

        $idle = new BackupShipPlanner()->plan([], $this->root, [], 1_000_000.0, BackupShipEncryption::off());
        $this->assertSame(BackupShipStep::MIRROR, $idle?->step);
        $this->assertNull($idle->backupId);
        $this->assertSame($this->root . '/full', $idle->localPath);
        $this->assertSame(['deleted-one'], $idle->bases);
    }

    public function testTheMirrorPassWalksEveryScopeAndThenStops(): void
    {
        // Markers in every scope are what the pass walks; the attempt map sequences them so
        // a owed sweep cannot loop on the first scope forever.
        foreach (BackupScope::cases() as $scope) {
            BackupDeletionMarker::write($this->root . '/' . $scope->value, $scope->value . '-owed');
        }

        $planner = new BackupShipPlanner();
        $now = 1_000_000.0;
        $lastAttemptAt = [];

        $mirrored = [];
        while (($plan = $planner->plan([], $this->root, $lastAttemptAt, $now, BackupShipEncryption::off())) !== null) {
            $mirrored[] = $plan->scope;
            $lastAttemptAt[BackupShipPlanner::MIRROR_ATTEMPT_PREFIX . $plan->scope] = $now;
        }

        $this->assertSame(['full', 'schema-seed', 'schema-only'], $mirrored);
    }

    public function testASweepSlowerThanTheRetryIntervalStillEnds(): void
    {
        // Completion holds on dropping the debt, not on a presence mark: an aged attempt stamp
        // would make the first scope due again before the last one is reached, and without
        // clearing the markers the loop would never end. The agent drops them after a success.
        foreach (BackupScope::cases() as $scope) {
            BackupDeletionMarker::write($this->root . '/' . $scope->value, $scope->value . '-owed');
        }

        $planner = new BackupShipPlanner();
        $now = 1_000_000.0;
        $lastAttemptAt = [];

        $mirrored = [];
        while (($plan = $planner->plan([], $this->root, $lastAttemptAt, $now, BackupShipEncryption::off())) !== null) {
            $mirrored[] = $plan->scope;
            $lastAttemptAt[BackupShipPlanner::MIRROR_ATTEMPT_PREFIX . $plan->scope] = $now;
            BackupDeletionMarker::clear($plan->localPath, $plan->bases);
            // Every scope takes longer to send than the interval a failing push is re-tried on.
            $now += BackupShipPlanner::RETRY_SECONDS * 2;
        }

        $this->assertSame(['full', 'schema-seed', 'schema-only'], $mirrored);
    }

    public function testAScopeWithNoLocalDirectoryIsNotMirrored(): void
    {
        // A missing directory globbing empty is the same as a present one with no markers:
        // the scope is skipped because nothing is owed, not because the path exists.
        rmdir($this->root . '/full');
        BackupDeletionMarker::write($this->root . '/schema-seed', 'seed-owed');

        $plan = new BackupShipPlanner()->plan([], $this->root, [], 1_000_000.0, BackupShipEncryption::off());

        $this->assertSame('schema-seed', $plan?->scope);

        mkdir($this->root . '/full');
    }

    public function testAMarkerOnDiskIsAMirrorPlanEvenWithNoAttemptMap(): void
    {
        // The in-memory dirty flag is gone: markers on disk are the debt, so a restart
        // between the local delete and the pass still owes the receiver that name.
        BackupDeletionMarker::write($this->root . '/full', 'survived');

        $plan = new BackupShipPlanner()->plan([], $this->root, [], 1_000_000.0, BackupShipEncryption::off());

        $this->assertSame(BackupShipStep::MIRROR, $plan?->step);
        $this->assertSame(['survived'], $plan->bases);
        $this->assertSame($this->root . '/full', $plan->localPath);
    }

    /**
     * Builds one index row, and by default the archive on disk that makes it shippable.
     *
     * @param string $id Backup id, also the archive base name
     * @param string $createdAt ISO-8601 creation timestamp
     * @param BackupStatus $status Terminal status of the run
     * @param ?BackupShipOutcome $shipOutcome Recorded outcome of the last copy attempt
     * @param bool $withArchive Whether the archive file exists locally
     * @param BackupScope $scope Scope the backup belongs to
     * @param ?string $shipEncryption Shape the last copy of it left in; null means in the clear
     * @return BackupHistory Index row for the planner
     */
    private function row(
        string $id,
        string $createdAt = '2026-08-16T00:00:00+00:00',
        BackupStatus $status = BackupStatus::SUCCESS,
        ?BackupShipOutcome $shipOutcome = null,
        bool $withArchive = true,
        BackupScope $scope = BackupScope::FULL,
        ?string $shipEncryption = null,
    ): BackupHistory {
        if ($withArchive) {
            $base = BackupCreator::archiveBaseName($id, 'test', $scope);
            file_put_contents($this->root . '/' . $scope->value . '/' . $base . '.tar.gz', 'archive');
        }

        $state = StateBackupHistory::fromMetadata(new BackupMetadata(
            id: $id,
            createdAt: $createdAt,
            env: 'test',
            scope: $scope,
            connections: [],
            sizeBytes: 7,
            durationSeconds: 1,
            keep: false,
            status: $status,
            shippedAt: $shipOutcome === BackupShipOutcome::OK ? $createdAt : null,
            shipOutcome: $shipOutcome,
            shipEncryption: $shipEncryption,
        ), null);

        return new BackupHistory($state);
    }

    /**
     * Builds the snapshot of an installation encrypting to the set a recipients file names.
     *
     * @param string $recipients Recipients file as an operator would write it
     * @return BackupShipEncryption Ready snapshot over that set
     */
    private function ready(string $recipients): BackupShipEncryption
    {
        $encryptor = BackupArchiveEncryptor::fromRecipientsFile($recipients);
        $this->assertNotNull($encryptor);

        return BackupShipEncryption::ready($encryptor);
    }
}
