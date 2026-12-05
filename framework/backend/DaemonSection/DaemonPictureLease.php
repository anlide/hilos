<?php

declare(strict_types=1);

namespace Hilos\DaemonSection;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\Hilos;

/** Tracks one page agent's viewer count and renewals with the Daemon collector. */
final class DaemonPictureLease
{
    private const float WATCH_KEEPALIVE_INTERVAL_SECONDS = 30.0;
    private const float FIRST_PICTURE_RETRY_INTERVAL_SECONDS = 1.0;
    private const float PICTURE_WAIT_COMPLAINT_SECONDS = 30.0;

    private float $lastWatchAt = 0.0;
    private int $lastReportedViewers = 0;
    private ?float $fullSnapshotWaitSince = null;
    private bool $pictureComplained = false;

    /** @var array<string, true> Viewers observed in this worker's connection roster */
    private array $rosteredViewers = [];

    /**
     * @param string $signalName Collector signal that carries the viewer count
     * @param string $waitWarning Agent warning when the first full picture is late
     * @param list<string> $rosteredViewers Current viewers seen in the worker roster before a restart
     */
    public function __construct(
        private readonly string $signalName,
        private readonly string $waitWarning,
        array $rosteredViewers = [],
    ) {
        $this->rosteredViewers = array_fill_keys($rosteredViewers, true);
    }

    /** @return list<string> Viewers already seen in the worker roster */
    public function rosteredViewerKeys(): array
    {
        return array_keys($this->rosteredViewers);
    }

    /**
     * @param float $now Wall clock of this tick
     * @param list<string> $viewerKeys Connections that received a page answer
     * @param Closure(string): void $removeViewer Removes a connection that left the roster
     * @param bool $hasFullSnapshot Whether the mirror holds a complete picture
     * @param Closure(string, DaemonPictureWatchSignalData): void $send Sends the watch from the serving agent
     * @param Closure(string): void $warn Logs the wait warning under that agent's id
     * @throws InvalidArgumentException When the claim cannot be routed
     */
    public function watchIfDue(
        float $now,
        array $viewerKeys,
        Closure $removeViewer,
        bool $hasFullSnapshot,
        Closure $send,
        Closure $warn,
    ): void {
        $viewers = $this->countConnectedViewers($viewerKeys, $removeViewer);
        $this->notePictureWait($viewers, $now, $hasFullSnapshot, $warn);

        $interval = $hasFullSnapshot ? self::WATCH_KEEPALIVE_INTERVAL_SECONDS : self::FIRST_PICTURE_RETRY_INTERVAL_SECONDS;
        if ($viewers !== $this->lastReportedViewers || ($viewers > 0 && $now - $this->lastWatchAt >= $interval)) {
            $send($this->signalName, new DaemonPictureWatchSignalData($viewers));
            $this->lastReportedViewers = $viewers;
            $this->lastWatchAt = $now;
        }
    }

    /**
     * @param int $viewers Connections still watching
     * @param float $now Wall clock of this tick
     * @param bool $hasFullSnapshot Whether the mirror holds a complete picture
     * @param Closure(string): void $warn Logs the wait warning under the serving agent's id
     */
    private function notePictureWait(int $viewers, float $now, bool $hasFullSnapshot, Closure $warn): void
    {
        if ($viewers === 0 || $hasFullSnapshot) {
            $this->fullSnapshotWaitSince = null;
            $this->pictureComplained = false;

            return;
        }

        $this->fullSnapshotWaitSince ??= $now;
        if (!$this->pictureComplained && $now - $this->fullSnapshotWaitSince >= self::PICTURE_WAIT_COMPLAINT_SECONDS) {
            $this->pictureComplained = true;
            $warn($this->waitWarning);
        }
    }

    /**
     * @param list<string> $viewerKeys Connections that received a page answer
     * @param Closure(string): void $removeViewer Removes a connection that left the roster
     * @return int Number of viewers after dropping keys the roster once knew and then lost
     */
    private function countConnectedViewers(array $viewerKeys, Closure $removeViewer): int
    {
        $count = count($viewerKeys);
        $connections = Hilos::$rt?->connectionsSource();
        if ($connections === null) {
            return $count;
        }

        $this->rosteredViewers = array_intersect_key($this->rosteredViewers, array_fill_keys($viewerKeys, true));
        foreach ($viewerKeys as $acceptKey) {
            if ($connections->get($acceptKey) !== null) {
                $this->rosteredViewers[$acceptKey] = true;
            } elseif (isset($this->rosteredViewers[$acceptKey])) {
                $removeViewer($acceptKey);
                unset($this->rosteredViewers[$acceptKey]);
                $count--;
            }
        }

        return $count;
    }
}
