<?php

declare(strict_types=1);

namespace Hilos\Log;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Hilos\Constants\TimeConstants;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Utils\Logger;

/**
 * Stateless read primitive over one selected daemon log file (HIL-384).
 *
 * Companion to {@see LogStoreReader}: where that enumerates the store, this reads the lines of a single
 * chosen file with cursor pagination and level/substring filtering, feeding the log viewer (HIL-388)
 * and live-tail (HIL-389) pages from the worker, off the master loop. Like the store reader it holds no
 * mutable state: it is bound to the log root and the store's stream classification, and each
 * {@see read()} does a fresh filesystem read (it reads the filesystem, not a `DbCollection`, so the
 * no-repository-service rule does not apply).
 *
 * Two independent scans share one line classifier: {@see LogReadQuery::ANCHOR_HEAD} walks forward from
 * the cursor a line at a time; {@see LogReadQuery::ANCHOR_TAIL} grows a byte window backward from the end
 * in {@see CHUNK_SIZE} steps until it holds one match more than the page was asked for, so large files are
 * never loaded whole for the common tail case. The extra match is what answers "is there an older page":
 * bytes before the page can be all non-matching under a filter, so only a found match proves one remains.
 * A query may cap that growth ({@see LogReadQuery::$maxWindowBytes}): a scan stopped by its ceiling has not
 * looked past it and answers "maybe" from the window's boundary instead (HIL-868).
 * Level detection is per line: every line of a stream {@see LogStoreReader::isErrorStream()} recognizes
 * is ERROR; elsewhere a recognized prefix (`[ERROR]`/`ERROR:` and the like, or the
 * `agentId|level|message` agent-pipe format under {@see Logger::AGENT_LOG_MARKER}) updates a running
 * level, and a line without one is a continuation that inherits it. The running level resets to
 * {@see Logger::LEVEL_INFO} unless the caller carries it over in {@see LogReadQuery::$inheritedLevel}
 * or a read opening on a continuation finds its entry head at most one {@see CHUNK_SIZE} step behind
 * the cut (HIL-1025).
 *
 * A forward read serves the live tail too (HIL-389), and a forward read by path is therefore always append-aware:
 * a trailing line with no newline yet is half-written, so it is neither returned nor counted into
 * {@see LogLinePage::$endCursor} — the next read picks it up whole once the writer has finished it. A rotated file
 * the log owner holds open ({@see LogHeldFile}) is read forward through its handle ({@see readHeld()}), and once
 * the owner has marked it final its trailing fragment is its last line (HIL-2565). A backward read is
 * append-aware only when the query says the file is still being written ({@see LogReadQuery::$stillWritten}):
 * read from the end of the file, it then leaves the half-written trailing line out and names the end of the last
 * whole line as its {@see LogLinePage::$endCursor}, the position a follower starts from; for a final file the
 * trailing fragment is its last line (HIL-2564).
 *
 * Each {@see read()} opens the file once and labels the page with the device and inode of what it opened
 * ({@see LogLinePage::$fileId}). A cursor is a byte offset into one file, and a rotation puts a new file under
 * the same name, so a query carrying the label of the file its cursor came from ({@see LogReadQuery::$fileId}) is
 * checked against the opened file before anything is read, and another file answers
 * {@see LogLinePage::replaced()} (HIL-2566). The label is as unique as the inode: a file system may give the
 * inode of a deleted file to a new one, so a label held past the deletion of its file could match a stranger. A
 * rotation ({@see LogRotator}) only renames the live file into staging, which keeps its inode taken. Carrying the
 * batch on ({@see LogBatchCarrier}) is another rename when the archive is on the same device, but to another
 * device it copies and deletes the staged file: the inode is then free soon after the rotation, and a label that
 * stays unread through a second rotation can be fooled by a new file. One rotation is enough when nothing is
 * written under the name until the staged file is gone, since the new live file appears with its first write.
 *
 * A missing/unreadable file, or a path escaping the log root via {@see realpath()} validation, yields
 * {@see LogLinePage::unavailable()} rather than a fatal. Every answer the reader gives about a file is
 * taken from the OS live rather than from this process's stat cache: the log file is written by the master
 * while this worker reads it, so the growth of a followed file would otherwise be invisible here (HIL-874).
 */
final class LogLineReader
{
    /**
     * Matches the `[YYYY-MM-DDTHH:MM:SS.mmmZ] ` UTC prefix a fresh log entry starts with.
     *
     * Public because the same prefix is what tells a fresh entry from a continuation for anyone
     * reading these files, not just for this scan: {@see LogRecentTailReader} takes the entry's text
     * apart after it (HIL-867). A second copy of the pattern would be a second answer to "what is an entry".
     */
    public const string TIMESTAMP_PREFIX_PATTERN = '/^\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\] /';

    /** Window growth step (bytes) for the backward tail scan and the anchor search. */
    private const int CHUNK_SIZE = 65536;

    /** Length of the fixed-width "[YYYY-MM-DDTHH:MM:SS.mmmZ] " prefix used by the anchor search. */
    private const int STAMP_PREFIX_BYTES = 27;

    /** Allow one second per MiB examined on an archive volume, including line classification. */
    private const int SCAN_FLOOR_BYTES_PER_SECOND = 1_048_576;

    /** Format of the timestamp {@see TIMESTAMP_PREFIX_PATTERN} matches, with milliseconds. */
    private const string TIMESTAMP_FORMAT = TimeConstants::ISO_UTC_MILLISECONDS_FORMAT;

    /** Bytes framing the stamp: the opening bracket, closing bracket and following space. */
    private const int TIMESTAMP_WRAPPER_BYTES = 3;

    /** Format printing a parsed timestamp back as unix milliseconds. */
    private const string UNIX_MILLISECONDS_FORMAT = 'Uv';

