<?php

declare(strict_types=1);

namespace Hilos\Testing\TimeLimit;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\TextUI\Configuration\NoConfigurationFileException;
use PHPUnit\TextUI\Configuration\Registry;
use UnexpectedValueException;

/** Covers the PHPUnit child, where the normal extension's event subscribers are absent. */
trait IsolatedTestTimeLimit
{
    private static ?TestTimeLimit $isolatedTimeLimit = null;

    /** Arms the child before its class setup. */
    #[BeforeClass(PHP_INT_MAX)]
    final public static function armIsolatedClassTimeLimit(): void
    {
        // PHPUnit 11.5.57 src/Framework/TestRunner/templates/{method,class}.tpl:35–44,72–80,131–143.
        // src/Event/Facade.php:94–113 replaces the dispatcher after the child's bootstrap.
        if (!function_exists('__phpunit_run_isolated_test')) {
            return;
        }

        // ChildProcessResultProcessor.php:40–75 reports stderr with the original test ID before replaying events.
        self::$isolatedTimeLimit = new TestTimeLimit(reportFirstStack: true);
        self::$isolatedTimeLimit->arm(static::class);
    }

    /** Releases the alarm after the child's class teardown. */
    #[AfterClass(PHP_INT_MIN)]
    final public static function releaseIsolatedClassTimeLimit(): void
    {
        self::$isolatedTimeLimit?->disarm();
        self::$isolatedTimeLimit = null;
    }

    /**
     * Covers the exact test method and its setup and teardown with the registered limit.
     *
     * @throws NoConfigurationFileException If PHPUnit reports an XML path and cannot supply it
     * @throws UnexpectedValueException If the time limit registry or project manifest is invalid
     */
    #[Before(PHP_INT_MAX)]
    final public function armIsolatedMethodTimeLimit(): void
    {
        if (self::$isolatedTimeLimit === null) {
            return;
        }

        $configuration = Registry::get();
        $configurationFile = $configuration->hasConfigurationFile() ? $configuration->configurationFile() : null;
        $registry = TestTimeLimitRegistry::forConfiguration($configurationFile);
        $project = TestTimeLimitRegistry::projectForConfiguration($configurationFile);
        $test = $this->valueObjectForEvents();
        self::$isolatedTimeLimit->arm($test->id(), $registry->secondsFor($project, $test->id()));
    }

    /** Hands the alarm back to class teardown if the method phase ran. */
    #[After(PHP_INT_MIN)]
    final public function releaseIsolatedMethodTimeLimit(): void
    {
        self::$isolatedTimeLimit?->finishIsolatedTest($this->valueObjectForEvents());
    }
}
