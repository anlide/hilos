<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileAlreadyExistsException;
use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Utils\Logger;
use Throwable;

/**
 * The marker of one launch of the master: a locked file that proves, once its lock is free, that the launch serves nobody.
 *
 * A master that crashed closes no connection in the journal, and nothing it left there says so: a
 * torn file, a silent node or a restarted journal agent look the same while the master lives. The
 * lock does tell them apart. The master holds it for the whole of its service, and the kernel lets
 * it go when the process is gone, whatever ended it.
 *
 * The marker lies in the node's journal subdirectory ({@see AnalyticsJournalDirectory}) as
 * `ws-run-<launch key>.lock` and names its node and launch. It is written and locked under a `.tmp`
 * name and renamed, so a published marker is whole and was never free while its master served. The
 * descriptor is close-on-exec: the workers are children of the master, and one that outlived it
 * would hold the lock for it.
 *
 * The master only creates markers; the journal agent of the same node reads and removes them
 * ({@see AnalyticsJournalAgent}). Files are touched before the service and after it, never on the
 * way of a connection.
 */
final class AnalyticsWsRunMarker
{
    private const string NAME_PREFIX = 'ws-run-';
    private const string PUBLISHED_SUFFIX = '.lock';
    private const string TEMP_SUFFIX = '.tmp';
    private const string PUBLISHED_NAME_PATTERN = '/^ws-run-([0-9a-f]{32})\.lock$/D';

    /**
     * Runs the master's service once, holding the marker of this launch for as long as it lasts.
     *
     * A marker that cannot be published costs one warning and nothing else: the service runs without
     * it, and the end of this launch stays unknown if it crashes. The marker is not removed here; the
     * next start of the journal agent records the end and removes it.
     *
     * @param ?AnalyticsCollector $collector Collector of the master, or null when analytics is off
     * @param callable(): DaemonDeparture $serve The service of the master, from its first connection to its last
     * @return DaemonDeparture What the service returned
     * @throws Throwable Whatever the service threw
     */
    public static function during(?AnalyticsCollector $collector, callable $serve): DaemonDeparture
    {
        if ($collector === null) {
            return $serve();
        }

        $departure = null;
        $serviceFailure = null;
        try {
            self::whilePublished($collector->wsRunKey(), static function () use ($serve, &$departure, &$serviceFailure): void {
                try {
                    $departure = $serve();
                } catch (Throwable $failure) {
                    // Kept apart from the failures of the marker, which are only warned about.
                    $serviceFailure = $failure;
                }
            });
        } catch (HilosException $failure) {
            Logger::warning('Analytics has no marker of this master launch, a crash would leave its end unknown: ' . $failure->getMessage());
        }

        if ($serviceFailure !== null) {
            throw $serviceFailure;
        }

        return $departure ?? $serve();
    }

    /**
     * @param string $name Entry of the journal subdirectory
     * @return bool Whether it is the name of a published marker
     */
    public static function isPublishedName(string $name): bool
    {
        return preg_match(self::PUBLISHED_NAME_PATTERN, $name) === 1;
    }

    /**
     * Records the end of the launch a published marker names, when nobody holds the marker and it is this node's.
     *
     * The marker is judged and removed under its own lock. A held marker, an incomplete one, one of
     * another node or one whose name and content disagree proves nothing and is left as it is. So is
     * a marker whose end could not be recorded: the recorder throws, and the next start tries again.
     *
     * @param string $path Absolute path of the marker
     * @param string $node Effective node id of this node
     * @param callable(string): void $recordEnd Takes the launch key; returns once the end is on the disk in a ready file
     * @return ?string Key of the launch whose end was recorded, or null when the marker proves none
     * @throws FsException When the marker is gone or cannot be opened, or whatever the recorder threw
     */
    public static function endIfFree(string $path, string $node, callable $recordEnd): ?string
    {
        if (preg_match(self::PUBLISHED_NAME_PATTERN, basename($path), $name) !== 1) {
            return null;
        }

        return FsPath::readWith($path, static function ($handle) use ($path, $node, $name, $recordEnd): ?string {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }

            $marker = json_decode((string)stream_get_contents($handle), true);
            if (!is_array($marker)
                || ($marker[AnalyticsJournalRecord::KEY_NODE] ?? null) !== $node
                || ($marker[AnalyticsJournalRecord::KEY_RUN_KEY] ?? null) !== $name[1]) {
                return null;
            }

            $recordEnd($name[1]);
            try {
                FsPath::delete($path);
            } catch (FileDeleteException) {
                // The next start records this end again, and the writer keeps the earlier moment.
            }

            return $name[1];
        });
    }

    /**
     * Publishes the marker of a launch and runs the work while its lock is held.
     *
     * @param string $runKey Key of the launch
     * @param callable(): void $work Work done under the marker; it does not run when the publication failed
     * @throws EnvException When APP_ENV or a cluster environment value cannot be read
     * @throws ClusterConfigurationException When the enabled cluster has no valid local identity
     * @throws ClusterDisabledException When the cluster reports itself enabled but refuses its identity
     * @throws InvalidTopologyException When analytics_journal is declared a cluster directory
     * @throws FsException When the subdirectory or the marker cannot be set up, or its lock is taken
     */
    private static function whilePublished(string $runKey, callable $work): void
    {
        $directory = AnalyticsJournalDirectory::currentNodePath();
        $content = AnalyticsJournalRecord::encode([
            AnalyticsJournalRecord::KEY_NODE => Hilos::$cluster?->localNodeId() ?? HilosClusterNode::STANDALONE_NODE_ID,
            AnalyticsJournalRecord::KEY_RUN_KEY => $runKey,
        ]) ?? throw new FileWriteException('The node id does not fit a launch marker');

        AnalyticsJournalDirectory::prepare($directory);
        $stem = $directory . '/' . self::NAME_PREFIX . $runKey;
        $isHeld = FsPath::withExclusiveLockIfFree(
            $stem . self::TEMP_SUFFIX,
            static function () use ($stem, $content, $work): bool {
                self::publish($stem . self::TEMP_SUFFIX, $stem . self::PUBLISHED_SUFFIX, $content);
                $work();

                return false;
            },
            true,
        );
        if ($isHeld) {
            throw new FileWriteException('Launch marker is held by another descriptor: ' . $stem . self::TEMP_SUFFIX);
        }
    }

    /**
     * Fills the locked temp file and renames it; the inode stays, and the lock with it.
     *
     * @param string $temp Absolute path of the temp file, locked by the caller
     * @param string $published Absolute path the marker is published under
     * @param string $content Whole content of the marker
     * @throws FsException When the marker cannot be written or its name is taken; the temp file is removed
     */
    private static function publish(string $temp, string $published, string $content): void
    {
        try {
            FsPath::chmod($temp, AnalyticsJournalDirectory::FILE_MODE);
            FsPath::write($temp, $content);
            if (file_exists($published)) {
                throw new FileAlreadyExistsException("Launch marker already exists: {$published}");
            }
            FsPath::publish($temp, $published);
        } catch (FsException $failure) {
            try {
                FsPath::delete($temp);
            } catch (FileDeleteException) {
                // best-effort cleanup: the publication failure is what the caller is told about
            }

            throw $failure;
        }
    }
}
