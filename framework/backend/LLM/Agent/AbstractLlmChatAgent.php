<?php

declare(strict_types=1);

namespace Hilos\LLM\Agent;

use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\LLM\ClientFactory;
use Hilos\LLM\Contract\AsyncChatLLMInterface;
use Hilos\LLM\Contract\AsyncChatLLMWithCallContextInterface;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Exception\LLMException;
use Hilos\LLM\Routing\LlmProfile;

/**
 * Reusable agent base that drives a non-blocking LLM chat client in the tick loop.
 *
 * Hoists the pull-loop shared by runtime bot-agents: hold one async chat client
 * resolved from a named LLM profile, and each tick advance it, drain a ready
 * result, then start the next request when idle and there is pending work — with
 * uniform LLMException recovery. Subclasses supply the profile key, the pending
 * trigger, request building, and result handling.
 */
abstract class AbstractLlmChatAgent extends AbstractAgent
{
    /** Profile used by the current client; source of model/timeout/provider. */
    protected LlmProfile $profile;

    /** Async chat client for this agent's profile. */
    protected AsyncChatLLMInterface $chatClient;

    /**
     * Resolves the agent's profile and builds its chat client.
     *
     * @throws LLMConfigurationException When the profile cannot be resolved, a remote API key is missing,
     *                                   or the Claude base URL is invalid
     * @throws LogicException When routing asks the local provider for a remote address or key
     * @throws EnvException When an env variable the profile names is missing, outside the
     *                      catalog, or of the wrong type
     * @throws SettingException When a profile override cannot read its setting
     * @throws DatabaseException When the persisted provider lookup fails
     * @throws InvalidArgumentException When a setting object has the wrong collection type
     */
    public function __construct()
    {
        $this->profile = Hilos::$llm->resolve($this->profileKey());
        $this->chatClient = $this->createChatClient();
    }

    /**
     * @return string The named LLM profile key this agent routes through
     */
    abstract protected function profileKey(): string;

    /**
     * @return bool Whether there is work waiting to start a new request
     */
    abstract protected function hasPendingWork(): bool;

    /**
     * Builds the messages/options and calls startGenerate for the pending work.
     *
     * Called only when the client is idle. Implementations own prompt/options
     * assembly (from {@see self::$profile}) and their own pending-flag lifecycle.
     *
     * @throws HilosException Whatever the concrete agent's request assembly raises
     */
    abstract protected function startRequest(): void;

    /**
     * Handles one completed result string (parse and dispatch/apply).
     *
     * @param string $text Model output consumed from the client
     * @throws HilosException Whatever the concrete agent's result handling raises
     */
    abstract protected function handleResult(string $text): void;

    /**
     * Builds the chat client for the resolved profile.
     *
     * Overridable so an agent can inject a test double (e.g. moderation tests).
     *
     * @return AsyncChatLLMInterface Async chat client for the profile
     * @throws LLMConfigurationException When a remote profile has no API key or the Claude base URL is invalid
     */
    protected function createChatClient(): AsyncChatLLMInterface
    {
        return ClientFactory::createChatClientForProfile($this->profile);
    }

    /**
     * Refreshes the profile and client before starting the next request.
     *
     * The factory remains overridable and sees the candidate profile. A failed build
     * restores the old profile; the active client is replaced only after success.
     *
     * @throws LogicException When the client still owns work or routing asks the local provider for a remote address or key
     * @throws LLMConfigurationException When the profile or client configuration is invalid
     * @throws EnvException When an env variable the profile names is missing or invalid
     * @throws SettingException When a profile override cannot read its setting
     * @throws DatabaseException When the persisted provider lookup fails
     * @throws InvalidArgumentException When a setting object has the wrong collection type
     */
    protected function refreshChatClientForNextRequest(): void
    {
        if ($this->chatClient->isBusy() || $this->chatClient->hasResult()) {
            throw new LogicException('Cannot refresh an LLM client before its request is consumed');
        }

        $candidateProfile = Hilos::$llm->resolve($this->profileKey());
        if (
            $candidateProfile->key === $this->profile->key
            && $candidateProfile->provider === $this->profile->provider
            && $candidateProfile->url === $this->profile->url
            && $candidateProfile->model === $this->profile->model
            && $candidateProfile->apiKey === $this->profile->apiKey
            && $candidateProfile->timeoutSec === $this->profile->timeoutSec
            && $candidateProfile->placement === $this->profile->placement
        ) {
            return;
        }

        $previousProfile = $this->profile;
        $this->profile = $candidateProfile;
        try {
            $candidateClient = $this->createChatClient();
        } finally {
            $this->profile = $previousProfile;
        }

        $this->chatClient = $candidateClient;
        $this->profile = $candidateProfile;
    }

    /**
     * Starts a request under the running agent's ID.
     *
     * @param list<Message> $messages Chat messages
     * @param ChatGenerateOptions $options Options for this attempt
     * @throws LLMException When the client cannot start the request
     */
    protected function startChatGeneration(array $messages, ChatGenerateOptions $options): void
    {
        if ($this->chatClient instanceof AsyncChatLLMWithCallContextInterface) {
            $this->chatClient->startGenerate($messages, $options, ChatCallContext::forAgent($this->getId()));

            return;
        }

        $this->chatClient->startGenerate($messages, $options);
    }

    /**
     * Handles an LLM error surfaced by the drive loop; logs by default.
     *
     * @param LLMException $error The error raised while driving the client
     */
    protected function onLlmError(LLMException $error): void
    {
        $this->logAgentError($error->getMessage());
    }

    /**
     * Advances the client, drains a ready result, and pumps pending work.
     *
     * @throws HilosException Whatever the concrete agent's result handling or request assembly raises
     */
    public function onTick(): void
    {
        try {
            $this->chatClient->tick(microtime(true) * TimeConstants::MS_PER_SECOND);
        } catch (LLMException $error) {
            $this->onLlmError($error);
            $this->chatClient->reset();
            $this->pumpPending();

            return;
        }

        if ($this->chatClient->hasResult()) {
            try {
                $text = $this->chatClient->consumeResult();
            } catch (LLMException $error) {
                $this->onLlmError($error);
                $this->pumpPending();

                return;
            }

            $this->handleResult($text);
        }

        $this->pumpPending();
    }

    /**
     * Starts the next request when the client is idle and work is pending.
     *
     * @throws HilosException Whatever the concrete agent's request assembly raises
     */
    protected function pumpPending(): void
    {
        if ($this->hasPendingWork() && !$this->chatClient->isBusy()) {
            $this->startRequest();
        }
    }
}
