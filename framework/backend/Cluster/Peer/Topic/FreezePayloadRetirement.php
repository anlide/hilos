<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use WeakMap;

/** Pays for the storage of a freeze value after the last reader releases it. */
final class FreezePayloadRetirement
{
    /** A cursor can always earn one reservation even when it shares the dispatch. */
    public const int BYTES_PER_STEP = 4096;

    /** @var ?WeakMap<object, WeakMap<Closure(Generator<int, ?int>): void, bool>> Live process-local owners in registration order */
    private static ?WeakMap $owners = null;

    /** @var ?WeakMap<Closure(Generator<int, ?int>): void, true> Registrations without an owning budget */
    private static ?WeakMap $unavailableOwners = null;

    /**
     * @param Closure(Generator<int, ?int>): void $owner Existing receiver for freeze storage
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
     * @param Closure(Generator<int, ?int>): void $owner Registered retirement receiver
     * @return bool Whether the receiver still owns a budget for retirement
     */
    public static function isOwnerAvailable(Closure $owner): bool
    {
        return !isset(self::$unavailableOwners[$owner]);
    }

    /**
     * @param object $value Freeze data with exclusively owned component arrays
     * @param Closure(Generator<int, ?int>): void $owner Callback retained by the live owner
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
     * @return ?Closure(Generator<int, ?int>): void Last proof's owner, or the first live ordinary owner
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
     * @param array<array-key, mixed> ...$fields Independent component arrays owned by this value
     */
    public static function release(object $value, array ...$fields): void
    {
        $owner = self::owner($value);
        if ($owner !== null && array_any($fields, static fn (array $field): bool => $field !== [])) {
            $owner(self::walk($fields));
        }
    }

    /**
     * @param object $value Last reader of a scalar field
     * @param ?string $text Scalar whose storage needs a separate cursor only beyond one portion
     */
    public static function releaseLongText(object $value, ?string $text): void
    {
        if ($text !== null && strlen($text) > self::BYTES_PER_STEP) {
            self::release($value, [$text]);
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
     * @param int $bytes Logical byte cost of the next item
     * @return Generator<int, int> One reservation per portion, even for an item with no payload bytes
     */
    public static function portions(int $bytes): Generator
    {
        do {
            $portion = min(self::BYTES_PER_STEP, $bytes);
            yield $portion;
            $bytes -= $portion;
        } while ($bytes > 0);
    }

    /**
     * @param list<array<array-key, mixed>> $fields Arrays handed over by the departing value
     * @return Generator<int, int> Pay for each array entry before releasing it
     */
    private static function walk(array $fields): Generator
    {
        yield 0;
        while (($field = array_pop($fields)) !== null) {
            while ($field !== []) {
                $key = array_key_last($field);
                $value = $field[$key];
                $bytes = match (true) {
                    is_string($value) => strlen($value),
                    $value instanceof FreezeScannedText => strlen($value->value),
                    $value instanceof FreezeWindowAdmission => strlen($value->passHash) + strlen($value->sessionTokenHash),
                    $value instanceof FreezeProgressSeen => strlen($value->nodeId) + strlen($value->start),
                    default => 0,
                };
                foreach (self::portions($bytes + (is_string($key) ? strlen($key) : 0)) as $portion) {
                    yield $portion;
                }
                array_pop($field);
                if (is_array($value) && $value !== []) {
                    $fields[] = $field;
                    $field = $value;
                }
                unset($value);
            }
        }
    }
}