    /**
     * Recognized new-entry level prefixes, tested in order against the text after the `[timestamp] `.
     *
     * Covers both the `[LEVEL]` form (show-log-level mode) and the `LEVEL:` form (default mode); a
     * timestamped line matching none of these is a fresh INFO entry.
     *
     * @var array<string, string> Prefix → {@see Logger} `LEVEL_*` value
     */
    private const array LEVEL_PREFIXES = [
        '[' . Logger::LEVEL_ERROR . '] ' => Logger::LEVEL_ERROR,
        Logger::LEVEL_ERROR . ': ' => Logger::LEVEL_ERROR,
        '[' . Logger::LEVEL_WARNING . '] ' => Logger::LEVEL_WARNING,
        Logger::LEVEL_WARNING . ': ' => Logger::LEVEL_WARNING,
        '[' . Logger::LEVEL_DEBUG . '] ' => Logger::LEVEL_DEBUG,
        Logger::LEVEL_DEBUG . ': ' => Logger::LEVEL_DEBUG,
        '[' . Logger::LEVEL_INFO . '] ' => Logger::LEVEL_INFO,
    ];

    /**
     * @param ?string $logDirectory Log root holding the live `*.log` files and the archive subtree, or null when it could not be resolved
     * @param ?LogStoreReader $store Store reader naming which streams carry only errors, or null when none are known
     * @param ?Closure(string, float, Closure): mixed $longOperation Agent declaration around an extended file scan
     */
    public function __construct(
        private readonly ?string $logDirectory,
        private readonly ?LogStoreReader $store = null,
        private readonly ?Closure $longOperation = null,
    ) {
    }

    /**
     * Build a reader over the daemon log root (the directory of `DAEMON_LOG_FILE`).
     *
     * A missing env value yields a reader whose {@see read()} returns {@see LogLinePage::unavailable()},
     * mirroring {@see LogStoreReader::fromEnv()} rather than raising.
     *
     * @param ?Closure(string, float, Closure): mixed $longOperation Agent declaration around an extended file scan
     * @return self Reader bound to the configured log directory, or an unresolved reader
     */
    public static function fromEnv(?Closure $longOperation = null): self
    {
        $store = LogStoreReader::fromEnv();

        return new self($store->logDirectory(), $store, $longOperation);
    }

    /**
     * Read one page of lines from a log file under the log root.
     *
     * The file is opened once for both directions, and the label of what was opened — `"<dev>:<ino>"`, asked of
     * the handle ({@see openFileId()}) — is checked in that same opening before a byte is read: a query naming
     * another file ({@see LogReadQuery::$fileId}) gets {@see LogLinePage::replaced()}, since its cursor was
     * measured in a file a rotation has moved off the name. A page that was read carries the label, so the
     * cursor it gives can travel with it (HIL-2566).
     *
     * @param string $relativePath Path of the target file relative to the log root (e.g.
     *     `worker-1.log` or `archive/2026-03-23-19-01-20Z/worker-1.log`)
     * @param LogReadQuery $query Anchor, cursor, limit, filters and the label of the file the cursor belongs to
     *
     * @return LogLinePage Matched lines plus the adjacent-page cursor and the file's label,
     *     {@see LogLinePage::replaced()} when the query named another file than the one under the name, or
     *     {@see LogLinePage::unavailable()} when the file is missing/unreadable or the path escapes the log root
     */
    public function read(string $relativePath, LogReadQuery $query): LogLinePage
    {
        $path = $this->resolveReadablePath($relativePath);
        if ($path === null) {
            return LogLinePage::unavailable();
        }

        $limit = max(1, $query->limit);
        $errorStream = $this->store !== null && $this->store->isErrorStream(basename($relativePath));

        try {
            return FsPath::readWith($path, function ($handle) use ($query, $limit, $errorStream): LogLinePage {
                $fileId = self::openFileId($handle);
                if ($fileId === null) {
                    return LogLinePage::unavailable();
                }
                if ($query->fileId !== null && $query->fileId !== $fileId) {
                    return LogLinePage::replaced($fileId);
                }

                $page = $query->anchor === LogReadQuery::ANCHOR_TAIL
                    ? $this->readTail($handle, $query, $limit, $errorStream)
                    : $this->readHead($handle, $query, $limit, $errorStream);

                return $page->readable ? $page->withFileId($fileId) : $page;
            });
        } catch (FsException) {
            return LogLinePage::unavailable();
        }
    }

    /**
     * Size in bytes of a log file under the log root.
     *
     * The live tail needs both a starting position and a way to see the file grow, and the log root is
     * private to this reader — a caller reaching for `filesize()` itself would leave the traversal guard
     * of {@see resolveReadablePath()} standing aside (HIL-389).
     *
     * Measured by PATH on purpose, unlike the reads, which take the size of the file they hold open: the
     * follower has to see the file now under this name to notice a rotation (a size below its offset).
     *
     * @param string $relativePath Path of the target file relative to the log root
     *
     * @return ?int Size in bytes, or null when the path is unresolved, escapes the log root, or is not a readable file
     */
    public function size(string $relativePath): ?int
    {
        $path = $this->resolveReadablePath($relativePath);
        if ($path === null) {
            return null;
        }

        try {
            return FsPath::size($path);
        } catch (FsException) {
            return null;
        }
    }

    /**
     * Read the stamp that opens a new log entry, without its brackets.
     *
     * A line without this prefix is a continuation or output outside the logger. The viewer and
     * the anchor search use this same answer to decide whether a line starts an entry.
     *
     * @param string $text Line text as read from the file
     * @return ?string UTC ISO timestamp with milliseconds, or null when no valid stamp opens the line
     */
    public static function stampText(string $text): ?string
    {
        if (preg_match(self::TIMESTAMP_PREFIX_PATTERN, $text, $match) !== 1) {
            return null;
        }

        $stamp = substr($match[0], 1, -2);
        $parsed = DateTimeImmutable::createFromFormat(
            '!' . self::TIMESTAMP_FORMAT,
            $stamp,
            new DateTimeZone(TimeConstants::UTC_TIME_ZONE),
        );

        return $parsed !== false && $parsed->format(self::TIMESTAMP_FORMAT) === $stamp ? $stamp : null;
    }

