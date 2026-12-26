<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\Exception\McpDeclarationException;
use Hilos\Utils\Logger;
use JsonException;
use Throwable;

/**
 * Executor's side of a call the Site MCP server handed out.
 *
 * The server's verdict does not travel with the call: it is admitted again here, with the rights the
 * caller has now, right before the operation runs. The one reply tells a call that did not run from
 * one that may have. A change or a deletion runs under one journal receipt, which the reply does not
 * carry.
 */
final class McpOperationDelivery
{
    /**
     * Executes one call and answers the server in the name of the agent that received it.
     *
     * A call from another sender, or one this agent does not execute, gets no reply: the agent may not
     * speak for the operation.
     *
     * @param McpOperationRequestSignalData $call Call to execute
     * @param SignalSourceInterface $source Sender from the envelope of the signal
     * @param AgentInterface $recipient Agent the signal was delivered to
     * @throws AgentException When the server did not send the call or the agent does not execute its operation
     * @throws InvalidArgumentException Never: the reply signal has a name
     * @throws InvalidFormatException Never: each reply is filled for its status
     */
    public static function deliver(McpOperationRequestSignalData $call, SignalSourceInterface $source, AgentInterface $recipient): void
    {
        $sender = SignalSource::describe($source);
        if ($sender !== SignalSource::describe(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP))) {
            throw new AgentException("MCP operation #{$call->correlationId} came from {$sender}, not from the Site MCP server");
        }

        try {
            $catalog = Hilos::mcpOperations();
        } catch (McpDeclarationException $failure) {
            throw new AgentException("MCP operation #{$call->correlationId} has no executor: the declarations are invalid", previous: $failure);
        }
        $operation = $catalog->find($call->operation);
        if ($operation?->address !== $call->address || $operation->agentType !== $recipient->getType()
            || !$recipient instanceof AbstractAgent || !$recipient instanceof McpOperationExecutor) {
            throw new AgentException("MCP operation #{$call->correlationId} is not executed by this agent");
        }

        $recipient->sendToAgent(HilosSignalConstants::HILOS_SITE_MCP_REPLY, self::reply($call, $catalog, $recipient, $recipient->getId()));
    }

    /**
     * Admits and executes the call under separate guards: the same failure means that nothing ran
     * before the executor is entered, and that nobody can tell afterwards. A receipt that cannot be
     * opened is a failure before it.
     *
     * @param McpOperationRequestSignalData $call Call to execute
     * @param McpOperationCatalog $catalog Operations of the installation
     * @param McpOperationExecutor $executor Agent that executes the operation
     * @param string $agentId Its id for the journal
     * @return McpOperationReplySignalData How the call ended
     * @throws InvalidFormatException Never: each reply is filled for its status
     */
    private static function reply(
        McpOperationRequestSignalData $call,
        McpOperationCatalog $catalog,
        McpOperationExecutor $executor,
        string $agentId,
    ): McpOperationReplySignalData {
        try {
            $admitted = self::admit($call, $catalog);
        } catch (McpCallRefusedException $refusal) {
            return McpOperationReplySignalData::refused($call->correlationId, $call->operation, $refusal);
        } catch (Throwable $failure) {
            return self::notRun($call, $agentId, $failure);
        }

        $entered = false;
        $perform = static function () use ($executor, $admitted, &$entered): McpOperationResult {
            $entered = true;

            return $executor->executeMcp($admitted);
        };
        try {
            return self::execute($call, $admitted, $agentId, $perform);
        } catch (Throwable $failure) {
            if (!$entered) {
                return self::notRun($call, $agentId, $failure);
            }
            Logger::logAgentError($agentId, "MCP operation #{$call->correlationId} failed after it started: " . $failure::class);

            return McpOperationReplySignalData::unknown($call->correlationId, $call->operation);
        }
    }

    /**
     * @param McpOperationRequestSignalData $call Call whose operation was not entered
     * @param string $agentId Id of the executor for the journal
     * @param Throwable $failure What stopped the call
     * @return McpOperationReplySignalData Reply that nothing ran
     * @throws InvalidFormatException Never: the reply is filled for its status
     */
    private static function notRun(McpOperationRequestSignalData $call, string $agentId, Throwable $failure): McpOperationReplySignalData
    {
        Logger::logAgentError($agentId, "MCP operation #{$call->correlationId} did not run: " . $failure::class);

        return McpOperationReplySignalData::notDelivered($call->correlationId, $call->operation);
    }

    /**
     * @param McpOperationRequestSignalData $call Call to check
     * @param McpOperationCatalog $catalog Operations of the installation
     * @return McpAdmittedCall Call admitted with the caller's present rights
     * @throws McpCallRefusedException When the call fails a check
     * @throws HilosException When the arguments cannot be read or reading the caller's rights fails
     */
    private static function admit(McpOperationRequestSignalData $call, McpOperationCatalog $catalog): McpAdmittedCall
    {
        $arguments = $call->arguments();
        $caller = $call->userId === null
            ? McpCaller::guest($call->address)
            : McpCaller::person($call->address, $call->userId);

        return $call->runLevel === null
            ? McpAdmittedCall::direct($catalog, $caller, $call->operation, $arguments)
            : McpAdmittedCall::run($catalog, $caller, $call->runLevel, $call->operation, $arguments);
    }

    /**
     * Opens a receipt for a change or a deletion. A read has none, and a call that came under a receipt
     * goes on under that one.
     *
     * @param McpOperationRequestSignalData $call Call to answer
     * @param McpAdmittedCall $admitted The same call, admitted
     * @param string $agentId Id of the executor for the receipt
     * @param Closure(): McpOperationResult $perform Enters the executor with the admitted call
     * @return McpOperationReplySignalData Result, or the refusal of the operation itself
     * @throws HilosException When the receipt cannot be opened or the operation fails
     * @throws JsonException When the result cannot be written as JSON
     */
    private static function execute(
        McpOperationRequestSignalData $call,
        McpAdmittedCall $admitted,
        string $agentId,
        Closure $perform,
    ): McpOperationReplySignalData {
        $operation = $admitted->operation;
        try {
            $result = $operation->level === McpLevel::READ || JournalReceiptScope::currentId() !== null
                ? $perform()
                : JournalReceiptScope::run(
                    JournalReceiptData::mcp(
                        $admitted->caller->userId,
                        $operation->name,
                        $agentId,
                        $call->runLevel === null ? $operation->name : "run_{$call->runLevel->value}",
                    ),
                    $perform,
                );
        } catch (McpCallRefusedException $refusal) {
            return McpOperationReplySignalData::refused($call->correlationId, $call->operation, $refusal);
        }

        return McpOperationReplySignalData::ok(
            $call->correlationId,
            $call->operation,
            json_encode($result->value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        );
    }
}
