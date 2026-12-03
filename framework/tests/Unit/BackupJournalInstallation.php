<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Hilos;
use ReflectionProperty;

/**
 * An installation that takes a full copy's journal inside the archive window, for the backup cases that need one.
 *
 * Two things make it one: the facade declares the journal, and the journal's connection is
 * configured. Neither connects to anything. What it replaced is put back by {@see unmount()}.
 */
final class BackupJournalInstallation
{
    /**
     * @param string $previousAppClass Facade the installation replaced
     * @param array<int, mixed> $previousConfigurations Connection configuration it replaced
     */
    private function __construct(
        private readonly string $previousAppClass,
        private readonly array $previousConfigurations,
    ) {
    }

    /**
     * @param bool $journalConnection Whether the journal's connection is configured beside the declared feature
     * @return self Installation to unmount on tear-down
     */
    public static function mount(bool $journalConnection = true): self
    {
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $configurations = new ReflectionProperty(Database::class, 'configurations');
        $installation = new self($appClass->getValue(), $configurations->getValue());
        $appClass->setValue(null, BackupJournalTestHilos::class);
        if ($journalConnection) {
            Database::configure(index: ChangeLogDatabase::CONNECTION_INDEX, database: 'backup_unit-change-log');
        }

        return $installation;
    }

    /** Puts back the facade and the connection configuration. */
    public function unmount(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        new ReflectionProperty(Database::class, 'configurations')->setValue(null, $this->previousConfigurations);
    }
}

/**
 * Facade of an installation that declares the journal; only its feature list is read.
 */
abstract class BackupJournalTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];
}
