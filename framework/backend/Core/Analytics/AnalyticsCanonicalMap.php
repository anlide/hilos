<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * One order for the keys of a decoded JSON map, so that maps differing only in key order read as one.
 *
 * The JSON dictionaries of the writer are stored in this order, and the master compares the
 * parameters of an open page by it. The master is the stricter of the two: it also tells apart
 * types that JSON text writes alike, such as 1 and 1.0.
 */
final class AnalyticsCanonicalMap
{
    /**
     * Sorts maps by key at every level; the order of a list is part of its value and stays.
     *
     * @param mixed $value Decoded JSON value
     * @return mixed Same value with its maps key-sorted
     */
    public static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = self::sorted($item);
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Compares two maps by value and type, leaving out only the order of their keys.
     *
     * @param ?array<string, mixed> $first Decoded map; null and an empty map are the same
     * @param ?array<string, mixed> $second Decoded map; null and an empty map are the same
     * @return bool True when the maps hold the same keys and values
     */
    public static function same(?array $first, ?array $second): bool
    {
        return self::sorted($first ?? []) === self::sorted($second ?? []);
    }
}
