<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

/**
 * A token with a half-open byte span in the original trigger body.
 *
 * @internal
 */
final readonly class CustomTriggerToken
{
    public int $end;

    /**
     * @param CustomTriggerTokenKind $kind Lexical category
     * @param string $text Verbatim bytes covered by the token
     * @param int $start Zero-based byte offset of the first byte
     * @param bool $qualified Whether the word follows a dot in a qualified name
     * @param ?bool $nationalString True for national strings, false for ordinary strings, null for other tokens
     * @param ?string $rewritten Escape or byte that the catalog rewrites, when present
     */
    public function __construct(
        public CustomTriggerTokenKind $kind,
        public string $text,
        public int $start,
        public bool $qualified = false,
        public ?bool $nationalString = null,
        public ?string $rewritten = null,
    ) {
        $this->end = $start + strlen($text);
    }
}
