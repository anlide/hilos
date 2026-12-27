<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use DateTimeImmutable;
use FilesystemIterator;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupJournalSnapshotOutcome;
use Hilos\Backup\Agent\DTO\BackupCreateSignalData;
use Hilos\Backup\Agent\DTO\BackupDeleteSignalData;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreSignalData;
use Hilos\Backup\Agent\DTO\BackupSetKeepSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupDeletionMarker;
use Hilos\Backup\BackupDump;
use Hilos\Backup\BackupJournalArchive;
use Hilos\Backup\BackupJournalArchiveBatch;
use Hilos\Backup\BackupJournalArchiveFileStatus;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchivePlacer;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupPhase;
use Hilos\Backup\BackupProgressMarker;
use Hilos\Backup\BackupRunStage;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupShipOutcome;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Backup\Ship\BackupArchiveEncryptor;
use Hilos\Backup\Ship\BackupShipCommand;
use Hilos\Backup\Ship\BackupShipEncryption;
use Hilos\Backup\Ship\BackupShipTarget;
use Hilos\Backup\Ship\LocalBackupShipper;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Process;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Context\FsContext;
use Hilos\Hilos;
use Hilos\Log\AgentLogStream;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\State\Collection\BackupHistories as StateBackupHistories;
use Hilos\Runtime\State\Item\BackupHistory as StateBackupHistory;
use Hilos\Runtime\State\Item\BackupRuntime as StateBackupRuntime;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RestoreRuntime as StateRestoreRuntime;
use Hilos\Runtime\View\Actions\Collection\BackupHistoriesActions;
use Hilos\Runtime\View\Actions\Item\BackupHistoryActions;
use Hilos\Runtime\View\Collection\BackupHistories;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RestoreRuntime;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Unit tests for the pure, side-effect-free logic of the backup supervisor.
 *
 * The spawn/poll/timeout path drives a live child and is exercised at e2e; here we pin the
 * id-from-timestamp format, the child argv contract (command name + scope option) the
 * supervisor and the project child command must agree on, and the create-path precondition
 * that keeps a misconfigured install from launching a run it could never report on.
 *
 * The restore-admission cases (HIL-276) go through the public agent-signal entrance rather
 * than at the admission itself, because what they pin is what leaves the agent: the freeze
 * request naming the tab that asked, and the addressed refusal when the run is turned away
 * after the page already acked it.
 *
 * The out-of-reach cases (HIL-940) mount the backup index: an archive another node's disk holds
 * is refused by name at all three operator requests, and the readers of this node's own archives
 * never count it.
 *
 * The rotation cases (HIL-1581) mount the index too and run one pass over it: the age buckets
 * fall on the project clock the environment declares, while the process clock stays UTC as a
 * daemon's does. *
 * The journal snapshot cases (HIL-2393) go through the page entrance and the owner's answer, and
 * drive the run's poll directly: a full copy of an installation with the journal asks the archive
 * owner first and spawns its child only on that owner's `ready` for the same attempt. Nothing is
 * spawned for real - the agent's launcher records the argv - and the timeout is reached by moving
 * the attempt's acceptance back, never by waiting.
 */
final class BackupAgentTest extends TestCase
{
    private const string INITIATOR = 'accept-key-of-the-tab';

    private const string WARSAW = 'Europe/Warsaw';

    /** Half an hour before midnight UTC, 1 January 1970: still 1969 in UTC, already 1970 in Warsaw. */
    private const string BEFORE_UTC_NEW_YEAR = '1969-12-31_23-30-00';

    /** Half an hour after that midnight: 1970 on both clocks. */
    private const string AFTER_UTC_NEW_YEAR = '1970-01-01_00-30-00';

    /** Environment name the sidecars of a journal case are written under. */
    private const string JOURNAL_ENV = 'test';

    /** The age public key the recipients file of a shipping case names. */
    private const string FIRST_RECIPIENT = 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq';

    /** The key an operator rotates that file to. */
    private const string ROTATED_RECIPIENT = 'age1qgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpquuzgag';

    private string $previousProcessZone;

    /** Storage root of a journal case, removed on tear-down; null when the case made none. */
    private ?string $journalRoot = null;

    /** Installation a journal case mounted, unmounted on tear-down; null when the case mounted none. */
    private ?BackupJournalInstallation $journalInstallation = null;

    /** @var list<list<string>> Argv of every `backup:run` child a journal case's agent spawned, in order */
    private array $spawned = [];

    /** Journal archive directory a case mounted, or null when the case mounted none. */
    private ?string $journalArchive = null;

    /** File-system context a case's archive replaced; only read when {@see self::$journalArchive} is set. */
    private ?FsContext $previousFs = null;

    private ?EnvAccessor $previousEnv = null;

    /**
     * Preserve the process environment before mounting the backup fixture.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEnv = Hilos::$env;
        $this->previousProcessZone = date_default_timezone_get();
        date_default_timezone_set(TimeConstants::UTC_TIME_ZONE);
        Hilos::$sr = new SignalRouter();
        Hilos::$env = $this->env();
    }

    /**
     * Release the fixture and restore the process environment and time zone.
     */
    protected function tearDown(): void
    {
        if ($this->journalArchive !== null) {
            Hilos::$fs = $this->previousFs;
        }
        $this->journalInstallation?->unmount();
        if ($this->journalRoot !== null) {
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->journalRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->journalRoot);
        }
        RtTruthSourceRegistry::unregisterDaemon(StateBackupRuntime::RT_ITEM);
        RtTruthSourceRegistry::unregisterDaemon(StateRestoreRuntime::RT_ITEM);
        RtTruthSourceRegistry::unregisterDaemon(StateBackupHistory::RT_COLLECTION);
        Hilos::$rt = null;
        Hilos::$sr = null;
        Hilos::$env = $this->previousEnv;
        Hilos::$db = null;
        date_default_timezone_set($this->previousProcessZone);

