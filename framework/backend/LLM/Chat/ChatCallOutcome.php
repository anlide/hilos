<?php

declare(strict_types=1);

namespace Hilos\LLM\Chat;

/** @internal Terminal outcomes recorded in the LLM journal. */
enum ChatCallOutcome: string
{
    case OK = 'ok';
    case TRANSPORT_ERROR = 'transport_error';
    case HTTP_ERROR = 'http_error';
    case TIMEOUT = 'timeout';
    case INVALID_RESPONSE = 'invalid_response';
    case CANCELED = 'canceled';
}
