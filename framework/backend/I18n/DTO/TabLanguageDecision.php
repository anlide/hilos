<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

/** The tab's settled language and region, with the outcome of the address rung. */
final readonly class TabLanguageDecision
{
    /**
     * @param TabLanguage $tab Language and region of the tab
     * @param bool $byAddress Whether the language ladder took the language of the tab's address
     */
    public function __construct(
        public TabLanguage $tab,
        public bool $byAddress,
    ) {
    }
}
