<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\I18n\Translation\TabTranslationDecision;

/** Unfinished first outcome shared by the worker mirror and its bound copies. */
final class PageOpeningRetry
{
    /**
     * @param ?TabTranslationDecision $decision Recipient and decision of the queued opening
     * @param array<string, TableWindowDescriptorDTO> $windows Original reports, separate from the attempt's draft
     * @param bool $refused Whether the opening awaits a domain refusal
     */
    public function __construct(
        public ?TabTranslationDecision $decision,
        public array $windows,
        public bool $refused,
    ) {
    }

    /** Drop the reports and the reference to the connection row in every copy of this opening. */
    public function finish(): void
    {
        $this->decision = null;
        $this->windows = [];
        $this->refused = false;
    }
}
