<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Constants\CommandConstants;

/**
 * Wire keys for cluster commands on the command channel and in peer replies from the leader.
 */
final class ClusterCommandConstants
{
    /**
     * Command-channel wire name that asks the leader how a change of the voter set stands. It has no terminal
     * command of its own: the vote commands send it to read the number they start from and a lost outcome.
     */
    public const string VOTE_STATUS_COMMAND = 'cluster:vote:status';

    /** @var string Reply key: whether cluster mode is enabled on the daemon */
    public const string FIELD_ENABLED = 'enabled';

    /** @var string Reply key: whether a cluster:reload changed the local node record */
    public const string FIELD_CHANGED = 'changed';

    /** @var string Reload reply key: names of memory ceilings requiring a restart */
    public const string FIELD_RESTART_REQUIRED_KEYS = 'restartRequiredKeys';

    /** @var string Reply key: list of node rows the daemon knows about */
    public const string FIELD_NODES = 'nodes';

    /** @var string Node id in a node row or leader command */
    public const string FIELD_NODE_ID = CommandConstants::FIELD_NODE_ID;

    /** @var string How the leader command ended */
    public const string FIELD_RESULT = 'result';

    /** @var string Reason the leader refused the handshake */
    public const string FIELD_REFUSAL_DETAIL = 'refusalDetail';

    /** @var string Run of the node accepted by the leader */
    public const string FIELD_ACCEPTED_START = 'acceptedStart';

    /** @var string Whether the admitted or inspected node has a vote */
    public const string FIELD_HAS_VOTE = 'hasVote';

    /** @var string Readiness of the accepted or reopened node for placed work */
    public const string FIELD_WORK_READINESS = 'workReadiness';

    /** @var string Cordon, uncordon and inspect placement-mode key: last known placement mode */
    public const string FIELD_MODE = 'mode';

    /** @var string Cordon, uncordon and inspect placement-mode key: last known placement mode revision */
    public const string FIELD_REVISION = 'revision';

    /** @var string Cordon, uncordon and inspect placement-mode key: whether the node stated the mode on its current session */
    public const string FIELD_CONFIRMED = 'confirmed';

    /** @var string Uncordon request key: consent to end an unfinished drain, or one whose record cannot be read */
    public const string FIELD_CANCEL_DRAIN = 'cancelDrain';

    /**
     * @var string Drain key for two replies. Uncordon gives the status before the order or
     * null when unread. Inspect gives the local record or null without a drain control.
     */
    public const string FIELD_DRAIN = 'drain';

    /** @var string Readable node name in a node row or join reply */
    public const string FIELD_NODE_NAME = 'name';

    /** @var string Node role in a node row or join reply */
    public const string FIELD_NODE_ROLE = 'role';

    /** @var string Node-row key: declared capability tags */
    public const string FIELD_NODE_CAPABILITIES = 'capabilities';

    /** @var string Node-row key: whether the node is currently online */
    public const string FIELD_NODE_ONLINE = 'online';

    /** @var string Inspect node-row key: microtime the node was last observed */
    public const string FIELD_NODE_LAST_SEEN = 'lastSeen';

    /** @var string Inspect node-row and drain-pass-row key: start of the node's master, or null in a node row when unknown */
    public const string FIELD_NODE_START = 'start';

    /** @var string Inspect node-row key: last known placement mode, its revision and whether the node confirms it */
    public const string FIELD_NODE_PLACEMENT_MODE = 'placementMode';

    /** @var string Inspect node-row and uncordon reply key: state of the node's browser entrance as the asked node knows it, or null */
    public const string FIELD_NODE_BROWSER_ENTRANCE = 'browserEntrance';

    /** @var string Inspect reply key: id of the local node whose view this snapshot is */
    public const string FIELD_LOCAL_NODE_ID = 'localNodeId';

    /** @var string Inspect reply key: the local node's coarse lifecycle phase name */
    public const string FIELD_LIFECYCLE_STATE = 'lifecycleState';

    /** @var string Inspect reply key: node id the local node recognises as leader, or null */
    public const string FIELD_LEADER_ID = 'leaderId';

    /** @var string Inspect reply and drain-passes key: current election term, or null off consensus */
    public const string FIELD_TERM = 'term';

    /** @var string Inspect reply key: local consensus role value, or null off consensus */
    public const string FIELD_CONSENSUS_ROLE = 'consensusRole';

    /** @var string Inspect reply key: whether the local node currently sees a quorum */
    public const string FIELD_HAS_QUORUM = 'hasQuorum';

    /** @var string Inspect and vote reply key: voter record, the local or recognised leader's saved one or the accepted one, if known */
    public const string FIELD_VOTER_SET = 'voterSet';

    /** @var string Inspect and vote reply key: majority threshold of the reported record */
    public const string FIELD_QUORUM_SIZE = 'quorumSize';

    /** @var string Vote request key: number of the voter set the change starts from, null in a status request that has chosen none */
    public const string FIELD_VOTER_SET_NUMBER = 'voterSetNumber';

