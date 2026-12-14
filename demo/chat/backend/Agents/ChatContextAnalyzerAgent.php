<?php

declare(strict_types=1);

namespace Demo\Chat\Agents;

use Demo\Chat\Constants\AgentType;
use Demo\Chat\Constants\ChatContextAnalyzerConstants;
use Demo\Chat\Constants\ChatEventType;
use Demo\Chat\Constants\ChatLLMConstants;
use Demo\Chat\Constants\ChatTopicConstants;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Object\Item\Event as ObjectEvent;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\DTO\ChatContextUpdateData;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\HilosException;
use Hilos\LLM\Agent\AbstractLlmChatAgent;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Routing\LlmProtocol;
use Hilos\Utils\Helpers\JsonHelper;

/**
 * Monopolistic agent that derives shared chat topic and summary runtime context from chat events.
 *
 * It owns the chat context runtime collection and uses async LLM summarization when message events arrive.
 */
final class ChatContextAnalyzerAgent extends AbstractLlmChatAgent
{
    /**
     * @var list<string> The event and messages it summarizes, plus the provider key for its LLM profile.
     */
    public const array READS_DB = [ChatDbContext::events, ChatDbContext::eventMessages, ChatDbContext::llmProviderKeys];

    /**
     * @var array<string, list<TruthSourceOperation>> The running summary of the room, which this
     *     agent is the only writer of.
     */
    public const array OWNS_RT = [ChatRtContext::chatContext => TruthSourceOperation::BY_KIND];

    public const string AGENT_TYPE = AgentType::CHAT_CONTEXT_ANALYZER;

    private bool $pendingSummarize = false;

    /**
     * @return string The chat analyzer LLM profile key
     */
    protected function profileKey(): string
    {
        return ChatLLMConstants::PROFILE_ANALYZER;
    }

    /** Cancels active generation and leaves the shared chat context available. */
    public function onStop(): void
    {
        $this->chatClient->reset();
    }

    /**
     * @return bool Whether a summarization is queued
     */
    protected function hasPendingWork(): bool
    {
        return $this->pendingSummarize;
    }

    /**
     * Applies parsed analyzer output to chat context runtime state.
     *
     * @param string $text Raw LLM response text
     * @throws HilosException When runtime context update fails
     */
    protected function handleResult(string $text): void
    {
        $parsed = $this->parseAnalyzerOutput($text);
        if ($parsed !== null) {
            Hilos::$rt->chatContext->actions->update($parsed);
        }
    }

    /**
     * Routes created chat event rows into analyzer scheduling.
     *
     * @param DbSyncCreatedSignalData $data Created row sync payload
     * @param string $source Framework signal source identifier (unused)
     * @param string $name Framework signal name (unused)
     * @throws HilosException When a chat-clear reset cannot update runtime context
     */
    public function onSignalDbSyncCreated(DbSyncCreatedSignalData $data, string $source, string $name): void
    {
        $this->handleDbSyncChange($data->collectionKey, $data->row);
    }

    /**
     * Routes updated chat event rows into analyzer scheduling.
     *
     * @param DbSyncUpdatedSignalData $data Updated row sync payload
     * @param string $source Framework signal source identifier (unused)
     * @param string $name Framework signal name (unused)
     * @throws HilosException When a chat-clear reset cannot update runtime context
     */
    public function onSignalDbSyncUpdated(DbSyncUpdatedSignalData $data, string $source, string $name): void
    {
        $this->handleDbSyncChange($data->collectionKey, $data->row);
    }

    /**
     * Resets context on chat clear or queues summarization after message events.
     *
     * @param string $collectionKey Sync collection key
     * @param array<string, mixed> $row Synced row data
     * @throws HilosException When a chat-clear reset cannot update runtime context
     */
    private function handleDbSyncChange(string $collectionKey, array $row): void
    {
        if ($collectionKey === ChatDbContext::events) {
            $eventType = $row[ObjectEvent::type] ?? null;
            if ($eventType === ChatEventType::CHAT_CLEARED->value) {
                $this->pendingSummarize = false;
                $this->chatClient->reset();
                Hilos::$rt->chatContext->actions->update(new ChatContextUpdateData(null, 0.0, null));
            } elseif ($eventType === ChatEventType::MESSAGE_SENT->value) {
                $this->pendingSummarize = true;
            }
        }
    }

