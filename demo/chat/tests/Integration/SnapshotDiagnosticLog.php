<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use ErrorException;
use Hilos\Utils\Logger;
use ReflectionProperty;

/** Simulates an unavailable sink while snapshot cleanup still needs to finish. */
final class SnapshotDiagnosticLog
{
    /**
     * A directory used as the log file makes the existing writer report a normal file warning.
     *
     * @param Closure $operation Work expected to write diagnostics
     * @return int Number of diagnostic writes that failed
     */
    public static function withUnwritableFile(Closure $operation): int
    {
        $previousLogFile = (new ReflectionProperty(Logger::class, 'logFile'))->getValue();
        $directory = sys_get_temp_dir();
        $failedWrites = 0;
        $previousHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (
            $directory,
            &$failedWrites,
            &$previousHandler,
        ): bool {
            if (!str_starts_with($message, "file_put_contents({$directory}):")) {
                return $previousHandler === null ? false : $previousHandler($severity, $message, $file, $line) !== false;
            }
            $failedWrites++;
            throw new ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING);
        Logger::setLogFile($directory);
        try {
            $operation();
        } finally {
            restore_error_handler();
            if ($previousLogFile === null) {
                Logger::resetLogFile();
            } else {
                Logger::setLogFile($previousLogFile);
            }
        }

        return $failedWrites;
    }
}
