<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * How a recognized MCP call ended, as analytics counts it.
 *
 * A refusal keeps the value it has among the outcomes of the MCP server.
 */
enum AnalyticsMcpOutcome: string
{
    /** The call ended with a result, an empty one included. */
    case OK = 'ok';

    /** The call failed on the way, or nobody can tell how it ended. */
    case ERROR = 'error';

    case SIGN_IN_REQUIRED = 'sign_in_required';
    case FORBIDDEN = 'forbidden';
    case WRONG_LEVEL = 'wrong_level';
    case INVALID_PARAMETERS = 'invalid_parameters';
    case NOT_FOUND = 'not_found';
}
