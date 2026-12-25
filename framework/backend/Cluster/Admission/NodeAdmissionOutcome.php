<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

use Hilos\Cluster\NodeRole;

/**
 * Answer of the leader to one admission of a node, true at the moment it was given.
 *
 * An acceptance is of one run of the node and names it: the node may restart while the answer
 * travels, so a caller compares the run it asked for with {@see self::matchesAccepted()}.
 */
final readonly class NodeAdmissionOutcome
{
    /**
     * @param string $nodeId Node the admission was asked for
     * @param NodeAdmissionResult $result How the leader answered
     * @param ?NodeAdmissionRefusal $refusal Why it refused, null unless the result is a refusal
     * @param ?string $refusalDetail Reason the handshake was refused with, null unless that is the refusal
     * @param ?string $nodeName Readable name of the node, null when the leader has no record of it or did not look
     * @param ?NodeRole $role Role of the node, null when the leader has no record of it or did not look
     * @param ?string $acceptedStart Run of the node that is accepted, null unless the result is an acceptance
     * @param bool $hasVote Whether the master set of the answering node names the node; an admission never changes it
     * @param ?NodeWorkReadiness $workReadiness Whether the node can take placed work, null unless the result is an acceptance
     */
    public function __construct(
        public string $nodeId,
        public NodeAdmissionResult $result,
        public ?NodeAdmissionRefusal $refusal,
        public ?string $refusalDetail,
        public ?string $nodeName,
        public ?NodeRole $role,
        public ?string $acceptedStart,
        public bool $hasVote,
        public ?NodeWorkReadiness $workReadiness,
    ) {
    }

    /**
     * @return bool Whether the node is in the cluster with the run this answer names
     */
    public function isAccepted(): bool
    {
        return in_array(
            $this->result,
            [NodeAdmissionResult::Admitted, NodeAdmissionResult::AlreadyAdmitted, NodeAdmissionResult::Rejoined],
            true,
        );
    }

    /**
     * Tells an answer about the asked run of the node from a late one about an earlier run.
     *
     * @param string $nodeId Node the caller waits for
     * @param string $start Run of that node the caller waits for
     * @return bool Whether this answer accepts exactly that run of exactly that node
     */
    public function matchesAccepted(string $nodeId, string $start): bool
    {
        return $this->isAccepted() && $this->nodeId === $nodeId && $this->acceptedStart === $start && $start !== '';
    }
}
