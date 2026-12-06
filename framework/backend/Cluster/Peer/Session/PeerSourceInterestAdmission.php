<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** One physical publication attempt on an exact session, shared by its collection waits. */
final class PeerSourceInterestAdmission
{
    public private(set) ?float $refusedAt = null;
    public private(set) bool $usable = false;
    public private(set) bool $settled = false;

    /**
     * @param int $version Topic version carried by the frame
     * @param bool $snapshot Whether this is an initial picture
     */
    public function __construct(public readonly int $version, public readonly bool $snapshot)
    {
    }

    /**
     * @param bool $usable Whether the accepted frame continues the recipient's picture
     * @param ?float $refusedAt Local monotonic instant of physical refusal
     */
    public function settle(bool $usable, ?float $refusedAt): void
    {
        $this->usable = $usable;
        $this->refusedAt = $refusedAt;
        $this->settled = true;
    }
}
