<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** The original cohort of one full photograph in the freeze publisher. */
final readonly class FreezeCircleBroadcast
{
    /**
     * @param int $term Authority that published the photograph
     * @param string $generation Full freeze photographed
     * @param int $version Last preceding freeze publication
     * @param int $throughSlot Last session slot in the captured roster
     */
    public function __construct(
        public int $term,
        public string $generation,
        public int $version,
        public int $throughSlot,
    ) {
    }
}
