<?php

declare(strict_types=1);

namespace Hilos\Utils\Helpers;

/**
 * Fixes the Status Works wire examples' clock at 2026-01-01 00:00:00 UTC.
 *
 * @param bool $asFloat Whether to return epoch seconds as a float
 * @return string|float Fixed epoch in the requested microtime format
 */
function microtime(bool $asFloat = false): string|float
{
    $seconds = 1767225600;
    return $asFloat ? (float) $seconds : "0.00000000 $seconds";
}
