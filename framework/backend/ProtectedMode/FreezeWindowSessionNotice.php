<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use WeakReference;

/** One session's notification obligation in the installed generation. */
final class FreezeWindowSessionNotice
{
    /** @var ?WeakReference<FreezeWindowSessionAuthority> A local 101 can join authority still retained by a sender */
    public ?WeakReference $authority = null;

    /** @var ?Closure(): void Requeues the original tabs and any unfinished pair */
    public ?Closure $resume = null;

    public bool $scheduled = false;

    public bool $complete = false;

    /** Retires the original cohort cursor. Transport queues retain their pending permissions. */
    public function finish(): void
    {
        $this->complete = true;
        $this->resume = null;
        $authority = $this->authority?->get();
        if ($authority !== null) {
            $authority->original = null;
        }
    }
}
