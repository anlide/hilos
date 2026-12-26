<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * Fixes the collector's intake clock for the same-millisecond case in its PHPUnit child.
 *
 * @param bool $asFloat Whether to return epoch seconds as a float
 * @return string|float Fixed epoch in the requested microtime format
 */
function microtime(bool $asFloat = false): string|float
{
    $seconds = 1767225600;

    return $asFloat ? (float)$seconds : "0.00000000 $seconds";
}