    /**
     * Take the stamp and level prefix off an entry, leaving what it says.
     *
     * An unstamped line stays whole, including any text that resembles a level: it does not
     * start an entry. This is the one server-side answer to where display text begins.
     *
     * @param string $text Line text as read from the file
     * @return string Entry text, or the original unstamped line
     */
    public static function entryText(string $text): string
    {
        $stamp = self::stampText($text);
        if ($stamp === null) {
            return $text;
        }

        return self::textAfterLevel(substr($text, strlen($stamp) + self::TIMESTAMP_WRAPPER_BYTES));
    }

    /**
     * Read the stamp a line opens with as unix milliseconds.
     *
     * The stamp is explicit UTC, independent of the reading process's zone. Public for the reason
     * {@see TIMESTAMP_PREFIX_PATTERN} is: "when was this line written" has one answer, and both the
     * recent-failures reader ({@see LogRecentTailReader}) and the anchor search ({@see locate()}) ask it
     * (HIL-868).
     *
     * @param string $text Line text as read from the file
     *
     * @return ?int Unix milliseconds, or null when the line does not open with a stamp
     */
    public static function stampMilliseconds(string $text): ?int
    {
        $stamp = self::stampText($text);
        if ($stamp === null) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(
            '!' . self::TIMESTAMP_FORMAT,
            $stamp,
            new DateTimeZone(TimeConstants::UTC_TIME_ZONE),
        );

        return $parsed === false ? null : (int)$parsed->format(self::UNIX_MILLISECONDS_FORMAT);
    }

    /**
     * Take the level prefix off the text of an entry, leaving what the entry says (HIL-868).
     *
     * What counts as a prefix, in either form — `[WARNING] ` and `WARNING: ` — is the table the level of a line is
     * read off ({@see LEVEL_PREFIXES}), so a reader that shows the level on its own does not show it twice. Public
     * for the reason {@see TIMESTAMP_PREFIX_PATTERN} is: "where does the text of an entry begin" has one answer, and
     * the recent-failures reader ({@see LogRecentTailReader}) asks it.
     *
     * @param string $afterTimestamp Text following the `[timestamp] ` prefix
     *
     * @return string The same text without its level prefix, or unchanged when it opens with none
     */
    public static function textAfterLevel(string $afterTimestamp): string
    {
        foreach (array_keys(self::LEVEL_PREFIXES) as $prefix) {
            if (str_starts_with($afterTimestamp, $prefix)) {
                return substr($afterTimestamp, strlen($prefix));
            }
        }

        return $afterTimestamp;
    }

    /**
     * Find where in a log file the entry written at a given moment begins (HIL-868).
     *
     * Walks back from the end of the file one {@see CHUNK_SIZE} chunk at a time, newest line first, looking for
     * the last stamped line earlier than `$atMs`; the place is the stamped line right after it. The walk stops
     * at that boundary — nothing further back can move the answer — or at the start of the file, or once it
     * has gone `$maxWindowBytes` back. Each chunk is scanned once, so the search costs the distance to the
     * place rather than that distance squared, which over the megabytes an anchored read allows is the
     * difference between a click and a stall.
     *
     * A place is claimed only where it is proven. Past a boundary, the first line not earlier than the moment
     * is the place. With no boundary in reach, only a line stamped exactly `$atMs` is: a later one could be
     * the first line of a file that rotation started after the entry had left, or a line written long after
     * a place that lies beyond the ceiling, and opening the viewer there would claim a place that is not it.
     * Lines without a stamp — continuations, what PHP printed past the Logger — are stepped over, since
     * nothing orders them.
     *
     * @param string $relativePath Path of the target file relative to the log root
     * @param int $atMs Moment the entry was written, unix milliseconds
     * @param int $maxWindowBytes Furthest the search reads back from the end of the file, in bytes
     *
     * @return ?int Byte offset of the line the entry begins on, or null when the file is unreadable or outside
     *     the log root, every line is older than `$atMs`, or the place is not proven within the ceiling
     */
    public function locate(string $relativePath, int $atMs, int $maxWindowBytes): ?int
    {
        $path = $this->resolveReadablePath($relativePath);
        if ($path === null) {
            return null;
        }

        try {
            return FsPath::readWith($path, function ($handle) use ($atMs, $maxWindowBytes): ?int {
                $fileSize = self::openFileSize($handle);
                if ($fileSize === null || $fileSize === 0) {
                    return null;
                }

                $bytes = min($fileSize, max(1, $maxWindowBytes));
                return $this->scanWindow(
                    $bytes,
                    static fn (): ?int => self::locateInWindow($handle, $atMs, $fileSize, $fileSize - $bytes),
                );
            });
        } catch (FsException) {
            return null;
        }
    }

    /**
     * Find where the line that is being written now begins (HIL-2564).
     *
     * A followed position is always the start of a whole line: the raw size of a growing file may fall in the
     * middle of a line the writer has not finished, and a follower parked there would hand the rest of that line
     * out as a line of its own. The answer is the position just past the last newline in `[$floor, $end)`, found
     * walking back from `$end` one {@see CHUNK_SIZE} chunk at a time, each byte read once. `$end` is held to the
     * size of the file the search opens, and `$floor` to the range `[0, $end]`.
     *
     * @param string $relativePath Path of the target file relative to the log root
     * @param int $floor Earliest offset the search may inspect
     * @param int $end Exclusive end of the search
     *
     * @return ?int Byte offset where the line being written now begins, or null when the range holds no line end
     *     or the file is not readable
     */
    public function lastLineStart(string $relativePath, int $floor, int $end): ?int
    {
        $path = $this->resolveReadablePath($relativePath);
        if ($path === null) {
            return null;
        }

        try {
            return FsPath::readWith($path, fn ($handle): ?int => $this->lastLineStartOpen($handle, $floor, $end));
        } catch (FsException) {
            return null;
        }
    }

    /**
     * Take a log file in hand before a rotation renames it (HIL-2565).
     *
     * The open handle keeps reading the file the viewer was following after the rename moves it out of the log
     * root, so the lines written before the rotation can still be read to their end ({@see readHeld()}).
     *
     * @param string $relativePath Path of the target file relative to the log root
     *
     * @return ?LogHeldFile Held file, or null when the path is unresolved, escapes the log root, or cannot be opened
     */
    public function hold(string $relativePath): ?LogHeldFile
    {
        $path = $this->resolveReadablePath($relativePath);
        if ($path === null) {
            return null;
        }

        try {
            return new LogHeldFile($relativePath, FsPath::openForReading($path));
        } catch (FsException) {
            return null;
        }
    }

