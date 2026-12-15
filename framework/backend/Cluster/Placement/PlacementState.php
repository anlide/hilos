<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;

/**
 * Lifecycle state of a placed agent as the leader tracks it.
 *
 * Placing tracks an outstanding assignment. Managed entries in hosted_agents snapshots and
 * changes can carry placing or started. A terminal request outcome can settle the assignment.
 * An unknown outcome keeps it pending for failover or fresh hosting evidence from the host.
 * A reply with a placement ID uses Started, Failed, or Stopped in the {@see PeerAgentStatusDTO}
 * nested in a {@see PeerRequestOutcomeDTO} for the exact order.
 *
 * Unplaced means no capable online node could host new or lost work. Failed and Unplaced share
 * the leader's bounded retry queue (HIL-446), with joins and released reservations waking only
 * Unplaced. Refused means the agent lost a conflicting RT claim (HIL-696). The refusal suppresses
 * placement for that term. A new leader can record a new refusal if the conflict recurs.
 *
 * A confirmed placement view carries waiting intent and cancellation across terms. An inherited
 * assignment can reserve an address while its host is uncertain. Fresh hosting facts establish
 * live worker state.
 */
enum PlacementState: string
{
    case Placing = 'placing';

    case Started = 'started';

    case Failed = 'failed';

    case Stopped = 'stopped';

    case Unplaced = 'unplaced';

    case Refused = 'refused';

    /**
     * Whether an agent in this state is running on no node at all.
     *
     * The question every consumer of the view asks, and the reason it has a name: an agent
     * nothing hosts must not be addressed, must not be published as placed, and must not be
     * failed over. Failed and stopped have released their host too. Refused is separately
     * terminal: unlike a failed or unplaced agent, it waits for a person to fix the declaration.
     *
     * @return bool True when no node hosts the agent in this state
     */
    public function runsNowhere(): bool
    {
        return !$this->hostsAgent();
    }

    /**
     * Whether a node currently hosts an agent in this state, as an address a frame may travel to.
     *
     * Only a start that is under way or has been reported occupies a node. Failed used to read
     * as an address because it is neither unplaced nor refused, so a frame for an agent the
     * node tried and could not start was sent to that same node (HIL-1041). Stopped is the
     * same kind of leftover: the node that last ran it is not a host any more.
     *
     * @return bool True when this state is an address
     */
    public function hostsAgent(): bool
    {
        return $this === self::Placing || $this === self::Started;
    }
}
