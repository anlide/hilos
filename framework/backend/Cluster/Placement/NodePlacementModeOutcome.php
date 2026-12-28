<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * End of one command to change the placement mode of a node, with what the leader knows of that node.
 *
 * The mode, the revision and the confirmation are read from the registry at the moment the command
 * ends, not from the answer of the node: the node announces its mode ahead of that answer, and the
 * registry takes the announcement only from a picture it may rely on. So an applied command can come
 * with `confirmed` false, and the node stays unknown to a reader until its next statement.
 */
final readonly class NodePlacementModeOutcome
{
    /**
     * @param NodePlacementModeResult $result How the command ended
     * @param ?NodePlacementModeRefusal $refusal Why it was refused, null unless the result is a refusal
     * @param ?NodePlacementMode $mode Last mode the registry knows of the node, null for a node it has no record of
     * @param ?int $revision Highest revision the node has stated, null for a node the registry has no record of
     * @param bool $confirmed Whether the node states that mode on its current session
     * @param bool $orderNotHandled Whether transport proved the node could not start handling the order
     */
    public function __construct(
        public NodePlacementModeResult $result,
        public ?NodePlacementModeRefusal $refusal,
        public ?NodePlacementMode $mode,
        public ?int $revision,
        public bool $confirmed,
        public bool $orderNotHandled = false,
    ) {
    }

    /** @return bool Whether the leader refused before ordering any change for this command */
    public function refusedBeforeOrder(): bool
    {
        return $this->result === NodePlacementModeResult::Refused && $this->refusal !== NodePlacementModeRefusal::NodeRefused;
    }
}
