<?php

declare(strict_types=1);

namespace Hilos\Core\Sync\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\ReHydrateRound;

/**
 * DbReHydrateSignalData - payload of the whole-database re-hydrate signal (HIL-479).
 *
 * The database underneath the running node was replaced, so every DB-backed collection has to
 * be re-read ({@see DbSyncApplicator::applyReHydrate()}). The fact names no collection and no
 * row - which is why, unlike its siblings in this namespace, it does not implement
 * {@see DbSyncSignalDataInterface}: there is no key to dedupe or route on.
 *
 * It does name its sender (HIL-436). The announcement is no longer fire-and-forget: the daemon
 * opens a {@see ReHydrateRound} over it and has to send the verdict back to exactly the agent
 * that is waiting for it, which mirrors how the protected-mode payloads in this codebase carry
 * their initiator.
 */
final class DbReHydrateSignalData extends BaseDTO implements SignalDataInterface
{
    /** @var string Field key carrying the node that announced the swap to this one */
    public const string FIELD_REPLY_TO_NODE_ID = 'replyToNodeId';

    /** @var string Field key carrying the round number that node opened its own round under */
    public const string FIELD_REPLY_TO_ROUND = 'replyToRound';

    /**
     * Exactly one of the two addresses is set: a swap is announced either by an agent on this
     * node, or by another node over the mesh, and the barrier reports back to whichever it was.
     * The round number travels beside the second one and is set exactly when it is: it is the
     * announcing node's own number, which this node keeps as an opaque token and returns with
     * its answer (HIL-694).
     *
     * @param ?string $agentId Agent that replaced the database here, null when another node announced it
     * @param ?string $replyToNodeId Node that announced the swap to this one, null when this node did
     * @param ?int $replyToRound Round number that node is waiting under, null when this node announced it
     * @param ?string $rehydrateId Correlation id of Backup's local announcement
     */
    public function __construct(
        public readonly ?string $agentId,
        public readonly ?string $replyToNodeId = null,
        public readonly ?int $replyToRound = null,
        public readonly ?string $rehydrateId = null,
    ) {
    }

    /**
     * @return array<string, mixed> Announcing agent id and announcing node, whichever applies
     */
    public function toArray(): array
    {
        $fields = [
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            self::FIELD_REPLY_TO_NODE_ID => $this->replyToNodeId,
            self::FIELD_REPLY_TO_ROUND => $this->replyToRound,
        ];
        if ($this->rehydrateId !== null) {
            $fields[AgentConstants::FIELD_REHYDRATE_ID] = $this->rehydrateId;
        }

        return $fields;
    }

    /**
     * The signal and both IPC frames omit the key entirely for an unmarked call.
     *
     * @param array<string, mixed> $data Signal or worker frame
     * @param bool $local Whether this leg connects the initiator and its own master
     * @return ?string Local announcement id when present
     * @throws InvalidFormatException When an explicit id is malformed or outside the local Backup exchange
     */
    public static function readRehydrateId(array $data, bool $local): ?string
    {
        if (!array_key_exists(AgentConstants::FIELD_REHYDRATE_ID, $data)) {
            return null;
        }

        $id = self::requireString($data, AgentConstants::FIELD_REHYDRATE_ID);
        if (!$local || self::requireString($data, AgentConstants::FIELD_AGENT_ID) !== HilosAgentType::HILOS_BACKUP
            || preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            throw new InvalidFormatException('Invalid Backup rehydrateId');
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $data Source data with optional local announcement id
     * @return static DTO instance
     * @throws InvalidFormatException When an explicit announcement id is malformed or misplaced
     */
    public static function fromArray(array $data): static
    {
        $agentId = $data[AgentConstants::FIELD_AGENT_ID] ?? null;
        $replyToNodeId = $data[self::FIELD_REPLY_TO_NODE_ID] ?? null;
        $replyToRound = $data[self::FIELD_REPLY_TO_ROUND] ?? null;

        return new static(
            agentId: $agentId === null ? null : (string)$agentId,
            replyToNodeId: $replyToNodeId === null ? null : (string)$replyToNodeId,
            replyToRound: $replyToRound === null ? null : (int)$replyToRound,
            rehydrateId: self::readRehydrateId($data, $replyToNodeId === null && $replyToRound === null),
        );
    }
}