    /**
     * Read one page forward from the cursor through the handle a held file keeps open, whatever the query's anchor.
     *
     * The handle stays open: it belongs to the held file. A trailing fragment without a newline is a line only once
     * the file is final ({@see LogHeldFile::isFinal()}); until then it is left out, as a read by path leaves it.
     *
     * @param LogHeldFile $file Held file to read
     * @param LogReadQuery $query Cursor, limit, end and filters for this page
     *
     * @return LogLinePage Matched lines in file order plus the next forward cursor and the read's end position, or
     *     {@see LogLinePage::unavailable()} once the held file is closed
     */
    public function readHeld(LogHeldFile $file, LogReadQuery $query): LogLinePage
    {
        $handle = $file->handle();
        if ($handle === null) {
            return LogLinePage::unavailable();
        }

        $errorStream = $this->store !== null && $this->store->isErrorStream(basename($file->stream));

        return $this->readForward($handle, $query, max(1, $query->limit), $errorStream, $file->isFinal());
    }

    /**
     * Find where the line that is being written now begins in a held file, as {@see lastLineStart()} does by path.
     *
     * @param LogHeldFile $file Held file to search
     * @param int $floor Earliest offset the search may inspect
     * @param int $end Exclusive end of the search
     *
     * @return ?int Byte offset where the line being written now begins, or null when the range holds no line end
     *     or the held file is closed
     */
    public function lastLineStartHeld(LogHeldFile $file, int $floor, int $end): ?int
    {
        $handle = $file->handle();

        return $handle === null ? null : $this->lastLineStartOpen($handle, $floor, $end);
    }

    /**
     * Size in bytes of a held file, asked of its handle: the name it was held under may lead elsewhere by now.
     *
     * @param LogHeldFile $file Held file to measure
     *
     * @return ?int Size in bytes, or null when the held file is closed or its descriptor does not answer
     */
    public function heldSize(LogHeldFile $file): ?int
    {
        $handle = $file->handle();

        return $handle === null ? null : self::openFileSize($handle);
    }

    /**
     * @param resource $handle Open read handle, left open
     * @param int $floor Earliest offset the search may inspect
     * @param int $end Exclusive end of the search, held to the size of the open file
     *
     * @return ?int Byte offset just past the last newline in the range, or null when the range holds none or the
     *     descriptor does not answer
     */
    private function lastLineStartOpen($handle, int $floor, int $end): ?int
    {
        $fileSize = self::openFileSize($handle);
        if ($fileSize === null) {
            return null;
        }

        $searchEnd = max(0, min($end, $fileSize));
        $searchFloor = max(0, min($floor, $searchEnd));
        return $this->scanWindow(
            $searchEnd - $searchFloor,
            static fn (): ?int => self::wholeLinesEnd($handle, $searchFloor, $searchEnd),
        );
    }

    /**
     * @param resource $handle Open log stream
     * @param int $atMs Timestamp sought, in Unix milliseconds
     * @param int $end Measured end of the file
     * @param int $floor Earliest offset the search may inspect
     * @return ?int Proven start of the entry, or null when the window does not establish one
     */
    private static function locateInWindow($handle, int $atMs, int $end, int $floor): ?int
    {
        $fragment = '';
        $placeOffset = null;
        $placeStamp = null;
        $foundNewline = false;
        while ($end > $floor) {
            $start = max($floor, $end - self::CHUNK_SIZE);
            fseek($handle, $start);
            $chunk = fread($handle, $end - $start);
            if ($chunk === false) {
                return null;
            }

            if (!$foundNewline) {
                $lastNewline = strrpos($chunk, "\n");
                if ($lastNewline === false) {
                    $end = $start;
                    continue;
                }
                $chunk = substr($chunk, 0, $lastNewline + 1);
                $foundNewline = true;
            }
            $buffer = $chunk . $fragment;
            foreach (array_reverse(iterator_to_array(self::stampedLines($buffer, $start)), true) as $offset => $stamp) {
                if ($stamp < $atMs) {
                    return $placeOffset;
                }
                $placeOffset = $offset;
                $placeStamp = $stamp;
            }

            // Only the prefix of the split line can contribute to a stamp in the preceding chunk.
            $fragment = substr($buffer, 0, strcspn($buffer, "\n", 0, self::STAMP_PREFIX_BYTES));
            $end = $start;
        }
        return $placeStamp === $atMs ? $placeOffset : null;
    }

    /**
     * Walk back from `$end` one {@see CHUNK_SIZE} chunk at a time, reading each byte once, to the last newline.
     *
     * @param resource $handle Open log stream
     * @param int $floor Earliest offset the search may inspect
     * @param int $end Exclusive end of the search
     * @return ?int Offset just past the last newline in `[$floor, $end)`, or null when the range holds none
     */
    private static function wholeLinesEnd($handle, int $floor, int $end): ?int
    {
        while ($end > $floor) {
            $start = max($floor, $end - self::CHUNK_SIZE);
            fseek($handle, $start);
            $chunk = fread($handle, $end - $start);
            if ($chunk === false) {
                return null;
            }

            $lastNewline = strrpos($chunk, "\n");
            if ($lastNewline !== false) {
                return $start + $lastNewline + 1;
            }
            $end = $start;
        }

        return null;
    }

