<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Closure;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use InvalidArgumentException;
use JsonException;

/**
 * The local snapshot of one master, kept beside its daemon log across restarts.
 */
final class VoterSetStore
{
    public const string FILE_NAME = 'voter-set.state.json';
    public const int FORMAT_VERSION = 1;

    private const string TEMP_SUFFIX = '.tmp';

    /** @param ?string $directory Explicit state directory for isolated filesystem fixtures */
    public function __construct(private readonly ?string $directory = null)
    {
    }

    /**
     * The parent directory must be readable before a failed lookup counts as absence.
     * Only the published name is a source of state.
     *
     * @param ?Closure(string): string $read Optional replacement for the file read in tests
     * @return ?VoterSetState Saved state, or null when the directory proves the final name is absent
     * @throws EnvException If the daemon log path cannot be read
     * @throws FileReadException If lookup is inconclusive or the saved file cannot be read or validated
     */
    public function load(?Closure $read = null): ?VoterSetState
    {
        $path = $this->path();
        $read ??= FsPath::read(...);

        try {
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new FileReadException("The voter set file must be a regular file: {$path}");
            }
            $raw = $read($path);
        } catch (FileNotFoundException $e) {
            self::requireAbsent($path, $e);

            return null;
        }

        try {
            return VoterSetState::fromObject(json_decode($raw, flags: JSON_THROW_ON_ERROR));
        } catch (InvalidArgumentException | JsonException $e) {
            throw new FileReadException("Invalid voter set state at {$path}: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * Save the whole state, including when a restart needs to confirm the same snapshot on disk.
     *
     * @param VoterSetState $state Snapshot to publish
     * @param ?Closure(string, string, Closure): mixed $run Optional filesystem operation replacement in tests
     * @throws EnvException If the daemon log path cannot be read
     * @throws FileWriteException If encoding, writing, or synchronizing fails
     * @throws FileMoveException If the completed temporary file cannot replace the state file
     */
    public function save(VoterSetState $state, ?Closure $run = null): void
    {
        $path = $this->path();

        try {
            $payload = json_encode($state->toArray(), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new FileWriteException("Cannot encode voter set state at {$path}: {$e->getMessage()}", previous: $e);
        }

        FsPath::publishDurably($path . self::TEMP_SUFFIX, $path, $payload, $run);
    }

    /**
     * @param string $path Absolute path of the published file
     * @param FileNotFoundException $lookupFailure The failed regular-file lookup
     * @throws FileReadException If the directory cannot establish that the published name is absent
     */
    private static function requireAbsent(string $path, FileNotFoundException $lookupFailure): void
    {
        try {
            $entries = FsPath::entries(dirname($path));
        } catch (DirectoryNotFoundException | FileReadException $e) {
            throw new FileReadException("Cannot establish absence of the voter set file at {$path}", previous: $e);
        }

        if (in_array(self::FILE_NAME, $entries, true)) {
            throw new FileReadException("Cannot read the named voter set file at {$path}", previous: $lookupFailure);
        }
    }

    /**
     * @return string Absolute path of the local state file
     * @throws EnvException If the daemon log path cannot be read
     */
    private function path(): string
    {
        return ($this->directory ?? dirname(Hilos::$env[EnvConstants::DAEMON_LOG_FILE]->string())) . '/' . self::FILE_NAME;
    }
}
