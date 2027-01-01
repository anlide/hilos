<?php

declare(strict_types=1);

namespace Hilos\API\Exception;

use Throwable;

/**
 * Exception thrown when an async HTTP response exceeds the configured byte limit.
 */
class AsyncHttpResponseTooLargeException extends AsyncHttpException
{
    /**
     * Creates response-too-large exception.
     *
     * @param int $maxBytes Configured maximum allowed bytes
     * @param int $observedBytes Observed or declared byte count that exceeded the limit
     * @param ?Throwable $previous Previous exception
     */
    public function __construct(
        public readonly int $maxBytes,
        public readonly int $observedBytes,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            "Async HTTP response exceeded limit of {$maxBytes} bytes (observed {$observedBytes} bytes)",
            previous: $previous,
        );
    }
}
