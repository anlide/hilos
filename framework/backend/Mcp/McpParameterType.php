<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Types available in an operation's parameter declaration. */
enum McpParameterType: string
{
    case STRING = 'string';
    case INTEGER = 'integer';
    case NUMBER = 'number';
    case BOOLEAN = 'boolean';
    case OBJECT = 'object';
}
