<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use DateTimeImmutable;
use FilesystemIterator;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\BackupDeleteSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreSignalData;
use Hilos\Backup\Agent\DTO\BackupSetKeepSignalData;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupScope;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Backup\Ship\BackupArchiveEncryptor;
use Hilos\Backup\Ship\BackupShipCommand;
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
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\State\Collection\BackupHistories as StateBackupHistories;
use Hilos\Runtime\State\Item\BackupHistory as StateBackupHistory;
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
 * daemon's does.
 */
final class BackupAgentTest extends TestCase
{
    private const string INITIATOR = 'accept-key-of-the-tab';

    private const string WARSAW = 'Europe/Warsaw';

    /** Half an hour before midnight UTC, 1 January 1970: still 1969 in UTC, already 1970 in Warsaw. */
    private const string BEFORE_UTC_NEW_YEAR = '1969-12-31_23-30-00';

    /** Half an hour after that midnight: 1970 on both clocks. */
    private const string AFTER_UTC_NEW_YEAR = '1970-01-01_00-30-00';

    private string $previousProcessZone;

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
            $firstKey = BackupArchiveEncryptor::fromEnv()->fingerprint();
            $poll->invoke($agent); // Start encryption.
            $poll->invoke($agent); // Encryption succeeded. Start pushing the archive.
            $poll->invoke($agent); // Archive succeeded. The sidecar now occupies the scheduled slot.
            self::assertEquals($this->shipCommands($scope, $id), $commands);

            file_put_contents($recipients, "age1qgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpquuzgag\n");
            $nextKey = BackupArchiveEncryptor::fromEnv()->fingerprint();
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

    /** @return list<BackupShipCommand> Encryption and both transfers for precisely this archive */
    private function shipCommands(string $scopeDir, string $id): array
    {
        $base = BackupCreator::archiveBaseName($id, 'dev', BackupScope::FULL);
        $stem = $scopeDir . '/' . $base;
        $staged = BackupArchiveEncryptor::stagedArchivePath($scopeDir, $base, getmypid());
        $driver = new LocalBackupShipper(BackupShipTarget::fromEnv());
        return [
            BackupArchiveEncryptor::fromEnv()->encryptCommand($stem . BackupCreator::ARCHIVE_EXTENSION, $staged),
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
     * and the project zone are named; every other string key reads as the CLI entry and every
     * integer key as 600. A case that needs another answer for a key passes it in `$answers`.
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
             * @return array<string, array<string, mixed>> Framework catalog plus the entry point and retention keys a project declares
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
                ];
            }

            /**
             * @param string $key Environment variable name
             * @return mixed Named answer, else a fixture for a string or integer key, else the catalog answer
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
