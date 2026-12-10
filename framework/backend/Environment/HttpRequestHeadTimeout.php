<?php

declare(strict_types=1);

namespace Hilos\Environment;

/**
 * Accepted request head timeout and the original source reported to the operator.
 *
 * @internal
 */
final readonly class HttpRequestHeadTimeout
{
    /**
     * @param int $milliseconds Timeout checked by the catalog reader
     * @param EnvResolution $resolution Original value and source of that timeout
     */
    public function __construct(
        public int $milliseconds,
        public EnvResolution $resolution,
    ) {
    }
}
