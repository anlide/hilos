<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Fixtures;

use Closure;
use Demo\EcommerceShop\Database\Database;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\MigrationClaim;
use Hilos\Database\MigrationClaimHolder;
use Hilos\HilosException;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use Hilos\Tests\Fixtures\TriggerSourceState;
use ReflectionProperty;
use Throwable;

/** Installs the shop's committed triggers outside the case transaction and restores the previous journal and catalog. */
trait ProjectTriggers
{
    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    /** @var array<string, int> Journal row high water marks before the case */
    private array $baseline = [];

    /** @var list<array<string, mixed>>|null Original catalog once this fixture starts changing triggers */
    private ?array $originalTriggers = null;

    /** @var ?int Caller connection restored at the end of the case */
    private ?int $originalIndex = null;

    private ?TriggerSourceState $source = null;

    /** @var list<array{ReflectionProperty, mixed}> Previous migration track */
    private array $track = [];

    /** Call after database initialization and before opening a rollback scope. */
    protected function installProjectTriggers(): void
    {
        try {
            $this->originalIndex = Database::getCurrentIndex();
            $this->source = new TriggerSourceState();
            foreach ([
                new ReflectionProperty(Migration::class, 'migrationListPath'),
                new ReflectionProperty(Migration::class, 'migrationName'),
            ] as $property) {
                $this->track[] = [$property, $property->getValue()];
            }
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $path = dirname(__DIR__, 2) . '/backend/Database/Migration';
            Migration::setMigrationListPath($path);
            Migration::setMigrationName('Schema');
            JournalTriggerFiles::setPath($path . '/Triggers');
            $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
            foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
                $this->baseline[$table] = (int)Database::sql(
                    "SELECT COALESCE(MAX(`id`), 0) AS `id` FROM {$database}.`{$table}`",
                    tryReconnect: false,
                )->field('id');
            }
            $this->originalTriggers = TriggerCatalog::read();
            self::installTriggers();
        } catch (Throwable $failure) {
            FixtureCleanup::run(static fn () => throw $failure, $this->releaseProjectTriggers(...));
        }
    }

    /**
     * Releases the journal and catalog after the rollback or the cleanup of committed rows.
     *
     * @param callable(): mixed ...$removeRows Cleanup of rows committed by this case
     */
    protected function releaseProjectTriggers(callable ...$removeRows): void
    {
        if ($this->originalIndex === null) {
            return;
        }
        $steps = [];
        if ($this->originalTriggers !== null) {
            $steps = $removeRows;
            $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
            foreach ($this->baseline as $table => $id) {
                $steps[] = static fn () => Database::sqlRun("DELETE FROM {$database}.`{$table}` WHERE `id` > ?", [$id],
                    tryReconnect: false, index: DatabaseConnectionDefaults::PRIMARY_INDEX);
            }
            $steps[] = fn () => TriggerCatalog::replace($this->originalTriggers);
        }
        $steps[] = fn () => Database::useConnection($this->originalIndex);
        foreach ($this->track as [$property, $value]) {
            $steps[] = static fn () => $property->setValue(null, $value);
        }
        $restored = false;
        try {
            FixtureCleanup::run(
                static function () use ($steps, &$restored): void {
                    FixtureCleanup::run(...$steps);
                    $restored = true;
                },
                function () use (&$restored): void {
                    $this->source?->restore($restored);
                },
            );
        } finally {
            $this->originalIndex = null;
        }
    }

    /**
     * @param (Closure(): void)|null $apply Override used to simulate an installation failure
     * @param (Closure(MigrationClaimHolder): void)|null $release Override used to simulate a release failure
     * @throws HilosException When the primary rollout claim or trigger installer fails
     */
    private static function installTriggers(?Closure $apply = null, ?Closure $release = null): void
    {
        $index = Database::getCurrentIndex();
        $holder = null;
        FixtureCleanup::run(
            static function () use ($index, &$holder, $apply): void {
                Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
                $claim = MigrationClaimHolder::process();
                MigrationClaim::take($claim);
                $holder = $claim;

                Database::useConnection($index);
                ($apply ?? JournalTriggerInstaller::apply(...))();
            },
            static function () use (&$holder, $release): void {
                if ($holder !== null) {
                    Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
                    ($release ?? MigrationClaim::release(...))($holder);
                }
            },
            static fn () => Database::useConnection($index),
        );
    }
}
