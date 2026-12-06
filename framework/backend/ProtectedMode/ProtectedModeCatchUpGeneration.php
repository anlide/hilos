<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

/** A peer's possible occupation of one generation and its first catch-up deadline. */
final class ProtectedModeCatchUpGeneration
{
    public ?float $deadline = null;

    public bool $alerted = false;

    public ?string $phase = null;

    /**
     * @param string $id Exact freeze generation
     * @param string $position Local admission ordinal, encoded for ordered traversal
     * @param ?string $operation Operation established by the intent, if known
     */
    public function __construct(
        public readonly string $id,
        public readonly string $position,
        public ?string $operation,
    ) {
    }
}
