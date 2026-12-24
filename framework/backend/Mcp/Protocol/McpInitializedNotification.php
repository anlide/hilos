<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Constants\HttpConstants;

/** Judged notifications/initialized. It has no id to answer, so its status is the whole answer. */
enum McpInitializedNotification
{
    case ACCEPTED;
    case REFUSED;

    /** @return int Status of the HTTP response with an empty body */
    public function httpStatus(): int
    {
        return $this === self::ACCEPTED ? HttpConstants::HTTP_ACCEPTED : HttpConstants::HTTP_BAD_REQUEST;
    }
}
