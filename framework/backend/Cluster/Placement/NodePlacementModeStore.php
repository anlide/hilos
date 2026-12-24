<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Exception\NodePlacementModeUnreadableException;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\Module\PeerModule;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use JsonException;

/**
 * NodePlacementModeStore - the placement mode of this node, kept where a restarting daemon finds it.
 *
 * The node is the owner of its mode, so the mode has to outlive the daemon: a blocked node that
 * restarts comes back blocked. The daemon reads the file once, while it is composed and before the
 * peer port opens ({@see PeerModule::register()}).
 *
 * **A file that exists and cannot be understood refuses the startup.** Absent is not the same thing
 * as unreadable: a node whose mode was never changed has no file, while a damaged one may have said
 * "blocked", and reading it as open would lift a block nobody lifted. It raises
 * {@see NodePlacementModeUnreadableException} instead.
 *
 * **The file is never removed.** A node whose block was lifted keeps a file that says open at the
 * revision of that change. Without it the revision would start from 0 again, and a state older than
 * the last one could no longer be told from a newer one. That is why this class has no way to
 * delete.
 *
 * The write is published rather than streamed into place, and the path is derived from
 * `DAEMON_LOG_FILE` rather than declared by an env value of its own, both for the reasons
 * {@see ProtectedModeFreezeStore} gives.
 */
final class NodePlacementModeStore
{
    /** @var string Name of the state file inside the daemon log directory */
    public const string FILE_NAME = 'placement-mode.state.json';

    /** @var string Suffix of the temp file the write is published from, beside the target */
    private const string TEMP_SUFFIX = '.tmp';

    /**
     * @var int Shape of the file this build writes and accepts
     *
     * Read back on load and refused when it differs: a build that does not understand what it finds
     * must say so rather than guess the mode.
     */
    private const int FORMAT_VERSION = 1;

    /** @var string File key carrying {@see FORMAT_VERSION} */
    private const string KEY_VERSION = 'version';

    /** @var string File key carrying the {@see NodePlacementMode} value */
    private const string KEY_MODE = 'mode';

    /** @var string File key carrying the revision of the mode */
    private const string KEY_REVISION = 'revision';

    /**
     * Writes the placement mode of this node over whatever was there before.
     *
     * The node writes through here when it carries out an order of the leader, before it changes the
     * mode in memory and before it answers.
     *
     * @param NodePlacementModeState $state Mode and revision to keep
     * @throws EnvException When the daemon log path the store lives beside cannot be read
     * @throws FileMoveException When the finished file cannot be moved into place
     * @throws FileWriteException When the file cannot be written
     * @throws JsonException When the state cannot be encoded
     */
    public function save(NodePlacementModeState $state): void
    {
        $path = self::path();
        $payload = json_encode([
            self::KEY_VERSION => self::FORMAT_VERSION,
            self::KEY_MODE => $state->mode->value,
            self::KEY_REVISION => $state->revision,
        ], JSON_THROW_ON_ERROR);

        $tempPath = $path . self::TEMP_SUFFIX;
        FsPath::write($tempPath, $payload);
        FsPath::publish($tempPath, $path);
    }

    /**
     * Reads the placement mode this node was left with.
     *
     * @return ?NodePlacementModeState State left on disk, or null when the mode was never changed
     * @throws EnvException When the daemon log path the store lives beside cannot be read
     * @throws NodePlacementModeUnreadableException When a file is there and cannot be understood
     */
    public function load(): ?NodePlacementModeState
    {
        $path = self::path();

        try {
            $raw = FsPath::read($path);
        } catch (FileNotFoundException) {
            return null;
        } catch (FileReadException $e) {
            throw new NodePlacementModeUnreadableException(
                "Placement mode: the state left at {$path} cannot be read: {$e->getMessage()}",
                previous: $e,
            );
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new NodePlacementModeUnreadableException(
                "Placement mode: the state left at {$path} is not valid JSON: {$e->getMessage()}",
                previous: $e,
            );
        }

        if (!is_array($decoded) || ($decoded[self::KEY_VERSION] ?? null) !== self::FORMAT_VERSION) {
            throw new NodePlacementModeUnreadableException(
                "Placement mode: the state left at {$path} is not a version " . self::FORMAT_VERSION . ' state file',
            );
        }

        $modeValue = $decoded[self::KEY_MODE] ?? null;
        $mode = is_string($modeValue) ? NodePlacementMode::tryFrom($modeValue) : null;
        if ($mode === null) {
            throw new NodePlacementModeUnreadableException(
                "Placement mode: the state left at {$path} names no mode this node knows",
            );
        }

        $revision = $decoded[self::KEY_REVISION] ?? null;
        if (!is_int($revision) || $revision < 0) {
            throw new NodePlacementModeUnreadableException(
                "Placement mode: the state left at {$path} carries no revision of 0 or above",
            );
        }

        return new NodePlacementModeState($mode, $revision);
    }

    /**
     * Where the state file lives on this node.
     *
     * @return string Absolute path of the state file
     * @throws EnvException When the daemon log path cannot be read
     */
    private static function path(): string
    {
        return dirname(Hilos::$env[EnvConstants::DAEMON_LOG_FILE]->string()) . '/' . self::FILE_NAME;
    }
}
