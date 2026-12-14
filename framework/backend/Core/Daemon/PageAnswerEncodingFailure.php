<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Diagnostic from packing a full page answer for worker IPC. */
final readonly class PageAnswerEncodingFailure
{
    /** @param string $reason Encoder diagnostic without payload values */
    public function __construct(public string $reason)
    {
    }
}