    /** @var string Vote request key: identifier of the change, the same in every repeat of its command */
    public const string FIELD_CHANGE_ID = 'changeId';

    /** @var string Form of that identifier on the command port: 16 lowercase hexadecimal characters */
    public const string CHANGE_ID_PATTERN = '/\A[0-9a-f]{16}\z/';

    /** @var string Inspect reply key: local master's saved voting state */
    public const string FIELD_VOTING_STATE = 'votingState';

    /** @var string Inspect reply key: list of leader-tracked placement rows */
    public const string FIELD_PLACEMENTS = 'placements';

    /** @var string Placement-row key: placed agent type */
    public const string FIELD_PLACEMENT_AGENT_TYPE = 'agentType';

    /** @var string Placement-row key: placed agent index, or null for a singleton */
    public const string FIELD_PLACEMENT_AGENT_INDEX = 'agentIndex';

    /** @var string Placement-row key: derived agent id ("type" or "type:index") */
    public const string FIELD_PLACEMENT_AGENT_ID = 'agentId';

    /** @var string Placement-row key: last-known placement state value */
    public const string FIELD_PLACEMENT_STATE = 'state';

    /** @var string Placement-row, refusal-snapshot and move-row key: why the placement failed, or null (HIL-447) */
    public const string FIELD_PLACEMENT_REASON = 'reason';

    /**
     * @var string Placement-row and refusal-snapshot key: the gate's refusals per node, or an empty list (HIL-447).
     *     In a `noDestination` row of a drain pass, null when they could not be judged.
     */
    public const string FIELD_PLACEMENT_REFUSALS = 'refusals';

    /** @var string Placement-row and hosted-row key: identity of the order, or null when the record has none */
    public const string FIELD_PLACEMENT_ID = 'placementId';

    /** @var string Placement-row and hosted-row key: whether the worker confirmed this exact order */
    public const string FIELD_PLACEMENT_WORKER_STARTED = 'workerStarted';

    /** @var string Inspect reply key: placed agents the local node holds, a list, or null without placement */
    public const string FIELD_HOSTED_AGENTS = 'hostedAgents';

    /** @var string Hosted-row key: whether a local stop of the agent is not settled yet */
    public const string FIELD_HOSTED_AGENT_STOPPING = 'stopping';

    /** @var string Inspect reply key: the leader's unfinished moves, a list, or null on any other node */
    public const string FIELD_MOVES = 'moves';

    /** @var string Move-row key: node the agent is taken off */
    public const string FIELD_MOVE_FROM_NODE_ID = 'fromNodeId';

    /** @var string Move-row key: node the agent is to run on at this stage */
    public const string FIELD_MOVE_TO_NODE_ID = 'toNodeId';

    /** @var string Move-row key: how far the move has come */
    public const string FIELD_MOVE_STAGE = 'stage';

    /** @var string Inspect reply key: the drain passes the leader holds now, or null on a node that leads no drains */
    public const string FIELD_DRAIN_PASSES = 'drainPasses';

    /** @var string Drain-passes key: whether some nodes are still to be checked for a drain */
    public const string FIELD_DRAIN_SCANNING = 'scanning';

    /** @var string Drain-passes key: list of drain-pass rows */
    public const string FIELD_DRAIN_PASS_ROWS = 'passes';

    /** @var string Drain-pass-row key: record version known to the pass, 0 until it has read the record; a reread starts from 0 */
    public const string FIELD_DRAIN_VERSION = 'version';

    /** @var string Drain-pass-row key: what the pass is doing */
    public const string FIELD_DRAIN_STAGE = 'stage';

    /** @var string Drain-pass-row key: ids of the agents whose outcome is unproven */
    public const string FIELD_DRAIN_HELD = 'held';

    /** @var string Drain-pass-row key: agents without a destination and the refusals of the other nodes */
    public const string FIELD_DRAIN_NO_DESTINATION = 'noDestination';

    /** @var string Inspect reply key: the leader's last failed placement attempt per agent, a list (HIL-447) */
    public const string FIELD_PLACEMENT_REFUSALS_SNAPSHOT = 'placementRefusals';

    /** @var string Complete placement registry retained by this node, or null when never received */
    public const string FIELD_PLACEMENT_SNAPSHOT = 'placementSnapshot';

    /**
     * @var string Signal name the test-only client commands raise, and the browser side of the
     *     mesh answers to
     *
     * A name of its own rather than a page's, because the point of these scenarios is the
     * transport under the pages: the harness drives it from a command line, on a demo that has
     * no browser at all, and asserts on what the receiving node accepted.
     */
    public const string SIGNAL_CLIENT_TEST = 'cluster_client_test';

    /** @var string Inspect reply key: how many browser connections this node's index holds per node */
    public const string FIELD_CLIENT_INDEX = 'clientIndex';

    /** @var string Inspect reply key: cross-node deliveries this node has accepted for its browsers */
    public const string FIELD_CLIENT_DELIVERIES = 'clientDeliveries';