    /**
     * Validate that a relative path resolves to a readable file inside the log root.
     *
     * The traversal guard is `realpath()`-based: both the root and the candidate are canonicalized and
     * the candidate must sit under the root, defeating `..` escapes and symlinks pointing outside.
     *
     * The stat cache is dropped for the canonical path before anything is asked about the file (HIL-874).
     * PHP caches the OS answer per path and refreshes it only on calls that change the file from this same
     * process — but a daemon log file is appended to by the master, which harvests the line from the
     * worker's output ({@see WorkerServer}), so a worker that asked once is served its own first answer and
     * watches the file stand still while it grows. {@see size()} is where that is felt: the live tail
     * compares it against the follower's position each round, and a stale one holds the tail a tick or two
     * behind. A {@see read()} happens to escape it today only because opening the file drops the cache as a
     * side effect — an implementation detail of the engine, not a contract, so the flush sits on the entry
     * both public calls share rather than inside `size()` alone. Exactly one path is flushed, not the whole
     * cache: agents, the ORM and `Fs\Watch` share this process, and their cached answers are not ours to
     * pay with. The flush sits after the root check so a path that escaped the log root is refused without
     * a single extra stat.
     *
     * @param string $relativePath Path relative to the log root
     *
     * @return ?string Canonical absolute file path, or null when unresolved, outside the root or not a readable file
     */
    private function resolveReadablePath(string $relativePath): ?string
    {
        if ($this->logDirectory === null) {
            return null;
        }

        $realRoot = realpath($this->logDirectory);
        if ($realRoot === false) {
            return null;
        }

        $real = realpath($this->logDirectory . DIRECTORY_SEPARATOR . $relativePath);
        if ($real === false) {
            return null;
        }
        if (!str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
            return null;
        }

        clearstatcache(true, $real);
        if (!is_file($real) || !is_readable($real)) {
            return null;
        }

        return $real;
    }

    /**
     * Scan forward from the cursor, collecting up to `$limit` matched lines.
     *
     * A read by path is always append-aware: it stops before a trailing line that carries no newline, because the
     * writer is still appending it, and handing out half of it now would deliver the other half as a separate line on
     * the next read. Only a held file marked final hands such a fragment out as its last line ({@see readHeld()}).
     *
     * @param resource $handle Open read handle of the file, the one {@see read()} checked the label of
     * @param LogReadQuery $query Query providing the cursor, the inherited level and the filters
     * @param int $limit Positive page size
     * @param bool $errorStream Whether every line of the file carries the ERROR level
     *
     * @return LogLinePage Matched lines in file order plus the next forward cursor and the read's end position
     */
    private function readHead($handle, LogReadQuery $query, int $limit, bool $errorStream): LogLinePage
    {
        return $this->readForward($handle, $query, $limit, $errorStream, false);
    }

    /**
     * Scan forward from the cursor through an open handle, collecting up to `$limit` matched lines.
     *
     * @param resource $handle Open read handle, left open
     * @param LogReadQuery $query Query providing the cursor, the measured end, the inherited level and the filters
     * @param int $limit Positive page size
     * @param bool $errorStream Whether every line of the file carries the ERROR level
     * @param bool $finalTail Whether a trailing fragment without a newline is the file's last line rather than a line
     *     the writer is still appending
     *
     * @return LogLinePage Matched lines in file order plus the next forward cursor and the read's end position
     */
    private function readForward($handle, LogReadQuery $query, int $limit, bool $errorStream, bool $finalTail): LogLinePage
    {
        $fileSize = self::openFileSize($handle);
        if ($fileSize !== null && $query->headEnd !== null) {
            $fileSize = min($fileSize, $query->headEnd);
        }
        $start = max(0, $query->cursor ?? 0);
        $currentLevel = $errorStream ? Logger::LEVEL_ERROR : ($query->inheritedLevel ?? Logger::LEVEL_INFO);
        if ($fileSize === null || $start >= $fileSize) {
            return new LogLinePage(true, [], null, false, $start, $query->inheritedLevel);
        }
        $read = static function () use ($handle, $start, $query, $errorStream, $fileSize, $limit, $currentLevel, $finalTail): LogLinePage {
            fseek($handle, $start);

            $lines = [];
            $nextCursor = null;
            $hasMore = false;
            $endCursor = $start;
            $endLevel = $query->inheritedLevel;
            $first = true;
            while ($endCursor < $fileSize) {
                $raw = self::readCompleteLine($handle, $fileSize - $endCursor, $finalTail);
                if ($raw === null) {
                    break;
                }
                $text = rtrim($raw, "\r\n");
                if ($first) {
                    $first = false;
                    if ($start > 0
                        && $query->inheritedLevel === null
                        && !$errorStream
                        && self::isContinuation($text)
                    ) {
                        $currentLevel = self::entryLevelBefore($handle, $start) ?? Logger::LEVEL_INFO;
                    }
                }
                [$currentLevel, $isContinuation] = self::classify($text, $currentLevel, $errorStream);
                $endCursor += strlen($raw);
                $endLevel = $currentLevel;
                if (self::passesFilter($text, $currentLevel, $query)) {
                    $lines[] = new LogLine($text, $currentLevel, $isContinuation);
                    if (count($lines) === $limit) {
                        $hasMore = $endCursor < $fileSize;
                        $nextCursor = $hasMore ? $endCursor : null;
                        break;
                    }
                }
            }

            return new LogLinePage(true, $lines, $nextCursor, $hasMore, $endCursor, $endLevel);
        };

        return $this->scanWindow($fileSize - $start, $read);
    }

    /**
     * @param resource $handle Open log stream at the next line
     * @param int $remaining Bytes left before the measured end
     * @param bool $finalTail Whether a trailing fragment without a newline is the file's last line
     * @return ?string Complete line including its newline, the trailing fragment of a final file, or null at a partial
     *     line or EOF
     */
    private static function readCompleteLine($handle, int $remaining, bool $finalTail): ?string
    {
        $line = '';
        while ($remaining > 0) {
            $chunk = fgets($handle, min($remaining, self::CHUNK_SIZE) + 1);
            if ($chunk === false) {
                break;
            }
            $line .= $chunk;
            if (str_ends_with($chunk, "\n")) {
                return $line;
            }
            $remaining -= strlen($chunk);
        }
        if ($finalTail && $line !== '') {
            return $line;
        }
        return null;
    }

