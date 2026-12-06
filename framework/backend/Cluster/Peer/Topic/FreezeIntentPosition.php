<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** Identity of one publication and the facts learned when it takes a session position. */
final readonly class FreezeIntentPosition
{
    /**
     * @param int $term Authority declared by the publication
     * @param ?string $generation Generation that the recipient could apply
     * @param ?string $operation Operation for the catch-up obligation, when occupied
     */
    public function __construct(public int $term, public ?string $generation, public ?string $operation)
    {
    }
}
