<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Constants\ErrorConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\Bootstrap\EntrypointPrelude;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Daemon\Exception\InvalidWorkerIdException;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\Log\LogWriteLevelApplier;
use Hilos\Utils\Helpers\ArgumentHelper;
use Hilos\Utils\Logger;
use Throwable;

/**
 * The worker process spine: the invariant startup sequence every worker.php shares,
 * lifted out of the four near-identical bootstraps into one framework entrypoint.
 *
 * A worker.php collapses to a single {@see run()} call naming its Hilos facade, its
 * worker manager class, and its persistence init. The spine runs the env prelude, parses
 * the worker index and launch, constructs the manager, and enters its main loop — all under
 * the same catch structure the duplicated bootstraps carried: an invalid worker id exits
 * INVALID_ARGUMENT, any other failure exits ERROR. On a clean return the process exits
 * SUCCESS.
 */
final class WorkerApplication
{
    /**
     * Runs a worker from its thin entrypoint. Terminates the process; never returns.
     *
     * @param string $projectRoot Project root that holds .env
     * @param class-string<Hilos> $hilosClass Project Hilos facade whose catalogs drive env/cluster init
     * @param class-string<WorkerManager> $workerClass Worker manager to construct and run
     * @param callable(): void $persistenceInit Persistence bootstrap (e.g. Database::initialize) run after env is ready
     * @param list<string> $argv Command-line arguments carrying --worker-id and --launch
     * @return never
     */
    public static function run(
        string $projectRoot,
        string $hilosClass,
        string $workerClass,
        callable $persistenceInit,
        array $argv,
    ): void {
        $workerIndex = null;

        try {
            EntrypointPrelude::run($hilosClass, $projectRoot, $persistenceInit);

            // Every process of a project with analytics collects, the master included until HIL-1156;
            // the framework starts the collector so the project's bootstrap has nothing to forget.
            if ($hilosClass::hasFeature(HilosFeature::ANALYTICS)) {
                $hilosClass::initAnalytics();
            }

            // Both, and in this order: the environment answers long before the database does,
            // and the worker writes its first lines before the settings are reachable at all.
            LogWriteLevelApplier::applyFromEnv();
            LogWriteLevelApplier::applyFromSettings();

            $workerIndex = ArgumentHelper::getWorkerIndex($argv);
            ArgumentHelper::getWorkerLaunch($argv);
            CustomTriggerWriteColumnSource::verifyAndPublish();

            $workerManager = self::createManager($workerClass, $workerIndex, $argv);
            $workerManager->run();
        } catch (InvalidWorkerIdException $e) {
            Logger::error('Worker bootstrap failed: ' . $e->getMessage(), [
                ErrorConstants::CONTEXT_KEY_FILE => $e->getFile(),
                ErrorConstants::CONTEXT_KEY_LINE => $e->getLine(),
            ]);
            exit(ExitCode::INVALID_ARGUMENT);
        } catch (Throwable $e) {
            $prefix = $workerIndex !== null ? "Worker #{$workerIndex} failed: " : 'Worker bootstrap failed: ';
            Logger::error($prefix . $e->getMessage(), [
                ErrorConstants::CONTEXT_KEY_FILE => $e->getFile(),
                ErrorConstants::CONTEXT_KEY_LINE => $e->getLine(),
                ErrorConstants::CONTEXT_KEY_TRACE => $e->getTraceAsString(),
            ]);
            exit(ExitCode::ERROR);
        }

        exit(ExitCode::SUCCESS);
    }

    /**
     * Checks the worker's loaded environment before construction can initialize worker-local services.
     *
     * @internal
     * @param class-string<WorkerManager> $workerClass Project worker manager class
     * @param int $workerIndex Worker index assigned by the daemon
     * @param list<string> $argv Validated worker launch arguments
     * @return WorkerManager Manager ready to enter its run loop
     * @throws EnvException When a required environment value cannot be read
     * @throws EnvInvalidValueException When a ceiling violates its catalog bound or a startup ratio
     * @throws InvalidWorkerIdException When supplied arguments omit a valid launch number
     */
    public static function createManager(string $workerClass, int $workerIndex, array $argv): WorkerManager
    {
        Hilos::$env->prepareNodeMemoryCeilings();

        return new $workerClass($workerIndex, $argv);
    }
}
