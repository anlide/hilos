<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\PlacementId;

/** Historical peer address of one admitted socket opening. */
final class PageReleaseAddress
{
    /** A published order retains this address even while the old registration is being retired. */
    public bool $issued = false;

    /** Socket ledger address after the worker's grant takes its peer position. */
    public ?int $workerGrantSourceId = null;

    /**
     * @param string $nodeId Node that received the opening
     * @param string $remoteStart Authenticated start of its master
     * @param string $agentId Full agent id including its index when present
     * @param ?self $forwardedBy Original recipient before the relay was granted
     * @param ?PlacementId $order Order granted to the one recipient of the relay
     * @param ?PeerPageOpening $localOpening Exact cancellation when the socket master is also the recipient
     */
    public function __construct(
        public readonly string $nodeId, public readonly string $remoteStart, public readonly string $agentId,
        public readonly ?self $forwardedBy = null, public readonly ?PlacementId $order = null,
        public readonly ?PeerPageOpening $localOpening = null,
    ) {
    }

    /**
     * @param ?string $nodeId Authenticated reply address, null on the socket master
     * @param ?PeerNodeSession $sender Direct question's session
     * @param ?PlacementId $order Order named by the worker or a repeated master question
     * @return bool Whether the question comes from the one recipient already granted this opening
     */
    public function isRelayRecipient(?string $nodeId, ?PeerNodeSession $sender, ?PlacementId $order): bool
    {
        if ($this->issued || $this->forwardedBy === null || !$this->order?->equals($order)) {
            return false;
        }
        if ($nodeId === null) {
            return $sender === null && $this->localOpening !== null && !$this->localOpening->isRevoked();
        }
        return $this->localOpening === null && $this->nodeId === $nodeId && $sender?->nodeId === $nodeId
            && $this->remoteStart === $sender->remoteStart && !$sender->announcedLeave;
    }
}
