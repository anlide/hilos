<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Minimum access declared by an operation. */
enum McpAccess: string
{
    case GUEST = 'guest';
    case USER = 'user';
    case ADMIN = 'admin';
}
