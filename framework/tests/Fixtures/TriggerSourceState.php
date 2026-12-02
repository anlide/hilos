<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use ReflectionProperty;

/** Preserves the process-local trigger source around a test fixture. */
final class TriggerSourceState
{
    /** @var list<array{ReflectionProperty, mixed}> */
    private array $properties = [];

    public function __construct()
    {
        foreach ([
            new ReflectionProperty(JournalTriggerFiles::class, 'path'),
            new ReflectionProperty(CustomTriggerWriteColumnSource::class, 'snapshot'),
            new ReflectionProperty(CustomTriggerWriteColumnSource::class, 'offlinePreparationAllowed'),
        ] as $property) {
            $this->properties[] = [$property, $property->getValue()];
        }
    }

    /**
     * Restores the exact source once the database fixture is gone.
     *
     * @param bool $catalogRestored Whether the saved source can describe the live catalog again
     */
    public function restore(bool $catalogRestored = true): void
    {
        if (!$catalogRestored) {
            [$path, $value] = $this->properties[0];
            $path->setValue(null, $value);
            if (!JournalTriggerFiles::hasPath()) {
                JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
            }
            CustomTriggerWriteColumnSource::invalidate();
            return;
        }
        foreach ($this->properties as [$property, $value]) {
            $property->setValue(null, $value);
        }
    }
}
