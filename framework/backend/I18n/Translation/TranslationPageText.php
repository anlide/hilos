<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * Heading, breadcrumb caption and lead of a page as one source declares them on one tag.
 *
 * Null is a field the declaration left out, an empty string is a field it declared empty.
 */
final readonly class TranslationPageText
{
    /**
     * @param string|null $label Heading of the page
     * @param string|null $breadcrumb Breadcrumb caption; declared empty, it omits the link
     * @param string|null $lead One-line description under the heading
     */
    public function __construct(
        public ?string $label,
        public ?string $breadcrumb,
        public ?string $lead,
    ) {
    }
}
