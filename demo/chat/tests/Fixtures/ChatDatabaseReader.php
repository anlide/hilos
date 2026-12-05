<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Demo\Chat\Database\Database;
use Demo\Chat\Hilos;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos as HilosFacade;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\FixtureCleanup;
use ReflectionProperty;
use Throwable;

/** Reuses a ready Chat database or prepares a complete replacement on private slots. */
final class ChatDatabaseReader
{
    private readonly int $index;

    private ?DatabaseFixtureScope $scope = null;

    /** @var list<array{ReflectionProperty, ?object, mixed}> Context held while bootstrapping Hilos */
    private array $context = [];

    public function __construct()
    {
        $this->index = Database::getCurrentIndex();
    }

    /** @param bool $initHilos Whether the caller needs the shared application facade */
    public function open(bool $initHilos = true): void
    {
        $indices = Database::getConfiguredIndices();
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $connected = Database::isConnected($primary) && Database::isConnected($journal);
        $initializeFacade = $initHilos && Hilos::$db === null;
        if ($connected && Schema::isInitialized($primary) && !$initializeFacade) {
            Database::useConnection($primary);
            return;
        }

        try {
            if ($initializeFacade) {
                $this->captureContext();
            }
            $this->scope = new DatabaseFixtureScope($primary, $journal);
            if ($connected) {
                Database::connect($primary);
                Database::connect($journal);
            } else {
                Database::openConnections();
            }
            Database::useConnection($primary);
            Schema::initialize($primary);
            if ($initializeFacade) {
                Hilos::init();
            }
        } catch (Throwable $failure) {
            FixtureCleanup::run(static fn () => throw $failure, $this->restore(...));
        }
        // A successful cold bootstrap becomes the shared installation. A replacement of live slots stays private.
        if ($indices === []) {
            $this->scope = null;
            $this->context = [];
        }
    }

    /** @param bool $baselineRestored Whether any caller-owned physical changes have been undone */
    public function restore(bool $baselineRestored = true): void
    {
        $scope = $this->scope;
        $this->scope = null;
        FixtureCleanup::run(
            function (): void {
                foreach ($this->context as [$property, $owner, $value]) {
                    $property->setValue($owner, $value);
                }
                $this->context = [];
            },
            function () use ($scope, $baselineRestored): void {
                if ($scope !== null) {
                    $scope->restore($baselineRestored);
                } elseif (in_array($this->index, Database::getConfiguredIndices(), true)) {
                    Database::useConnection($this->index);
                }
            },
        );
    }

    /** Captures the facade contexts before initialization can replace or bind them. */
    private function captureContext(): void
    {
        foreach ([
            HilosFacade::class => ['env', 'setting', 'db', 'rt', 'browser', 'sr', 'table', 'notify', 'files', 'mail', 'sms', 'fs', 'appClass'],
            SourceChangeBus::class => ['mirrors', 'reactions', 'provenance'],
            SourceInterestRegistry::class => ['byConsumer', 'states'],
        ] as $class => $names) {
            foreach ($names as $name) {
                $property = new ReflectionProperty($class, $name);
                $this->context[] = [$property, null, $property->getValue()];
            }
        }
        if (Hilos::$setting !== null) {
            // Hilos::init() reads the catalog even when it reuses the incoming accessor.
            $property = new ReflectionProperty(SettingsAccessor::class, 'catalogCache');
            $this->context[] = [$property, Hilos::$setting, $property->getValue(Hilos::$setting)];
        }
        if (Hilos::$browser !== null) {
            $property = new ReflectionProperty(BrowserContext::class, 'hilosClass');
            $this->context[] = [$property, Hilos::$browser, $property->getValue(Hilos::$browser)];
        }
    }
}