    /**
     * Grow a window backward from the cursor until it holds more than `$limit` matches (or reaches the start).
     *
     * One match beyond the page is what {@see tailPageFromMatches()} reads the "older page remains" answer off,
     * so the window keeps growing past a full page until either that match turns up or the file runs out on the left.
     * A third reason to stop is the query's {@see LogReadQuery::$maxWindowBytes}, and it sits beside the other two
     * rather than replacing either (HIL-868): a window that holds the extra match still answers by it, and only a
     * window that reaches the ceiling without one answers from its boundary ({@see tailPageAtCeiling()}).
     *
     * A file still being written ({@see LogReadQuery::$stillWritten}) and read from its end is first cut back to
     * the end of its last whole line, and that end is the page's {@see LogLinePage::$endCursor} (HIL-2564). One
     * byte, the last, is read first: when it is a newline there is no search. Otherwise the search walks back to
     * the last newline one {@see CHUNK_SIZE} chunk at a time, reading each byte once, and stays under the query's
     * ceiling: a file with no newline in reach is a single unfinished line, or nothing whole under the ceiling.
     *
     * @param resource $handle Open read handle of the file, the one {@see read()} checked the label of
     * @param LogReadQuery $query Query providing the cursor, the filters and whether the file is still being written
     * @param int $limit Positive page size
     * @param bool $errorStream Whether every line of the file carries the ERROR level
     *
     * @return LogLinePage The last `$limit` matched lines in file order plus the next backward cursor, and the end
     *     of the last whole line for a file still being written read from its end
     */
    private function readTail($handle, LogReadQuery $query, int $limit, bool $errorStream): LogLinePage
    {
        $fileSize = self::openFileSize($handle);
        if ($fileSize === null) {
            return LogLinePage::unavailable();
        }

        $end = $query->cursor ?? $fileSize;
        $end = max(0, min($end, $fileSize));
        $tracksEnd = $query->stillWritten && $end === $fileSize;
        if ($tracksEnd && $end > 0) {
            fseek($handle, $end - 1);
            if (fread($handle, 1) !== "\n") {
                $floor = $query->maxWindowBytes === null ? 0 : max(0, $fileSize - $query->maxWindowBytes);
                // A line being written is short as a rule, so its end is looked for in one chunk first,
                // undeclared like the first window; only a longer one makes the search a scan of its own,
                // allowed time for all of it.
                $recentFloor = max($floor, $fileSize - self::CHUNK_SIZE);
                $whole = self::wholeLinesEnd($handle, $recentFloor, $fileSize) ?? $this->scanWindow(
                    $fileSize - $floor,
                    static fn (): ?int => self::wholeLinesEnd($handle, $floor, $recentFloor),
                );
                if ($whole === null && $floor > 0) {
                    return new LogLinePage(true, [], null, false, null);
                }
                $end = $whole ?? 0;
            }
        }
        $endCursor = $tracksEnd ? $end : null;
        if ($end === 0) {
            return new LogLinePage(true, [], null, false, $endCursor);
        }

        $ceiling = $query->maxWindowBytes === null ? $end : min($end, max(1, $query->maxWindowBytes));
        $windowSize = 0;
        while (true) {
            $windowSize = min($ceiling, $windowSize + self::CHUNK_SIZE);
            $windowStart = $end - $windowSize;
            $page = $this->scanWindow(
                $windowSize,
                static fn (): ?LogLinePage => self::tailWindow(
                    $handle,
                    $query,
                    $limit,
                    $errorStream,
                    $windowStart,
                    $windowSize,
                    $ceiling,
                    $endCursor,
                ),
            );
            if ($page !== null) {
                return $page;
            }
        }
    }

    /**
     * @template T of LogLinePage|int|null
     * @param int $bytes Bytes this pass can inspect
     * @param Closure(): T $read One scan within the measured byte budget
     * @return T Outcome of the scan
     */
    private function scanWindow(int $bytes, Closure $read): LogLinePage|int|null
    {
        // The small backward windows together read at most 8.5 MiB before the first declaration.
        // Each wider pass rereads the overlap, so its allowance covers the complete window.
        // The search for the end of the last whole line never declares its first chunk. The rest comes here with
        // the whole search range as its size, so it is declared only when that range is above 1 MiB.
        if ($this->longOperation === null || $bytes <= self::SCAN_FLOOR_BYTES_PER_SECOND) {
            return $read();
        }

        return ($this->longOperation)('scan log file', ceil($bytes / self::SCAN_FLOOR_BYTES_PER_SECOND), $read);
    }

    /**
     * @param resource $handle Open log stream
     * @param LogReadQuery $query Filters and byte ceiling for this request
     * @param int $limit Number of matching lines requested
     * @param bool $errorStream Whether every line has the error level
     * @param int $windowStart Offset of the first byte in this pass
     * @param int $windowSize Number of bytes in this pass, including overlap with preceding passes
     * @param int $ceiling Largest window this request permits
     * @param ?int $endCursor End of the last whole line to report, or null when this read does not track one
     * @return ?LogLinePage Completed page, or null to continue growing the window
     */
    private static function tailWindow(
        $handle,
        LogReadQuery $query,
        int $limit,
        bool $errorStream,
        int $windowStart,
        int $windowSize,
        int $ceiling,
        ?int $endCursor,
    ): ?LogLinePage {
        fseek($handle, $windowStart);
        $buffer = fread($handle, $windowSize);
        if ($buffer === false) {
            return LogLinePage::unavailable();
        }

        $startLevel = $errorStream ? Logger::LEVEL_ERROR : Logger::LEVEL_INFO;
        if (!$errorStream && $windowStart > 0 && $query->maxWindowBytes === null) {
            $firstNewline = strpos($buffer, "\n");
            $firstWholePosition = $firstNewline === false ? strlen($buffer) : $firstNewline + 1;
            if ($firstWholePosition < strlen($buffer)) {
                $nextNewline = strpos($buffer, "\n", $firstWholePosition);
                $firstWholeEnd = $nextNewline === false ? strlen($buffer) : $nextNewline + 1;
                $firstWholeText = rtrim(
                    substr($buffer, $firstWholePosition, $firstWholeEnd - $firstWholePosition),
                    "\r\n",
                );
                if (self::isContinuation($firstWholeText)) {
                    $startLevel = self::entryLevelBefore(
                        $handle,
                        $windowStart + $firstWholePosition,
                    ) ?? Logger::LEVEL_INFO;
                }
            }
        }
        $matches = self::matchWindow(
            $buffer,
            $windowStart,
            $windowStart > 0,
            $query,
            $startLevel,
            $errorStream,
        );
        if (count($matches) > $limit || $windowStart === 0) {
            return self::tailPageFromMatches($matches, $limit, $endCursor);
        }
        if ($windowSize === $ceiling) {
            return self::tailPageAtCeiling($matches, $buffer, $windowStart, $endCursor);
        }

        return null;
    }