    /**
     * Starts one async LLM summarization request from recent chat event context.
     *
     * @throws HilosException When recent event lookup fails
     */
    protected function startRequest(): void
    {
        $this->pendingSummarize = false;

        $eventsText = $this->buildRecentEventsContext();
        if ($eventsText === '') {
            return;
        }

        $topicsList = ChatTopicConstants::getTopicsForPrompt();
        $topicKey = ChatContextUpdateData::topic;
        $topicConfidenceKey = ChatContextUpdateData::topicConfidence;
        $summaryKey = ChatContextUpdateData::summary;
        $systemPrompt = <<<PROMPT
You analyze a chat transcript and extract structured insights.

CRITICAL: Your response must be ONLY a single valid JSON object. No markdown, no code blocks, no explanation, no surrounding text. Just the raw JSON.

Required JSON schema:
{"{$topicKey}": "exactly one from allowed list below OR null if unclear", "{$topicConfidenceKey}": 0.0-1.0, "{$summaryKey}": "detailed 3-5 sentence summary"}

Allowed topics (copy exactly, character-for-character): {$topicsList}

Rules:
- {$topicKey}: exactly one value from the allowed list above, or null if no match. No variations, no new topics.
- {$topicConfidenceKey}: 0.0 to 1.0; use 0 when {$topicKey} is null or unclear
- {$summaryKey}: comprehensive but concise, capture context, decisions, sentiment

Output only the JSON object, nothing else.
PROMPT;

        $messages = [
            new Message(Message::ROLE_SYSTEM, $systemPrompt),
            new Message(Message::ROLE_USER, $eventsText),
        ];

        try {
            $this->refreshChatClientForNextRequest();
            $options = new ChatGenerateOptions(
                model: $this->profile->model,
                timeoutSec: $this->profile->timeoutSec,
                maxTokens: ChatContextAnalyzerConstants::MAX_RESPONSE_TOKENS,
                responseFormat: $this->profile->provider->protocol() === LlmProtocol::OPENAI_CHAT
                    ? [ChatContextAnalyzerConstants::RESPONSE_FORMAT_TYPE => ChatContextAnalyzerConstants::RESPONSE_FORMAT_JSON_OBJECT]
                    : [ChatContextAnalyzerConstants::RESPONSE_FORMAT_FORMAT => ChatContextAnalyzerConstants::RESPONSE_FORMAT_JSON],
            );
            $this->startChatGeneration($messages, $options);
        } catch (HilosException $e) {
            $this->logAgentError($e->getMessage());
            $this->pendingSummarize = true;
        }
    }

    /**
     * Builds recent chat events as formatted text for LLM context.
     *
     * @return string Recent message and clear-event lines for LLM context
     */
    private function buildRecentEventsContext(): string
    {
        $linesByEventId = [];
        foreach (Hilos::$db->events as $event) {
            if ($event->type === ChatEventType::MESSAGE_SENT->value) {
                $eventMessage = $event->eventMessage;
                $author = $eventMessage?->authorUserId !== null
                    ? "User#{$eventMessage->authorUserId}"
                    : "Bot#{$eventMessage?->authorBotId}";
                $message = $eventMessage?->message !== null && $eventMessage->message !== ''
                    ? $eventMessage->message
                    : '(no text)';
                $linesByEventId[($event->id ?? 0)] = $author . ': ' . $message;
            }
            if ($event->type === ChatEventType::CHAT_CLEARED->value) {
                $linesByEventId[($event->id ?? 0)] = 'System: [chat cleared]';
            }
        }

        ksort($linesByEventId);

        return implode("\n", array_slice($linesByEventId, -ChatContextAnalyzerConstants::MAX_RECENT_EVENTS));
    }

    /**
     * Parses LLM JSON output into structured topic, confidence, and summary.
     *
     * @param string $text Raw LLM response text
     * @return ?ChatContextUpdateData Parsed context update data, or null on failure
     */
    private function parseAnalyzerOutput(string $text): ?ChatContextUpdateData
    {
        $candidate = JsonHelper::extractJsonObject($text);
        if ($candidate === null) {
            return null;
        }

        $decoded = json_decode($candidate, true);
        if (!is_array($decoded)) {
            return null;
        }

        $topicRaw = isset($decoded[ChatContextUpdateData::topic]) && $decoded[ChatContextUpdateData::topic] !== ''
            ? trim((string)$decoded[ChatContextUpdateData::topic])
            : null;
        $topic = $topicRaw !== null && $topicRaw !== '' && in_array($topicRaw, ChatTopicConstants::TOPICS, true)
            ? $topicRaw
            : null;
        $confidence = isset($decoded[ChatContextUpdateData::topicConfidence])
            ? (float)$decoded[ChatContextUpdateData::topicConfidence]
            : 0.0;
        $summaryRaw = $decoded[ChatContextUpdateData::summary] ?? null;
        $summary = $summaryRaw !== null && $summaryRaw !== '' ? (string)$summaryRaw : null;

        return new ChatContextUpdateData(
            topic: $topic,
            topicConfidence: max(0, min(1, $confidence)),
            summary: $summary,
        );
    }
}
