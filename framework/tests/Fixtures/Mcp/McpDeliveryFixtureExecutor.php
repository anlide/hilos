<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Closure;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpOperationExecutor;
use Hilos\Mcp\McpOperationResult;

/** Executor that touches no data: it counts the calls that entered it and, by default, answers with what it was given. */
abstract class McpDeliveryFixtureExecutor extends AbstractAgent implements McpOperationExecutor
{
    /** Calls that entered this instance */
    public private(set) int $entries = 0;

    /** @var ?Closure(McpAdmittedCall): McpOperationResult Work of the operation, or null for the usual answer */
    public ?Closure $work = null;

    /**
     * @param McpAdmittedCall $call Call to execute
     * @return McpOperationResult Who executed what, in which process, for whom and with which arguments
     */
    public function executeMcp(McpAdmittedCall $call): McpOperationResult
    {
        $this->entries++;
        if ($this->work !== null) {
            return ($this->work)($call);
        }

        return new McpOperationResult([
            'executor' => $this->getType(),
            'pid' => getmypid(),
            'operation' => $call->operation->name,
            'userId' => $call->caller->userId,
            'arguments' => $call->arguments,
        ]);
    }

    /** The fixture holds nothing to release. */
    public function onStop(): void
    {
    }
}
