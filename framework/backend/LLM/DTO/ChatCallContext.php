<?php

declare(strict_types=1);

namespace Hilos\LLM\DTO;

use Closure;

/** Identifies the caller for one attempt, independently of the provider request. */
final readonly class ChatCallContext
{
    public const string APP_INITIATOR = 'app';

    /**
     * @param string $initiator Journal identifier of the caller
     * @param ?string $agentId Agent stream when the caller knows the executing agent
     * @param (Closure(string): void)|null $writeCliLine CLI sink for one timestamped INFO message
     */
    private function __construct(
        public string $initiator,
        public ?string $agentId = null,
        public ?Closure $writeCliLine = null,
    ) {
    }

    /**
     * @param int $userId Confirmed internal user ID from the current request
     * @param ?string $agentId Executing agent, when known
     * @return self Context for generation on behalf of the user
     */
    public static function forUser(int $userId, ?string $agentId = null): self
    {
        return new self("user:{$userId}", $agentId);
    }

    /**
     * @param string $agentId Executing agent's ID
     * @return self Context for background generation in the agent's stream
     */
    public static function forAgent(string $agentId): self
    {
        return new self("agent:{$agentId}", $agentId);
    }

    /**
     * The sink owns the explicit node log address and its CLI fallback.
     *
     * @param Closure(string): void $writeLine Receives the stamped message for AgentLogStream::append()
     * @return self Context for an llm:ping probe
     */
    public static function forCliPing(Closure $writeLine): self
    {
        return new self('cli:llm:ping', writeCliLine: $writeLine);
    }
}
