<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Closure;
use Hilos\Database\DatabaseException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;

/** Reads a project's custom trigger files from the shared migration directory. */
final class CustomTriggerFiles
{
    private const string FILE_SUFFIX = '.sql';
    private const string CREATE_PATTERN = '/\ACREATE TRIGGER `(?<name>[A-Za-z_][A-Za-z0-9_]*)` (?<timing>BEFORE|AFTER)'
        . ' (?<event>INSERT|UPDATE|DELETE) ON `(?<table>[A-Za-z_][A-Za-z0-9_]*)`\nFOR EACH ROW (?<body>BEGIN\n.*\nEND;)\z/sD';
    private const string WRITES_PATTERN = '/\A-- writes ([A-Za-z_][A-Za-z0-9_]*): ([A-Za-z_][A-Za-z0-9_]*(?:, [A-Za-z_][A-Za-z0-9_]*)*)\z/';

    /**
     * Reads the files' shape and headers. Only the installer proves on its own session that a file holds one statement.
     *
     * @param int $migrationIndex Highest applied migration
     * @param bool $forGeneration Whether to allow an absent directory and check for misnamed custom files
     * @return list<CustomTriggerFile> Structurally valid custom files in filename order
     * @throws DatabaseException When the directory cannot be listed or contains invalid custom trigger files
     */
    public static function readAll(int $migrationIndex, bool $forGeneration = false): array
    {
        return self::read($migrationIndex, forGeneration: $forGeneration, allowAbsent: $forGeneration);
    }

    /**
     * @internal
     *
     * @param int $migrationIndex Highest applied migration
     * @param Closure(CustomTriggerFile, string): (CustomTriggerFile|string) $checkCreate Checked file or installation-session problem
     * @param bool $allowAbsent Whether verification may treat a missing directory as empty
     * @return list<CustomTriggerFile> Validated custom files in filename order
     * @throws DatabaseException When the directory, a file or the session fails preflight
     */
    public static function readForInstallation(int $migrationIndex, Closure $checkCreate, bool $allowAbsent = false): array
    {
        return self::read($migrationIndex, $checkCreate, allowAbsent: $allowAbsent);
    }

    /**
     * The directory may be absent when the project has no change log.
     *
     * @throws DatabaseException When the directory cannot be checked or contains a non-service SQL entry
     */
    public static function refuseWithoutJournal(): void
    {
        $custom = self::sourceEntries();
        if ($custom !== []) {
            throw new DatabaseException('Custom trigger files need the change log: ' . implode(', ', $custom));
        }
    }

    /**
     * @internal
     * @return list<string> SQL entries outside the service filename convention, including tombstones and misnamed files
     * @throws DatabaseException When the configured directory cannot be listed
     */
    public static function sourceEntries(): array
    {
        $custom = [];
        foreach (JournalTriggerFiles::entries(JournalTriggerFiles::path(), allowAbsent: true) as $entry) {
            if (str_ends_with(strtolower($entry), self::FILE_SUFFIX) && preg_match(JournalTriggerFiles::SERVICE_FILE_PATTERN, $entry) !== 1) {
                $custom[] = $entry;
            }
        }

        return $custom;
    }

    /**
     * @param int $migrationIndex Highest applied migration
     * @param (Closure(CustomTriggerFile, string): (CustomTriggerFile|string))|null $checkCreate Optional installation-session check
     * @param bool $forGeneration Whether to check for misnamed custom files during generation
     * @param bool $allowAbsent Whether a missing directory may be treated as empty
     * @return list<CustomTriggerFile> Validated custom files in filename order
     * @throws DatabaseException When the directory, a file or the session fails preflight
     */
    private static function read(
        int $migrationIndex,
        ?Closure $checkCreate = null,
        bool $forGeneration = false,
        bool $allowAbsent = false,
    ): array {
        $path = JournalTriggerFiles::path();
        $problems = [];
        $parsed = [];
        $checkReservedNames = $forGeneration || $checkCreate !== null;
        foreach (JournalTriggerFiles::entries($path, allowAbsent: $allowAbsent) as $entry) {
            if (!str_ends_with(strtolower($entry), self::FILE_SUFFIX)) {
                continue;
            }
            if (stripos($entry, 'hilos') === 0) {
                if ($checkReservedNames && preg_match(JournalTriggerFiles::SERVICE_FILE_PATTERN, $entry) !== 1) {
                    $problems[] = "{$entry}: " . JournalTriggerFiles::RESERVED_PREFIX_PROBLEM;
                }
                continue;
            }
            $source = self::readFile($path, $entry, $migrationIndex, $problems);
            if ($source !== null) {
                $parsed[$entry] = $source;
            }
        }

        $groups = [];
        $files = [];
        foreach ($parsed as $entry => [$file, $body]) {
            if ($body === null) {
                $files[] = $file;
                continue;
            }
            if ($checkCreate !== null) {
                $checked = $checkCreate($file, $body);
                if (is_string($checked)) {
                    $problems[] = "{$entry}: {$checked}";
                } else {
                    $file = $checked;
                }
            }
            $group = strtolower((string)$file->table) . ':' . $file->timing . ':' . $file->event;
            if (isset($groups[$group])) {
                $problems[] = "{$entry}: {$groups[$group]} already fires {$file->timing} {$file->event} on {$file->table}; "
                    . 'keep one custom trigger per table, time and event';
                continue;
            }
            $groups[$group] = $entry;
            $files[] = $file;
        }
        if ($problems !== []) {
            throw new DatabaseException('Custom trigger files refused: ' . implode('; ', $problems));
        }

        return $files;
    }

