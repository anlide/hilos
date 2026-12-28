<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** A position in one hosted holder journal. Versions coalesce changes from the same source. */
final class HostedHolderChange
{
    public ?self $next = null;
    public int $version = 0;
    public int $readers = 0;

    /**
     * @param int $sequence Position within this journal
     * @param ?string $nodeId Changed source, absent at the start of the journal
     */
    public function __construct(public readonly int $sequence, public readonly ?string $nodeId = null)
    {
    }
}
