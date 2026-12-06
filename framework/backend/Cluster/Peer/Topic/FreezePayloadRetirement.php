<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use WeakMap;

/** Pays for the storage of a freeze value after the last reader releases it. */
final class FreezePayloadRetirement
{
    /** @var ?WeakMap<object, WeakMap<Closure(Generator<int, void>): void, bool>> Live process-local owners in registration order */
    private static ?WeakMap $owners = null;

    /** @var ?WeakMap<Closure(Generator<int, void>): void, true> Registrations without an owning budget */
    private static ?WeakMap $unavailableOwners = null;

    /**
     * @param Closure(Generator<int, void>): void $owner Existing receiver for freeze storage
     * @param bool $available Whether it can continue accepted work now or on an ordinary rebind
     */
    public static function setOwnerAvailable(Closure $owner, bool $available): void
    {
        self::$unavailableOwners ??= new WeakMap();
        if ($available) {
            unset(self::$unavailableOwners[$owner]);
        } else {
            self::$unavailableOwners[$owner] = true;
        }
    }

    /**
     * @param Closure(Generator<int, void>): void $owner Registered retirement receiver
     * @return bool Whether the receiver still owns a budget for retirement
     */
    public static function isOwnerAvailable(Closure $owner): bool
    {
        return !isset(self::$unavailableOwners[$owner]);
    }

    /**
     * @param object $value Freeze data with exclusively owned component arrays
     * @param Closure(Generator<int, void>): void $owner Callback retained by the live owner
     * @param bool $prefer Whether this owner is relinquishing a diagnostic proof
     */
    public static function bind(object $value, Closure $owner, bool $prefer = false): void
    {
        self::$owners ??= new WeakMap();
        $owners = self::$owners[$value] ??= new WeakMap();
        $owners[$owner] = $prefer || ($owners[$owner] ?? false);
    }

    /**
     * @param object $value Freeze data with exclusively owned component arrays
     * @return ?Closure(Generator<int, void>): void Last proof's owner, or the first live ordinary owner
     */
    public static function owner(object $value): ?Closure
    {
        $first = null;
        foreach (self::$owners[$value] ?? [] as $owner => $preferred) {
            if (!self::isOwnerAvailable($owner)) {
                continue;
            }
            if ($preferred) {
                return $owner;
            }
            $first ??= $owner;
        }
        return $first;
    }

    /**
     * @param object $value Value whose last reader left
     * @param array<array-key, scalar> ...$fields Independent component arrays owned by this value
     */
    public static function release(object $value, array ...$fields): void
    {
        $owner = self::owner($value);
        if ($owner !== null && array_any($fields, static fn (array $field): bool => $field !== [])) {
            $owner(self::walk($fields));
        }
    }

    /**
     * @template Key of array-key
     * @template Value of scalar
     * @param array<Key, Value> $source Native data at a read or construction boundary
     * @return array<Key, Value> Independent array in the original order, with the original keys
     */
    public static function copy(array $source): array
    {
        $copy = [];
        foreach ($source as $key => $value) {
            $copy[$key] = $value;
        }
        return $copy;
    }

    /**
     * @param list<array<array-key, scalar>> $fields Arrays handed over by the departing value
     * @return Generator<int, void> One array entry per step after the destructor has returned
     */
    private static function walk(array $fields): Generator
    {
        yield;
        while (($field = array_pop($fields)) !== null) {
            while ($field !== []) {
                array_pop($field);
                yield;
            }
        }
    }
}
