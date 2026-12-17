<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Exception\PeerTransportException;

/** Issuer-local wait for one socket-owner order, including before its start is known. */
final class ConnectionsGroupRequest
{
    public private(set) ?ConnectionOrderResult $result = null;
    public private(set) bool $canceled = false;
    public private(set) ?ConnectionsOrder $publishedOrder = null;
    public private(set) ?string $witnessedNodeId = null;
    public private(set) ?string $witnessedStart = null;

    /**
     * @param string $acceptKey Connection whose socket master owns the operation
     * @param ?ConnectionsGroupOperation $operation Arguments of a group order with a typed result
     * @param ?int $throughMembershipGeneration Cutoff for an addressed leaveGroups
     * @param ?Closure(ConnectionOrderResult, ?string): void $complete Wakes the requester with its outcome and accepted join id
     * @param ?Closure(): bool $requesterCurrent Whether the original local owner can still authorize an unstarted effect
     * @param bool $generationWitnessed Whether the issuer saw the exact RT generation during this admission
     * @param int $witnessedAt Last master snapshot position at the time of the witness
     * @throws PeerTransportException When the request has no address or describes incompatible operations
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly ?ConnectionsGroupOperation $operation = null,
        private readonly ?int $throughMembershipGeneration = null,
        private ?Closure $complete = null,
        private ?Closure $requesterCurrent = null,
        public private(set) bool $generationWitnessed = false,
        public private(set) int $witnessedAt = 0,
    ) {
        if ($acceptKey === '' || ($operation === null) === ($throughMembershipGeneration === null) || $throughMembershipGeneration < 0) {
            throw new PeerTransportException('Invalid group request for a browser connection');
        }
    }

    /**
     * @param int $id Number reserved at issue time
     * @param string $nodeId Socket master's node id
     * @param string $start Socket master's authenticated process start
     * @return ConnectionsOrder Immutable debt addressed to that start
     * @throws PeerTransportException When the process address is incomplete
     */
    public function bind(int $id, string $nodeId, string $start): ConnectionsOrder
    {
        return new ConnectionsOrder(
            $id, $nodeId, $start, $this->operation?->kind ?? ConnectionsOrderKind::LeaveGroups, $this->acceptKey,
            throughMembershipGeneration: $this->throughMembershipGeneration, groupOperation: $this->operation,
        );
    }

    /**
     * @param int $generation Confirmed connection generation at the issuing master
     * @param int $snapshot Last cut before the generation was observed
     */
    public function witnessGeneration(int $generation, int $snapshot): void
    {
        if ($this->operation?->membershipGeneration === $generation) {
            $this->witnessedAt = $this->generationWitnessed ? min($this->witnessedAt, $snapshot) : $snapshot;
            $this->generationWitnessed = true;
        }
    }

    /**
     * @param string $nodeId Socket master that handed off this browser admission
     * @param string $start Authenticated start of that master
     */
    public function witnessSocketAddress(string $nodeId, string $start): void
    {
        $this->witnessedNodeId ??= $nodeId;
        $this->witnessedStart ??= $start;
    }

    /** @param ConnectionsOrder $order Exact numbered debt now in the publisher's topic */
    public function notePublished(ConnectionsOrder $order): void
    {
        $this->publishedOrder = $order;
    }

    /**
     * @return ?ConnectionsGroupOperation Exact revocation when this IPC held a browser join
     * @throws PeerTransportException When the checked original request cannot supply a revocation
     */
    public function browserJoinRevocation(): ?ConnectionsGroupOperation
    {
        $operation = $this->operation;
        if ($operation?->kind === ConnectionsOrderKind::RevokeGroupJoin) {
            return $operation;
        }
        if ($operation?->kind !== ConnectionsOrderKind::JoinGroup || $operation->groupJoinAttemptId === null) {
            return null;
        }
        return new ConnectionsGroupOperation(
            ConnectionsOrderKind::RevokeGroupJoin, $operation->membershipGeneration, $operation->group,
            groupJoinAttemptId: $operation->groupJoinAttemptId,
        );
    }

    /** Releases the local requester when its lifetime ends. */
    public function cancel(): void
    {
        $this->canceled = true;
        $this->complete = null;
        $this->requesterCurrent = null;
    }

    /** @return bool Whether the operation still has authority to take effect on this master */
    public function isCurrent(): bool
    {
        return !$this->canceled && $this->result === null && ($this->requesterCurrent === null || ($this->requesterCurrent)());
    }

    /**
     * @param ConnectionOrderResult $result Terminal result paying the wait
     * @param ?ConnectionsApplied $identity Coordinates of the applied order
     */
    public function finish(ConnectionOrderResult $result, ?ConnectionsApplied $identity = null): void
    {
        if ($this->result !== null || $this->canceled || $result === ConnectionOrderResult::Deferred) {
            return;
        }
        $this->result = $result;
        $complete = $this->complete;
        $this->complete = null;
        $this->requesterCurrent = null;
        $groupOperationId = $result === ConnectionOrderResult::Applied && $this->operation?->kind === ConnectionsOrderKind::JoinGroup
            ? $identity?->key() : null;
        $complete?->__invoke($result, $groupOperationId);
    }
}
