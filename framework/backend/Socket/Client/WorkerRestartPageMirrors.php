<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Hilos\Core\Daemon\PeerPageOpening;

/** Identity mirror openings of a numbered stop on one worker connection. */
final class WorkerRestartPageMirrors
{
    /** @var ?array<string, array<string, PeerPageOpening>> Identity openings at the stop report, by socket and token */
    public ?array $stoppedOpenings = null;

    /** @var ?array<string, array<string, PeerPageOpening>> Old openings omitted by the first START, null until it is ordered */
    public ?array $omittedOpenings = null;

    /** An ordinary stop behind START clears KEEP while the START report still needs the snapshot. */
    public bool $keeping = true;

    /**
     * @param int $stopId Stop that retained the mirrors
     * @param ?string $generation Original placement generation, when known
     */
    public function __construct(public readonly int $stopId, public readonly ?string $generation)
    {
    }
}