        parent::tearDown();
    }

    public function testForcedShipDeclaresItsConfiguredStepTimeoutBeforeSpawning(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $scope = $root . '/' . BackupScope::FULL->value;
        mkdir($scope, recursive: true);
        $marker = $scope . '/previous.deleted';
        touch($marker);
        try {
            Hilos::$env = $this->env([
                EnvConstants::BACKUP_DIR->name => $root,
                EnvConstants::BACKUP_SHIP_TARGET->name => 'file:///receiver',
                EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name => '',
                EnvConstants::BACKUP_SHIP_TIMEOUT->name => 217,
            ]);
            $this->mountIndex();
            $agent = new BackupAgent();
            $agent->bindLongOperation(static function (string $what, float $seconds): void {
                self::assertSame('ship rsync', $what);
                self::assertSame(217.0, $seconds);
                throw new RuntimeException('Declaration stopped before spawning');
            });
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Declaration stopped before spawning');
            $agent->onSignalCommand(new CommandRequestDTO('forced', BackupConstants::SHIP_COMMAND), 'test', BackupConstants::SHIP_COMMAND);
        } finally {
            unlink($marker);
            rmdir($scope);
            rmdir($root);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testForcedShipDiscardsOnlyItsEncryptedCopyWhenTheArchiveDeclarationFails(bool $scheduledCopy): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $scope = $root . '/' . BackupScope::FULL->value;
        mkdir($scope, recursive: true);
        $id = self::AFTER_UTC_NEW_YEAR;
        $base = BackupCreator::archiveBaseName($id, 'dev', BackupScope::FULL);
        $source = $scope . '/' . $base . BackupCreator::ARCHIVE_EXTENSION;
        $scheduled = BackupArchiveEncryptor::stagedArchivePath($scope, $base, getmypid());
        $staged = $scheduledCopy ? dirname($scheduled) . '-forced/' . basename($scheduled) : $scheduled;
        $recipients = $root . '/recipients';
        file_put_contents($source, 'original archive');
        file_put_contents($recipients, "age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq\n");
        try {
            Hilos::$env = $this->env([
                EnvConstants::BACKUP_DIR->name => $root,
                EnvConstants::BACKUP_SHIP_TARGET->name => 'file://' . $root . '/receiver',
                EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name => $recipients,
                EnvConstants::BACKUP_SHIP_TIMEOUT->name => 217,
            ]);
            $this->mountIndex($this->indexRow($id));
            $steps = [];
            $refusal = new AgentException('Link closed before archive push');
            $agent = new BackupAgent();
            if ($scheduledCopy) {
                mkdir(dirname($scheduled));
                file_put_contents($scheduled, 'scheduled ciphertext');
                new ReflectionProperty(BackupAgent::class, 'shipStagedPath')->setValue($agent, $scheduled);
            }
            $agent->bindLongOperation(static function (string $what, float $seconds) use (&$steps, $refusal, $staged): void {
                $steps[] = $what;
                self::assertSame(217.0, $seconds);
                if ($what === 'ship rsync') {
                    self::assertStringStartsWith('age-encryption.org/v1', file_get_contents($staged));
                    throw $refusal;
                }
            });
            try {
                $agent->onSignalCommand(new CommandRequestDTO('forced', BackupConstants::SHIP_COMMAND), 'test', BackupConstants::SHIP_COMMAND);
                self::fail('The archive push should have been refused before spawn');
            } catch (AgentException $failure) {
                self::assertSame($refusal, $failure);
            }
            self::assertSame(['ship age', 'ship rsync'], $steps);
            self::assertDirectoryDoesNotExist(dirname($staged));
            self::assertFileDoesNotExist($root . '/receiver');
            self::assertSame('original archive', file_get_contents($source));
            if ($scheduledCopy) {
                self::assertSame('scheduled ciphertext', file_get_contents($scheduled));
            }
        } finally {
            if ($scheduledCopy && is_file($scheduled)) {
                unlink($scheduled);
                rmdir(dirname($scheduled));
            }
            if (is_file($staged)) {
                unlink($staged);
            }
            if (is_dir(dirname($staged))) {
                rmdir(dirname($staged));
            }
            unlink($source);
            unlink($recipients);
            rmdir($scope);
            rmdir($root);
        }
    }

    public function testForcedShipWaitsForTheScheduledSidecarOfTheSameArchive(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $scope = $root . '/' . BackupScope::FULL->value;
        mkdir($scope, recursive: true);
        $id = self::AFTER_UTC_NEW_YEAR;
        $otherId = self::BEFORE_UTC_NEW_YEAR;
        $sidecar = $scope . '/' . BackupCreator::archiveBaseName($id, 'dev', BackupScope::FULL) . BackupCreator::SIDECAR_EXTENSION;
        $recipients = $root . '/recipients';
        try {
            Hilos::$env = $this->env([
                EnvConstants::BACKUP_DIR->name => $root,
                EnvConstants::BACKUP_SHIP_TARGET->name => 'file://' . $root . '/receiver',
                EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name => $recipients,
                EnvConstants::BACKUP_SHIP_TIMEOUT->name => 10,
            ]);
            $this->mountIndex($this->indexRow($id), $this->indexRow($otherId));
            RtTruthSourceRegistry::registerDaemon(StateBackupHistory::RT_COLLECTION);
            foreach ([$id, $otherId] as $backupId) {
                $stem = $scope . '/' . BackupCreator::archiveBaseName($backupId, 'dev', BackupScope::FULL);
                file_put_contents($stem . BackupCreator::ARCHIVE_EXTENSION, $backupId);
                file_put_contents($stem . BackupCreator::SIDECAR_EXTENSION, json_encode($this->indexRow($backupId)->toArray(), JSON_THROW_ON_ERROR));
            }

            $finished = $this->createStub(Process::class);
            $finished->method('getStatus')->willReturn([Process::STATUS_RUNNING => false]);
            $finished->method('getExitCode')->willReturn(0);
            $commands = [];
            $agent = new BackupAgent(static function (BackupShipCommand $command) use ($finished, &$commands): Process {
                $commands[] = $command;
                return $finished;
            });
            $poll = new ReflectionMethod(BackupAgent::class, 'pollShipping');
            file_put_contents($recipients, "age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq\n");
            $firstKey = BackupShipEncryption::fromEnv()->fingerprint();
            $poll->invoke($agent); // Start encryption.
            $poll->invoke($agent); // Encryption succeeded. Start pushing the archive.
            $poll->invoke($agent); // Archive succeeded. The sidecar now occupies the scheduled slot.
            self::assertEquals($this->shipCommands($scope, $id), $commands);

            file_put_contents($recipients, "age1qgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpquuzgag\n");
            $nextKey = BackupShipEncryption::fromEnv()->fingerprint();
            self::assertNotSame($firstKey, $nextKey);
            $commands = [];
            $this->assertForcedCounts($agent, 1, 1);
            self::assertEquals($this->shipCommands($scope, $otherId), $commands);
            self::assertSame($nextKey, $this->histories()[$otherId]->shipEncryption);
            self::assertNull($this->histories()[$id]->shipOutcome);

            $poll->invoke($agent); // Finish the scheduled sidecar with the original pass's key.
            self::assertSame($firstKey, $this->histories()[$id]->shipEncryption);
            self::assertSame($firstKey, json_decode(file_get_contents($sidecar), true, flags: JSON_THROW_ON_ERROR)[BackupMetadata::shipEncryption]);

            $commands = [];
            $this->assertForcedCounts($agent, 1, 0);
            self::assertEquals($this->shipCommands($scope, $id), $commands);
            self::assertSame($nextKey, json_decode(file_get_contents($sidecar), true, flags: JSON_THROW_ON_ERROR)[BackupMetadata::shipEncryption]);
            self::assertSame($nextKey, $this->histories()[$id]->shipEncryption);
            $commands = [];
            $this->assertForcedCounts($agent, 0, 0);
            self::assertSame([], $commands);
        } finally {
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    /**
     * An installation that never configured a recipients file ships the way it did before
     * encryption existed: the stored archive goes across as it is, then the sidecar, nothing is
     * encrypted, and the record carries no key.
     */
    public function testScheduledCopyWithNoRecipientsConfiguredShipsTheStoredArchive(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $id = self::AFTER_UTC_NEW_YEAR;
        try {
            $scope = $this->mountShipStore($root, '', $id);
            // No recipients path at all: the empty file the store writes would read as unusable, not off.
            Hilos::$env = $this->env([
                EnvConstants::BACKUP_DIR->name => $root,
                EnvConstants::BACKUP_SHIP_TARGET->name => 'file://' . $root . '/receiver',
                EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name => '',
                EnvConstants::BACKUP_SHIP_TIMEOUT->name => 10,
            ]);
            $driver = new LocalBackupShipper(BackupShipTarget::fromEnv());
            $commands = [];
            $agent = $this->launchRecordingAgent($commands);
            $poll = new ReflectionMethod(BackupAgent::class, 'pollShipping');

            $poll->invoke($agent); // Push the stored archive.
            $poll->invoke($agent); // Archive succeeded. Push the sidecar.
            $poll->invoke($agent); // Sidecar succeeded. Record the copy.

            self::assertEquals([
                $driver->pushCommand($this->storedStem($scope, $id) . BackupCreator::ARCHIVE_EXTENSION, BackupScope::FULL->value),
                $driver->pushCommand($this->storedStem($scope, $id) . BackupCreator::SIDECAR_EXTENSION, BackupScope::FULL->value),
            ], $commands);
            self::assertSame(BackupShipOutcome::OK->value, $this->histories()[$id]->shipOutcome);
            self::assertNull($this->histories()[$id]->shipEncryption);
        } finally {
            $this->removeShipStore($root);
        }
    }

    /**
     * An operator who set the recipients file but left it empty gets nothing shipped by the test
     * command: no process is launched, the receiver is never made, and the stored archive is
     * left as it was.
     */
    public function testForcedShipWithAnEmptyRecipientsFileLaunchesNothing(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $id = self::AFTER_UTC_NEW_YEAR;
        try {
            $scope = $this->mountShipStore($root, '', $id);
            $commands = [];
            $agent = $this->launchRecordingAgent($commands);

            $this->assertForcedCounts($agent, 0, 0);

            self::assertSame([], $commands);
            self::assertDirectoryDoesNotExist($root . '/receiver');
            self::assertSame($id, file_get_contents($this->storedStem($scope, $id) . BackupCreator::ARCHIVE_EXTENSION));
        } finally {
            $this->removeShipStore($root);
        }
    }

    /**
     * The same empty recipients file on the scheduled pass: no copy is launched, and the mirror owed
     * for a rotated-out archive is held back with it - its deletion marker stays where it was.
     */
    public function testScheduledShipWithAnEmptyRecipientsFileLaunchesNeitherACopyNorTheMirror(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        try {
            $scope = $this->mountShipStore($root, '', self::AFTER_UTC_NEW_YEAR);
            BackupDeletionMarker::write($scope, 'deleted-one');
            $commands = [];
            $agent = $this->launchRecordingAgent($commands);

            new ReflectionMethod(BackupAgent::class, 'pollShipping')->invoke($agent);

            self::assertSame([], $commands);
            self::assertFileExists(BackupDeletionMarker::path($scope, 'deleted-one'));
        } finally {
            $this->removeShipStore($root);
        }
    }

    /**
     * The operator rewrites the recipients file in place, and it reads empty once the scheduled copy
     * is already encrypted. The copy under way finishes under the reading its pass started with: the
     * staged ciphertext goes across rather than the stored archive, then the sidecar, and the record
     * names the set the copy was encrypted to. The next pass reads the empty file and sends nothing.
     */
    public function testScheduledCopyEncryptedBeforeTheRecipientsFileReadsEmptyFinishesUnderItsPassReading(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $id = self::AFTER_UTC_NEW_YEAR;
        try {
            $scope = $this->mountShipStore($root, self::FIRST_RECIPIENT . "\n", $id);
            $expected = $this->shipCommands($scope, $id);
            $passKey = BackupShipEncryption::fromEnv()->fingerprint();
            $commands = [];
            $agent = $this->launchRecordingAgent($commands);
            $poll = new ReflectionMethod(BackupAgent::class, 'pollShipping');

            $poll->invoke($agent); // Start encryption.
            file_put_contents($root . '/recipients', '');
            $poll->invoke($agent); // Encryption succeeded. Push the staged ciphertext.
            $poll->invoke($agent); // Archive succeeded. Push the sidecar.
            $poll->invoke($agent); // Sidecar succeeded. Record the copy.

            self::assertEquals($expected, $commands);
            self::assertSame(BackupShipOutcome::OK->value, $this->histories()[$id]->shipOutcome);
            self::assertSame($passKey, $this->histories()[$id]->shipEncryption);
            $sidecar = $this->storedStem($scope, $id) . BackupCreator::SIDECAR_EXTENSION;
            self::assertSame($passKey, json_decode(file_get_contents($sidecar), true, flags: JSON_THROW_ON_ERROR)[BackupMetadata::shipEncryption]);

            $commands = [];
            $poll->invoke($agent); // The next pass reads the empty file.
            self::assertSame([], $commands);
        } finally {
            $this->removeShipStore($root);
        }
    }

    /**
     * The operator rotates the recipients file to a new key while a test command is shipping two
     * archives. The command keeps the set it read when it started: both archives are encrypted to the
     * old key and recorded under it. The next command reads the rotated file and re-sends both under
     * the new key.
     */
    public function testKeyRotatedDuringAForcedPassReachesBothArchivesOnTheNextPass(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $id = self::AFTER_UTC_NEW_YEAR;
        $otherId = self::BEFORE_UTC_NEW_YEAR;
        $recipients = $root . '/recipients';
        try {
            $scope = $this->mountShipStore($root, self::FIRST_RECIPIENT . "\n", $id, $otherId);
            $expected = [...$this->shipCommands($scope, $id), ...$this->shipCommands($scope, $otherId)];
            $firstKey = BackupShipEncryption::fromEnv()->fingerprint();
            $commands = [];
            $agent = $this->launchRecordingAgent($commands, static function () use ($recipients): void {
                file_put_contents($recipients, self::ROTATED_RECIPIENT . "\n");
            });

            $this->assertForcedCounts($agent, 2, 0);

            self::assertEquals($expected, $commands);
            self::assertSame($firstKey, $this->histories()[$id]->shipEncryption);
            self::assertSame($firstKey, $this->histories()[$otherId]->shipEncryption);

            $expected = [...$this->shipCommands($scope, $id), ...$this->shipCommands($scope, $otherId)];
            $rotatedKey = BackupShipEncryption::fromEnv()->fingerprint();
            self::assertNotSame($firstKey, $rotatedKey);
            $commands = [];

            $this->assertForcedCounts($agent, 2, 0);

            self::assertEquals($expected, $commands);
            self::assertSame($rotatedKey, $this->histories()[$id]->shipEncryption);
            self::assertSame($rotatedKey, $this->histories()[$otherId]->shipEncryption);
        } finally {
            $this->removeShipStore($root);
        }
    }

    /**
     * An archive step reached under a usable recipient set with no ciphertext staged for it sends
     * nothing: the stored archive never stands in for the missing ciphertext, no transfer is
     * launched, and the copy is recorded as refused with the reason.
     */
    public function testScheduledArchiveStepWithNoStagedCiphertextIsRecordedAsRefused(): void
    {
        $root = sys_get_temp_dir() . '/ship-' . bin2hex(random_bytes(8));
        $id = self::AFTER_UTC_NEW_YEAR;
        try {
            $scope = $this->mountShipStore($root, self::FIRST_RECIPIENT . "\n", $id);
            $encryption = $this->shipCommands($scope, $id)[0];
            $commands = [];
            $agent = $this->launchRecordingAgent($commands);
            $poll = new ReflectionMethod(BackupAgent::class, 'pollShipping');

            $poll->invoke($agent); // Start encryption.
            new ReflectionProperty(BackupAgent::class, 'shipStagedPath')->setValue($agent, null);
            $poll->invoke($agent); // Encryption succeeded, but the pass holds no ciphertext to push.

            self::assertEquals([$encryption], $commands);
            self::assertSame(BackupShipOutcome::FAILED->value, $this->histories()[$id]->shipOutcome);
            self::assertSame(
                'the encrypted copy of this archive is not staged; the stored archive is never sent in its place',
                $this->histories()[$id]->shipError,
            );
            self::assertSame($id, file_get_contents($this->storedStem($scope, $id) . BackupCreator::ARCHIVE_EXTENSION));
        } finally {
            $this->removeShipStore($root);
        }
    }

    /** @return list<BackupShipCommand> Encryption and both transfers for precisely this archive */
    private function shipCommands(string $scopeDir, string $id): array
    {
        $base = BackupCreator::archiveBaseName($id, 'dev', BackupScope::FULL);
        $stem = $scopeDir . '/' . $base;
        $staged = BackupArchiveEncryptor::stagedArchivePath($scopeDir, $base, getmypid());
        $driver = new LocalBackupShipper(BackupShipTarget::fromEnv());
        return [
            BackupShipEncryption::fromEnv()->encryptor()->encryptCommand($stem . BackupCreator::ARCHIVE_EXTENSION, $staged),
            $driver->pushCommand($staged, BackupScope::FULL->value),
            $driver->pushCommand($stem . BackupCreator::SIDECAR_EXTENSION, BackupScope::FULL->value),
        ];
    }

    private function assertForcedCounts(BackupAgent $agent, int $shipped, int $failed): void
    {
        $agent->onSignalCommand(new CommandRequestDTO('forced', BackupConstants::SHIP_COMMAND), 'test', BackupConstants::SHIP_COMMAND);
        $reply = $this->nextSignalOfType(SignalTypeConstants::COMMAND_REPLY);
        self::assertInstanceOf(CommandReplyDTO::class, $reply);
        self::assertSame([BackupConstants::FIELD_SHIPPED_COUNT => $shipped, BackupConstants::FIELD_SHIP_FAILED_COUNT => $failed], $reply->payload);
    }

    /**
     * Stores each backup's archive and sidecar in the full scope under the root, writes the recipients
     * file beside them, and points shipping at a receiver under the same root.
     *
     * The index is mounted with the same rows and the daemon made its truth source, so an outcome a
     * pass records lands in both the sidecar and the index.
     *
     * @param string $root Store root, created here and removed by {@see self::removeShipStore()}
     * @param string $recipients Contents of the recipients file
     * @param string ...$ids Backups to store, indexed in this order
     * @return string Scope directory the archives were written into
     */
    private function mountShipStore(string $root, string $recipients, string ...$ids): string
    {
        $scope = $root . '/' . BackupScope::FULL->value;
        mkdir($scope, recursive: true);
        file_put_contents($root . '/recipients', $recipients);
        Hilos::$env = $this->env([
            EnvConstants::BACKUP_DIR->name => $root,
            EnvConstants::BACKUP_SHIP_TARGET->name => 'file://' . $root . '/receiver',
            EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name => $root . '/recipients',
            EnvConstants::BACKUP_SHIP_TIMEOUT->name => 10,
        ]);
        $this->mountIndex(...array_map($this->indexRow(...), $ids));
        RtTruthSourceRegistry::registerDaemon(StateBackupHistory::RT_COLLECTION);
        foreach ($ids as $id) {
            file_put_contents($this->storedStem($scope, $id) . BackupCreator::ARCHIVE_EXTENSION, $id);
            file_put_contents(
                $this->storedStem($scope, $id) . BackupCreator::SIDECAR_EXTENSION,
                json_encode($this->indexRow($id)->toArray(), JSON_THROW_ON_ERROR),
            );
        }

        return $scope;
    }

    /**
     * @param string $scopeDir Scope directory of the store
     * @param string $id Backup id
     * @return string Path of the backup's files without their extension
     */
    private function storedStem(string $scopeDir, string $id): string
    {
        return $scopeDir . '/' . BackupCreator::archiveBaseName($id, 'dev', BackupScope::FULL);
    }

    /**
     * An agent whose every launch is recorded and finishes at once with exit code 0; nothing runs.
     *
     * @param list<BackupShipCommand> $commands Receives each launched command, in order
     * @param ?Closure(): void $onFirstLaunch Runs once, as the agent launches its first command
     * @return BackupAgent Agent launching through the recorder
     */
    private function launchRecordingAgent(array &$commands, ?Closure $onFirstLaunch = null): BackupAgent
    {
        $finished = $this->createStub(Process::class);
        $finished->method('getStatus')->willReturn([Process::STATUS_RUNNING => false]);
        $finished->method('getExitCode')->willReturn(0);

        return new BackupAgent(static function (BackupShipCommand $command) use ($finished, &$commands, &$onFirstLaunch): Process {
            if ($onFirstLaunch !== null) {
                $onFirstLaunch();
                $onFirstLaunch = null;
            }
            $commands[] = $command;

            return $finished;
        });
    }

    /**
     * @param string $root Store root made by {@see self::mountShipStore()}, removed with everything under it
     */
    private function removeShipStore(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }

    public function testShipTruncatesALongBinaryNameInTheDeclaration(): void
    {
        $agent = new BackupAgent();
        $agent->bindLongOperation(static function (string $what, float $seconds): void {
            self::assertSame('ship ' . str_repeat('日', 114) . '…', $what);
            self::assertSame(217.0, $seconds);
            throw new RuntimeException('Declaration stopped before spawning');
        });

        $command = new BackupShipCommand(str_repeat('日', 116), []);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Declaration stopped before spawning');
        new ReflectionMethod(BackupAgent::class, 'runToCompletion')->invoke($agent, $command, 217.0);
    }

    public function testGenerateBackupIdIsTheSortableTimestampStem(): void
    {
        $id = BackupAgent::generateBackupId(new DateTimeImmutable('2026-07-19T10:30:00'));

        $this->assertSame('2026-07-19_10-30-00', $id);
    }

    public function testGenerateBackupIdZeroPadsSingleDigitParts(): void
    {
        $id = BackupAgent::generateBackupId(new DateTimeImmutable('2026-01-02T03:04:05'));

        $this->assertSame('2026-01-02_03-04-05', $id);
    }

    public function testChildArgsCarryTheCommandNameIdAndScopeOption(): void
    {
        $args = BackupAgent::buildChildArgs('/app/cli.php', '2026-07-19_10-30-00', BackupScope::FULL);

        $this->assertSame(
            ['/app/cli.php', BackupConstants::RUN_COMMAND, '2026-07-19_10-30-00', '--scope=full'],
            $args,
        );
    }

    public function testChildArgsOfAStagedCopyCarryTheStageAfterTheScope(): void
    {
        $this->assertSame(
            ['/app/cli.php', 'backup:run', '2026-07-19_10-30-00', '--scope=full', '--stage=pack'],
            BackupAgent::buildChildArgs('/app/cli.php', '2026-07-19_10-30-00', BackupScope::FULL, BackupRunStage::Pack),
        );
    }

    public function testChildArgsUseTheScopeStorageValue(): void
    {
        $args = BackupAgent::buildChildArgs('/app/cli.php', 'id', BackupScope::SCHEMA_ONLY);

        $this->assertSame('--scope=schema-only', $args[3]);
    }

    public function testRestoreChildArgsCarryNoMigrationIndexWhenNobodyNamedOne(): void
    {
        // The option's absence is the message: the child reads "no level named" from a missing
        // option, so an argv carrying an empty one would say something else entirely.
        $args = BackupAgent::buildRestoreChildArgs(
            '/app/cli.php',
            'id',
            BackupScope::SCHEMA_ONLY,
            RestoreEnvDecision::ALLOW,
            null,
        );

        $this->assertSame(
            [
                '/app/cli.php',
                BackupConstants::RESTORE_RUN_COMMAND,
                'id',
                '--scope=schema-only',
                '--decision=' . RestoreEnvDecision::ALLOW->value,
            ],
            $args,
        );
    }

    public function testRestoreChildArgsCarryTheMigrationIndexTheOperatorNamed(): void
    {
        $args = BackupAgent::buildRestoreChildArgs(
            '/app/cli.php',
            'id',
            BackupScope::SCHEMA_ONLY,
            RestoreEnvDecision::ALLOW,
            3,
        );

        $this->assertSame('--' . BackupConstants::MIGRATION_INDEX_OPTION . '=3', $args[5]);
    }

    public function testALevelOfZeroReachesTheChildRatherThanBeingDroppedAsEmpty(): void
    {
        // "Never migrated" is a level a schema archive may legitimately be restored at, so it
        // must not share the wire shape of "the operator named nothing".
        $args = BackupAgent::buildRestoreChildArgs(
            '/app/cli.php',
            'id',
            BackupScope::SCHEMA_ONLY,
            RestoreEnvDecision::ALLOW,
            0,
        );

        $this->assertSame('--' . BackupConstants::MIGRATION_INDEX_OPTION . '=0', $args[5]);
    }

    public function testNothingIsMissingWhenBothCreateSettingsAreConfigured(): void
    {
        $missing = BackupAgent::missingCreateConfig('/app/data/backup', '/app/cli.php');

        $this->assertSame([], $missing);
    }

    public function testAnEmptyStorageRootIsReportedMissing(): void
    {
        $missing = BackupAgent::missingCreateConfig('', '/app/cli.php');

        $this->assertSame([EnvConstants::BACKUP_DIR->name], $missing);
    }

    public function testAnEmptyCliEntryIsReportedMissing(): void
    {
        $missing = BackupAgent::missingCreateConfig('/app/data/backup', '');

        $this->assertSame([EnvConstants::BACKUP_CLI_ENTRY->name], $missing);
    }

    public function testBothSettingsAreReportedWhenNeitherIsConfigured(): void
    {
        $missing = BackupAgent::missingCreateConfig('', '');

        $this->assertSame(
            [EnvConstants::BACKUP_DIR->name, EnvConstants::BACKUP_CLI_ENTRY->name],
            $missing,
        );
    }

    public function testFailureNoticeCarriesTheIdAndTheReason(): void
    {
        $notice = BackupAgent::failureNotice('2026-07-19_10-30-00', 'child exited with code 1');

        $this->assertSame('Backup 2026-07-19_10-30-00 failed: child exited with code 1', $notice);
    }

    public function testFailureNoticeKeepsOnlyTheFirstStderrLine(): void
    {
        $notice = BackupAgent::failureNotice('id', "dump failed\nmysqldump: not found\nstack trace");

        $this->assertSame('Backup id failed: dump failed', $notice);
    }

    public function testFailureNoticeCapsALongDetail(): void
    {
        $notice = BackupAgent::failureNotice('id', str_repeat('x', 500));

        $this->assertSame(200, mb_strlen(substr($notice, strlen('Backup id failed: '))));
        $this->assertStringEndsWith('…', $notice);
    }

    public function testFailureNoticeStandsAloneWithoutADetail(): void
    {
        $notice = BackupAgent::failureNotice('id', '');

        $this->assertSame('Backup id failed', $notice);
    }

    public function testTheIntactExitCodeIsTheOnlyOneThatMeansTheDatabaseWasNotTouched(): void
    {
        $this->assertFalse(BackupAgent::restoreTouchedDatabase(BackupConstants::RESTORE_EXIT_DATABASE_INTACT));
        $this->assertTrue(BackupAgent::restoreTouchedDatabase(ExitCode::SUCCESS));
        $this->assertTrue(BackupAgent::restoreTouchedDatabase(ExitCode::ERROR));
    }

    public function testAChildThatLeftNoExitCodeIsAssumedToHaveBeenWriting(): void
    {
        $this->assertTrue(
            BackupAgent::restoreTouchedDatabase(null),
            'A killed restore is assumed to have touched the database: the optimistic guess costs'
            . ' a production database nobody checked',
        );
    }

    public function testARestoreFromThePageFreezesTheNodeInTheNameOfTheTabThatAskedForIt(): void
    {
        $this->admitFromPage();

        $enable = $this->nextSignalOfType(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->assertSame(
            self::INITIATOR,
            $enable->initiatorAcceptKey,
            'The freeze must name the initiator: protected mode keeps that one connection alive so'
            . ' the operation has somewhere to report',
        );
    }

    public function testARestoreWithNoInitiatorFreezesTheNodeInNobodyName(): void
    {
        $this->admitFromPage(initiator: null);

        $enable = $this->nextSignalOfType(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->assertSame(
            '',
            $enable->initiatorAcceptKey,
            'A CLI restore has no browser connection to keep alive through the freeze, and says so'
            . ' the way the protected-mode request has always said it',
        );
    }

    public function testASecondRestoreIsRefusedToTheTabThatAskedForIt(): void
    {
        $agent = $this->admitFromPage();

        $agent->onSignalAgent(
            new AgentSignalData($this->restoreRequest('2026-08-15_11-00-00', self::INITIATOR)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The tab that asked is told the subsystem is busy');
        $this->assertSame(HilosSignalConstants::BACKUP_RESTORE, $error->action);
        $this->assertStringStartsWith('Backup subsystem busy', $error->reason);
    }

    public function testARefusingEnvVerdictIsTurnedAwayAtTheAgentToo(): void
    {
        $agent = new BackupAgent();

        $agent->onSignalAgent(
            new AgentSignalData($this->restoreRequest(
                '2026-08-15_10-30-00',
                self::INITIATOR,
                RestoreEnvDecision::REFUSE,
            )),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The backstop refusal reaches the initiator as this action failing');
        $this->assertSame('Restore refused by the environment guard', $error->reason);
    }

    public function testARefusedRestoreNobodyAskedForTellsNobody(): void
    {
        $agent = new BackupAgent();

        $agent->onSignalAgent(
            new AgentSignalData($this->restoreRequest(
                '2026-08-15_10-30-00',
                null,
                RestoreEnvDecision::REFUSE,
            )),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $this->assertNull($this->lastActionError(), 'An unattended restore has no connection to answer');
    }

    public function testTheInitiatorIdentitiesArePhotographedWhileTheOldDatabaseIsStillTheLiveOne(): void
    {
        $db = new BackupAgentIdentityTestDbContext();
        Hilos::$db = $db;

        $this->admitFromPage(initiatorUserId: 41);

        self::assertSame(
            [41],
            $db->askedFor,
            'The identities are read at admission, before the freeze and long before the archive'
            . ' replaces the database that knows the answer',
        );
    }

    public function testAnUnattendedRestoreAsksTheDatabaseAboutNobody(): void
    {
        $db = new BackupAgentIdentityTestDbContext();
        Hilos::$db = $db;

        $this->admitFromPage(initiator: null);

        self::assertSame([], $db->askedFor, 'A CLI restore names no person to announce the outcome to');
    }

    public function testARestoreNamingAnUnknownScopeIsDroppedRatherThanAdmitted(): void
    {
        $agent = new BackupAgent();

        $agent->onSignalAgent(
            new AgentSignalData(
                new BackupRestoreSignalData('2026-08-15_10-30-00', 'not-a-scope', 'allow', self::INITIATOR),
            ),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $this->assertNull(
            $this->nextSignalOfType(SignalTypeConstants::PROTECTED_MODE_ENABLE),
            'A payload the page cannot have produced freezes nothing',
        );
    }

    public function testARestoreOfAnArchiveOnAnotherNodeIsRefusedBeforeAnythingIsEngaged(): void
    {
        $this->mountIndex($this->indexRow('there', [StateBackupHistory::nodeId => 'm1', StateBackupHistory::reachable => false]));

        new BackupAgent()->onSignalAgent(
            new AgentSignalData($this->restoreRequest('there', self::INITIATOR)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The button is dead on the page, and the agent says why all the same');
        $this->assertSame('Backup there is stored on node m1 and cannot be reached from here', $error->reason);
        $this->assertFalse($this->restoreRow()->running, 'A refusal leaves no pending restore behind');
    }

    public function testADeleteOfAnArchiveOnAnotherNodeIsIgnoredByName(): void
    {
        $this->mountIndex($this->indexRow('there', [StateBackupHistory::nodeId => 'm1', StateBackupHistory::reachable => false]));

        ob_start();
        new BackupAgent()->onSignalAgent(
            new AgentSignalData(new BackupDeleteSignalData('there')),
            'test',
            HilosSignalConstants::BACKUP_AGENT_DELETE,
        );
        $log = (string)ob_get_clean();

        $this->assertStringContainsString('Ignoring delete of backup there stored on node m1', $log);
        $this->assertNotNull($this->histories()['there'], 'The archive is still on the disk of m1');
    }

    public function testAKeepToggleOfAnArchiveOnAnotherNodeIsIgnoredByName(): void
    {
        $this->mountIndex($this->indexRow('there', [StateBackupHistory::nodeId => 'm1', StateBackupHistory::reachable => false]));

        ob_start();
        new BackupAgent()->onSignalAgent(
            new AgentSignalData(new BackupSetKeepSignalData('there', true)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_SET_KEEP,
        );
        $log = (string)ob_get_clean();

        $this->assertStringContainsString('Ignoring keep toggle of backup there stored on node m1', $log);
        $this->assertFalse($this->histories()['there']?->keep);
    }

    public function testTheReadersOfThisNodesArchivesNeverCountAnArchiveOutOfReach(): void
    {
        // The restore estimate is one of the readers of the index rows: a speed times a size, the
        // speed being the median of the recent restores. Counted, the far archive would lift it
        // from 0.1 s/byte to the median of 0.1 and 0.9 - that is, from 100 s to 500 s.
        $this->mountIndex(
            $this->indexRow('target', [StateBackupHistory::nodeId => 'm2', StateBackupHistory::sizeBytes => 1000]),
            $this->indexRow('restored-here', [
                StateBackupHistory::nodeId => 'm2',
                StateBackupHistory::sizeBytes => 1000,
                StateBackupHistory::restoredAt => '2026-09-01T00:00:00+00:00',
                StateBackupHistory::restoreDurationSeconds => 100,
            ]),
            $this->indexRow('restored-there', [
                StateBackupHistory::nodeId => 'm1',
                StateBackupHistory::reachable => false,
                StateBackupHistory::sizeBytes => 1000,
                StateBackupHistory::restoredAt => '2026-09-02T00:00:00+00:00',
                StateBackupHistory::restoreDurationSeconds => 900,
            ]),
        );

        new BackupAgent()->onSignalAgent(
            new AgentSignalData($this->restoreRequest('target', null)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $this->assertTrue($this->restoreRow()->running);
        $this->assertSame(100, $this->restoreRow()->estimatedSeconds);
    }

    public function testRotationCountsItsYearsOnTheProjectClockAndNotOnTheProcessOne(): void
    {
        // Midnight of 1 January 1970 came an hour earlier in Warsaw than in UTC, so the two rows
        // half an hour either side of the UTC one share Warsaw's 1970, and the yearly grid keeps
        // one of them: the newer.
        $this->assertSame([self::AFTER_UTC_NEW_YEAR], $this->rowsLeftByRotationOn(self::WARSAW));
    }

    public function testRotationOnAUtcProjectKeepsTheRowsEitherSideOfTheUtcNewYear(): void
    {
        $this->assertSame(
            [self::BEFORE_UTC_NEW_YEAR, self::AFTER_UTC_NEW_YEAR],
            $this->rowsLeftByRotationOn(TimeConstants::UTC_TIME_ZONE),
        );
    }

    public function testAFullCopyWithTheJournalAsksTheArchiveOwnerBeforeAnyChildIsSpawned(): void
    {
        $agent = $this->journalAgent();

        $this->create($agent, BackupScope::FULL);

        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare, 'The full copy did not ask the archive owner');
        $this->assertNotSame('', $prepare->requestId);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}$/', $prepare->backupId);
        $this->assertSame([], $this->spawned);
        $this->pollRun($agent);
        $this->assertSame([], $this->spawned, 'A wait with no answer spawned a child');
    }

    public function testAFullCopyWithTheJournalLogsItsStartAtAcceptanceAndItsDumpChildOnlyItsStage(): void
    {
        $agent = $this->journalAgent();

        ob_start();
        $this->create($agent, BackupScope::FULL);
        $accepted = $this->loggedMessages((string)ob_get_clean());
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);
        $started = "Backup started: {$prepare->backupId} (scope=full)";
        $this->assertCount(1, array_keys($accepted, $started, true), 'The accepted attempt did not log its start exactly once');
        $this->assertContains("Backup {$prepare->backupId} is waiting for the change log archive owner", $accepted);

        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        ob_start();
        $this->pollRun($agent);
        $polled = $this->loggedMessages((string)ob_get_clean());

        $this->assertContains("Backup dump started: {$prepare->backupId} (scope=full)", $polled);
        $this->assertNotContains($started, $polled, 'The dump child logged the start of the attempt a second time');
    }

    public function testAReadyAnswerToTheWaitingAttemptSpawnsItsChildOnTheNextPoll(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->assertSame([], $this->spawned, 'The handler spawned instead of the tick');
        $this->pollRun($agent);

        $this->assertSame(
            [BackupAgent::buildChildArgs('/app/cli.php', $prepare->backupId, BackupScope::FULL, BackupRunStage::Dump)],
            $this->spawned,
        );
    }

    #[TestWith([
        self::INITIATOR, BackupPhase::DUMPING,
        'Last reported phase: dumping the databases. See the server log for this backup ID.',
    ])]
    #[TestWith([
        null, BackupPhase::DUMPING,
        'Last reported phase: dumping the databases. See the server log for this backup ID.',
    ])]
    #[TestWith([
        self::INITIATOR, BackupPhase::ARCHIVING,
        'Last reported phase: packing the backup archive. See the server log for this backup ID.',
    ])]
    #[TestWith([
        self::INITIATOR, BackupPhase::DIGESTING,
        'Last reported phase: calculating the backup checksum. See the server log for this backup ID.',
    ])]
    #[TestWith([
        self::INITIATOR, BackupPhase::PUBLISHING,
        'Last reported phase: publishing the backup. See the server log for this backup ID.',
    ])]
    #[TestWith([self::INITIATOR, null, 'See the server log for this backup ID.'])]
    public function testFailedCreateChildRecordsTheReasonAndOnlyNotifiesItsInitiator(
        ?string $initiator,
        ?BackupPhase $phase,
        string $reason,
    ): void {
        $diagnostic = "Backup failed: Failed to write /app/data/backup/metadata.json\r\n"
            . "No space left on device\nCould not save backup metadata";
        $child = $this->createMock(Process::class);
        $child->method('observe')->willReturn([Process::STATUS_RUNNING => false]);
        $child->method('getExitCode')->willReturn(1);
        $child->method('getStdOut')->willReturn($phase === null ? '' : BackupProgressMarker::statement($phase->value));
        $child->method('getStdErr')->willReturn($diagnostic);
        $agent = $this->journalAgent(startCreateProcess: static fn (array $args): Process => $child);
        $this->create($agent, BackupScope::SCHEMA_ONLY, $initiator);
        $id = $this->spawned[0][2];

        Logger::setLogFile($this->journalRoot . '/daemon.log');
        try {
            $this->pollRun($agent);
        } finally {
            Logger::resetLogFile();
        }

        $log = AgentLogStream::pathFor($this->journalRoot, $agent->getId(), errorStream: true);
        $expectedMessage = "Backup {$id} failed: child exited with code 1: "
            . 'Backup failed: Failed to write /app/data/backup/metadata.json\r\nNo space left on device\nCould not save backup metadata';
        preg_match_all(
            '/^\[[^\]\r\n]+\] (Backup ' . preg_quote($id, '/') . ' failed: [^\r\n]*)\r?$/m',
            file_get_contents($log),
            $failures,
        );
        $this->assertSame([$expectedMessage], $failures[1]);
        $this->assertSame($reason, $this->recordedCreationFailure($id, BackupScope::SCHEMA_ONLY));

        $notices = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalConstants::ACTION_ERROR) {
                $notices[] = $signal;
            }
        }
        if ($initiator === null) {
            $this->assertSame([], $notices);

            return;
        }
        $this->assertCount(1, $notices);
        $this->assertSame(SignalTypeConstants::WS_USER, $notices[0]->signalType->getType());
        $notice = $notices[0]->data;
        $this->assertInstanceOf(WebSocketSignalData::class, $notice);
        $this->assertSame($initiator, $notice->targetAcceptKey);
        $this->assertInstanceOf(PageActionErrorSignalData::class, $notice->data);
        $this->assertSame(['action' => 'backup_create', 'reason' => "Backup {$id} failed: {$reason}"], $notice->data->toArray());
    }

    #[TestWith([true, 'Last reported phase: calculating the backup checksum. See the server log for this backup ID.'])]
    #[TestWith([false, 'See the server log for this backup ID.'])]
    public function testPackMetadataWriteFailureReportsOnlyAPhaseFromPack(bool $reportedDigest, string $reason): void
    {
        $dump = $this->createMock(Process::class);
        $dump->method('observe')->willReturn([Process::STATUS_RUNNING => false]);
        $dump->method('getExitCode')->willReturn(0);
        $dump->method('getStdOut')->willReturn(BackupProgressMarker::statement(BackupPhase::DUMPING->value));

        $metadataFile = $reportedDigest ? '.tmp-full-backup.json' : '.tmp-full-backup-work/metadata.json';
        $diagnostic = "Backup failed: Failed to write /app/data/backup/full/{$metadataFile}";
        $pack = $this->createMock(Process::class);
        $pack->method('observe')->willReturn([Process::STATUS_RUNNING => false]);
        $pack->method('getExitCode')->willReturn(1);
        if ($reportedDigest) {
            $pack->method('getStdOut')->willReturn(BackupProgressMarker::statement(BackupPhase::DIGESTING->value));
        }
        $pack->method('getStdErr')->willReturn($diagnostic);

        $next = $this->createMock(Process::class);
        $next->method('observe')->willReturn([Process::STATUS_RUNNING => false]);
        $next->method('getExitCode')->willReturn(1);
        $agent = $this->journalAgent(startCreateProcess: static fn (array $args): Process => match (true) {
            in_array('--' . BackupConstants::STAGE_OPTION . '=' . BackupRunStage::Dump->value, $args, true) => $dump,
            in_array('--' . BackupConstants::STAGE_OPTION . '=' . BackupRunStage::Pack->value, $args, true) => $pack,
            default => $next,
        });
        $id = $this->dumpChildSpawned($agent, self::INITIATOR);
        $this->dumpChildLeaves($id, new BackupJournalArchive([$this->archivedFile('2026-01', 'january')]));
        $this->pollRun($agent);
        $this->pollRun($agent);
        $this->pollRun($agent);
        $this->assertSame(
            BackupAgent::buildChildArgs('/app/cli.php', $id, BackupScope::FULL, BackupRunStage::Pack),
            $this->spawned[1] ?? null,
        );

        Logger::setLogFile($this->journalRoot . '/daemon.log');
        try {
            $this->pollRun($agent);
        } finally {
            Logger::resetLogFile();
        }

        $log = AgentLogStream::pathFor($this->journalRoot, $agent->getId(), errorStream: true);
        $this->assertStringContainsString("Backup {$id} failed: child exited with code 1: {$diagnostic}", file_get_contents($log));
        $this->assertSame($reason, $this->recordedCreationFailure($id, BackupScope::FULL));
        $this->assertSame("Backup {$id} failed: {$reason}", $this->lastActionError()?->reason);

        $this->create($agent, BackupScope::SCHEMA_ONLY, self::INITIATOR);
        $nextId = $this->spawned[2][2];
        $this->pollRun($agent);

        $this->assertSame('See the server log for this backup ID.', $this->recordedCreationFailure($nextId, BackupScope::SCHEMA_ONLY));
        $this->assertSame("Backup {$nextId} failed: See the server log for this backup ID.", $this->lastActionError()?->reason);
    }

    public function testCreateThatCannotSpawnRecordsTheStartFailure(): void
    {
        $agent = $this->journalAgent(startCreateProcess: static function (array $args): Process {
            throw new RuntimeException('Cannot open a process pipe');
        });

        $this->create($agent, BackupScope::SCHEMA_ONLY, self::INITIATOR);

        $id = $this->spawned[0][2];
        $this->assertSame('Could not start the backup process.', $this->recordedCreationFailure($id, BackupScope::SCHEMA_ONLY));
        $this->assertSame("Backup {$id} failed: Could not start the backup process.", $this->lastActionError()?->reason);
    }

    public function testAStuckAnswerFailsTheAttemptWithItsMonthAndPublishesNothing(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL, self::INITIATOR);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Stuck, '2026-09');
        $this->pollRun($agent);

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The initiator was not told the attempt failed');
        $reason = 'change log month 2026-09 is stuck moving to or from the archive';
        $this->assertSame("Backup {$prepare->backupId} failed: {$reason}", $error->reason);
        $this->assertSame($reason, $this->recordedCreationFailure($prepare->backupId, BackupScope::FULL));
        $this->assertSame([], $this->spawned);
        $this->assertSame([], glob($this->journalRoot . '/' . BackupScope::FULL->value . '/*' . BackupCreator::ARCHIVE_EXTENSION));
        $this->assertFileExists(
            $this->journalRoot . '/' . BackupScope::FULL->value . '/'
            . BackupCreator::archiveBaseName($prepare->backupId, self::JOURNAL_ENV, BackupScope::FULL) . BackupCreator::SIDECAR_EXTENSION,
        );
    }

    public function testAWaitWithNoAnswerAsksTheOwnerAgainWithTheSameRequestAtItsPace(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->pollRun($agent);
        $this->assertNull($this->nextPrepareRequest(), 'The owner was asked again before the pace allows');

        $this->outwaitTheOwner($agent);
        $this->pollRun($agent);
        $again = $this->nextPrepareRequest();
        $this->assertNotNull($again, 'A wait with no answer did not ask the owner again');
        $this->assertSame($prepare->requestId, $again->requestId);
        $this->assertSame($prepare->backupId, $again->backupId);
        $this->pollRun($agent);
        $this->assertNull($this->nextPrepareRequest(), 'The repeated request did not restart the pace');

        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->pollRun($agent);
        $this->assertCount(1, $this->spawned);
    }

    public function testOnlyTheFirstAnswerToTheRequestIsTakenAndOneAfterTheWaitEndedIsDropped(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL, self::INITIATOR);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Stuck, '2026-09');
        $this->pollRun($agent);

        $this->assertNull($this->lastActionError(), 'A repeated answer replaced the first one');
        $this->assertCount(1, $this->spawned);
        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Stuck, '2026-09');
        $this->assertNull($this->heldAnswer($agent), 'An answer after the wait ended was kept');
        $this->assertNull($this->lastActionError());
    }

    public function testAnAnswerToAnotherRequestOrAnotherCopyIsIgnoredAndTheAttemptKeepsWaiting(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->answer($agent, 'an-earlier-request', $prepare->backupId, BackupJournalSnapshotOutcome::Stuck, '2026-09');
        $this->answer($agent, $prepare->requestId, '2026-01-01_00-00-00', BackupJournalSnapshotOutcome::Stuck, '2026-09');
        $this->pollRun($agent);

        $this->assertNull($this->lastActionError());
        $this->assertSame([], $this->spawned);
        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->pollRun($agent);
        $this->assertCount(1, $this->spawned, 'The attempt stopped waiting on a foreign answer');
    }

    public function testTheWaitTimesOutWithoutPublishingAndALateAnswerIsIgnored(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL, self::INITIATOR);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->outlive($agent);
        $this->pollRun($agent);

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The initiator was not told the wait timed out');
        $reason = 'timed out after 600s waiting for the change log archive to be ready';
        $this->assertSame("Backup {$prepare->backupId} failed: {$reason}", $error->reason);
        $this->assertSame($reason, $this->recordedCreationFailure($prepare->backupId, BackupScope::FULL));
        $this->assertSame([], glob($this->journalRoot . '/' . BackupScope::FULL->value . '/*' . BackupCreator::ARCHIVE_EXTENSION));
        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->pollRun($agent);
        $this->assertSame([], $this->spawned, 'A late answer spawned a child for a closed attempt');
    }

    public function testAnAnswerThatArrivesAfterTheAttemptRanOutDoesNotSpawn(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->outlive($agent);
        $this->pollRun($agent);

        $this->assertSame([], $this->spawned);
    }

    public function testASecondCreateAndARestoreAreTurnedAwayWhileTheAttemptWaits(): void
    {
        $agent = $this->journalAgent();
        $this->create($agent, BackupScope::FULL);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);

        $this->create($agent, BackupScope::FULL);
        $this->assertNull($this->nextPrepareRequest(), 'A second create started while the first one waits');
        $agent->onSignalAgent(
            new AgentSignalData($this->restoreRequest('2026-08-15_10-30-00', self::INITIATOR)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $this->assertSame("Backup subsystem busy: {$prepare->backupId}", $this->lastActionError()?->reason);
        $this->assertSame([], $this->spawned);
    }

    public function testAFullCopyWithTheJournalDumpsThenPlacesOneBatchATickThenPacks(): void
    {
        $agent = $this->journalAgent();
        $january = $this->archivedFile('2026-01', 'january, as the journal sealed it');
        $february = $this->archivedFile('2026-02', 'february, as the journal sealed it');
        $backupId = $this->dumpChildSpawned($agent);
        $placed = $this->dumpChildLeaves($backupId, new BackupJournalArchive([$january, $february]))
            . '/' . BackupJournalArchivePlacer::DIRECTORY;

        $this->pollRun($agent);
        $this->assertCount(1, $this->spawned, 'The dump child was followed by a child before the files were placed');
        $this->assertSame([], glob($placed . '/*') ?: [], 'The dump child exit placed a file in its own tick');
        $this->pollRun($agent);
        $this->assertSame([$placed . '/2026-01.v1.jsonl.gz'], glob($placed . '/*') ?: []);
        $this->pollRun($agent);
        $this->assertSame([$placed . '/2026-01.v1.jsonl.gz', $placed . '/2026-02.v1.jsonl.gz'], glob($placed . '/*') ?: []);
        $this->assertCount(1, $this->spawned, 'The pack child was spawned in the tick of the last file');
        $this->pollRun($agent);

        $this->assertSame(
            BackupAgent::buildChildArgs('/app/cli.php', $backupId, BackupScope::FULL, BackupRunStage::Pack),
            $this->spawned[1] ?? null,
        );
        $this->assertSame(
            [BackupJournalArchiveFileStatus::Included, BackupJournalArchiveFileStatus::Included],
            array_map(
                static fn(BackupJournalArchiveMetaBatch $batch): BackupJournalArchiveFileStatus => $batch->fileStatus,
                new BackupCreator()->readStagedDump($backupId, BackupScope::FULL)->journalArchiveMeta?->batches ?? [],
            ),
        );
        $this->pollRun($agent);
        $this->create($agent, BackupScope::FULL);
        $this->assertNotNull($this->nextPrepareRequest(), 'The slot stayed taken after the pack child finished');
    }

    public function testAPlacingThatRunsOutOfTimeFailsTheAttemptAndSweepsIt(): void
    {
        $agent = $this->journalAgent();
        $backupId = $this->dumpChildSpawned($agent, self::INITIATOR);
        $this->dumpChildLeaves($backupId, new BackupJournalArchive([
            $this->archivedFile('2026-01', 'january'),
            $this->archivedFile('2026-02', 'february'),
        ]));
        $this->pollRun($agent);
        $this->pollRun($agent);

        $this->outlive($agent);
        $this->pollRun($agent);

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The initiator was not told the placing ran out of time');
        $reason = 'timed out after 600s placing the change log archive into the copy';
        $this->assertSame("Backup {$backupId} failed: {$reason}", $error->reason);
        $this->assertSame($reason, $this->recordedCreationFailure($backupId, BackupScope::FULL));
        $this->assertCount(1, $this->spawned, 'A pack child was spawned for an attempt that ran out');
        $scopeDir = $this->journalRoot . '/' . BackupScope::FULL->value;
        $this->assertSame([], glob($scopeDir . '/*' . BackupCreator::ARCHIVE_EXTENSION) ?: []);
        $this->assertSame([], glob($scopeDir . '/' . BackupCreator::TEMP_PREFIX . '*') ?: []);
        $this->assertFileExists(
            $scopeDir . '/' . BackupCreator::archiveBaseName($backupId, self::JOURNAL_ENV, BackupScope::FULL) . BackupCreator::SIDECAR_EXTENSION,
        );
    }

    public function testASecondCreateAndARestoreAreTurnedAwayWhileTheArchiveIsPlacedAndPacked(): void
    {
        $agent = $this->journalAgent();
        $backupId = $this->dumpChildSpawned($agent);
        $this->dumpChildLeaves($backupId, new BackupJournalArchive([$this->archivedFile('2026-01', 'january')]));
        $this->pollRun($agent);

        $this->assertTheAttemptTurnsAway($agent, $backupId, 'placing');
        $this->pollRun($agent);
        $this->pollRun($agent);
        $this->assertCount(2, $this->spawned);
        $this->assertTheAttemptTurnsAway($agent, $backupId, 'packing');
    }

    public function testArchiveFilesThatDoNotFitFailTheAttemptBeforeAnyIsPlaced(): void
    {
        $agent = $this->journalAgent();
        $backupId = $this->dumpChildSpawned($agent, self::INITIATOR);
        // The SQL names a file far larger than the disk the case runs on: twice it, times the margin, cannot be free.
        $workDir = $this->dumpChildLeaves($backupId, new BackupJournalArchive([
            new BackupJournalArchiveBatch('2026-01', ChangeLogBatchState::Archived, 1, hash('sha256', 'january'), 1 << 50),
        ]));

        $this->pollRun($agent);

        $error = $this->lastActionError();
        $this->assertNotNull($error, 'The initiator was not told the archive files do not fit');
        $reason = $this->recordedCreationFailure($backupId, BackupScope::FULL);
        $this->assertNotNull($reason);
        $this->assertMatchesRegularExpression(
            '/\AInsufficient free space to place the change log archive into the full backup: '
            . 'need 2251799813685248 bytes \(1125899906842624 archive bytes × 2 × 1\.00 margin\), [0-9]+ bytes free\z/',
            $reason,
        );
        $this->assertSame("Backup {$backupId} failed: {$reason}", $error->reason);
        $this->assertDirectoryDoesNotExist($workDir);
        $this->assertCount(1, $this->spawned);
    }

    #[TestWith([BackupScope::SCHEMA_ONLY, true])]
    #[TestWith([BackupScope::SCHEMA_SEED, true])]
    #[TestWith([BackupScope::FULL, false])]
    public function testACopyThatTakesNoJournalSnapshotSpawnsAtOnceWithoutAskingTheOwner(BackupScope $scope, bool $journalConnection): void
    {
        $agent = $this->journalAgent($journalConnection);

        $this->create($agent, $scope);

        $this->assertCount(1, $this->spawned);
        $this->assertSame([], preg_grep('/^--' . BackupConstants::STAGE_OPTION . '=/', $this->spawned[0]), 'A copy without the window was staged');
        $this->assertNull($this->nextPrepareRequest());
    }

    /**
     * Runs one rotation pass over the two rows either side of the 1970 UTC new year.
     *
     * Both are successful full backups more than half a century old, and every age is one unit,
     * so both sit in the yearly band whatever today's date is; which year each falls in is the
     * only thing the project zone can change. Nothing on disk is touched: the storage root is
     * empty, which makes the stored-file delete a no-op, and the byte ceiling is off, so the
     * rows that leave the index are exactly the ones the age ladder dropped.
     *
     * @param string $projectZone Project time zone the environment declares
     * @return list<string> Ids left in the backup index, in index order
     */
    private function rowsLeftByRotationOn(string $projectZone): array
    {
        Hilos::$env = $this->env([
            EnvConstants::HILOS_PROJECT_TIME_ZONE->name => $projectZone,
            EnvConstants::BACKUP_DIR->name => '',
            EnvConstants::BACKUP_RETENTION_DAILY->name => 1,
            EnvConstants::BACKUP_RETENTION_WEEKLY->name => 1,
            EnvConstants::BACKUP_RETENTION_MONTHLY->name => 1,
            EnvConstants::BACKUP_RETENTION_YEARLY->name => 1,
            EnvConstants::BACKUP_MAX_TOTAL_BYTES->name => 0,
        ]);
        $this->mountIndex(
            $this->indexRow(self::BEFORE_UTC_NEW_YEAR, [StateBackupHistory::createdAt => '1969-12-31T23:30:00+00:00']),
            $this->indexRow(self::AFTER_UTC_NEW_YEAR, [StateBackupHistory::createdAt => '1970-01-01T00:30:00+00:00']),
        );
        // The agent owns the index in a daemon; here the daemon stands in for it, as it does for
        // the restore runtime row, so the pass may forget what it pruned.
        RtTruthSourceRegistry::registerDaemon(StateBackupHistory::RT_COLLECTION);

        // Every entrance to rotation rescans storage first, and the rescan would replace these rows
        // with what a disk holds; the pass itself is what is asked about, so it is called directly.
        ob_start();
        new ReflectionMethod(BackupAgent::class, 'pruneHistory')->invoke(new BackupAgent());
        ob_end_clean();

        $ids = [];
        foreach ($this->histories() as $row) {
            $ids[] = $row->getId();
        }

        return $ids;
    }

    /**
     * Mounts the backup index holding the given rows, and the restore runtime row beside it.
     *
     * @param StateBackupHistory ...$rows Index rows
     */
    private function mountIndex(StateBackupHistory ...$rows): void
    {
        $states = StateBackupHistories::init();
        foreach ($rows as $row) {
            $states->add($row);
        }

        Hilos::$rt = new BackupAgentTestRtContext();
        Hilos::$rt->mountFeatureCollection(StateBackupHistory::RT_COLLECTION, $states);
        Hilos::$rt->setRepresent(
            StateBackupHistory::RT_COLLECTION,
            BackupHistories::class,
            BackupHistoriesActions::class,
            BackupHistoryActions::class,
        );
        Hilos::$rt->mountFeatureItem(StateRestoreRuntime::RT_ITEM, StateRestoreRuntime::create());
        RtTruthSourceRegistry::registerDaemon(StateRestoreRuntime::RT_ITEM);
    }

    /**
     * @param string $id Backup id
     * @param array<string, mixed> $overrides Fields replacing the successful full-scope default
     * @return StateBackupHistory Index row
     */
    private function indexRow(string $id, array $overrides = []): StateBackupHistory
    {
        return StateBackupHistory::fromRow($overrides + [
            StateBackupHistory::id => $id,
            StateBackupHistory::createdAt => '2026-08-15T10:30:00+00:00',
            StateBackupHistory::env => 'dev',
            StateBackupHistory::scope => BackupScope::FULL->value,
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
    }

    /**
     * @return BackupHistories The mounted backup index view
     */
    private function histories(): BackupHistories
    {
        $view = Hilos::$rt?->hilosBackupHistories;

        return $view instanceof BackupHistories
            ? $view
            : throw new RuntimeException('The backup index is not mounted.');
    }

    /**
     * @return RestoreRuntime The mounted restore runtime row
     */
    private function restoreRow(): RestoreRuntime
    {
        $view = Hilos::$rt?->hilosRestoreRuntime;

        return $view instanceof RestoreRuntime
            ? $view
            : throw new RuntimeException('The restore runtime singleton is not mounted.');
    }

    /**
     * Drives one page restore through the agent's public signal entrance.
     *
     * @param ?string $initiator Accept key of the connection that asked, or null for an unattended run
     * @param ?int $initiatorUserId User id behind that connection, or null when unattended
     * @return BackupAgent The agent that admitted it, for a follow-up request
     */
    private function admitFromPage(
        ?string $initiator = self::INITIATOR,
        ?int $initiatorUserId = null,
    ): BackupAgent {
        $agent = new BackupAgent();
        $agent->onSignalAgent(
            new AgentSignalData($this->restoreRequest('2026-08-15_10-30-00', $initiator, initiatorUserId: $initiatorUserId)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        return $agent;
    }

    /**
     * Mounts the freeze row as if placed by a restore or operator command.
     *
     * @param string $phase Freeze phase to mount
     */
    private function freeze(string $phase): void
    {
        Hilos::$rt = new BackupAgentTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => 'restore',
            StateProtectedModeRuntime::initiatorAgentType => BackupAgent::AGENT_TYPE,
            StateProtectedModeRuntime::initiatorAgentIndex => null,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * @param string $id Backup id to restore
     * @param ?string $initiator Accept key of the connection that asked, or null when unattended
     * @param RestoreEnvDecision $decision Recorded ENV guard verdict
     * @param ?int $initiatorUserId User id behind the connection, or null when unattended
     * @return BackupRestoreSignalData Page → agent restore request
     */
    private function restoreRequest(
        string $id,
        ?string $initiator,
        RestoreEnvDecision $decision = RestoreEnvDecision::ALLOW,
        ?int $initiatorUserId = null,
    ): BackupRestoreSignalData {
        return new BackupRestoreSignalData(
            $id,
            BackupScope::FULL->value,
            $decision->value,
            $initiator,
            $initiatorUserId,
        );
    }

    /**
     * Mounts an installation that takes backups and declares the journal, and builds its agent.
     *
     * Storage is a temporary root, and the backup runtime row is mounted so the acceptance can mark
     * it. The agent spawns nothing: its `backup:run` launcher records the argv and hands back a
     * stand-in process.
     *
     * @param bool $journalConnection Whether the journal's connection is configured beside the declared feature
     * @param ?Closure $startCreateProcess Optional replacement for the successful child
     * @return BackupAgent Agent of that installation
     */
    private function journalAgent(bool $journalConnection = true, ?Closure $startCreateProcess = null): BackupAgent
    {
        $this->journalInstallation = BackupJournalInstallation::mount($journalConnection);
        $this->journalRoot = sys_get_temp_dir() . '/backup-journal-' . bin2hex(random_bytes(8));
        mkdir($this->journalRoot);
        Hilos::$env = $this->journalEnv();
        Hilos::$rt = new BackupAgentTestRtContext();
        Hilos::$rt->mountFeatureItem(StateBackupRuntime::RT_ITEM, StateBackupRuntime::create());
        RtTruthSourceRegistry::registerDaemon(StateBackupRuntime::RT_ITEM);

        return new BackupAgent(startCreateProcess: function (array $args) use ($startCreateProcess): Process {
            $this->spawned[] = $args;
            if ($startCreateProcess !== null) {
                return $startCreateProcess($args);
            }
            // Every child has exited cleanly by the time a case polls it; a case that never polls never asks.
            $child = $this->createMock(Process::class);
            $child->method('observe')->willReturn([Process::STATUS_RUNNING => false]);
            $child->method('getExitCode')->willReturn(0);

            return $child;
        });
    }

    /**
     * @param string $id Id of the failed attempt
     * @param BackupScope $scope Scope of the failed attempt
     * @return ?string Reason from the published error sidecar
     */
    private function recordedCreationFailure(string $id, BackupScope $scope): ?string
    {
        $base = BackupCreator::archiveBaseName($id, self::JOURNAL_ENV, $scope);
        $path = $this->journalRoot . '/' . $scope->value . '/' . $base . BackupCreator::SIDECAR_EXTENSION;
        $this->assertFileExists($path);
        $record = BackupMetadata::fromArray(json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($id, $record->id);
        $this->assertSame('error', $record->status->value);

        return $record->failureReason;
    }

    /**
     * The environment of a journal case: backups on, stored under the case's root.
     *
     * @param array<string, string|int> $answers Further answers keyed by env variable name
     * @return EnvAccessor Accessor for the case
     */
    private function journalEnv(array $answers = []): EnvAccessor
    {
        return $this->env($answers + [
            EnvConstants::BACKUP_ENABLED->name => 1,
            EnvConstants::BACKUP_DIR->name => $this->journalRoot,
            EnvConstants::APP_ENV->name => self::JOURNAL_ENV,
        ]);
    }

    /**
     * Asks for a full copy, lets the archive owner answer ready, and spawns its dump child.
     *
     * @param BackupAgent $agent Agent asked
     * @param ?string $initiator Accept key of the tab that asked, or null for an unattended request
     * @return string Id of the copy
     */
    private function dumpChildSpawned(BackupAgent $agent, ?string $initiator = null): string
    {
        $this->create($agent, BackupScope::FULL, $initiator);
        $prepare = $this->nextPrepareRequest();
        $this->assertNotNull($prepare);
        $this->answer($agent, $prepare->requestId, $prepare->backupId, BackupJournalSnapshotOutcome::Ready);
        $this->pollRun($agent);
        $this->assertSame(
            [BackupAgent::buildChildArgs('/app/cli.php', $prepare->backupId, BackupScope::FULL, BackupRunStage::Dump)],
            $this->spawned,
        );

        return $prepare->backupId;
    }

    /**
     * Stands in for the dump child: a work directory with a dump in it, and the dump file beside it.
     *
     * @param string $backupId Id of the copy
     * @param BackupJournalArchive $window Batch list the dump fixed
     * @return string Absolute path of the work directory
     */
    private function dumpChildLeaves(string $backupId, BackupJournalArchive $window): string
    {
        $workDir = BackupCreator::attemptWorkDir(
            $this->journalRoot . '/' . BackupScope::FULL->value,
            BackupCreator::archiveBaseName($backupId, self::JOURNAL_ENV, BackupScope::FULL),
        );
        mkdir($workDir, 0700, true);
        file_put_contents($workDir . '/db-0.sql', "-- dump\n");
        new BackupCreator()->writeStagedDump(
            $backupId,
            BackupScope::FULL,
            new BackupDump([new BackupConnectionMeta(0, 'app', 1)], $window),
        );

        return $workDir;
    }

    /**
     * Puts a whole file of an archived month into the case's archive, mounting the archive the first time.
     *
     * @param string $month Month of the batch
     * @param string $bytes Bytes of its first file, the same the SQL names
     * @return BackupJournalArchiveBatch Archived batch as the window fixes it
     */
    private function archivedFile(string $month, string $bytes): BackupJournalArchiveBatch
    {
        if ($this->journalArchive === null) {
            $this->journalArchive = $this->journalRoot . '/change-log-archive';
            mkdir($this->journalArchive);
            $this->previousFs = Hilos::$fs;
            Hilos::$fs = new BackupJournalArchiveFsContext($this->journalArchive);
            Hilos::$fs->configure();
        }
        file_put_contents($this->journalArchive . '/' . $month . '.v1.jsonl.gz', $bytes);

        return new BackupJournalArchiveBatch($month, ChangeLogBatchState::Archived, 1, hash('sha256', $bytes), strlen($bytes));
    }

    /**
     * Asks for a second copy and a restore while an attempt is in flight, and expects both turned away.
     *
     * @param BackupAgent $agent Agent asked
     * @param string $backupId Id of the attempt in flight
     * @param string $while What the attempt is doing, for the failure message
     */
    private function assertTheAttemptTurnsAway(BackupAgent $agent, string $backupId, string $while): void
    {
        $spawned = count($this->spawned);
        $this->create($agent, BackupScope::FULL);
        $this->assertNull($this->nextPrepareRequest(), "A second create started while the attempt was {$while}");
        $agent->onSignalAgent(
            new AgentSignalData($this->restoreRequest('2026-08-15_10-30-00', self::INITIATOR)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
        );

        $this->assertSame("Backup subsystem busy: {$backupId}", $this->lastActionError()?->reason, "A restore was let in while {$while}");
        $this->assertCount($spawned, $this->spawned);
    }

    /**
     * Asks the agent for a copy through its page entrance.
     *
     * @param BackupAgent $agent Agent asked
     * @param BackupScope $scope Scope of the copy
     * @param ?string $initiator Accept key of the tab that asked, or null for an unattended request
     */
    private function create(BackupAgent $agent, BackupScope $scope, ?string $initiator = null): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(new BackupCreateSignalData($scope->value, $initiator)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_CREATE,
        );
    }

    /**
     * Hands the agent the archive owner's answer.
     *
     * @param BackupAgent $agent Agent answered
     * @param string $requestId Request the answer names
     * @param string $backupId Copy the answer names
     * @param BackupJournalSnapshotOutcome $outcome Ready or stuck
     * @param ?string $month Stuck month, or null when ready
     */
    private function answer(
        BackupAgent $agent,
        string $requestId,
        string $backupId,
        BackupJournalSnapshotOutcome $outcome,
        ?string $month = null,
    ): void {
        $agent->onSignalAgent(
            new AgentSignalData(new BackupJournalSnapshotPreparedSignalData($requestId, $backupId, $outcome, $month)),
            'test',
            HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED,
        );
    }

    /**
     * Drains the queue up to the next request to the archive owner, and answers with it.
     *
     * @return ?ChangeLogArchiverPrepareBackupSignalData The request, or null when the queue held none
     */
    private function nextPrepareRequest(): ?ChangeLogArchiverPrepareBackupSignalData
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $data = $signal->data;
            if (
                $signal->signalName->getName() === HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP
                && $data instanceof AgentSignalData
                && $data->data instanceof ChangeLogArchiverPrepareBackupSignalData
            ) {
                return $data->data;
            }
        }

        return null;
    }

    /**
     * Runs one poll of the run in flight, the part of the tick that drives it.
     *
     * Bound to the agent rather than driven through the whole tick, which would poll shipping, the
     * freeze and the schedule as well.
     *
     * @param BackupAgent $agent Agent polled
     */
    private function pollRun(BackupAgent $agent): void
    {
        $poll = Closure::bind(
            static function (BackupAgent $agent): void {
                $agent->pollRunningBackup();
            },
            null,
            BackupAgent::class,
        );

        $poll($agent);
    }

    /**
     * Reads the messages out of captured agent log lines, each without its marker, agent, level and time.
     *
     * @param string $output Captured output
     * @return list<string> Messages in the order written
     */
    private function loggedMessages(string $output): array
    {
        $separator = preg_quote(Logger::AGENT_LOG_FIELD_SEPARATOR, '/');
        preg_match_all(
            '/^' . preg_quote(Logger::AGENT_LOG_MARKER, '/')
                . "[^{$separator}\\n]*{$separator}[^{$separator}\\n]*{$separator}\\[[^\\]\\n]*\\] (.*)$/m",
            $output,
            $matches,
        );

        return $matches[1];
    }

    /**
     * Moves the attempt's acceptance back past its timeout, so the next poll finds it run out.
     *
     * @param BackupAgent $agent Agent whose attempt runs out
     */
    private function outlive(BackupAgent $agent): void
    {
        $outlive = Closure::bind(
            static function (BackupAgent $agent): void {
                $agent->startedAt = microtime(true) - $agent->timeoutSeconds - 1;
            },
            null,
            BackupAgent::class,
        );

        $outlive($agent);
    }

    /**
     * The archive owner's answer the agent holds for its next poll, or null when it holds none.
     *
     * @param BackupAgent $agent Agent read
     * @return ?BackupJournalSnapshotPreparedSignalData Held answer
     */
    private function heldAnswer(BackupAgent $agent): ?BackupJournalSnapshotPreparedSignalData
    {
        $read = Closure::bind(
            static fn (BackupAgent $agent): ?BackupJournalSnapshotPreparedSignalData => $agent->journalSnapshotAnswer,
            null,
            BackupAgent::class,
        );

        return $read($agent);
    }

    /**
     * Moves the last request to the archive owner back past the pace of asking again.
     *
     * @param BackupAgent $agent Agent whose attempt waits
     */
    private function outwaitTheOwner(BackupAgent $agent): void
    {
        $outwait = Closure::bind(
            static function (BackupAgent $agent): void {
                $agent->journalSnapshotAskedAt = microtime(true) - BackupAgent::JOURNAL_SNAPSHOT_REASK_SECONDS - 1;
            },
            null,
            BackupAgent::class,
        );

        $outwait($agent);
    }

    /**
     * Drains the queue up to the first signal of a type, and answers with its payload.
     *
     * @param string $type Signal type to look for
     * @return ?object Payload of that signal, or null when the queue held none
     */
    private function nextSignalOfType(string $type): ?object
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === $type) {
                return $signal->data;
            }
        }

        return null;
    }

    /**
     * Drains the queue and answers with the last addressed action error in it.
     *
     * @return ?PageActionErrorSignalData The action error a client would receive, or null when none was sent
     */
    private function lastActionError(): ?PageActionErrorSignalData
    {
        $error = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== SignalConstants::ACTION_ERROR) {
                continue;
            }
            $data = $signal->data;
            if ($data instanceof WebSocketSignalData && $data->data instanceof PageActionErrorSignalData) {
                $error = $data->data;
            }
        }

        return $error;
    }

    /**
     * Builds an environment the restore admission and the rotation pass can read every value they need from.
     *
     * The fixtures answer at the catalog and the value seam rather than at the typed readers,
     * because an index read reaches those two and never the readers themselves. The storage root
     * and the project zone are named; every other string key reads as the CLI entry, every
     * integer key as 600, the space margin as 1.0 and the no-estimate refusal as off. A case that
     * needs another answer for a key passes it in `$answers`.
     *
     * @param array<string, string|int> $answers Answers keyed by env variable name, replacing the fixtures
     * @return EnvAccessor Accessor answering the backup keys with fixtures
     */
    private function env(array $answers = []): EnvAccessor
    {
        return new class ($answers + [
            EnvConstants::BACKUP_DIR->name => '/app/data/backup',
            EnvConstants::HILOS_PROJECT_TIME_ZONE->name => TimeConstants::UTC_TIME_ZONE,
        ]) extends EnvAccessor {
            /**
             * @param array<string, string|int> $answers Answers keyed by env variable name
             */
            public function __construct(private readonly array $answers)
            {
                parent::__construct();
            }

            /**
             * @return array<string, array<string, mixed>> Framework catalog plus the entry point, retention, timeout and
             *     space keys a project declares
             */
            protected function getCatalog(): array
            {
                $integer = [EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_INTEGER];

                return [
                    ...parent::getCatalog(),
                    EnvConstants::BACKUP_CLI_ENTRY->name => [
                        EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
                    ],
                    EnvConstants::BACKUP_RETENTION_DAILY->name => $integer,
                    EnvConstants::BACKUP_RETENTION_WEEKLY->name => $integer,
                    EnvConstants::BACKUP_RETENTION_MONTHLY->name => $integer,
                    EnvConstants::BACKUP_RETENTION_YEARLY->name => $integer,
                    EnvConstants::BACKUP_ERROR_RETENTION_COUNT->name => $integer,
                    EnvConstants::BACKUP_MAX_TOTAL_BYTES->name => $integer,
                    EnvConstants::BACKUP_MIN_FREE_BYTES->name => $integer,
                    EnvConstants::BACKUP_TIMEOUT->name => $integer,
                    EnvConstants::BACKUP_SPACE_MARGIN->name => [EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_FLOAT],
                    EnvConstants::BACKUP_REFUSE_WITHOUT_ESTIMATE->name => [
                        EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_BOOLEAN,
                    ],
                ];
            }

            /**
             * @param string $key Environment variable name
             * @return mixed Named answer, else a fixture for a string, integer, float or boolean key, else the catalog answer
             * @throws EnvException When the key is invalid, uncataloged, or has no answer
             */
            public function effectiveValueFor(string $key): mixed
            {
                if (array_key_exists($key, $this->answers)) {
                    return $this->answers[$key];
                }

                return match ($this->typeFor($key)) {
                    EnvCatalogConstants::TYPE_STRING => '/app/cli.php',
                    EnvCatalogConstants::TYPE_INTEGER => 600,
                    EnvCatalogConstants::TYPE_FLOAT => 1.0,
                    EnvCatalogConstants::TYPE_BOOLEAN => false,
                    default => parent::effectiveValueFor($key),
                };
            }
        };
    }
}

