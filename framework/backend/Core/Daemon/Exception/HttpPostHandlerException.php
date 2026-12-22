<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon\Exception;

use Hilos\HilosException;

/**
 * An unexpected POST handler failure carrying only the request address, number and failure class.
 */
final class HttpPostHandlerException extends HilosException
{
}
