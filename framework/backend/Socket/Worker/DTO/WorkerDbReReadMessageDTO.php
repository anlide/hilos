<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Cluster\DbSyncSink;
use Hilos\Constants\WorkerConstants;
use Hilos\Database\DbSyncApplicator;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/**
 * WorkerDbReReadMessageDTO - stop trusting the database rows you hold (HIL-670).
 *
 * The daemon sends this to every local worker when a new session starts with a peer. A worker
 * cannot tell which DB facts it missed before the session started.
 * {@see DbSyncApplicator::applyReHydrate()} drops what a lazy collection holds and re-reads
 * what an eager one does. The database is the source either way.
 *
 * Carries no fields at all, and answers nothing — the two ways it differs from its neighbour
 * {@see WorkerDbReHydrateMessageDTO}, and both for the same reason. That frame means "the
 * database underneath you is a different one now", which is a restore: it names the agent
 * waiting on the verdict and its answers are counted into a barrier that holds a freeze open.
 * Here nobody is waiting. A barrier would exist only to be closed.
 *
 * Only the daemon observes the start of the peer session. It receives the cue through
 * {@see DbSyncSink::reReadOnNewSession()} and sends this frame to its workers.
 */
class WorkerDbReReadMessageDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_DB_RE_READ;

    /**
     * @return DeliveryClass Database reread notification
     */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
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
        return [
            self::TYPE => $this->getType(),
        ];
    }

    /**
     * Creates DTO from array.
     *
     * @param array<string, mixed> $data Source data; this frame reads none of it
     * @return static DTO instance.
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}
