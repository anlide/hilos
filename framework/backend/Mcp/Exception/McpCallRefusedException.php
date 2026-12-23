<?php

declare(strict_types=1);

namespace Hilos\Mcp\Exception;

use Hilos\Mcp\McpOutcome;

/**
 * A call that was refused, with the outcome the caller is owed.
 *
 * Admission raises it before the operation runs. An executor raises it with
 * NOT_FOUND when the object it was asked for does not exist; an empty selection
 * is an ordinary successful reply.
 */
final class McpCallRefusedException extends McpException
{
    /**
     * @param McpOutcome $outcome Outcome of the call
     * @param non-empty-list<string> $errors Diagnostics in check order
     */
    public function __construct(public readonly McpOutcome $outcome, public readonly array $errors)
    {
        parent::__construct(implode("\n", $errors));
    }
}
