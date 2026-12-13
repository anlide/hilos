<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Composer\Autoload\ClassLoader;

/** Loads the demo's connection runtime and receiver into the framework test process. */
trait LoadsSolarSystemModel
{
    private static ClassLoader $solarSystemModelLoader;

    /** Registers the project namespace for the duration of this test class. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$solarSystemModelLoader = new ClassLoader();
        self::$solarSystemModelLoader->addPsr4('Demo\\SolarSystemModel\\', __DIR__ . '/../../../demo/solar-system-model/backend');
        self::$solarSystemModelLoader->register();
    }

    /** Releases the loader after the last case. */
    public static function tearDownAfterClass(): void
    {
        self::$solarSystemModelLoader->unregister();
        parent::tearDownAfterClass();
    }
}
