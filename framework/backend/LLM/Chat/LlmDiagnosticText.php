<?php

declare(strict_types=1);

namespace Hilos\LLM\Chat;

use SensitiveParameter;

/** @internal Redaction for diagnostics of an LLM attempt. */
final class LlmDiagnosticText
{
    /**
     * @param string $text Diagnostic text before normalization or truncation
     * @param ?string $apiKey Known API key of this attempt, if present
     * @return string Text with exact occurrences of the non-empty key replaced by [redacted]
     */
    public static function redactApiKey(#[SensitiveParameter] string $text, #[SensitiveParameter] ?string $apiKey): string
    {
        return $apiKey === null || $apiKey === '' ? $text : str_replace($apiKey, '[redacted]', $text);
    }
}
