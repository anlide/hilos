<?php

declare(strict_types=1);

namespace Hilos\Mcp\Exception;

/** One or more reasons why MCP declarations could not be accepted. */
final class McpDeclarationException extends McpException
{
    /** @param non-empty-list<string> $errors Declaration diagnostics in check order */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode("\n", $errors));
    }

    /**
     * @param string $path Field path relative to the operation entry
     * @param string $reason What the field must satisfy
     * @return self Failure for one field
     */
    public static function forField(string $path, string $reason): self
    {
        return new self(["{$path} {$reason}"]);
    }
}
