<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Widget metadata available to an operation declaration. */
enum McpWidget: string
{
    case CONFIRM = 'confirm';
    case STATUS = 'status';
    case CARDS = 'cards';
    case TABLE = 'table';
}
