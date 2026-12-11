<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Closure;
use Hilos\Backup\Anonymization\ArchiveSchemaReader;
use Hilos\Backup\Anonymization\CatalogRestoreAnonymizer;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\Backup\Exception\RestoreArchiveNotFoundException;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Backup\FullRestore\PreparedTarget;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Process;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBoundary;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBusy;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseMarker;
use Hilos\Database\DatabaseMarkerRow;
use Hilos\Database\Entity\Item\NotificationDelivery as EntityNotificationDelivery;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Migration;
use Hilos\Database\MigrationClaim;
use Hilos\Database\MigrationClaimHolder;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Context\FsContext;
use Hilos\HilosException;
use Hilos\Fs\Exception\FilePermissionException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Notification\Delivery\RestoredDeliveries;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/**
 * BackupRestorer - the restore engine shared by the cold CLI path and the hot child.
 *
 * The mirror of {@see BackupCreator} for the read-back direction: it locates the
 * archive the creator published, re-checks its digest, unpacks it into a temp workdir
 * and replays each `db-<index>.sql` through the mysql client into the connection of
 * the same index. All blocking work happens here, off the daemon event loop - the
 * caller is either the `--cold` CLI process or the short-lived restore child the
 * monopoly backup agent spawns under protected mode.
 *
 * The order of steps is the safety argument: everything that can refuse (locate,
 * sidecar read, digest check, migration gate, anonymizer availability via the decision,
 * and the anonymizer's own verdict on the archive's schema) runs before the first import
 * touches a database. FULL also proves the entire migration replay and any necessary
 * target-only table removal before writing. Only proven late tables are dropped, in
 * dependency order; independent target-only objects stay. Import then replaces the
 * archived tables as the dump directs (mysqldump's DROP TABLE IF EXISTS + CREATE).
 *
 * Dumps carry no triggers. After importing every connection, the engine migrates the
 * data databases (the primary track also moves the journal schema), anonymizes, settles
 * restored deliveries, restores the journal archive, then installs the journal's service triggers.
 * That last step runs only on installations with the journal and follows every restore write.
 *
 * The ENV decision is made by {@see RestoreEnvGuard} in the caller and arrives here
 * as a value: the engine acts on it (runs the anonymization seam or not) but does not
 * re-derive it, so both execution paths act on the same recorded verdict. The migration
 * gate is the opposite case and is re-run here rather than passed in: it reads only the
 * sidecar, migration files and configured connections, all of which this process has,
 * and the engine is the last thing standing before the data is overwritten - the same
 * argument that makes it re-check the digest.
 *
 * The database marker ({@see DatabaseMarker}) does not travel with the archive: it is the name of
 * the database, not its content, and a production archive restored on staging would otherwise
 * hand the staging database the production name, and its nodes would be refused by one another on
 * the first restart. The target keeps the marker it had, and a target that had none is left
 * without one.
 */
final class BackupRestorer
{
    /** Import client binary; the counterpart of the creator's mysqldump hardcode-with-seam. */
    private const string MYSQL_BIN = 'mysql';

    /** Archiver binary unpacking the gzip tarball. */
    private const string TAR_BIN = 'tar';

    /** Temp workdir prefix; distinct from the creator's `.tmp-` so failure sweeps never collide. */
    private const string WORKDIR_PREFIX = 'hilos-restore-';