    /**
     * Size of the file a read holds open, asked of the handle rather than the path.
     *
     * A rotation renames the live file while a read is under way; the handle still names the file the
     * read started on, and its size is the one the offsets inside that read are measured against.
     *
     * @param resource $handle Open read handle
     *
     * @return ?int Size in bytes, or null when the descriptor does not answer
     */
    private static function openFileSize($handle): ?int
    {
        $stat = fstat($handle);

        return $stat === false ? null : $stat['size'];
    }

    /**
     * Label of the file a read holds open — its device and inode — asked of the handle rather than the path.
     *
     * The same rename that keeps {@see openFileSize()} honest is what this label tells apart: after a rotation
     * the name leads to a new file with a new inode, while the handle a read holds still names the one it opened.
     *
     * @param resource $handle Open read handle
     *
     * @return ?string Label `"<dev>:<ino>"`, or null when the descriptor does not answer
     */
    private static function openFileId($handle): ?string
    {
        $stat = fstat($handle);

        return $stat === false ? null : $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Find the level of the last entry head before a read cut, looking back one chunk at most.
     *
     * @param resource $handle Open read handle whose position is restored before returning
     * @param int $offset Byte offset of the continuation the caller is about to classify
     *
     * @return ?string Level of the last entry head in reach, or null when the chunk carries none
     */
    private static function entryLevelBefore($handle, int $offset): ?string
    {
        $returnPosition = ftell($handle);
        if ($returnPosition === false) {
            return null;
        }

        try {
            $start = max(0, $offset - self::CHUNK_SIZE);
            fseek($handle, $start);
            $buffer = fread($handle, $offset - $start);
            if ($buffer === false) {
                return null;
            }

            $length = strlen($buffer);
            $position = 0;
            if ($start > 0) {
                $firstNewline = strpos($buffer, "\n");
                $position = $firstNewline === false ? $length : $firstNewline + 1;
            }

            $currentLevel = Logger::LEVEL_INFO;
            $entryLevel = null;
            while ($position < $length) {
                $newline = strpos($buffer, "\n", $position);
                $lineEnd = $newline === false ? $length : $newline + 1;
                $text = rtrim(substr($buffer, $position, $lineEnd - $position), "\r\n");
                [$currentLevel, $isContinuation] = self::classify($text, $currentLevel, false);
                if (!$isContinuation) {
                    $entryLevel = $currentLevel;
                }
                $position = $lineEnd;
            }

            return $entryLevel;
        } finally {
            fseek($handle, $returnPosition);
        }
    }

    /**
     * Classify and filter every complete line in a backward window, tracking level forward.
     *
     * @param string $buffer Raw bytes of the window `[$windowStart, $end)`
     * @param int $windowStart Absolute byte offset the buffer begins at
     * @param bool $dropPartialHead Whether to discard the first line (a fragment when the window does not start at BOF)
     * @param LogReadQuery $query Query providing the filters
     * @param string $startLevel Running level before the first whole line in the window
     * @param bool $errorStream Whether every line of the file carries the ERROR level
     *
     * @return list<array{offset: int, line: LogLine}> Matched lines with their absolute start offsets, in file order
     */
    private static function matchWindow(
        string $buffer,
        int $windowStart,
        bool $dropPartialHead,
        LogReadQuery $query,
        string $startLevel,
        bool $errorStream,
    ): array {
        $matches = [];
        $currentLevel = $startLevel;
        $length = strlen($buffer);
        $position = 0;
        $first = true;
        while ($position < $length) {
            $newline = strpos($buffer, "\n", $position);
            $lineEnd = $newline === false ? $length : $newline + 1;
            $text = rtrim(substr($buffer, $position, $lineEnd - $position), "\r\n");
            $offset = $windowStart + $position;
            $position = $lineEnd;

            if ($first) {
                $first = false;
                if ($dropPartialHead) {
                    continue;
                }
            }

            [$currentLevel, $isContinuation] = self::classify($text, $currentLevel, $errorStream);
            if (self::passesFilter($text, $currentLevel, $query)) {
                $matches[] = ['offset' => $offset, 'line' => new LogLine($text, $currentLevel, $isContinuation)];
            }
        }

        return $matches;
    }

    /**
     * Take the last `$limit` matches as a tail page, deriving the backward cursor from the earliest kept line.
     *
     * @param list<array{offset: int, line: LogLine}> $matches Matched lines with offsets, in file order
     * @param int $limit Positive page size
     * @param ?int $endCursor End of the last whole line to report, or null when this read does not track one
     *
     * @return LogLinePage Last `$limit` lines in file order; cursor is the earliest kept line's offset when an older MATCH remains
     */
    private static function tailPageFromMatches(array $matches, int $limit, ?int $endCursor): LogLinePage
    {
        $kept = count($matches) > $limit ? array_slice($matches, -$limit) : $matches;
        if ($kept === []) {
            return new LogLinePage(true, [], null, false, $endCursor);
        }

        $earliestOffset = $kept[0]['offset'];
        $lines = array_map(static fn (array $match): LogLine => $match['line'], $kept);
        $hasMore = count($matches) > $limit;

        return new LogLinePage(true, $lines, $hasMore ? $earliestOffset : null, $hasMore, $endCursor);
    }

    /**
     * Take every match of a window its ceiling stopped, handing the window's own boundary back as the cursor.
     *
     * A window stopped by {@see LogReadQuery::$maxWindowBytes} did not look past its left edge, so it cannot say
     * whether an older match remains; the honest answer is "there may be — read on from here" (HIL-868). The
     * boundary is the start of the first line the window read whole: {@see matchWindow()} dropped the fragment
     * in front of it, and a cursor at the raw edge would hand the next page that line cut in two. A window
     * holding no whole line at all — one line longer than the ceiling — gives its raw edge instead, so a caller
     * paging on still moves back rather than being handed the page it already has.
     *
     * @param list<array{offset: int, line: LogLine}> $matches Matched lines with offsets, in file order, no more than the page holds
     * @param string $buffer Raw bytes of the window
     * @param int $windowStart Absolute byte offset the buffer begins at, above zero
     * @param ?int $endCursor End of the last whole line to report, or null when this read does not track one
     *
     * @return LogLinePage Every match in file order, flagged as possibly preceded by older ones before the boundary
     */
    private static function tailPageAtCeiling(array $matches, string $buffer, int $windowStart, ?int $endCursor): LogLinePage
    {
        $firstNewline = strpos($buffer, "\n");
        $firstWholeLine = $firstNewline === false ? null : $windowStart + $firstNewline + 1;
        $boundary = $firstWholeLine === null || $firstWholeLine === $windowStart + strlen($buffer) ? $windowStart : $firstWholeLine;
        $lines = array_map(static fn (array $match): LogLine => $match['line'], $matches);

        return new LogLinePage(true, $lines, $boundary, true, $endCursor);
    }

    /**
     * Walk the whole stamped lines of a backward window, yielding where each begins and when it was written.
     *
     * The first line is skipped when the window does not start at the beginning of the file: it is a fragment,
     * and its stamp — if the cut happened to leave one — would belong to a line this window never saw whole.
     *
     * @param string $buffer Raw bytes of the window
     * @param int $windowStart Absolute byte offset the buffer begins at
     *
     * @return Generator<int, int> Absolute line offset → unix milliseconds of its stamp, in file order
     */
    private static function stampedLines(string $buffer, int $windowStart): Generator
    {
        $length = strlen($buffer);
        $position = 0;
        if ($windowStart > 0) {
            $firstNewline = strpos($buffer, "\n");
            $position = $firstNewline === false ? $length : $firstNewline + 1;
        }

        while ($position < $length) {
            $newline = strpos($buffer, "\n", $position);
            $lineEnd = $newline === false ? $length : $newline + 1;
            $stamp = self::stampMilliseconds(substr($buffer, $position, $lineEnd - $position));
            if ($stamp !== null) {
                yield $windowStart + $position => $stamp;
            }
            $position = $lineEnd;
        }
    }

    /**
     * Classify one line's level and continuation flag, advancing the running level.
     *
     * @param string $text Line text without the trailing newline
     * @param string $currentLevel Running level inherited from the preceding line
     * @param bool $errorStream Whether every line of the file carries the ERROR level
     *
     * @return array{0: string, 1: bool} New running level and whether the line is a continuation
     */
    private static function classify(string $text, string $currentLevel, bool $errorStream): array
    {
        if (str_starts_with($text, Logger::AGENT_LOG_MARKER)) {
            return [$errorStream ? Logger::LEVEL_ERROR : self::detectAgentLevel($text, $currentLevel), false];
        }
        $stamp = self::stampText($text);
        if ($stamp !== null) {
            return [
                $errorStream
                    ? Logger::LEVEL_ERROR
                    : self::detectEntryLevel(substr($text, strlen($stamp) + self::TIMESTAMP_WRAPPER_BYTES)),
                false,
            ];
        }

        return [$errorStream ? Logger::LEVEL_ERROR : $currentLevel, true];
    }

    /**
     * @param string $text Line text without the trailing newline
     *
     * @return bool Whether the line carries no entry head of its own
     */
    private static function isContinuation(string $text): bool
    {
        return !str_starts_with($text, Logger::AGENT_LOG_MARKER)
            && self::stampText($text) === null;
    }

    /**
     * Detect the level of a timestamped entry from its prefix, defaulting to INFO.
     *
     * @param string $afterTimestamp Text following the `[timestamp] ` prefix
     *
     * @return string One of the {@see Logger} `LEVEL_*` constants
     */
    private static function detectEntryLevel(string $afterTimestamp): string
    {
        foreach (self::LEVEL_PREFIXES as $prefix => $level) {
            if (str_starts_with($afterTimestamp, $prefix)) {
                return $level;
            }
        }

        return Logger::LEVEL_INFO;
    }

    /**
     * Detect the level from the `agentId|level|message` agent-pipe format.
     *
     * @param string $text Line beginning with {@see Logger::AGENT_LOG_MARKER}
     * @param string $currentLevel Running level to fall back on when the field is missing or unrecognized
     *
     * @return string One of the {@see Logger} `LEVEL_*` constants
     */
    private static function detectAgentLevel(string $text, string $currentLevel): string
    {
        $fields = explode(
            Logger::AGENT_LOG_FIELD_SEPARATOR,
            substr($text, strlen(Logger::AGENT_LOG_MARKER)),
            Logger::AGENT_LOG_FIELDS_COUNT,
        );
        if (count($fields) < Logger::AGENT_LOG_FIELDS_COUNT) {
            return $currentLevel;
        }

        return self::isKnownLevel($fields[1]) ? $fields[1] : $currentLevel;
    }

    /**
     * Whether a line passes the query's level and substring filters.
     *
     * @param string $text Line text
     * @param string $level Detected level of the line
     * @param LogReadQuery $query Query providing the optional filters
     *
     * @return bool True when the line matches both active filters
     */
    private static function passesFilter(string $text, string $level, LogReadQuery $query): bool
    {
        if ($query->levelFilter !== null && $level !== $query->levelFilter) {
            return false;
        }
        if ($query->substring !== null && $query->substring !== '' && !str_contains($text, $query->substring)) {
            return false;
        }

        return true;
    }

    /**
     * Whether a value is one of the recognized {@see Logger} `LEVEL_*` constants.
     *
     * Public because a caller asking for a filtered read must be able to refuse a level this
     * reader would never match, and the answer is the reader's own: a second list elsewhere
     * would drift into rejecting a level the filter still recognizes.
     *
     * @param string $level Candidate level token
     *
     * @return bool True when the token is a known level
     */
    public static function isKnownLevel(string $level): bool
    {
        return in_array($level, [Logger::LEVEL_INFO, Logger::LEVEL_ERROR, Logger::LEVEL_WARNING, Logger::LEVEL_DEBUG], true);
    }
}
