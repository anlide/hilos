<?php

declare(strict_types=1);

namespace Hilos\Utils\Helpers;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Daemon\Exception\InvalidWorkerIdException;

/**
 * ArgumentHelper - Command line argument parsing utilities.
 *
 * Provides helper functions for parsing command line arguments.
 */
class ArgumentHelper
{
    /**
     * Gets worker ID argument format string.
     *
     * @return string Format string (e.g., "--worker-id=")
     */
    private static function getWorkerIdArgFormat(): string
    {
        return '--' . WorkerConstants::WORKER_ID_ARG . '=';
    }

    /**
     * Gets monopolistic argument format string.
     *
     * @return string Format string (e.g., "--monopolistic")
     */
    private static function getMonopolisticArgFormat(): string
    {
        return '--' . WorkerConstants::MONOPOLISTIC_ARG;
    }

    /**
     * Gets worker index from command line arguments.
     *
     * Parses --worker-id=N argument from $argv array.
     * Throws InvalidWorkerIdException if worker index is missing or invalid.
     *
     * @param list<string> $argv Command line arguments
     * @return int Worker index (positive integer)
     * @throws InvalidWorkerIdException If worker index is missing or not a positive integer
     */
    public static function getWorkerIndex(array $argv): int
    {
        return self::positiveWorkerArgument($argv, WorkerConstants::WORKER_ID_ARG, 'worker index');
    }

    /**
     * @param list<string> $argv Command line arguments
     * @return int Positive launch number assigned to this worker
     * @throws InvalidWorkerIdException When the launch argument is missing or malformed
     */
    public static function getWorkerLaunch(array $argv): int
    {
        return self::positiveWorkerArgument($argv, WorkerConstants::WORKER_LAUNCH_ARG, 'worker launch');
    }

    /**
     * @param list<string> $argv Command line arguments
     * @param string $name Argument name without dashes
     * @param string $label Name of the value in a refusal
     * @return int Positive integer in its canonical decimal form
     * @throws InvalidWorkerIdException When the argument is missing or malformed
     */
    private static function positiveWorkerArgument(array $argv, string $name, string $label): int
    {
        $prefix = '--' . $name . '=';
        foreach ($argv as $arg) {
            if (!str_starts_with($arg, $prefix)) {
                continue;
            }
            $value = substr($arg, strlen($prefix));
            if ($value === '') {
                throw new InvalidWorkerIdException("{$label} value is empty");
            }
            $number = (int)$value;
            if ((string)$number !== $value) {
                throw new InvalidWorkerIdException("{$label} '{$value}' is not a valid integer");
            }
            if ($number <= 0) {
                throw new InvalidWorkerIdException("{$label} must be positive, got {$number}");
            }
            return $number;
        }
        throw new InvalidWorkerIdException("--{$name} argument is missing");
    }

    /**
     * Checks if monopolistic flag is present in arguments.
     *
     * @param list<string> $argv Command line arguments
     * @return bool True if --monopolistic flag is present
     */
    public static function isMonopolistic(array $argv): bool
    {
        return in_array(self::getMonopolisticArgFormat(), $argv, true);
    }

    /**
     * Builds worker index argument string.
     *
     * @param int $workerIndex Worker index
     * @return string Argument string (e.g., "--worker-id=1")
     */
    public static function buildWorkerIdArg(int $workerIndex): string
    {
        return self::getWorkerIdArgFormat() . $workerIndex;
    }

    /**
     * Builds command line arguments array for worker process.
     *
     * @param int $workerIndex Worker index
     * @param bool $monopolistic Whether worker is monopolistic
     * @param int $launch Number assigned to this launch by the master
     * @return list<string> Array of command line arguments
     */
    public static function buildWorkerArgs(int $workerIndex, bool $monopolistic, int $launch): array
    {
        $args = [self::buildWorkerIdArg($workerIndex)];

        if ($monopolistic) {
            $args[] = self::getMonopolisticArgFormat();
        }

        $args[] = '--' . WorkerConstants::WORKER_LAUNCH_ARG . '=' . $launch;
        return $args;
    }
}
