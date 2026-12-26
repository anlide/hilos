<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use ErrorException;

/**
 * Keeps what a client sent out of the journal when project code working on its call raises a PHP error.
 *
 * PHP quotes values in its messages, a missing array key for one. The worker's error handler writes the
 * message down before it throws, so catching the exception comes too late.
 */
final class McpOperationErrorMask
{
    /**
     * Runs the work while every PHP error in it is reported by the error class and, when given, the number of the call.
     *
     * The handler that was in place still receives each error and decides what follows; only the message
     * is replaced. Whatever the work throws passes through.
     *
     * @template T
     * @param ?string $correlationId Id of the call, or null for work that does not know it
     * @param callable(): T $work Code that is given the client's values
     * @return T Result of the work
     */
    public static function run(?string $correlationId, callable $work): mixed
    {
        $previous = get_error_handler();
        $subject = $correlationId === null ? 'MCP operation' : "MCP operation #{$correlationId}";
        $diagnostic = "{$subject} raised a PHP error: " . ErrorException::class;
        set_error_handler(static fn (int $severity, string $message, string $file, int $line): bool => $previous !== null
            && $previous($severity, $diagnostic, $file, $line) !== false);
        try {
            return $work();
        } finally {
            restore_error_handler();
        }
    }
}
