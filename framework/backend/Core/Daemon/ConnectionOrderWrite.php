<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;

/** Receipt for the last byte of one connection order line in its original worker stream. */
final class ConnectionOrderWrite
{
    /** Whether the transport took a guarded line's first byte. */
    public private(set) bool $started = false;
    public private(set) bool $complete = false;
    public private(set) bool $refused = false;
    public private(set) ?int $end = null;

    /** @param ?Closure(): void $afterWrite Retirement due after the whole line and earlier first-byte observations */
    public function __construct(public readonly ?Closure $afterWrite = null)
    {
    }

    /** @param int $end Byte position immediately after the delimiter */
    public function admit(int $end): void
    {
        $this->end = $end;
    }

    /** Records when the transport took the first byte of a guarded line. */
    public function start(): void
    {
        $this->started = true;
    }

    /** Records that the line lost its authority before starting. */
    public function refuse(): void
    {
        $this->refused = true;
    }

    /** Records that the transport accepted the complete line, including its delimiter. */
    public function complete(): void
    {
        $this->complete = true;
    }
}
