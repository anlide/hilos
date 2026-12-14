<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Placement\PageMirrorProof;

/** Comparison and pending notification for a continuous local interest. */
final class PageMirrorObservation
{
    public ?PageMirrorProof $basis = null;
    public ?PageMirrorProof $usable = null;
    public ?int $through = null;
}
