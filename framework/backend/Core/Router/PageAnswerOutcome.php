<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

/**
 * Main frame accepted into the router FIFO for one page answer attempt.
 */
enum PageAnswerOutcome
{
    case None;
    case Response;
    case Moved;
    case Error;
}
