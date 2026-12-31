<?php

declare(strict_types=1);

namespace Hilos\Fs;

use Closure;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\Exception\DirectoryCreateException;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileAlreadyExistsException;
use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FilePermissionException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;

/**
 * Context-free file primitives addressed by absolute path.
 *
 * This is the only place in `framework/backend` that turns a failing file
 * primitive into a typed `Fs/Exception/*`: every suppression here carries its
 * marker, and the next line raises the exception. Callers use the primitive and
 * catch the exception — they never suppress a failing write themselves. A
 * deliberate degrade or a teardown step (class D of the error-suppression rule)
 * is not covered by this layer and stays marked at its own call site.
 *
 * Static because a path primitive has no state, and the named-directory registry
 * behind {@see FsContext} cannot address paths that are not registered in
 * it (backup scopes, per-pid work directories).
 */
final class FsPath
{
    private const int FILE_TYPE_MASK = 0170000;
    private const int REGULAR_FILE_TYPE = 0100000;
    private const int PRIVATE_TEMP_FILE_MODE = 0600;

    /**
     * @param string $path Absolute file path
     * @return string File contents
     *
     * @throws FileNotFoundException If the file does not exist
     * @throws FileReadException If the file exists but cannot be read
     */
    public static function read(string $path): string
    {
        if (!is_file($path)) {
            throw new FileNotFoundException("File not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new FileReadException("Cannot read file: {$path}");
        }

        return $content;
    }

    /**
     * Read the file line by line, holding no more than one line at a time.
     *
     * The pair of {@see read()} for a file too large to bring into memory: the
     * handle is opened and closed here, and the caller sees only strings. Each
     * line is yielded exactly as `fgets()` returned it, trailing line ending
     * included, because what the text means belongs to the reader.
     *
     * A generator body does not run until the first iteration, so both exceptions
     * below arrive on the `foreach`, not on the call that creates it — the caller
     * puts the `foreach` inside its `try`, not the assignment.
     *
     * @param string $path Absolute file path
     * @return iterable<int, string> File lines in file order, each with its trailing line ending
     *
     * @throws FileNotFoundException If the file does not exist
     * @throws FileReadException If the file cannot be opened, or the stream breaks before its end
     */
    public static function readLines(string $path): iterable
    {
        if (!is_file($path)) {
            throw new FileNotFoundException("File not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new FileReadException("Cannot read file: {$path}");
        }

        try {
            while (($line = fgets($handle)) !== false) {
                yield $line;
            }
            if (!feof($handle)) {
                throw new FileReadException("Cannot read file to its end: {$path}");
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Open the file for reading, hand the open handle to the reader for the length of the read, and close it here.
     *
     * The primitive for a read that jumps inside one file — a head, a tail, a search
     * for an offset — where {@see readLines()} serves only a sequential pass. The
     * handle is the seam's: the reader seeks and reads it with descriptor primitives
     * (`fseek`, `fread`, `fgets`, `fstat`) and never closes it; the `finally` below
     * closes it whether the reader returns or throws. An exception the reader raises
     * passes through unchanged. The file stays pinned for the whole read, so a rename
     * of the path in between (a rotation) does not change what is read — ask
     * `fstat()` of the handle for the size of what is being read, not the path.
     *
     * @template T
     *
     * @param string $path Absolute file path
     * @param callable(resource): T $reader Reads the open handle and returns the result of the read
     * @return T Whatever the reader returned
     *
     * @throws FileNotFoundException If the file does not exist
     * @throws FileReadException If the file exists but cannot be opened
     */
    public static function readWith(string $path, callable $reader): mixed
    {
        $handle = self::openForReading($path);
        try {
            return $reader($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Open the file for reading and hand the open handle to the caller, who owns it and closes it with `fclose()`.
     *
     * The primitive for a file that has to stay open past one call — a rotated log a viewer has not read to its end
     * yet (HIL-2565). The handle pins the inode, not the name: a rename of the path and an unlink of it leave what
     * the handle reads unchanged, and the file's bytes stay on disk until the handle is closed. A read that ends
     * inside one call takes {@see readWith()} instead, which closes the handle itself.
     *
     * @param string $path Absolute file path
     * @return resource Read handle (`rb`) on the file, owned by the caller
     *
     * @throws FileNotFoundException If the file does not exist
     * @throws FileReadException If the file exists but cannot be opened
     */
    public static function openForReading(string $path)
    {
        if (!is_file($path)) {
            throw new FileNotFoundException("File not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new FileReadException("Cannot read file: {$path}");
        }

        return $handle;
    }

    /**
     * Overwrite the file with the payload, creating it when absent.
     *
     * @param string $path Absolute file path
     * @param string $data Binary payload
     *
     * @throws FileWriteException If the write fails
     */
    public static function write(string $path, string $data): void
    {
        // warning-suppressed: false becomes FileWriteException on the next line
        if (@file_put_contents($path, $data) === false) {
            throw new FileWriteException("Cannot write file: {$path}");
        }
    }

    /**
     * Replaces a reserved range without truncating or extending an existing private staging file.
     *
     * @param string $path Existing staging file
     * @param int $offset Byte offset of the reserved range
     * @param string $data Replacement bytes
     * @throws FileWriteException When the range is outside the file or cannot be written completely
     */
    public static function writeAt(string $path, int $offset, string $data): void
    {
        // warning-suppressed: false becomes FileWriteException below
        $handle = @fopen($path, 'r+b');
        if ($handle === false) {
            throw new FileWriteException("Cannot open staging file: {$path}");
        }
        try {
            $stat = fstat($handle);
            if ($offset < 0 || $stat === false || $offset > $stat['size'] - strlen($data) || fseek($handle, $offset) !== 0) {
                throw new FileWriteException("Invalid staging range: {$path}");
            }
            // warning-suppressed: a short write becomes FileWriteException below
            if (@fwrite($handle, $data) !== strlen($data)) {
                throw new FileWriteException("Cannot replace staging range: {$path}");
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Create the file with the payload only when no file is there yet, and say which happened.
     *
     * The first write of a file that the filesystem itself decides — the marker of a cluster
     * directory ({@see ClusterDirectoryMarker}), which several nodes may try to write at once.
     * The file is opened with O_CREAT|O_EXCL: of two callers creating it, the second is told the
     * file is already there, and nothing is ever overwritten — on a local disk and on NFS v3 and
     * later alike. That is the difference from {@see write()}, which overwrites, and from
     * {@see publish()}, whose rename overwrites too.
     *
     * A caller that lost may read the file before the winner has finished writing it, so the
     * reader has to tell an incomplete file from a whole one. The payload is flushed and fsynced
     * best-effort, as {@see publish()} does: a failing fsync is a durability question, not a
     * reason to give up a written file. A payload that cannot be written whole leaves no file.
     *
     * @param string $path Absolute file path
     * @param string $data Binary payload
     * @return bool True when this call created the file; false when a file was already there, untouched
     *
     * @throws FileWriteException If the file is absent and cannot be created, or the payload cannot be written whole
     */
    public static function createExclusive(string $path, string $data): bool
    {
        // warning-suppressed: false is told apart on the next lines - a file already there or FileWriteException
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            if (is_file($path)) {
                return false;
            }

            throw new FileWriteException("Cannot create file: {$path}");
        }

        // warning-suppressed: a short count becomes FileWriteException on the next lines
        if (@fwrite($handle, $data) !== strlen($data)) {
            // warning-suppressed: the handle is dropped either way, the failed write is what the caller is told
            @fclose($handle);
            try {
                self::delete($path);
            } catch (FileDeleteException) {
                // best-effort cleanup: the write failure is what the caller is told about
            }

            throw new FileWriteException("Cannot write file: {$path}");
        }

        // warning-suppressed: a failed flush leaves the durability best-effort, the file is written
        @fflush($handle);
        // warning-suppressed: a failed fsync leaves the durability best-effort, the file is written
        @fsync($handle);
        // warning-suppressed: the handle is dropped either way, nothing reads it after this line
        @fclose($handle);

        return true;
    }

    /**
     * @param string $path Absolute file path
     * @param string $data Binary payload to append
     *
     * @throws FileWriteException If the append fails
     */
    public static function append(string $path, string $data): void
    {
        // warning-suppressed: false becomes FileWriteException on the next line
        if (@file_put_contents($path, $data, FILE_APPEND) === false) {
            throw new FileWriteException("Cannot append to file: {$path}");
        }
    }

    /**
     * Hold a blocking advisory lock for the callback, then close its private handle to release it.
     * The lock file is created if absent, never truncated, and retained so all callers lock the same inode.
     * An existing file may be opened read-only for locking; only creation requires a writable parent.
     * The callback receives no handle; its return value and exceptions pass through.
     *
     * @template T
     *
     * @param string $lockPath Absolute lock file path, in an existing directory
     * @param bool $exclusive True for an exclusive lock, false for a shared lock
     * @param callable(): T $callback Work performed while the lock is held
     * @return T Whatever the callback returned
     *
     * @throws FileWriteException If the lock file cannot be opened, locked, or closed
     */
    public static function withLock(string $lockPath, bool $exclusive, callable $callback): mixed
    {
        // warning-suppressed: failed write-open falls back to a read-only descriptor
        $handle = @fopen($lockPath, 'c');
        $readOnly = $handle === false;
        if ($readOnly) {
            // warning-suppressed: false becomes FileWriteException below
            $handle = @fopen($lockPath, 'rb');
        }
        if ($handle === false) {
            throw new FileWriteException("Cannot open lock file: {$lockPath}");
        }

        try {
            if ($readOnly) {
                // warning-suppressed: failed descriptor inspection becomes FileWriteException below
                $stat = @fstat($handle);
                if ($stat === false || ($stat['mode'] & self::FILE_TYPE_MASK) !== self::REGULAR_FILE_TYPE) {
                    throw new FileWriteException("Cannot open lock file: {$lockPath}");
                }
            }

            // warning-suppressed: false becomes FileWriteException on the next line
            if (!@flock($handle, $exclusive ? LOCK_EX : LOCK_SH)) {
                throw new FileWriteException("Cannot lock file: {$lockPath}");
            }

            return $callback();
        } finally {
            // warning-suppressed: false becomes FileWriteException on the next line
            if (!@fclose($handle)) {
                throw new FileWriteException("Cannot close lock file: {$lockPath}");
            }
        }
    }

    /**
     * Run the callback under an exclusive advisory lock when no other descriptor holds it; never wait.
     *
     * One attempt, no sleep: a lock another descriptor holds is an ordinary answer, not a failure, and
     * the callback does not run. A caller that may wait repeats the attempt itself, in a process where
     * a pause is allowed. The lock belongs to a private descriptor opened here and closed in `finally`
     * on every outcome, so the kernel also releases it when the process dies. The descriptor is
     * close-on-exec: a child the callback starts does not inherit it and cannot outlive the lock.
     * The lock file is created if absent, never truncated, and retained so all holders lock the same inode.
     *
     * @template T
     * @template H
     *
     * @param string $lockPath Absolute lock file path, in an existing writable directory
     * @param callable(): T $callback Work performed while the lock is held
     * @param H $whenHeld Answer when another descriptor holds the lock and the callback did not run
     * @return T|H Whatever the callback returned, or the held answer
     *
     * @throws FileWriteException If the lock file cannot be opened or closed, or the lock fails for a reason other than a holder
     */
    public static function withExclusiveLockIfFree(string $lockPath, callable $callback, mixed $whenHeld): mixed
    {
        // warning-suppressed: false becomes FileWriteException on the next line
        $handle = @fopen($lockPath, 'ce');
        if ($handle === false) {
            throw new FileWriteException("Cannot open lock file: {$lockPath}");
        }

        try {
            $held = 0;
            // warning-suppressed: false becomes FileWriteException below unless another holder is reported
            if (!@flock($handle, LOCK_EX | LOCK_NB, $held)) {
                if ($held === 1) {
                    return $whenHeld;
                }
                throw new FileWriteException("Cannot lock file: {$lockPath}");
            }

            return $callback();
        } finally {
            // warning-suppressed: false becomes FileWriteException on the next line
            if (!@fclose($handle)) {
                throw new FileWriteException("Cannot close lock file: {$lockPath}");
            }
        }
    }

    /**
     * @param string $sourcePath Absolute source path
     * @param string $targetPath Absolute target path
     *
     * @throws FileMoveException If the rename fails
     */
    public static function move(string $sourcePath, string $targetPath): void
    {
        // warning-suppressed: false becomes FileMoveException on the next line
        if (!@rename($sourcePath, $targetPath)) {
            throw new FileMoveException("Cannot move {$sourcePath} to {$targetPath}");
        }
    }

    /**
     * Copy a file, overwriting whatever is at the target.
     *
     * The primitive next to {@see move()} for the case a rename cannot serve: a target on another
     * device. Overwriting is deliberate — a caller repeating a copy that was interrupted has to be
     * able to write the whole file again over the part of it that arrived.
     *
     * @param string $sourcePath Absolute source path
     * @param string $targetPath Absolute target path
     *
     * @throws FileWriteException If the copy fails
     */
    public static function copy(string $sourcePath, string $targetPath): void
    {
        // warning-suppressed: false becomes FileWriteException on the next line
        if (!@copy($sourcePath, $targetPath)) {
            throw new FileWriteException("Cannot copy {$sourcePath} to {$targetPath}");
        }
    }

    /**
     * Move a finished temp file into its final place, so readers never see a partial write.
     *
     * The temp file is fsynced first; that part is best-effort, because a failing
     * fsync is a durability question and not a reason to abandon a written file.
     * A failing move is fatal, and the temp file is removed before it travels on.
     *
     * @param string $tmpPath Absolute path of the temp file, on the same filesystem as the target
     * @param string $finalPath Absolute target path
     *
     * @throws FileMoveException If the rename fails
     */
    public static function publish(string $tmpPath, string $finalPath): void
    {
        // warning-suppressed: an unopenable temp file is published without the fsync
        $handle = @fopen($tmpPath, 'r');
        if ($handle !== false) {
            // warning-suppressed: a failed flush leaves the durability best-effort, publication goes on
            @fflush($handle);
            // warning-suppressed: a failed fsync leaves the durability best-effort, publication goes on
            @fsync($handle);
            // warning-suppressed: the handle is dropped either way, nothing reads it after this line
            @fclose($handle);
        }

        try {
            self::move($tmpPath, $finalPath);
        } catch (FileMoveException $move) {
            try {
                self::delete($tmpPath);
            } catch (FileDeleteException) {
                // best-effort cleanup: the move failure is what the caller is told about
            }

            throw $move;
        }
    }

    /**
     * Replace a file and confirm that both its contents and its directory entry reached disk.
     * The caller owns both names. A failed write may leave the temporary file for the next attempt to discard.
     * Once renamed, the replacement stays in place even if directory synchronization fails.
     *
     * @param string $tmpPath Absolute path reserved for the temporary file
     * @param string $finalPath Absolute target path in the same directory
     * @param string $data Whole replacement payload
     * @param ?Closure(string, string, Closure): mixed $run Optional wrapper receiving operation name, path and native operation for tests
     * @throws FileWriteException If staging, writing, or synchronizing fails
     * @throws FileMoveException If the rename fails
     */
    public static function publishDurably(string $tmpPath, string $finalPath, string $data, ?Closure $run = null): void
    {
        $directory = dirname($finalPath);
        if (dirname($tmpPath) !== $directory || basename($tmpPath) === basename($finalPath)) {
            throw new FileWriteException("Durable publication needs a separate temporary file in {$directory}");
        }

        try {
            self::delete($tmpPath);
        } catch (FileDeleteException $e) {
            throw new FileWriteException("Cannot discard the old temporary file: {$tmpPath}", previous: $e);
        }

        $run ??= static fn(string $operation, string $path, Closure $perform): mixed => $perform();
        // warning-suppressed: false becomes FileWriteException below
        $file = @$run('open', $tmpPath, static fn() => fopen($tmpPath, 'xb'));
        if ($file === false) {
            throw new FileWriteException("Cannot open temporary file for writing: {$tmpPath}");
        }
        self::syncAndClose($file, $tmpPath, $run, $data);

        $run('rename', $finalPath, static fn() => self::move($tmpPath, $finalPath));

        // warning-suppressed: false becomes FileWriteException below
        $parent = @$run('open', $directory, static fn() => fopen($directory, 'rb'));
        if ($parent === false) {
            throw new FileWriteException("Cannot open directory for synchronization: {$directory}");
        }
        self::syncAndClose($parent, $directory, $run, null);
    }

    /**
     * Atomically expose a finished temp file through a hard link, without replacing any existing target.
     * The caller must finish writing before publication. A failed link keeps the temp file; success removes it.
     * If temp removal fails, both names remain and FileMoveException reports the already published target.
     *
     * @param string $tmpPath Absolute path of the finished temp file, on the same filesystem as the target
     * @param string $finalPath Absolute target path, in an existing directory
     *
     * @throws FileAlreadyExistsException If any entry already occupies the target, including a dangling symlink
     * @throws FileMoveException If the hard link fails for another reason, or the published temp cannot be removed
     */
    public static function publishExclusive(string $tmpPath, string $finalPath): void
    {
        // warning-suppressed: false becomes FileAlreadyExistsException or FileMoveException below
        if (!@link($tmpPath, $finalPath)) {
            clearstatcache(true, $finalPath);
            if (file_exists($finalPath) || is_link($finalPath)) {
                throw new FileAlreadyExistsException("File already exists: {$finalPath}");
            }

            throw new FileMoveException("Cannot publish {$tmpPath} to {$finalPath}");
        }

        // warning-suppressed: false becomes FileMoveException on the next line; the published target is retained
        if (!@unlink($tmpPath)) {
            throw new FileMoveException("File published at {$finalPath}, but cannot remove temp file: {$tmpPath}");
        }
    }

    /**
     * Create an empty temp file in the system temp directory and return its path.
     *
     * The mode is applied before the path is returned, so a caller writing a
     * secret into the file cannot leave it readable for the time between the two
     * calls. A file whose mode could not be set is removed instead of returned.
     *
     * @param string $prefix Basename prefix for the generated file
     * @param int|null $mode Permission mode to apply before returning, or null to keep the default
     * @return string Absolute path of the created file
     *
     * @throws FilePermissionException If the mode cannot be applied
     * @throws FileWriteException If the file cannot be created
     */
    public static function createTempFile(string $prefix, ?int $mode = null): string
    {
        // warning-suppressed: false becomes FileWriteException on the next line
        $path = @tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false) {
            throw new FileWriteException("Cannot create temp file with prefix: {$prefix}");
        }
        if ($mode === null) {
            return $path;
        }

        try {
            self::chmod($path, $mode);
        } catch (FilePermissionException $permission) {
            try {
                self::delete($path);
            } catch (FileDeleteException) {
                // best-effort cleanup: the mode failure is what the caller is told about
            }

            throw $permission;
        }

        return $path;
    }

    /**
     * Open raw and gzip handles on the same empty file, then remove its name before it receives any bytes.
     * The gzip reader starts at offset zero when first read, independently of the raw writer's offset.
     * The filesystem reclaims the data when both handles close, including on process death.
     *
     * @param string $prefix Basename prefix for the empty file
     * @return array{resource, resource} Raw read-write handle and gzip read handle, both owned by the caller
     *
     * @throws FilePermissionException If the empty file cannot be restricted to the process user
     * @throws FileWriteException If either handle cannot be opened or the file cannot be unlinked
     */
    public static function openUnlinkedGzipSnapshot(string $prefix): array
    {
        $path = self::createTempFile($prefix, self::PRIVATE_TEMP_FILE_MODE);
        try {
            // warning-suppressed: false becomes FileWriteException below
            $raw = @fopen($path, 'r+be');
            if ($raw === false) {
                throw new FileWriteException("Cannot open temporary snapshot: {$path}");
            }
            // warning-suppressed: false becomes FileWriteException below
            $gzip = @gzopen($path, 'rb');
            if ($gzip === false) {
                throw new FileWriteException("Cannot open temporary gzip reader: {$path}");
            }
        } finally {
            // warning-suppressed: the snapshot cannot receive data unless unlink succeeds
            if (!@unlink($path)) {
                throw new FileWriteException("Cannot unlink empty temporary snapshot: {$path}");
            }
        }

        return [$raw, $gzip];
    }

    /**
     * @param string $path Absolute file path
     * @param int $mode Permission mode
     *
     * @throws FilePermissionException If the mode cannot be applied
     */
    public static function chmod(string $path, int $mode): void
    {
        // warning-suppressed: false becomes FilePermissionException on the next line
        if (!@chmod($path, $mode)) {
            throw new FilePermissionException("Cannot change mode of file: {$path}");
        }
    }

    /**
     * Create the directory (recursively) when missing.
     *
     * @param string $path Absolute directory path
     * @param int $mode Permission mode for created directories
     *
     * @throws DirectoryCreateException If the directory does not exist and cannot be created
     */
    public static function ensureDirectory(string $path, int $mode = 0775): void
    {
        if (is_dir($path)) {
            return;
        }
        // warning-suppressed: a lost race is caught by the is_dir() re-check on the same line
        if (!@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new DirectoryCreateException("Cannot create directory: {$path}");
        }
    }

    /**
     * List the directory's entries, `.` and `..` left out.
     *
     * @param string $path Absolute directory path
     * @return list<string> Entry names in `scandir()` order
     *
     * @throws DirectoryNotFoundException If the path is not a directory
     * @throws FileReadException If the directory cannot be listed
     */
    public static function entries(string $path): array
    {
        if (!is_dir($path)) {
            throw new DirectoryNotFoundException("Directory not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $entries = @scandir($path);
        if ($entries === false) {
            throw new FileReadException("Cannot list directory: {$path}");
        }

        return array_values(array_diff($entries, ['.', '..']));
    }

    /**
     * @param string $path Absolute path of a directory on the filesystem to measure
     * @return float Free bytes on the filesystem holding the directory
     *
     * @throws DirectoryNotFoundException If the path is not a directory
     * @throws FileReadException If the filesystem does not answer
     */
    public static function freeSpace(string $path): float
    {
        if (!is_dir($path)) {
            throw new DirectoryNotFoundException("Directory not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $bytes = @disk_free_space($path);
        if ($bytes === false) {
            throw new FileReadException("Cannot read free space of: {$path}");
        }

        return $bytes;
    }

    /**
     * @param string $path Absolute path of a directory on the filesystem to measure
     * @return float Total bytes of the filesystem holding the directory
     *
     * @throws DirectoryNotFoundException If the path is not a directory
     * @throws FileReadException If the filesystem does not answer
     */
    public static function totalSpace(string $path): float
    {
        if (!is_dir($path)) {
            throw new DirectoryNotFoundException("Directory not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $bytes = @disk_total_space($path);
        if ($bytes === false) {
            throw new FileReadException("Cannot read total space of: {$path}");
        }

        return $bytes;
    }

    /**
     * @param string $path Absolute file path
     * @return int Size in bytes
     *
     * @throws FileNotFoundException If the file does not exist
     * @throws FileReadException If the size cannot be read
     */
    public static function size(string $path): int
    {
        if (!is_file($path)) {
            throw new FileNotFoundException("File not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $size = @filesize($path);
        if ($size === false) {
            throw new FileReadException("Cannot read size of file: {$path}");
        }

        return $size;
    }

    /**
     * @param string $algorithm Digest algorithm name as `hash_file()` takes it
     * @param string $path Absolute file path
     * @return string Lowercase hex digest of the file's bytes
     *
     * @throws FileNotFoundException If the file does not exist
     * @throws FileReadException If the digest cannot be read
     */
    public static function hash(string $algorithm, string $path): string
    {
        if (!is_file($path)) {
            throw new FileNotFoundException("File not found: {$path}");
        }
        // warning-suppressed: false becomes FileReadException on the next line
        $digest = @hash_file($algorithm, $path);
        if ($digest === false) {
            throw new FileReadException("Cannot read digest of file: {$path}");
        }

        return $digest;
    }

    /**
     * Delete the file (no-op when already absent).
     *
     * @param string $path Absolute file path
     *
     * @throws FileDeleteException If the file exists but cannot be removed
     */
    public static function delete(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        // warning-suppressed: false becomes FileDeleteException on the next line
        if (!@unlink($path)) {
            throw new FileDeleteException("Cannot delete file: {$path}");
        }
    }

    /**
     * Remove the directory (no-op when already absent).
     *
     * @param string $path Absolute directory path
     *
     * @throws FileDeleteException If the directory exists but stays — not empty, or no permission
     */
    public static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        // warning-suppressed: false becomes FileDeleteException on the next line
        if (!@rmdir($path)) {
            throw new FileDeleteException("Cannot remove directory: {$path}");
        }
    }

    /**
     * @param resource $handle Open file or directory handle, closed here on every outcome
     * @param string $path Path used in diagnostics
     * @param Closure(string, string, Closure): mixed $run Runs the filesystem operation
     * @param ?string $data Payload to write and flush, null when synchronizing a directory
     * @throws FileWriteException If any required step fails
     */
    private static function syncAndClose($handle, string $path, Closure $run, ?string $data): void
    {
        $synced = false;
        try {
            if ($data !== null) {
                // warning-suppressed: false or a short write becomes FileWriteException below
                $written = @$run('write', $path, static fn() => fwrite($handle, $data));
                if ($written !== strlen($data)) {
                    throw new FileWriteException("Cannot write the whole temporary file: {$path}");
                }

                // warning-suppressed: false becomes FileWriteException below
                if (!@$run('flush', $path, static fn() => fflush($handle))) {
                    throw new FileWriteException("Cannot flush temporary file: {$path}");
                }
            }

            // warning-suppressed: false becomes FileWriteException below
            if (!@$run('sync', $path, static fn() => fsync($handle))) {
                throw new FileWriteException("Cannot synchronize: {$path}");
            }
            $synced = true;
        } finally {
            // warning-suppressed: a failed close is reported unless an earlier failure is already in flight
            $closed = @$run('close', $path, static fn() => fclose($handle));
            if (!$closed && $synced) {
                throw new FileWriteException("Cannot close after synchronization: {$path}");
            }
        }
    }
}
