<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** What an operation that ran answers with: one JSON value, null included. */
final readonly class McpOperationResult
{
    /** @param array<array-key, mixed>|string|int|float|bool|null $value Value of the kind JSON decodes into, objects as maps */
    public function __construct(public array|string|int|float|bool|null $value)
    {
    }
}