    /** @var string Inspect reply key: existing CLI client-test signals accepted from peers */
    public const string FIELD_CLIENT_TEST_DELIVERIES = 'clientTestDeliveries';

    /** @var string Inspect reply key: browser the last addressed cross-node delivery was for */
    public const string FIELD_LAST_CLIENT_ACCEPT_KEY = 'lastClientAcceptKey';

    /** @var string Inspect reply key: what this node holds of each replicated RT collection */
    public const string FIELD_RT_COLLECTIONS = 'rtCollections';

    /** @var string Inspect reply key: remote RT frames this node has applied */
    public const string FIELD_RT_APPLIED = 'rtApplied';

    /** @var string Inspect reply key: remote RT frames this node refused as a two-owner split */
    public const string FIELD_RT_REFUSED = 'rtRefused';

    /** @var string Inspect reply key: RT ownership clashes this node has named as leader */
    public const string FIELD_RT_CLAIM_CONFLICTS = 'rtClaimConflicts';

    /** @var string Inspect reply key: RT claims of this node's agents the leader has refused */
    public const string FIELD_RT_CLAIM_REFUSALS = 'rtClaimRefusals';

    /**
     * @var string Inspect reply key: database collections a worker of this node reads (HIL-750).
     *     Beside the runtime rows above rather than among them: those are named per collection
     *     out of the mounted runtime, and there is no such walk for the database - what is
     *     observable is the list itself, which is exactly what decides where a frame goes.
     */
    public const string FIELD_DB_COLLECTIONS_READ = 'dbCollectionsRead';

    /** @var string RT-collection-row key: whether an agent of this node writes the collection */
    public const string FIELD_RT_OWNED = 'owned';

    /** @var string RT-collection-row key: whether this node owns it on both axes, rows and operations */
    public const string FIELD_RT_FULLY_OWNED = 'fullyOwned';

    /** @var string RT-collection-row key: whether a worker of this node reads the collection */
    public const string FIELD_RT_READ = 'read';

    /** @var string RT-collection-row key: ids of the rows this node holds under the collection */
    public const string FIELD_RT_ROW_IDS = 'rowIds';

    /** @var string RT-collection-row key: those rows themselves, keyed by id */
    public const string FIELD_RT_ROWS = 'rows';

    /**
     * @var string RT-collection-row key: those of the rows whose source node is unreachable, by
     *     id, each with the microtime it stopped being kept up to date (HIL-711). An empty object
     *     means every row of the collection is current, which is what a healthy mesh reports.
     */
    public const string FIELD_RT_STALE_ROWS = 'staleRows';

    /** @var string Inspect reply key: DB replicas from other nodes this one has accepted */
    public const string FIELD_DB_REPLICAS = 'dbReplicas';

    /** @var string Inspect reply key: accepted DB replica counts keyed by collection */
    public const string FIELD_DB_REPLICAS_BY_COLLECTION = 'dbReplicasByCollection';

    /** @var string Inspect reply key: collection the last accepted DB replica named */
    public const string FIELD_LAST_DB_REPLICA_COLLECTION = 'lastDbReplicaCollection';

    /** @var string Inspect reply key: whether this node's admin view mode is on (HIL-1274) */
    public const string FIELD_ADMIN_VIEW_MODE = 'adminViewMode';

    /** @var string Inspect reply key: live peer sessions on this node */
    public const string FIELD_PEER_SESSIONS = 'peerSessions';

    /** @var string Inspect reply key: latest ended session per peer on this node */
    public const string FIELD_ENDED_PEER_SESSIONS = 'endedPeerSessions';

    /** @var string Peer-session-row key: id shared by the two ends of the session */
    public const string FIELD_SESSION_ID = 'sessionId';

    /** @var string Peer-session-row key: whether a working link is attached */
    public const string FIELD_SESSION_LINKED = 'linked';

    /** @var string Peer-session-row key: number of working links lost */
    public const string FIELD_SESSION_LINK_LOSSES = 'linkLosses';

    /** @var string Peer-session-row key: payloads accepted for sending */
    public const string FIELD_SESSION_SENT = 'sent';

    /** @var string Peer-session-row key: payloads acknowledged by the peer */
    public const string FIELD_SESSION_ACKNOWLEDGED = 'acknowledged';

    /** @var string Peer-session-row key: numbered writes beyond the first write of each payload */
    public const string FIELD_SESSION_RESENT = 'resent';

    /** @var string Peer-session-row key: incoming payloads discarded as duplicates */
    public const string FIELD_SESSION_DUPLICATES_DROPPED = 'duplicatesDropped';

    /** @var string Peer-session-row key: cause of the session ending, or null while it lives */
    public const string FIELD_SESSION_END_REASON = 'endReason';

    /**
     * @var string Column a test DB announcement puts its row id in, so the payload is not empty.
     *
     * A sync payload with no changed column is dropped before it is announced, so the drill has
     * to change something. It changes the primary key of a row that does not exist, which is the
     * one value guaranteed to land nowhere.
     */
    public const string FIELD_DB_ANNOUNCE_COLUMN = 'id';
}
