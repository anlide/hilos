<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

/** Snapshot of one accepted update attempt; it carries neither the work nor its progress. */
final readonly class CatalogUpdateRun
{
    /**
     * @param string $runId Id of this attempt alone, 32 lowercase hex digits
     * @param CatalogUpdateRequest $request What the attempt was asked to cover
     */
    public function __construct(
        public string $runId,
        public CatalogUpdateRequest $request,
    ) {
    }
}
