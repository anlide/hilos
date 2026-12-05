<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Closure;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerSourceState;
use ReflectionProperty;
use Throwable;


/** Preserves the process-local source and active connection around a trigger fixture. */
final class TriggerFixtureState
{
    private int $connectionIndex;

    /** @var list<array{ReflectionProperty, mixed}> */
    private array $properties = [];

    private TriggerSourceState $source;

    /** Whether the saved source names a trigger directory; without one the chat directory is the fallback. */
    private bool $hadPath;

    public function __construct()
    {
        $this->connectionIndex = Database::getCurrentIndex();
        foreach ([
            new ReflectionProperty(Migration::class, 'migrationListPath'),
            new ReflectionProperty(Migration::class, 'migrationName'),
        ] as $property) {
            $this->properties[] = [$property, $property->getValue()];
        }
        $this->source = new TriggerSourceState();
        $this->hadPath = JournalTriggerFiles::hasPath();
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
        FixtureCleanup::run(...$steps);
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
        FixtureCleanup::run(...$steps);
    }

    /**
     * Restores the connection and the exact source state once the physical catalog is back.
     *
     * @param ?Closure(): void $restoreCatalog Physical cleanup, or null if the fixture never changed the catalog
     */
    public function restoreAfter(?Closure $restoreCatalog = null): void
    {
        $catalogRestored = false;
        FixtureCleanup::run(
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
            $property->setValue(null, $value);
        }
        $this->source->restore($catalogRestored);
        if (!$catalogRestored && !$this->hadPath) {
            JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        }
        if (isset($failure)) {
            throw $failure;
        }
    }
}
