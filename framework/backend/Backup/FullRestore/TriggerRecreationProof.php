<?php

declare(strict_types=1);

namespace Hilos\Backup\FullRestore;

use Hilos\Backup\BackupVerifier;
use Hilos\Backup\Exception\RestoreFailedException;
use Hilos\Backup\FullRestoreSchemaSnapshot;
use Hilos\Backup\RestoreMigrationGuard;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\HilosException;

/**
 * Read-only proof that triggers on removed primary tables will be recreated from verified trigger files.
 * Bound to one full restore preparation and rechecked before the first destructive write.
 */
final readonly class TriggerRecreationProof
{
    private const string SQL_FILE_SUFFIX = '.sql';

    /**
     * @param ?string $server Physical server identity of the verified primary connection
     * @param ?string $database Physical database name of the verified primary connection
     * @param array<string, array<string, true>> $triggers Proven active triggers keyed by table and trigger name
     * @param ?string $triggerDir Trigger directory captured at preparation, or null when no disk recheck is bound
     * @param array<string, string> $fileDigests Sorted map of SQL filenames to their content digests
     * @param ?string $journalDatabase Derived journal database name captured at preparation
     * @param ?string $refusalReason Diagnostic reason why trigger recreation could not be proven
     */
    private function __construct(
        private ?string $server,
        private ?string $database,
        private array $triggers,
        private ?string $triggerDir,
        private array $fileDigests,
        private ?string $journalDatabase,
        public ?string $refusalReason,
    ) {
    }

    /**
     * @return self Empty proof carrying no proven triggers and no refusal reason
     */
    public static function none(): self
    {
        return new self(null, null, [], null, [], null, null);
    }

    /**
     * @param string $reason Diagnostic reason why trigger recreation could not be proven
     * @return self Proof that refuses every trigger with the recorded reason
     */
    public static function refused(string $reason): self
    {
        return new self(null, null, [], null, [], null, $reason);
    }

    /**
     * @param string $server Physical server identity of the primary connection
     * @param string $database Primary database name
     * @param array<string, list<string>|array<string, true>> $triggers Proven triggers keyed by primary table name
     * @param ?string $triggerDir Optional trigger directory to snapshot for {@see assertUnchanged()}
     * @param ?string $journalDatabase Optional derived journal database name paired with the directory snapshot
     * @return self Proof bound to the primary triggers and optional directory snapshot
     * @throws DatabaseException When the trigger directory cannot be listed or the journal database cannot be derived
     * @throws FsException When a trigger file digest cannot be read
     */
    public static function forPrimary(
        string $server,
        string $database,
        array $triggers,
        ?string $triggerDir = null,
        ?string $journalDatabase = null,
    ): self {
        if ($triggerDir === null) {
            return new self($server, $database, self::indexTriggers($triggers), null, [], $journalDatabase, null);
        }

        return new self(
            $server,
            $database,
            self::indexTriggers($triggers),
            rtrim($triggerDir, '/\\'),
            self::snapshotFileDigests($triggerDir),
            $journalDatabase ?? ChangeLogDatabase::configuredName(),
            null,
        );
    }

    /**
     * Verifies the primary trigger catalog and snapshots its source directory only when a journaled
     * full restore sees at least one live trigger on an extra primary table absent from the archive.
     *
     * @param list<PreparedTarget> $targets Prepared physical destinations
     * @param FullRestoreSchemaSnapshot $schema Physical catalog snapshot
     * @param bool $recreatesJournalTriggers Whether the restore reinstalls journal triggers after migrations
     * @return self Recreation proof, empty proof when unneeded, or a recorded refusal reason
     */
    public static function prepare(array $targets, FullRestoreSchemaSnapshot $schema, bool $recreatesJournalTriggers): self
    {
        $primaryTarget = null;
        foreach ($targets as $target) {
            if ($target->connection->index === DatabaseConnectionDefaults::PRIMARY_INDEX) {
                $primaryTarget = $target;
                break;
            }
        }
        $primarySchema = $schema->schemas[DatabaseConnectionDefaults::PRIMARY_INDEX] ?? null;
        if (!$recreatesJournalTriggers || $primaryTarget === null || $primarySchema === null) {
            return self::none();
        }

        $hasExtraTableTrigger = false;
        foreach ($primarySchema->triggers as $trigger) {
            $eventSchema = (string)$trigger['EVENT_OBJECT_SCHEMA'];
            $eventTable = (string)$trigger['EVENT_OBJECT_TABLE'];
            if ($eventSchema === $primaryTarget->config->database && !isset($primaryTarget->dump->objects[$eventTable])) {
                $hasExtraTableTrigger = true;
                break;
            }
        }
        if (!$hasExtraTableTrigger) {
            return self::none();
        }

        if (!JournalTriggerFiles::hasPath()) {
            return self::refused('journal trigger directory is not configured');
        }

        try {
            $verified = JournalTriggerInstaller::verifiedActivePrimaryTriggers();
            $triggerDir = JournalTriggerFiles::path();
            $fileDigests = self::snapshotFileDigests($triggerDir);
            $journalDatabase = ChangeLogDatabase::configuredName();
        } catch (HilosException $failure) {
            return self::refused($failure->getMessage());
        }

        return new self(
            $primarySchema->server,
            $primaryTarget->config->database,
            self::indexTriggers($verified),
            $triggerDir,
            $fileDigests,
            $journalDatabase,
            null,
        );
    }

    /**
     * @param string $server Physical server identity carrying the trigger
     * @param string $triggerSchema Trigger catalog schema name
     * @param string $tableSchema Subject table schema name
     * @param string $table Subject table name
     * @param string $triggerName Live trigger name
     * @return bool Whether this exact trigger on the verified primary table will be recreated
     */
    public function proves(
        string $server,
        string $triggerSchema,
        string $tableSchema,
        string $table,
        string $triggerName,
    ): bool {
        return $this->server !== null
            && $server === $this->server
            && $triggerSchema === $this->database
            && $tableSchema === $this->database
            && isset($this->triggers[$table][$triggerName]);
    }

    /**
     * Rechecks the journal binding and trigger source files immediately before the first write.
     *
     * @throws RestoreFailedException When the journal configuration or trigger files changed after preparation
     */
    public function assertUnchanged(): void
    {
        if ($this->triggerDir === null) {
            return;
        }

        try {
            $unchanged = RestoreMigrationGuard::targetCarriesJournal()
                && JournalTriggerFiles::hasPath()
                && JournalTriggerFiles::path() === $this->triggerDir
                && ChangeLogDatabase::configuredName() === $this->journalDatabase
                && self::snapshotFileDigests($this->triggerDir) === $this->fileDigests;
        } catch (HilosException $failure) {
            throw RestoreFailedException::beforeDestructive(
                'The journal trigger sources changed after full restore preparation',
                $failure,
            );
        }

        if (!$unchanged) {
            throw RestoreFailedException::beforeDestructive(
                'The journal trigger sources changed after full restore preparation',
            );
        }
    }

    /**
     * @param string $dir Configured trigger source directory
     * @return array<string, string> Sorted map of SQL filenames to their content digests
     * @throws DatabaseException When the trigger directory cannot be listed
     * @throws FsException When a trigger file digest cannot be read
     */
    private static function snapshotFileDigests(string $dir): array
    {
        $digests = [];
        foreach (JournalTriggerFiles::entries($dir) as $entry) {
            if (!str_ends_with(strtolower($entry), self::SQL_FILE_SUFFIX)) {
                continue;
            }
            $filePath = $dir . '/' . $entry;
            clearstatcache(true, $filePath);
            $digests[$entry] = FsPath::hash(BackupVerifier::DIGEST_ALGO, $filePath);
        }
        ksort($digests);

        return $digests;
    }

    /**
     * @param array<string, list<string>|array<string, true>> $triggers Trigger names or presence maps keyed by table
     * @return array<string, array<string, true>> Presence map keyed by table and trigger name
     */
    private static function indexTriggers(array $triggers): array
    {
        $indexed = [];
        foreach ($triggers as $table => $entries) {
            $tableMap = [];
            foreach ($entries as $key => $value) {
                if (is_string($value)) {
                    $tableMap[$value] = true;
                } elseif (is_string($key) && $value === true) {
                    $tableMap[$key] = true;
                }
            }
            if ($tableMap !== []) {
                ksort($tableMap);
                $indexed[$table] = $tableMap;
            }
        }
        ksort($indexed);

        return $indexed;
    }
}
