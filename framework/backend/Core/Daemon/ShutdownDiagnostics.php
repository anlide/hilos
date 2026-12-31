<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use Throwable;

/** @internal Formats shutdown diagnostics for the master's existing log sink. */
final class ShutdownDiagnostics
{
    /**
     * Move output to the process streams after the master records a voter set failure.
     *
     * @param Closure(string): void $logException Project diagnostic sink
     * @param HilosException $failure First voter set write refusal
     */
    public static function voterSetFailed(Closure $logException, HilosException $failure): void
    {
        Logger::useProcessOutput();
        self::bestEffort($logException, 'Voter set publication failed; stopping this node: ' . $failure->getMessage());
    }

    /**
     * @param Closure(string): void $logException Project diagnostic sink
     * @param DaemonDeparture $departure Recorded exit verdict
     * @param ?Throwable $failure Subsequent loop or retirement failure
     */
    public static function voterSetDeparted(Closure $logException, DaemonDeparture $departure, ?Throwable $failure): void
    {
        self::bestEffort($logException, $failure === null
            ? 'Daemon ' . $departure->value
            : 'Error during failed voter set departure: ' . $failure->getMessage());
    }

    /**
     * @param Closure(string): void $logException Project diagnostic sink
     * @param bool $voterSetFailed Whether the master has recorded a voter set write refusal
     * @param string $step Description of the failed preparation step
     * @param Throwable $failure Original step failure
     * @throws Throwable When the diagnostic sink throws during an ordinary shutdown
     */
    public static function preparationFailed(Closure $logException, bool $voterSetFailed, string $step, Throwable $failure): void
    {
        $message = sprintf('%s: %s - %s', $step, get_class($failure), $failure->getMessage());
        if ($voterSetFailed) {
            self::bestEffort($logException, $message);
            return;
        }
        $logException($message);
    }

    /**
     * @param Closure(string): void $logException Project diagnostic sink
     * @param string $message Diagnostic for a departure already committed to an error exit
     */
    private static function bestEffort(Closure $logException, string $message): void
    {
        try {
            $logException($message);
        } catch (Throwable) {
            // Shutdown and its exit code survive a refused diagnostic sink.
        }
    }
}
