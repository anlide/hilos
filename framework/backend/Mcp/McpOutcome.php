<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** Why a call was refused. */
enum McpOutcome: string
{
    case SIGN_IN_REQUIRED = 'sign_in_required';
    case FORBIDDEN = 'forbidden';
    case WRONG_LEVEL = 'wrong_level';
    case INVALID_PARAMETERS = 'invalid_parameters';
    case NOT_FOUND = 'not_found';
}
