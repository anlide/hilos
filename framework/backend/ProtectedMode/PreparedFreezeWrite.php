<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use JsonException;

/** One unpublished transition and the v2 bytes for its exact resulting row. */
final readonly class PreparedFreezeWrite
{
    /**
     * @param RtPreparedDraft $draft Prepared RT action and its sync basis
     * @param string|JsonException $payload Encoded v2 descriptor or the original save failure
     */
    public function __construct(public RtPreparedDraft $draft, public string|JsonException $payload)
    {
    }

    /**
     * @param ProtectedModeRuntime $row Currently mounted singleton
     * @return bool Whether the exact mounted row and sync basis still authorize the write
     */
    public function isCurrent(ProtectedModeRuntime $row): bool
    {
        return $row->freezeGenerationBasis()[0]->get() === $this->draft->owner && $this->draft->isCurrent();
    }
}