    /**
     * @param string $path Configured trigger directory
     * @param string $entry Filename as listed in the directory
     * @param int $migrationIndex Highest applied migration
     * @param list<string> $problems Accumulated file diagnostics
     * @return array{CustomTriggerFile, ?string}|null Parsed file and optional body, or null after a structural refusal
     */
    private static function readFile(string $path, string $entry, int $migrationIndex, array &$problems): ?array
    {
        if (preg_match('/\A([A-Za-z_][A-Za-z0-9_]{0,63})\.sql\z/D', $entry, $filename) !== 1) {
            $problems[] = "{$entry}: the file name must be <trigger name>.sql, the name made of letters, digits and underscores, "
                . 'at most 64 characters, not starting with a digit';
            return null;
        }
        try {
            $content = FsPath::read($path . '/' . $entry);
        } catch (FsException $e) {
            $problems[] = "{$entry}: " . $e->getMessage();
            return null;
        }
        if (str_contains($content, "\r") || str_ends_with($content, "\n\n")
            || preg_match('/\A-- valid from migration #(0|[1-9][0-9]*)\n(.*)\n\z/sD', $content, $migration) !== 1
        ) {
            $problems[] = "{$entry}: invalid migration header or file format";
            return null;
        }
        $validFrom = filter_var($migration[1], FILTER_VALIDATE_INT);
        if ($validFrom === false || $validFrom > $migrationIndex) {
            $problems[] = "{$entry}: valid-from migration {$migration[1]} exceeds applied level {$migrationIndex}";
            return null;
        }

        $lines = explode("\n", $migration[2]);
        $declarations = [];
        foreach ($lines as $line) {
            if (!str_starts_with($line, '--')) {
                break;
            }
            $declarations[] = $line;
        }
        $problemCount = count($problems);
        $header = self::parseHeader($entry, $declarations, $problems);
        $statement = implode("\n", array_slice($lines, count($declarations)));
        $tombstone = preg_match('/\ADROP TRIGGER IF EXISTS `(?<name>[A-Za-z_][A-Za-z0-9_]*)`;\z/D', $statement, $parts) === 1;
        if (!$tombstone && preg_match(self::CREATE_PATTERN, $statement, $parts) !== 1) {
            $problems[] = "{$entry}: " . CustomTriggerBody::STATEMENT_PROBLEM;
            return null;
        }

        $name = $filename[1];
        if ($parts['name'] !== $name) {
            $problems[] = "{$entry}: the statement names trigger {$parts['name']}, but the file is {$entry}";
        }
        if ($tombstone && $declarations !== []) {
            $problems[] = "{$entry}: a tombstone carries only the migration header";
        }
        if (count($problems) !== $problemCount) {
            return null;
        }

        return [
            new CustomTriggerFile(
                $name,
                $validFrom,
                $tombstone,
                $statement,
                $parts['table'] ?? null,
                $parts['timing'] ?? null,
                $parts['event'] ?? null,
                $header,
            ),
            $parts['body'] ?? null,
        ];
    }

    /**
     * @param string $entry Filename for refusal messages
     * @param list<string> $declarations Header lines following the migration
     * @param list<string> $problems Accumulated file diagnostics
     * @return CustomTriggerHeader Recognized, unique declarations in file order
     */
    private static function parseHeader(string $entry, array $declarations, array &$problems): CustomTriggerHeader
    {
        $writes = [];
        $inserts = [];
        $deletes = [];
        foreach ($declarations as $line) {
            if (preg_match(self::WRITES_PATTERN, $line, $parts) === 1) {
                $columns = explode(', ', $parts[2]);
                if (!isset($writes[$parts[1]]) && count($columns) === count(array_unique(array_map(strtolower(...), $columns)))) {
                    $writes[$parts[1]] = $columns;
                    continue;
                }
            } elseif (preg_match('/\A-- inserts into ([A-Za-z_][A-Za-z0-9_]*)\z/', $line, $parts) === 1) {
                if (!in_array($parts[1], $inserts, true)) {
                    $inserts[] = $parts[1];
                    continue;
                }
            } elseif (preg_match('/\A-- deletes from ([A-Za-z_][A-Za-z0-9_]*)\z/', $line, $parts) === 1) {
                if (!in_array($parts[1], $deletes, true)) {
                    $deletes[] = $parts[1];
                    continue;
                }
            } else {
                $problems[] = "{$entry}: unknown header line \"{$line}\"; expected \"-- writes <table>: <column>, …\", "
                    . '"-- inserts into <table>" or "-- deletes from <table>"';
                continue;
            }
            $problems[] = "{$entry}: header line \"{$line}\" repeats a table or a column";
        }

        return new CustomTriggerHeader($writes, $inserts, $deletes);
    }
}
