<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\DatabaseException;
use Hilos\Fs\Exception\DirectoryCreateException;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;

/** Reads and writes service trigger files. Custom trigger files are read by CustomTriggerFiles. */
final class JournalTriggerFiles
{
    /** @internal */
    public const string SERVICE_FILE_PATTERN = '/\Ahilos_cl_([A-Za-z_][A-Za-z0-9_]*)_after_(insert|update|delete)\.sql\z/D';

    /** @internal Service trigger events in the order every journaled table carries them */
    public const array SERVICE_EVENTS = ['INSERT', 'UPDATE', 'DELETE'];

    /** @internal */
    public const string RESERVED_PREFIX_PROBLEM = 'a custom trigger name must not start with hilos, in any letter case; '
        . "the prefix is the framework's";

    private const string FILE_SUFFIX = '.sql';
    private const string MIGRATION_HEADER_PATTERN = '/\A-- valid from migration #(0|[1-9][0-9]*)\n(.*)\n\z/sD';
    private static ?string $path = null;

    /**
     * @param string $path Project Database/Migration/Triggers directory
     */
    public static function setPath(string $path): void
    {
        $path = rtrim($path, '/\\');
        if (self::$path !== $path) {
            self::$path = $path;
            CustomTriggerWriteColumnSource::invalidate();
        }
    }

    /**
     * @return bool Whether the process has a project trigger directory
     */
    public static function hasPath(): bool
    {
        return self::$path !== null && self::$path !== '';
    }

    /**
     * @return string Configured project trigger directory
     * @throws DatabaseException When no project path is configured
     */
    public static function path(): string
    {
        if (self::$path === null || self::$path === '') {
            throw new DatabaseException('Journal trigger file path is not configured');
        }
        return self::$path;
    }

    /**
     * @internal
     * @param string $path Configured trigger directory
     * @param bool $allowAbsent Whether an absent directory may be treated as empty
     * @return list<string> Entries in filename order
     * @throws DatabaseException When the directory cannot be listed
     */
    public static function entries(string $path, bool $allowAbsent = false): array
    {
        try {
            return FsPath::entries($path);
        } catch (FsException $e) {
            if ($allowAbsent && $e instanceof DirectoryNotFoundException) {
                $parent = dirname($path);
                $entry = basename($path);
                // Listing the parent distinguishes absence from a visible but inaccessible entry.
                if ($parent !== $path && $entry !== '.' && $entry !== '..'
                    && !in_array($entry, self::entries($parent, allowAbsent: true), true)
                ) {
                    return [];
                }
            }
            throw new DatabaseException("Journal trigger directory {$path}: " . $e->getMessage(), previous: $e);
        }
    }

    /**
     * @return list<string> Table names found in existing service trigger filenames
     * @throws DatabaseException When no project path is configured
     * @throws FileReadException When the directory cannot be listed
     * @throws DirectoryNotFoundException When it vanishes before listing
     */
    public static function existingTables(): array
    {
        $path = self::path();
        if (!is_dir($path)) {
            return [];
        }

        $tables = [];
        foreach (FsPath::entries($path) as $entry) {
            if (preg_match(self::SERVICE_FILE_PATTERN, $entry, $matches) === 1) {
                $tables[$matches[1]] = true;
            }
        }
        $names = array_keys($tables);
        sort($names);
        return $names;
    }

    /**
     * Names a service trigger without checking the name against the MariaDB length limit.
     *
     * @internal
     * @param string $table Journaled table
     * @param string $event INSERT, UPDATE, or DELETE, in any letter case
     * @return string Service trigger name without the .sql suffix
     */
    public static function serviceTriggerName(string $table, string $event): string
    {
        return 'hilos_cl_' . $table . '_after_' . strtolower($event);
    }

    /**
     * Splits a trigger file into the migration that first supplied its body and the body itself.
     *
     * @internal
     * @param string $content Whole trigger file
     * @return array{string, ?int, string}|null The migration number as written, its value or null when it overflows an int,
     *     and the body; null when the migration header or the file format is invalid
     */
    public static function parseMigrationHeader(string $content): ?array
    {
        if (preg_match(self::MIGRATION_HEADER_PATTERN, $content, $matches) !== 1) {
            return null;
        }
        $validFrom = filter_var($matches[1], FILTER_VALIDATE_INT);
        return [$matches[1], $validFrom === false ? null : $validFrom, $matches[2]];
    }

    /**
     * Reads the migration number printed by one already validated service trigger file.
     *
     * @param string $triggerName Service trigger name without the .sql suffix
     * @return int Migration that first supplied this body
     * @throws DatabaseException When the file is missing, unreadable, or has an invalid header
     */
    public static function validFrom(string $triggerName): int
    {
        $name = $triggerName . self::FILE_SUFFIX;
        if (preg_match(self::SERVICE_FILE_PATTERN, $name) !== 1) {
            throw new DatabaseException("Invalid journal trigger filename {$name}");
        }
        try {
            $content = FsPath::read(self::path() . '/' . $name);
        } catch (FsException $e) {
            throw new DatabaseException("Journal trigger {$name}: " . $e->getMessage(), previous: $e);
        }
        $header = self::parseMigrationHeader($content);
        if ($header === null) {
            throw new DatabaseException("Journal trigger {$name}: invalid migration header or file format");
        }
        [$writtenFrom, $validFrom] = $header;
        if ($validFrom === null) {
            throw new DatabaseException("Journal trigger {$name}: invalid migration number {$writtenFrom}");
        }
        return $validFrom;
    }

