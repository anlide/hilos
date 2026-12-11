<?php

declare(strict_types=1);

namespace Hilos\LLM\DTO;

/**
 * Generated text and the independently reported token counts for one response.
 */
final readonly class ChatGenerateResult
{
    /**
     * @param string $text Generated text
     * @param ?int $inputTokens Input token count, or null when unavailable
     * @param ?int $outputTokens Output token count, or null when unavailable
     */
    public function __construct(
        public string $text,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
    ) {
    }
}
