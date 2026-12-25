<?php

declare(strict_types=1);

namespace Hilos\Mcp;

/** How a call handed to its executor ended, as the server that sent it learns it. */
enum McpOperationReplyStatus: string
{
    /** The operation ran and answered with a result. */
    case OK = 'ok';

    /** The call was refused, before the operation ran or by the operation itself. */
    case REFUSED = 'refused';

    /** The operation certainly did not start, wherever on its way the call failed. */
    case NOT_DELIVERED = 'not_delivered';

    /** Nobody can tell whether the operation ran. */
    case UNKNOWN = 'unknown';
}
