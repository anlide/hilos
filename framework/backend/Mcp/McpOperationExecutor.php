<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Hilos\HilosException;
use Hilos\Mcp\Exception\McpCallRefusedException;

/** An agent that executes the Site MCP operations declared with its type. */
interface McpOperationExecutor
{
    /**
     * Executes one call. Its access, level and arguments are already checked.
     *
     * @param McpAdmittedCall $call Admitted call of an operation declared with this agent's type
     * @return McpOperationResult What the operation answers with
     * @throws McpCallRefusedException When the object the call asks for does not exist
     * @throws HilosException When the operation fails
     */
    public function executeMcp(McpAdmittedCall $call): McpOperationResult;
}
