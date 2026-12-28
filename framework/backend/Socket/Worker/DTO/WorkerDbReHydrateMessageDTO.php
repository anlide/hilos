<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\ReHydrateRound;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/**
 * WorkerDbReHydrateMessageDTO - whole-database re-hydration frame (HIL-479).
 *
 * Travels both ways over the worker link: an agent that replaced the database under the live
 * node emits it to its own daemon, and the daemon fans the same frame back out to every worker.
 * Unlike the {@see WorkerDbSyncClearedMessageDTO} family it carries no state at all - the
 * event is "the database underneath you is a different one now", which names no collection and
 * no row, and {@see DbSyncApplicator::applyReHydrate()} re-reads everything.
 *
 * It does name the agent that announced the swap (HIL-436). That agent now waits for a
 * {@see ReHydrateRound} to close. The agent name travels to the workers with the round.
 * Backup's additional announcement id stops at the local daemon.
 */
class WorkerDbReHydrateMessageDTO extends WorkerDTO
{
    /** @var string Number of the round the addressed workers are to answer under */
    public const string FIELD_ROUND = 'round';

    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_DB_REHYDRATE;

    /**
     * The round number is filled in on the second leg only, and that is the whole of it: on the
     * way agent -> daemon it is 0, because no round exists yet - the daemon mints the number when
     * it opens the barrier - and on the way daemon -> workers it is that number, which each
     * worker echoes back in its answer so a late one can be told apart (HIL-694).
     *
     * @param ?string $agentId Agent that announced the swap and awaits the verdict, null when nobody does
     * @param int $round Round the answer belongs to; 0 from the announcing agent, the real one from the daemon
     * @param ?string $rehydrateId Correlation id of Backup's local announcement
     */
    public function __construct(
        public readonly ?string $agentId,
        public readonly int $round = 0,
        public readonly ?string $rehydrateId = null,
    ) {
    }

    /**
     * @return DeliveryClass Rehydration barrier request
     */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }

    /**
     * Returns message type.
     *
     * @return string Message type identifier.
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * Converts DTO to array for transport.
     *
     * @return array<string, mixed> DTO data as array.
     */
    public function toArray(): array
    {
        $fields = [
            self::TYPE => $this->getType(),
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            self::FIELD_ROUND => $this->round,
        ];
        if ($this->rehydrateId !== null) {
            $fields[AgentConstants::FIELD_REHYDRATE_ID] = $this->rehydrateId;
        }

        return $fields;
    }

    /**
     * Creates DTO from array.
     *
     * A frame with no round number reads as round 0, which matches no open round: the numbering
     * starts at 1, so an answer echoing it is dropped rather than credited to whatever is open.
     *
     * @param array<string, mixed> $data Source data with optional local announcement id
     * @return static DTO instance
     * @throws InvalidFormatException When an explicit announcement id is malformed or misplaced
     */
    public static function fromArray(array $data): static
    {
        $agentId = $data[AgentConstants::FIELD_AGENT_ID] ?? null;

        return new static(
            agentId: $agentId === null ? null : (string)$agentId,
            // external-boundary: 0 is what the agent -> daemon leg really carries, no round exists there yet
            round: (int)($data[self::FIELD_ROUND] ?? 0),
            rehydrateId: DbReHydrateSignalData::readRehydrateId($data, ($data[self::FIELD_ROUND] ?? null) === 0),
        );
    }
}
