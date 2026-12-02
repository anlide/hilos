<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Closure;
use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Schema\Schema;
use ReflectionProperty;

/** Holds the incoming physical sessions outside a test that replaces or closes its own slots. */
final class DatabaseFixtureScope
{
    /** @var list<string> Static maps keyed by connection index */
    private const array SLOT_FIELDS = [
        'configurations', 'connections', 'resultSets', 'lastSql', 'transactions', 'closedByHand',
        'unreachable', 'reconnectWithoutRetry', 'sqlReadBoundaries',
    ];

    /** @var list<array{ReflectionProperty, mixed}> State held while the fixture operates */
    private array $baseline = [];

    private readonly TriggerSourceState $source;

    /** @var list<int> Slots owned by this scope, or empty to own all slots */
    private readonly array $indices;

    private bool $restored = false;

    /**
     * @param int ...$indices Slots to isolate, or none to isolate all existing and newly added slots
     */
    public function __construct(int ...$indices)
    {
        $this->indices = $indices;
        $this->source = new TriggerSourceState();
        foreach (self::SLOT_FIELDS as $field) {
            $property = new ReflectionProperty(Database::class, $field);
            $values = $property->getValue();
            $this->baseline[] = [$property, $values];
            if ($field !== 'configurations') {
                $property->setValue(null, $indices === [] ? [] : array_diff_key($values, array_flip($indices)));
            }
        }
        foreach ([
            new ReflectionProperty(Database::class, 'databaseBindings'),
            new ReflectionProperty(Database::class, 'currentIndex'),
            new ReflectionProperty(Database::class, 'transactionIndex'),
            new ReflectionProperty(Database::class, 'journalReceiptId'),
            new ReflectionProperty(Database::class, 'returnsAfterLoss'),
            new ReflectionProperty(Schema::class, 'initialized'),
            new ReflectionProperty(Schema::class, 'tables'),
            new ReflectionProperty(Migration::class, 'initialized'),
            new ReflectionProperty(Migration::class, 'migrationListPath'),
            new ReflectionProperty(Migration::class, 'migrationName'),
        ] as $property) {
            $this->baseline[] = [$property, $property->getValue()];
        }
        foreach ($indices === [] ? Database::getConfiguredIndices() : $indices as $index) {
            Schema::reset($index);
            Migration::reset($index);
        }
    }

    /**
     * Runs a self-contained connection operation surrounded by its original process state.
     *
     * @param Closure(): void $operation Case using the temporary slots
     * @param int ...$indices Slots owned by the operation, or none for all slots
     */
    public static function run(Closure $operation, int ...$indices): void
    {
        $scope = new self(...$indices);
        FixtureCleanup::run($operation, $scope->restore(...));
    }

    /**
     * Restores held handles, including an originally closed slot, before the trigger source.
     *
     * @param bool $baselineRestored Whether any physical changes to the original schemas were undone
     */
    public function restore(bool $baselineRestored = true): void
    {
        if ($this->restored) {
            return;
        }
        $steps = [];
        foreach ($this->indices === [] ? Database::getConfiguredIndices() : $this->indices as $index) {
            if (Database::isConnected($index)) {
                $steps[] = static fn () => Database::close($index);
            }
        }
        $steps[] = function (): void {
            foreach ($this->baseline as [$property, $value]) {
                $property->setValue(null, $value);
            }
            $this->restored = true;
        };
        $steps[] = fn () => $this->source->restore($baselineRestored && $this->restored);
        FixtureCleanup::run(...$steps);
    }
}
