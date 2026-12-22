<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Catalog address at which an operation is offered. */
enum McpAddress: string
{
    case SITE = 'site';
    case ADMIN = 'admin';
    case BOTH = 'both';
}
