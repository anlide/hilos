<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

/** Result of one tab's language calculation and its acceptance on the connection. */
final readonly class TabLanguageSettlement
{
    /**
     * @param ?TabLanguageDecision $decision Language and region, or null while the default language has no row
     * @param ?int $translationRevision Revision accepted for this decision, or null without a connection row to confirm it
     */
    public function __construct(
        public ?TabLanguageDecision $decision,
        public ?int $translationRevision,
    ) {
    }
}