    /**
     * Restores one stored backup into the configured connections.
     *
     * @param string $id Backup id as minted by the create path
     * @param BackupScope $scope Scope the archive was captured under; also its storage subdirectory
     * @param RestoreEnvDecision $decision Recorded ENV guard verdict this run acts on
     * @param ?int $migrationIndexOverride Migration level the operator named for a schema archive
     *     that declares none; null when they named none. Ignored for {@see BackupScope::FULL},
     *     which carries its level in the rows it imports - the CLI refuses the combination rather
     *     than letting the engine invent a second refusal for it
     * @param ?Closure(RestorePhase): void $onPhase Observer told as each phase begins; the cold
     *     CLI prints them inline and the hot child reports them to its supervisor
     * @return BackupMetadata Metadata of the selected copy after successful restoration
     * @throws RestoreFailedException When any step refuses or fails; the raised failure says
     *     whether the database was already being replaced ({@see RestoreFailedException::databaseTouched()})
     * @throws EnvException When the backup storage env value cannot be read
     * @throws DatabaseException When a connection the archive imports into cannot be reached
     * @throws InvalidMountedCollectionException When a mounted collection has no valid class chain or table
     */
    public function restore(
        string $id,
        BackupScope $scope,
        RestoreEnvDecision $decision,
        ?int $migrationIndexOverride = null,
        ?Closure $onPhase = null,
    ): BackupMetadata {
        $callerIndex = Database::getCurrentIndex();
        try {
            $targetCarriesJournal = RestoreMigrationGuard::targetCarriesJournal();
            if ($decision === RestoreEnvDecision::REFUSE) {
                throw new RestoreFailedException('Restore refused by the environment guard');
            }
            if (preg_match(BackupCreator::ID_PATTERN, $id) !== 1) {
                throw new RestoreFailedException("Invalid backup id: {$id}");
            }

            $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
            if ($root === '') {
                throw new RestoreFailedException('Backup directory (BACKUP_DIR) is not configured');
            }

            $archivePath = self::locateArchive($root, $id, $scope);
            $metadata = self::readSidecarForArchive($archivePath);

            $migration = RestoreMigrationGuard::decide(
                $metadata->connections,
                RestoreMigrationGuard::codeMigrationIndex(),
                $targetCarriesJournal,
            );
            if ($migration->decision === RestoreMigrationDecision::REFUSE) {
                throw new RestoreFailedException("Restore refused by the migration guard: {$migration->reason}");
            }

            if ($onPhase !== null) {
                $onPhase(RestorePhase::VERIFYING);
            }
            try {
                $this->verifyArchive($archivePath, $metadata);
            } catch (RestoreFailedException $e) {
                throw RestoreFailedException::beforeDestructive($e->getMessage(), $e);
            }

            $workDir = sys_get_temp_dir() . '/' . self::WORKDIR_PREFIX . getmypid() . '-' . $id;
            try {
                if ($onPhase !== null) {
                    $onPhase(RestorePhase::EXTRACTING);
                }
                try {
                    $this->ensureWorkDir($workDir);
                    $this->extract($archivePath, $workDir);
                } catch (RestoreFailedException $e) {
                    throw RestoreFailedException::beforeDestructive($e->getMessage(), $e);
                }

                $connections = $metadata->connections;
                usort($connections, static fn (BackupConnectionMeta $a, BackupConnectionMeta $b): int
                    => $a->index <=> $b->index);

                // The dump must name a usable migration level before the archive or registry is checked.
                $levels = $this->resolveMarkerLevels($scope, $connections, $workDir, $migrationIndexOverride);

                $fs = Hilos::$fs;
                if ($fs?->hasDirectory(FsContext::CHANGE_LOG_ARCHIVE) !== true) {
                    $fs = null;
                    try {
                        BackupJournalArchiveRestore::checkWithoutDirectory($workDir, $metadata->journalArchive);
                    } catch (Throwable $failure) {
                        throw RestoreFailedException::beforeDestructive($failure->getMessage(), $failure);
                    }
                }

                // The missing directory refusal takes precedence over collecting and checking the PII verdicts.
                // The target still holds its original data at each of these gates.
                $anonymizer = null;
                if ($decision === RestoreEnvDecision::REQUIRE_ANONYMIZATION) {
                    if ($scope === BackupScope::SCHEMA_ONLY) {
                        Logger::info('Restore: anonymization skipped, this archive carries schema only', [
                            'id' => $id,
                            'scope' => $scope->value,
                        ]);
                    } else {
                        $anonymizer = $this->resolveAnonymizer();
                        $anonymizer->validateArchive($this->readArchiveSchemas($connections, $workDir));
                    }
                }

                // FULL admits every input and pins every target before any import can run. Its primary
                // stream omits the marker block, so even a killed mysql cannot install the archive's marker.
                $plan = $scope === BackupScope::FULL
                    ? FullRestorePlanner::prepare(FullRestorePlan::prepare($connections, $workDir), $targetCarriesJournal)
                    : null;
                if ($plan !== null) {
                    $connections = array_map(static fn (PreparedTarget $target): BackupConnectionMeta => $target->connection,
                        $plan->inputs->targets);
                }
                $restoresPrimary = $this->carriesPrimary($connections);
                $keptMarker = $plan !== null ? $plan->inputs->marker : ($restoresPrimary ? $this->readKeptMarker() : null);

                $phase = RestorePhase::EXTRACTING;
                $affected = array_map(static fn (BackupConnectionMeta $connection): int => $connection->index, $connections);
                $step = 'prepare journal archive';
                $databaseTouched = false;
                $beforeWrite = static function () use ($plan, $archivePath, $metadata, &$databaseTouched): void {
                    if (!$databaseTouched && $plan !== null) {
                        if (self::readSidecarForArchive($archivePath) != $metadata) {
                            throw new RestoreFailedException('The archive sidecar changed after preparation');
                        }
                        $plan->assertUnchanged();
                    }
                    // The next operation can write even when it reports failure. DDL has no rollback here.
                    $databaseTouched = true;
                };
                $runRestore = function (?BackupJournalArchiveRestorePlan $archivePlan) use (
                    $anonymizer,
                    $archivePath,
                    $beforeWrite,
                    $connections,
                    $id,
                    $keptMarker,
                    $levels,
                    $metadata,
                    $onPhase,
                    $plan,
                    $restoresPrimary,
                    $scope,
                    $workDir,
                    &$affected,
                    &$phase,
                    &$step,
                ): void {
                    $phase = RestorePhase::IMPORTING;
                    $step = 'recheck prepared inputs';
                    if ($onPhase !== null) {
                        $onPhase(RestorePhase::IMPORTING);
                    }
                    if ($plan !== null) {
                        RestoreWorkLog::begin($archivePath, $plan->inputs, $metadata->journalArchive?->warnings() ?? []);
                        foreach ($plan->cleanup as $drop) {
                            $affected = [$drop->index];
                            $step = 'drop ' . $drop->table;
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                            Database::useConnection($drop->index);
                            $beforeWrite();
                            Database::sql('DROP TABLE `' . str_replace('`', '``', $drop->table) . '`', index: $drop->index);
                        }
                    }
                    foreach ($connections as $position => $connection) {
                        $affected = [$connection->index];
                        $step = 'import';
                        if ($plan !== null) {
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                        }
                        $this->importConnection(
                            $connection,
                            $workDir,
                            $plan?->inputs->targets[$position],
                            $beforeWrite,
                        );
                    }

                    // Before anonymization, not after: the anonymizer (HIL-275) works against the
                    // schema the CODE knows, which is the schema these migrations produce - and
                    // since HIL-600 that is true of its second gate as well, which reads that
                    // schema back out of the database rather than believing the archive's.
                    $phase = RestorePhase::MIGRATING;
                    $affected = array_map(static fn (BackupConnectionMeta $connection): int => $connection->index, $connections);
                    $step = 'begin migrations';
                    if ($onPhase !== null) {
                        $onPhase(RestorePhase::MIGRATING);
                    }
                    foreach ($connections as $connection) {
                        if (ChangeLogDatabase::isJournalConnection($connection->index, $this->targetDatabaseOf($connection->index))) {
                            continue;
                        }
                        $affected = [$connection->index];
                        if ($plan !== null) {
                            $step = 'prepare migrations';
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                            $this->prepareConnectionMigrations($connection, $levels[$connection->index] ?? null);
                            $step = 'recheck UP session before';
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                            $plan->schema->assertUpSessionUnchanged($connection->index, false);
                            $step = 'migrate';
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                            $this->runConnectionMigrateUp($connection);
                            $step = 'recheck UP session after';
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                            $plan->schema->assertUpSessionUnchanged($connection->index, true);
                        } else {
                            $step = 'migrate';
                            $this->migrateConnection($connection, $levels[$connection->index] ?? null);
                        }
                    }
                    if ($restoresPrimary && $plan === null) {
                        $affected = [DatabaseConnectionDefaults::PRIMARY_INDEX];
                        $step = 'keep marker';
                        $this->keepMarker($keptMarker);
                    }

                    if ($anonymizer !== null) {
                        $phase = RestorePhase::ANONYMIZING;
                        $affected = array_map(static fn (BackupConnectionMeta $connection): int => $connection->index, $connections);
                        $step = 'begin anonymization';
                        if ($onPhase !== null) {
                            $onPhase(RestorePhase::ANONYMIZING);
                        }
                        // Every connection is judged before any is rewritten: a refusal on the
                        // second one is bad news either way, but it must not arrive over a first
                        // one that has already been anonymized and can no longer be compared with
                        // the archive it came from.
                        foreach ($connections as $connection) {
                            $affected = [$connection->index];
                            $step = 'validate anonymization';
                            if ($plan !== null) {
                                RestoreWorkLog::starting($id, $phase, $affected, $step);
                            }
                            $anonymizer->validateTargetSchema(
                                $connection->index,
                                $this->targetDatabaseOf($connection->index),
                            );
                        }
                        foreach ($connections as $connection) {
                            $affected = [$connection->index];
                            $step = 'anonymize';
                            if ($plan !== null) {
                                RestoreWorkLog::starting($id, $phase, $affected, $step);
                            }
                            $anonymizer->anonymizeConnection(
                                $connection->index,
                                $this->targetDatabaseOf($connection->index),
                            );
                        }
                    }

                    $affected = [DatabaseConnectionDefaults::PRIMARY_INDEX];
                    $step = 'settle restored deliveries';
                    if ($plan !== null) {
                        RestoreWorkLog::starting($id, $phase, $affected, $step);
                    }
                    $this->settleRestoredDeliveries($scope, $restoresPrimary);
                    if ($archivePlan !== null) {
                        $phase = RestorePhase::RESTORING_JOURNAL_ARCHIVE;
                        $affected = [ChangeLogDatabase::CONNECTION_INDEX];
                        $step = 'restore journal archive';
                        if ($onPhase !== null) {
                            $onPhase($phase);
                        }
                        RestoreWorkLog::starting($id, $phase, $affected, $step);
                        BackupJournalArchiveRestore::apply($archivePlan, $id);
                    }
                };
                try {
                    if ($fs !== null) {
                        $archive = $fs->getDirectory(FsContext::CHANGE_LOG_ARCHIVE);
                        $held = ChangeLogArchiveBoundary::tryHold(static function () use (
                            $archive,
                            $workDir,
                            $metadata,
                            $anonymizer,
                            $runRestore,
                        ): void {
                            $runRestore(BackupJournalArchiveRestore::prepare(
                                $archive,
                                $workDir,
                                $metadata->journalArchive,
                                $anonymizer?->journalArchiveRowTransformer(),
                            ));
                        });
                        if ($held === ChangeLogArchiveBusy::BoundaryHeld) {
                            throw new RestoreFailedException('the change log archive boundary is held by another process');
                        }
                    } else {
                        $runRestore(null);
                    }
                    if ($targetCarriesJournal) {
                        $phase = RestorePhase::INSTALLING_TRIGGERS;
                        $affected = [DatabaseConnectionDefaults::PRIMARY_INDEX, ChangeLogDatabase::CONNECTION_INDEX];
                        $step = 'install journal triggers';
                        if ($onPhase !== null) {
                            $onPhase(RestorePhase::INSTALLING_TRIGGERS);
                        }
                        if ($plan !== null) {
                            RestoreWorkLog::starting($id, $phase, $affected, $step);
                        }
                        $this->installJournalTriggers();
                    }
                } catch (Throwable $e) {
                    $detail = 'phase=' . $phase->value . ', connections=' . implode(',', $affected)
                        . ', step=' . $step . ': ' . $e->getMessage();
                    throw $databaseTouched
                        ? RestoreFailedException::afterDestructive($detail, $e)
                        : RestoreFailedException::beforeDestructive($detail, $e);
                }
            } finally {
                $this->removeDirectory($workDir);
            }

            return $metadata;
        } finally {
            if (Database::getCurrentIndex() !== $callerIndex) {
                Database::useConnection($callerIndex);
            }
        }
    }