    /**
     * Validates service trigger files against the generator before any SQL is applied.
     * Custom trigger files are read by CustomTriggerFiles.
     * The migration header may be older than the current plan when the body is unchanged.
     *
     * @param list<JournalTriggerFile> $plan Complete canonical generator output
     * @param int $migrationIndex Highest applied migration
     * @param bool $allowAbsent Whether to validate a missing directory as an empty file set
     * @return list<JournalTriggerFile> Validated files in generator order
     * @throws DatabaseException When a file is missing, extra, unreadable or differs from the generator
     */
    public static function readAll(array $plan, int $migrationIndex, bool $allowAbsent = false): array
    {
        $path = self::path();
        $expected = [];
        foreach ($plan as $file) {
            $expected[$file->name . self::FILE_SUFFIX] = $file;
        }

        $entries = self::entries($path, allowAbsent: $allowAbsent);
        $problems = [];
        $files = [];
        foreach ($entries as $entry) {
            if (!str_ends_with(strtolower($entry), self::FILE_SUFFIX) || stripos($entry, 'hilos') !== 0) {
                continue;
            }
            if (!isset($expected[$entry])) {
                $problems[] = preg_match(self::SERVICE_FILE_PATTERN, $entry) === 1
                    ? "{$entry}: not in the journal trigger generator plan"
                    : "{$entry}: " . self::RESERVED_PREFIX_PROBLEM;
                continue;
            }
            try {
                $content = FsPath::read($path . '/' . $entry);
            } catch (FsException $e) {
                throw new DatabaseException("Journal trigger {$entry}: " . $e->getMessage(), previous: $e);
            }
            $header = self::parseMigrationHeader($content);
            if ($header === null) {
                $problems[] = "{$entry}: invalid migration header or file format";
                continue;
            }
            [$writtenFrom, $validFrom, $body] = $header;
            if ($validFrom === null || $validFrom > $migrationIndex) {
                $problems[] = "{$entry}: valid-from migration {$writtenFrom} exceeds applied level {$migrationIndex}";
                continue;
            }
            $canonical = $expected[$entry];
            // Exact equality also proves there is one expected CREATE/DROP statement; splitting
            // SQL on semicolons would break the generated BEGIN...END compound statement.
            if ($body !== $canonical->body) {
                $problems[] = "{$entry}: body differs from the journal trigger generator; regenerate the file";
                continue;
            }
            $files[$entry] = new JournalTriggerFile($canonical->name, $canonical->body, $validFrom, $canonical->tombstone);
        }
        foreach ($expected as $entry => $_file) {
            if (!in_array($entry, $entries, true)) {
                $problems[] = "{$entry}: missing journal trigger file";
            }
        }
        if ($problems !== []) {
            throw new DatabaseException('Journal trigger files refused: ' . implode('; ', $problems));
        }

        return array_map(static fn(string $entry): JournalTriggerFile => $files[$entry], array_keys($expected));
    }

    /**
     * Compare the whole rendered plan before changing any file. An unchanged SQL body
     * retains its older valid-from header, so startup drift checks can reproduce it.
     *
     * @param list<JournalTriggerFile> $files Complete rendered plan
     * @return list<string> Written filenames, sorted as the plan gives them
     * @throws DatabaseException When a file has an invalid header or no path is configured
     * @throws DirectoryCreateException When the project directory cannot be created
     * @throws FileReadException When an existing file cannot be read
     * @throws FileNotFoundException When an existing file vanishes during comparison
     * @throws FileWriteException When a temporary file cannot be written
     * @throws FileMoveException When a temporary file cannot be published
     * @throws FileDeleteException When failed temporary output cannot be removed
     */
    public static function write(array $files): array
    {
        $path = self::path();
        $pending = [];
        foreach ($files as $file) {
            $name = $file->name . self::FILE_SUFFIX;
            if (preg_match(self::SERVICE_FILE_PATTERN, $name) !== 1) {
                throw new DatabaseException("Invalid journal trigger filename {$name}");
            }
            $target = $path . '/' . $name;
            if (is_file($target)) {
                $existing = FsPath::read($target);
                if (preg_match('/\A-- valid from migration #[0-9]+\n(.*)\z/sD', $existing, $matches) !== 1) {
                    throw new DatabaseException("Invalid journal trigger header in {$name}");
                }
                if ($matches[1] === $file->body . "\n") {
                    continue;
                }
            }
            $pending[$name] = $file->content();
        }

        if ($pending === []) {
            return [];
        }
        FsPath::ensureDirectory($path);
        foreach ($pending as $name => $content) {
            $target = $path . '/' . $name;
            $temporary = $target . '.tmp.' . getmypid();
            try {
                FsPath::write($temporary, $content);
                FsPath::publish($temporary, $target);
            } finally {
                FsPath::delete($temporary);
            }
        }

        return array_keys($pending);
    }
}
