<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Receipt for the last byte of one connection order line in its original worker stream. */
final class ConnectionOrderWrite
{
    public private(set) bool $complete = false;
    public private(set) bool $refused = false;
    public private(set) ?int $end = null;

    /** @param int $end Byte position immediately after the delimiter */
    public function admit(int $end): void
    {
        $this->end = $end;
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
