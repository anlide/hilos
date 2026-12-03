<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Closure;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use ReflectionProperty;
use Throwable;


/** Preserves the process-local source and active connection around a trigger fixture. */
final class TriggerFixtureState
{
    private int $connectionIndex;

    /** @var list<array{ReflectionProperty, mixed}> */
    private array $properties = [];

    public function __construct()
    {
        $this->connectionIndex = Database::getCurrentIndex();
        foreach ([
            new ReflectionProperty(Migration::class, 'migrationListPath'),
            new ReflectionProperty(Migration::class, 'migrationName'),
            new ReflectionProperty(JournalTriggerFiles::class, 'path'),
            new ReflectionProperty(CustomTriggerWriteColumnSource::class, 'snapshot'),
            new ReflectionProperty(CustomTriggerWriteColumnSource::class, 'offlinePreparationAllowed'),
        ] as $property) {
            $this->properties[] = [$property, $property->getValue()];
        }
    }

    /**
     * Runs each independent cleanup step and propagates the first failure.
     *
     * @param callable(): mixed ...$steps Cleanup steps in execution order
     */
    public static function cleanUp(callable ...$steps): void
    {
        FixtureCleanup::run(...$steps);
    }

    /**
     * @param array<string, int> Journal high water marks in child-before-parent order
     * @param callable(): mixed ...$rows Fixture-owned row cleanup, in dependency order
     */
    public static function cleanUpJournal(array $baseline, callable ...$rows): void
    {
        $steps = [
            static fn () => Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX),
            static fn () => Database::setJournalReceiptId(null),
            ...$rows,
            static fn () => self::removeJournalRows($baseline),
        ];
        self::cleanUp(...$steps);
    }

    /** @return array<string, int> Journal high water marks in child-before-parent cleanup order */
    public static function journalBaseline(): array
    {
        $baseline = [];
        foreach ([
            'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
            'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
        ] as $table) {
            $baseline[$table] = (int)Database::sql("SELECT COALESCE(MAX(`id`), 0) AS `id` FROM `{$table}`",
                index: ChangeLogDatabase::CONNECTION_INDEX)->field('id');
        }
        return $baseline;
    }

    /** @param array<string, int> Journal high water marks in child-before-parent order */
    public static function removeJournalRows(array $baseline): void
    {
        if ($baseline === []) {
            return;
        }
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $steps = [];
        foreach ($baseline as $table => $id) {
            $steps[] = static fn () => Database::sqlRun("DELETE FROM {$journal}.`{$table}` WHERE `id` > ?", [$id],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
        self::cleanUp(...$steps);
    }

    /** @return list<array<string, mixed>> Executable primary trigger definitions in execution order */
    public static function catalog(): array
    {
        return TriggerCatalog::read();
    }

    /**
     * Replaces the live test catalog, or only the names changed by a scoped fixture.
     *
     * @param list<array<string, mixed>> $original Executable trigger definitions in execution order
     * @param ?list<string> $names Changed trigger names, or null to restore the full catalog
     */
    public static function replaceCatalog(array $original, ?array $names = null): void
    {
        TriggerCatalog::replace($original, $names);
    }

    /**
     * Restores the connection and the exact source state once the physical catalog is back.
     *
     * @param ?Closure(): void $restoreCatalog Physical cleanup, or null if the fixture never changed the catalog
     */
    public function restoreAfter(?Closure $restoreCatalog = null): void
    {
        $catalogRestored = false;
        self::cleanUp(
            static function () use ($restoreCatalog, &$catalogRestored): void {
                $restoreCatalog?->__invoke();
                $catalogRestored = true;
            },
            function () use (&$catalogRestored): void {
                $this->restore($catalogRestored);
            },
        );
    }

    /**
     * Restores the source after a separately managed physical cleanup.
     *
     * @param bool $catalogRestored Whether the saved source can describe the live catalog again
     */
    public function restore(bool $catalogRestored = true): void
    {
        try {
            Database::useConnection($this->connectionIndex);
        } catch (Throwable $failure) {
            $catalogRestored = false;
        }
        foreach ($this->properties as [$property, $value]) {
            if ($catalogRestored || $property->getDeclaringClass()->getName() !== CustomTriggerWriteColumnSource::class) {
                $property->setValue(null, $value);
            }
        }
        if (!$catalogRestored) {
            if (!JournalTriggerFiles::hasPath()) {
                JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
            }
            CustomTriggerWriteColumnSource::invalidate();
        }
        if (isset($failure)) {
            throw $failure;
        }
    }
}