/**
 * Runtime context that registers no project state: a case mounts the backup index itself.
 */
final class BackupAgentTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/**
 * DB context recording whose identities the admission asked for.
 */
final class BackupAgentIdentityTestDbContext extends HilosDbContext
{
    /** @var list<int> User ids the agent asked the identities of, in order */
    public array $askedFor = [];

    /**
     * No-op DB configuration for the fixture.
     */
    public function configure(): void
    {
    }

    /**
     * Answers any collection name with the identities stand-in: it is the only one asked for.
     *
     * @param string $name Collection name
     * @return object Identities collection stand-in
     */
    public function __get(string $name)
    {
        $context = $this;

        return new class ($context) {
            /**
             * @param BackupAgentIdentityTestDbContext $context Context recording the calls
             */
            public function __construct(private readonly BackupAgentIdentityTestDbContext $context)
            {
            }

            /**
             * @param int $userId Owning user id
             * @return list<object> Identity stand-ins of that user
             */
            public function listByUser(int $userId): array
            {
                $this->context->askedFor[] = $userId;

                return [
                    new class ('email', 'boss@example.test') {
                        /**
                         * @param string $type Identity type
                         * @param string $identifier Normalized identifier
                         */
                        public function __construct(
                            public readonly string $type,
                            public readonly string $identifier,
                        ) {
                        }
                    },
                ];
            }
        };
    }
}