    /**
     * Locates the stored archive of a backup by its id and scope.
     *
     * The base name is `<id>-<env>-<scope>` and the archive's env is not an input here -
     * a restore names what it wants restored, not where it came from - so the env slot is
     * globbed. The glob alone cannot be trusted with the answer: ids may themselves carry
     * dashes, so `nightly-*` also matches a neighbour named `nightly-2`. Each candidate's
     * sidecar is therefore asked for its recorded id, and only exact holders count -
     * which also refuses an id typo here, before anything is frozen or spawned for it.
     * More than one exact holder (the same id stored from two environments) is refused
     * rather than guessed at; a candidate whose sidecar is missing or unreadable simply
     * does not count as a match.
     *
     * @param string $root Backup storage root
     * @param string $id Backup id
     * @param BackupScope $scope Scope the archive was captured under
     * @return string Absolute archive path
     * @throws RestoreArchiveNotFoundException When no stored backup carries this id and scope
     * @throws RestoreFailedException When more than one archive carries this exact id
     */
    public static function locateArchive(string $root, string $id, BackupScope $scope): string
    {
        $pattern = $root . '/' . $scope->value . '/'
            . $id . '-*-' . $scope->value . BackupCreator::ARCHIVE_EXTENSION;
        $matches = [];
        foreach (glob($pattern) ?: [] as $candidate) {
            try {
                $metadata = self::readSidecarForArchive($candidate);
            } catch (RestoreFailedException) {
                continue;
            }
            if ($metadata->id === $id) {
                $matches[] = $candidate;
            }
        }

        if ($matches === []) {
            throw new RestoreArchiveNotFoundException(
                "No stored backup [{$id}] under scope [{$scope->value}]",
            );
        }
        if (count($matches) > 1) {
            throw new RestoreFailedException(
                "Backup id [{$id}] is ambiguous under scope [{$scope->value}]: "
                . implode(', ', array_map(basename(...), $matches)),
            );
        }

        return $matches[0];
    }

