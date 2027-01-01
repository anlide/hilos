<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

/** Snapshot of the releases an external attempt has identified so far. */
final readonly class CatalogSourceVersions
{
    /**
     * @param ?string $cldr CLDR release, if known
     * @param ?string $flagIcons Flag Icons release, if known
     */
    public function __construct(
        public ?string $cldr,
        public ?string $flagIcons,
    ) {
    }
}
