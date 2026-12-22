<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Origin of an operation declaration. */
enum McpSource: string
{
    case HILOS = 'hilos';
    case PROJECT = 'project';
}