    /**
     * Reads and decodes the sidecar belonging to a stored archive.
     *
     * The one owner of the archive→sidecar naming rule (same stem, sidecar extension);
     * shared by the engine and the CLI preflight so the two cannot read different
     * metadata for the same archive.
     *
     * @param string $archivePath Absolute archive path
     * @return BackupMetadata Decoded sidecar metadata
     * @throws RestoreFailedException When the sidecar is missing, not valid JSON, or names no backup
     */
    public static function readSidecarForArchive(string $archivePath): BackupMetadata
    {
        $sidecarPath = substr($archivePath, 0, -strlen(BackupCreator::ARCHIVE_EXTENSION))
            . BackupCreator::SIDECAR_EXTENSION;
        try {
            $raw = FsPath::read($sidecarPath);
        } catch (FsException $failure) {
            throw new RestoreFailedException("Backup sidecar not found: {$sidecarPath}", 0, $failure);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RestoreFailedException("Backup sidecar is not valid JSON: {$sidecarPath}");
        }

        try {
            return BackupMetadata::fromArray($decoded);
        } catch (BackupMetadataIncompleteException $failure) {
            throw new RestoreFailedException("Backup sidecar names no backup: {$sidecarPath}", 0, $failure);
        }
    }

    /**
     * Renders a mysql defaults-extra-file so credentials never appear in argv.
     *
     * The `[client]` counterpart of {@see BackupCreator::renderDefaultsIni()}: same
     * escaping, same fields, read by the import client instead of the dumper.
     *
     * @param DatabaseConnectionConfig $config Connection settings
     * @return string INI text for `--defaults-extra-file`
     */
    public static function renderClientIni(DatabaseConnectionConfig $config): string
    {
        $lines = [
            '[client]',
            'host = ' . BackupCreator::iniQuote($config->host),
            'port = ' . $config->port,
            'user = ' . BackupCreator::iniQuote($config->user),
            'password = ' . BackupCreator::iniQuote($config->password),
        ];
        if ($config->socket !== null && $config->socket !== '') {
            $lines[] = 'socket = ' . BackupCreator::iniQuote($config->socket);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Re-checks the archive digest right before the destructive steps.
     *
     * Defense in depth on top of the caller's own preflight check: the engine is the last
     * gate before data is overwritten, so it does not trust that a check happened earlier.
     * {@see BackupVerifyOutcome::NO_DIGEST} passes - a sidecar written before HIL-435
     * carries nothing to check, and refusing to ever restore the accumulated history over
     * that would be wrong.
     *
     * @param string $archivePath Absolute archive path
     * @param BackupMetadata $metadata Sidecar metadata carrying the recorded digest
     * @throws RestoreFailedException When the archive is missing, unreadable, or differs
     *     from its recorded digest
     */
    private function verifyArchive(string $archivePath, BackupMetadata $metadata): void
    {
        $result = new BackupVerifier()->verify($archivePath, $metadata);
        if ($result->outcome === BackupVerifyOutcome::OK || $result->outcome === BackupVerifyOutcome::NO_DIGEST) {
            return;
        }

        $detail = $result->reason ?? $result->outcome->value;
        throw new RestoreFailedException(
            "Archive failed verification before restore ({$detail}): {$archivePath}",
        );
    }

    /**
     * Unpacks the archive into the temp workdir.
     *
     * @param string $archivePath Absolute archive path
     * @param string $workDir Temp workdir receiving the dump files
     * @throws RestoreFailedException When tar exits non-zero
     */
    private function extract(string $archivePath, string $workDir): void
    {
        $this->runProcess(
            self::TAR_BIN,
            ['-xzf', $archivePath, '-C', $workDir],
            [Process::DESCRIPTOR_PIPE, Process::PIPE_READ],
        );
    }

    /**
     * Replays one connection's dump into that connection's configured database.
     *
     * The target database is the current configuration's, not the name recorded in the
     * archive: the same logical connection may carry different database names across
     * environments, and index is the identity the create path recorded.
     *
     * @param BackupConnectionMeta $connection Dumped connection being restored
     * @param string $workDir Temp workdir holding the extracted dump files
     * @param ?PreparedTarget $prepared FULL input and target checked before the destructive window
     * @param ?Closure(): void $beforeImport Called immediately before starting the writing client
     * @throws RestoreFailedException When the dump file is missing, credentials cannot be
     *     written, or the import client exits non-zero
     * @throws DatabaseException When the connection is no longer configured
     */
    private function importConnection(
        BackupConnectionMeta $connection,
        string $workDir,
        ?PreparedTarget $prepared = null,
        ?Closure $beforeImport = null,
    ): void {
        $sqlPath = $prepared?->sqlPath ?? self::dumpPath($connection->index, $workDir);
        if (!is_file($sqlPath)) {
            throw new RestoreFailedException(
                "Archive carries no dump for connection {$connection->index}",
            );
        }

        Database::useConnection($connection->index);
        $config = $prepared?->config ?? Database::getConnectionConfig($connection->index);

        $iniPath = $this->writeClientIni($config);
        try {
            if ($beforeImport !== null) {
                $beforeImport();
            }
            $this->runProcess(
                self::MYSQL_BIN,
                ['--defaults-extra-file=' . $iniPath, $config->database],
                [Process::DESCRIPTOR_FILE, $sqlPath, Process::PIPE_READ],
                "import into connection {$connection->index}",
            );
        } finally {
            // warning-suppressed: teardown of the credentials file, no-op when it is already gone
            @unlink($iniPath);
        }
    }

    /**
     * Prepares one restored database for the migrations the code expects, after its import.
     *
     * The caller skips the journal connection: the primary track moves its schema through
     * {{change_log_database}}. Calling initialize() there would create four service tables,
     * and a FULL archive with no migration rows would replay the whole track (P-495).
     *
     * Opens the link when the process has not already, the way the create path does before
     * reading the same table: the import before this one talks to the database through the
     * mysql client, so a connection the caller never needed in PHP is still closed here.
     *
     * A schema archive arrives with a level to declare first: it imported an empty `migration`
     * table, so `migrateUp` would otherwise read level 0 and replay the whole history over the
     * finished schema it just imported. A FULL archive brings the rows themselves and declares
     * nothing.
     *
     * The rollout claim table is emptied before the level is declared and the migrations run: a
     * FULL archive carries the claim row a process held at the moment of the backup, and
     * `migrateUp` would wait for that process forever (HIL-1228). Nothing live is lost: the
     * import has already replaced the target's table whole.
     *
     * @param BackupConnectionMeta $connection Restored connection to prepare
     * @param ?int $level Migration level to record before migrating; null when the archive
     *     imported the `migration` rows itself
     * @throws RestoreFailedException When the connection is not configured or cannot be opened,
     *     or the claim table or the level cannot be written; the data is already imported at this
     *     point, so the run ends partially restored (HIL-436)
     */
    private function prepareConnectionMigrations(BackupConnectionMeta $connection, ?int $level): void
    {
        try {
            Database::useConnection($connection->index);
            if (!Database::isConnected($connection->index)) {
                Database::connect($connection->index);
            }
            Migration::initialize();
            MigrationClaim::clear();
            if ($level !== null) {
                Migration::recordAppliedLevel($level);
            }
        } catch (HilosException $failure) {
            throw new RestoreFailedException(
                "Failed to migrate connection {$connection->index} after the import: "
                . $failure->getMessage(),
                0,
                $failure,
            );
        }
    }

    /**
     * Brings one prepared database up to the migration level the code expects.
     *
     * Unconditional, including when the levels already match: `migrateUp` applies nothing
     * then, and the alternative - deciding here whether to call it - would put a second
     * copy of the gate's arithmetic in the engine. The archive can only be at or below the
     * code level; anything ahead was refused before the first import.
     *
     * @param BackupConnectionMeta $connection Restored connection to migrate
     * @throws RestoreFailedException When a migration fails; the data is already imported at this
     *     point, so the run ends partially restored (HIL-436); also when the rollout claim's
     *     holder name cannot read CLUSTER_NODE_ID, so that failure too is told as one after the
     *     import
     */
    private function runConnectionMigrateUp(BackupConnectionMeta $connection): void
    {
        try {
            Migration::migrateUp();
        } catch (HilosException $failure) {
            throw new RestoreFailedException(
                "Failed to migrate connection {$connection->index} after the import: "
                . $failure->getMessage(),
                0,
                $failure,
            );
        }
    }

    /**
     * Prepares and migrates a connection in that order, without FULL's session rechecks (SCHEMA mode).
     *
     * Why each half does what it does: {@see self::prepareConnectionMigrations()}, {@see self::runConnectionMigrateUp()}.
     *
     * @param BackupConnectionMeta $connection Restored connection to migrate
     * @param ?int $level Migration level to record before migrating; null when the archive
     *     imported the `migration` rows itself
     * @throws RestoreFailedException When the connection cannot be prepared or migration fails
     */
    private function migrateConnection(BackupConnectionMeta $connection, ?int $level): void
    {
        $this->prepareConnectionMigrations($connection, $level);
        $this->runConnectionMigrateUp($connection);
    }

    /**
     * Installs service and custom triggers after all restore writes under the primary schema rollout claim.
     * The caller's active connection is restored on success and failure.
     *
     * @throws RestoreFailedException When the claim, trigger installation or connection restoration fails
     */
    private function installJournalTriggers(): void
    {
        try {
            $originalIndex = Database::getCurrentIndex();
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            try {
                $holder = MigrationClaimHolder::process();
                MigrationClaim::take($holder);
                try {
                    JournalTriggerInstaller::apply();
                } finally {
                    Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
                    MigrationClaim::release($holder);
                }
            } finally {
                Database::useConnection($originalIndex);
            }
        } catch (DatabaseException | EnvException $failure) {
            throw new RestoreFailedException(
                'Failed to install the journal triggers after the restore: ' . $failure->getMessage(),
                0,
                $failure,
            );
        }
    }

    /**
     * Says whether the archive imports into the primary connection, the only one that carries a marker.
     *
     * @param list<BackupConnectionMeta> $connections Connections the archive carries
     * @return bool True when one of them is the primary connection
     */
    private function carriesPrimary(array $connections): bool
    {
        foreach ($connections as $connection) {
            if ($connection->index === DatabaseConnectionDefaults::PRIMARY_INDEX) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the marker the target holds before the archive replaces it.
     *
     * @return ?DatabaseMarkerRow The target's marker, or null when it has none
     * @throws RestoreFailedException When the primary connection or the marker table cannot be read
     */
    private function readKeptMarker(): ?DatabaseMarkerRow
    {
        try {
            return DatabaseMarker::current();
        } catch (DatabaseException $failure) {
            throw new RestoreFailedException(
                'Failed to read the database marker of the target before the import: ' . $failure->getMessage(),
                0,
                $failure,
            );
        }
    }

    /**
     * Leaves the target with the marker it had before the import, or with none when it had none.
     *
     * @param ?DatabaseMarkerRow $keptMarker Marker the target held before the import
     * @throws RestoreFailedException When the marker table cannot be written
     */
    private function keepMarker(?DatabaseMarkerRow $keptMarker): void
    {
        try {
            if ($keptMarker === null) {
                DatabaseMarker::clear();
            } else {
                DatabaseMarker::put($keptMarker);
            }
        } catch (DatabaseException $failure) {
            throw new RestoreFailedException(
                'Failed to keep the database marker of the target after the import: ' . $failure->getMessage(),
                0,
                $failure,
            );
        }
    }

    /**
     * Marks restored pending journal rows as failed after any anonymization pass.
     *
     * @param BackupScope $scope Scope the archive was captured under
     * @param bool $restoresPrimary Whether the archive carried the primary connection
     * @throws RestoreFailedException When the live schema or journal update fails
     */
    private function settleRestoredDeliveries(BackupScope $scope, bool $restoresPrimary): void
    {
        if (!$restoresPrimary || $scope === BackupScope::SCHEMA_ONLY) {
            return;
        }

        $callerIndex = Database::getCurrentIndex();
        try {
            if (!isset(LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX)[EntityNotificationDelivery::_table])) {
                return;
            }

            $settled = RestoredDeliveries::settlePending();
            if ($settled > 0) {
                Logger::info('Restore: pending deliveries settled as failed', ['count' => $settled]);
            }
        } catch (DatabaseException $failure) {
            throw new RestoreFailedException(
                'Failed to settle the pending deliveries of the restored journal: ' . $failure->getMessage(),
                0,
                $failure,
            );
        } finally {
            Database::useConnection($callerIndex);
        }
    }

    /**
     * Names the database a connection index actually imported into.
     *
     * The archive records the database it was captured FROM, and the two names differ in
     * exactly the case anonymization exists for - a production dump restored into staging.
     * The seam is documented as taking the database the connection imported into, so it is
     * told the target's name rather than the archive's.
     *
     * @param int $index Connection index
     * @return string Configured database name
     * @throws RestoreFailedException When the connection index is not configured
     */
    private function targetDatabaseOf(int $index): string
    {
        try {
            return Database::getConnectionConfig($index)->database;
        } catch (DatabaseException $failure) {
            throw new RestoreFailedException("Connection {$index} is not configured", 0, $failure);
        }
    }

    /**
     * Resolves the migration level every connection of a schema archive is to be left at.
     *
     * Only schema archives are asked: a FULL archive imports the rows of `migration` itself, and
     * an empty map leaves {@see migrateConnection()} declaring nothing. Every connection is
     * resolved before any is imported, and one refusal ends the run - the rule
     * {@see RestoreMigrationGuard} already lives by, because a half-compatible restore is the
     * same unusable system, only harder to notice. The journal is skipped: its dump has no
     * migration table to carry a marker, and only the primary track migrates its schema.
     *
     * @param BackupScope $scope Scope the archive was captured under
     * @param list<BackupConnectionMeta> $connections Connections the archive carries
     * @param string $workDir Temp workdir holding the extracted dump files
     * @param ?int $override Migration level the operator named, or null when they named none
     * @return array<int, int> Level to record, per connection index; empty for a FULL archive
     * @throws RestoreFailedException When a dump file is unreadable, or a connection's level
     *     cannot be resolved; nothing has been imported yet, so the database is intact
     * @throws DatabaseException When the journal's primary connection is not configured
     */
    private function resolveMarkerLevels(
        BackupScope $scope,
        array $connections,
        string $workDir,
        ?int $override,
    ): array {
        if ($scope === BackupScope::FULL) {
            return [];
        }

        $codeIndex = RestoreMigrationGuard::codeMigrationIndex();
        $levels = [];
        foreach ($connections as $connection) {
            if (
                in_array($connection->index, Database::getConfiguredIndices(), true)
                && ChangeLogDatabase::isJournalConnection($connection->index, $this->targetDatabaseOf($connection->index))
            ) {
                continue;
            }
            $resolved = RestoreMigrationGuard::resolveLevel(
                ArchiveMigrationMarker::read(self::dumpPath($connection->index, $workDir)),
                $connection->migrationIndex,
                $override,
                $codeIndex,
                $connection->index,
            );
            if ($resolved->level === null) {
                throw new RestoreFailedException(
                    "Restore refused by the migration level check: {$resolved->reason}",
                );
            }

            $levels[$connection->index] = $resolved->level;
        }

        return $levels;
    }

    /**
     * Names one connection's dump file inside the extracted archive.
     *
     * Three steps read that file - the import, the marker, the schema the coverage gate is judged
     * against - and the layout they read it by belongs to the create path
     * ({@see BackupCreator::SQL_FILE_PREFIX}), so it is spelled once here rather than in each.
     *
     * @param int $index Connection index
     * @param string $workDir Temp workdir holding the extracted dump files
     * @return string Absolute path of that connection's `db-<index>.sql`
     */
    private static function dumpPath(int $index, string $workDir): string
    {
        return $workDir . '/' . BackupCreator::SQL_FILE_PREFIX . $index . BackupCreator::SQL_FILE_SUFFIX;
    }

    /**
     * Reads the tables every connection's dump file declares.
     *
     * @param list<BackupConnectionMeta> $connections Connections the archive carries
     * @param string $workDir Temp workdir holding the extracted dump files
     * @return array<int, list<string>> Declared table names per connection index
     * @throws RestoreFailedException When a connection's dump file is missing or unreadable
     */
    private function readArchiveSchemas(array $connections, string $workDir): array
    {
        $schemas = [];
        foreach ($connections as $connection) {
            $schemas[$connection->index] = ArchiveSchemaReader::read(
                self::dumpPath($connection->index, $workDir),
            );
        }

        return $schemas;
    }

    /**
     * Resolves the anonymizer implementation for this installation.
     *
     * The catalog is the resolution mechanism, the way it already is for the reference
     * registry and the schedule: the backup feature is activated by naming a catalog, and
     * a second, facade-level hook would be a second place to look for the same answer. An
     * installation always resolves to one: an empty registry is not an anonymizer that is
     * missing, it is a registry that classifies nothing, and the coverage gate is the one
     * that says so - naming the tables it found unclassified, which "no registry" could not.
     *
     * @return CatalogRestoreAnonymizer Anonymizer over this installation's declarations
     * @throws RestoreFailedException When the declared registry is not a registry, or the
     *     platform's secure random source refuses to mint this run's salt
     * @throws InvalidMountedCollectionException When a mounted collection has no valid class chain or table
     * @throws NamedDatabaseException When a mounted database name or configured binding cannot be resolved
     */
    private function resolveAnonymizer(): CatalogRestoreAnonymizer
    {
        try {
            return CatalogRestoreAnonymizer::fromCatalog();
        } catch (RandomException $failure) {
            throw new RestoreFailedException(
                'Cannot mint the anonymization salt for this restore: ' . $failure->getMessage(),
                0,
                $failure,
            );
        }
    }

    /**
     * Writes a 0600 defaults-extra-file for the mysql client and returns its path.
     *
     * @param DatabaseConnectionConfig $config Connection settings
     * @return string Path to the temporary INI file
     * @throws RestoreFailedException When the temp file cannot be created, restricted or written
     */
    private function writeClientIni(DatabaseConnectionConfig $config): string
    {
        try {
            $path = FsPath::createTempFile(self::WORKDIR_PREFIX, 0600);
        } catch (FilePermissionException $failure) {
            throw new RestoreFailedException('Failed to restrict mysql defaults file', 0, $failure);
        } catch (FsException $failure) {
            throw new RestoreFailedException('Failed to create mysql defaults file', 0, $failure);
        }

        try {
            FsPath::write($path, self::renderClientIni($config));
        } catch (FsException $failure) {
            // warning-suppressed: the half-written file is dropped best-effort, no-op when it resists
            @unlink($path);

            throw new RestoreFailedException('Failed to write mysql defaults file', 0, $failure);
        }

        return $path;
    }

    /**
     * Runs a child process to completion with the given stdin descriptor.
     *
     * Blocking is intentional and safe: this runs in the cold CLI process or the
     * short-lived restore child, never the daemon event loop.
     *
     * @param string $bin Executable
     * @param list<string> $params argv passed verbatim (no shell)
     * @param array{0: string, 1: string, 2?: string} $stdIn stdin descriptor spec
     * @param ?string $step Step name for the failure message; the binary name when null
     * @throws RestoreFailedException When the process cannot run or exits non-zero
     */
    private function runProcess(string $bin, array $params, array $stdIn, ?string $step = null): void
    {
        try {
            $process = new Process(
                $bin,
                $params,
                null,
                $stdIn,
                [Process::DESCRIPTOR_PIPE, Process::PIPE_WRITE],
                [Process::DESCRIPTOR_PIPE, Process::PIPE_WRITE],
            );

            do {
                $process->tick();
                if ($process->getStatus()[Process::STATUS_RUNNING]) {
                    usleep(BackupCreator::POLL_INTERVAL_US);
                }
            } while ($process->getStatus()[Process::STATUS_RUNNING]);

            $process->halt();
            $exitCode = $process->getExitCode();
            $stderr = $process->getStdErr();
        } catch (Throwable $e) {
            throw new RestoreFailedException(
                'Failed to run ' . ($step ?? $bin) . ': ' . $e->getMessage(),
                0,
                $e,
            );
        }

        if ($exitCode !== 0) {
            throw new RestoreFailedException(sprintf(
                '%s exited with code %s: %s',
                $step ?? $bin,
                $exitCode ?? 'unknown',
                trim($stderr),
            ));
        }
    }

    /**
     * Creates the temp workdir, private to the restoring process.
     *
     * @param string $workDir Temp workdir path
     * @throws RestoreFailedException When the directory cannot be created
     */
    private function ensureWorkDir(string $workDir): void
    {
        try {
            FsPath::ensureDirectory($workDir, 0700);
        } catch (FsException $failure) {
            throw new RestoreFailedException("Failed to create workdir {$workDir}", 0, $failure);
        }
    }

    /**
     * Recursively removes a directory (best effort).
     *
     * @param string $path Directory path
     */
    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        try {
            $entries = FsPath::entries($path);
        } catch (FsException) {
            $entries = [];
        }
        foreach ($entries as $entry) {
            $child = $path . '/' . $entry;
            // warning-suppressed: best-effort removal, an undeletable child leaves the tree in place
            is_dir($child) ? $this->removeDirectory($child) : @unlink($child);
        }
        // warning-suppressed: best-effort removal, a non-empty directory stays behind
        @rmdir($path);
    }

}
