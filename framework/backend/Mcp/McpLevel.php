<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Declared effect of an operation. */
enum McpLevel: string
{
    case READ = 'read';
    case CHANGE = 'change';
    case DELETE = 'delete';
}
