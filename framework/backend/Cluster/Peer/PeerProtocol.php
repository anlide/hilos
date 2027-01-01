<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/**
 * Wire-protocol version for the inter-daemon peer channel.
 *
 * A peer declares this version in its handshake; a link whose remote reports a
 * different version is rejected rather than risking a frame-format mismatch.
 * Bump it whenever the peer frame shape or handshake sequence changes in a way
 * an older node could not parse. Six protected-mode frames carry the initiator agent
 * identity as of HIL-1297.
 * The leader heartbeat reports WebSocket readiness as of HIL-1304.
 * The quiesce descriptor carries the operator session hash and a peer frame carries code
 * admission as of HIL-1305.
 * Sibling drops and page re-decision announcements reach every node as of HIL-1306.
 * A command reply answered on another node returns to the asking node as of HIL-1232.
 * HIL-1286 adds ready/ack before routing and a drain marker on a replaced link.
 * A change of person behind a connection drops its group memberships on every node as of HIL-1284.
 * A leader that stops leading releases the nodes that answered to it as of HIL-1287.
 * 19 — peer_agent_restart (HIL-1380).
 * 20 — peer_agent_status and peer_placement_verdict carry the placement-gate refusals (HIL-447).
 * 21 — peer_protected_mode_window opens the direct verification window on every master (HIL-1367).
 * 22 — peer_placement_view/report carry the complete term/revision-fenced placement snapshot (HIL-446).
 * 23 — peer_protected_mode_node_report carries node diagnostics independently of stopped agents (HIL-1678).
 * 24 — peer_clock_probe / peer_clock_reply measure a node's clock against the leader's (HIL-1646).
 * 25 — hello/welcome and roster/announce entries carry the node's readable name (HIL-1509).
 * 26 — protected-mode quiesce and window descriptors require a barrier generation (HIL-1818).
 * 27 — ordinary RT replication is the acknowledged peer_rt_sync_stream; peer_rt_sync is gone.
 * 28 — peer_rt_sync_stream operations carry the emitter stamp (HIL-2104).
 * 29 — the hand-over of an RT collection is a snapshot operation of peer_rt_sync_stream, asked again by
 *      peer_rt_snapshot_request; peer_rt_snapshot is gone (HIL-1817).
 * 30 — peer_source_interest carries the number of its announcement, answered by
 *      peer_source_interest_answered behind the snapshots it owed; the head of an
 *      rt_sync_snapshot names the worker's interest report it answers, null on a
 *      peer link (HIL-1817).
 * 31 — placement orders have an identity, status carries authority and worker start proof,
 *      hosted reports can answer a correlated query, and stops and placement requests have exact
 *      receipts. RT claim refusals carry the deciding term, and peer_client_signal correlates
 *      terminal page recovery with its original delivery (HIL-2273).
 * 32 — hello/welcome carry the sender's start and a new start ends the node's old link as a departure (HIL-2351).
 * 33 — hello/welcome carry the highest leader term the sender knows. A master takes a higher one, so masters that
 *      all restarted elect above the term a surviving node took orders from (HIL-2368).
 * 34 — reliable control frames carry the session's seq and ack, peer_session_ack acknowledges alone,
 *      and hello/welcome name the node session (HIL-2354).
 * 35 — peer_rt_sync_stream numbers an operation by the revision it was taken under, says kind skip for one
 *      dropped before its first part, answers it skipped, and goes on across link changes within the node
 *      session (HIL-2356).
 * 36 — a request carries requestId and deadlineAtMs and is answered once by peer_request_outcome;
 *      the placement verdict travels as its reply (HIL-2359).
 * 37 — peer_ready, peer_ready_ack and peer_drain are gone; peer_welcome carries keepNew, the acceptor's verdict on a
 *      duplicate link (HIL-2357).
 * 38 — an agent signal across nodes is a request: peer_request_outcome carries every outcome,
 *      every refusal reason and until (HIL-2363).
 * 39 — peer_topic_snapshot and peer_topic_change replace peer_roster, peer_announce, peer_node_leaving
 *      and peer_placement_release (HIL-2374).
 * 40 — browser connections, RT claims and claim refusals move to versioned peer topics (HIL-2376).
 * 41 — peer_place_agent, peer_stop_agent and peer_agent_restart are requests answered by peer_request_outcome;
 *      the placement acknowledgement timeout and its one query are gone (HIL-2372).
 * 42 — the freeze topic replaces the seven protected-mode transition and catch-up frames (HIL-2379).
 * 43 — routed agent commands and their replies carry the master-issued commandAttemptId (HIL-2364).
 * 44 — reader interest becomes a versioned state topic, and an RT snapshot repair carries its own position
 *      in the exchange (HIL-2377).
 * 45 — peer_signal and peer_client_signal can carry the original addressed page admission (HIL-2377).
 * 46 — the upload family carries uploadSeq and uploadAck and outlives a change of link (HIL-2382).
 * 47 — hosted agents and the leader's placement view use versioned topics with exact-session resync.
 *      Place and Stop statuses travel as nested request replies (HIL-2375).
 * 48 — marked control carries the terminal RT prefix it requires on receipt (HIL-2383).
 * 49 — protected-mode enable and disable are numbered requests, with ready nested in the enable outcome (HIL-2381).
 *      Enable can condition a legacy repeat on the closed generation observed by the caller.
 * 50 — multipart freeze publications carry window facts (HIL-2380).
 * 51 — browser_connections carries typed orders and applied records. Connection closes, group removals
 *      and page reassessments use the topic instead of separate peer frames (HIL-2385).
 * 52 — peer_request_working extends the sender's wait for a confirmed peer signal (HIL-2509).
 * 53 — peer_hello and peer_welcome carry transport byte limits for admission in both directions (HIL-2550).
 * 54 — a kept resume offer requires a confirmation and a decision on its own connection (HIL-2551).
 * 55 — browser_connections carries group orders addressed to one socket master and their exact results (HIL-2436).
 * 56 — browser_connections can revoke an unfinished browser join when its worker IPC closes (HIL-2436).
 * 57 — the socket master can cancel an unfinished browser admission at its original agent master (HIL-2436).
 * 58 — peer_stop_agent can mark a planned stop; a host whose worker declared long work refuses it as busy (HIL-2775).
 * 59 — browser_connections carries releasePage orders for an exact page opening (HIL-2631).
 *      An identity relay carries the socket node and start. The receiving master sends relayProbe to
 *      that node. Only relayGranted allows the first worker IPC byte. A relayRefused ends the attempt.
 * 60 — membership carries the owner's placement mode; peer_placement_mode orders a change of it, with
 *      peer_placement_mode_status nested in the outcome (HIL-2777).
 * 61 — a placement refusal can name placement_blocked or placement_mode_unknown (HIL-2778).
 * 62 — peer_place_agent can name the order it restores on its source, so that node may take it back while blocked (HIL-2779).
 * 63 — peer_leader_command carries cordon to the leader, with peer_leader_command_result nested in the outcome (HIL-2788).
 * 64 — peer_leader_command and its nested reply support join and the leader's admission result (HIL-2791).
 * 65 — peer_node_drain addresses a source's drain record, with peer_node_drain_status nested in the outcome.
 *      A drain's planned peer_stop_agent carries the confirmed record coordinates in drain.
 *      The source refuses stale admission as drain_mismatch (HIL-2780).
 * 66 — peer_visit_claim confirms the host's worker order with the leader before the visit writer can install (HIL-2748).
 * 67 — membership carries the state of the owner's browser entrance, null while it has none (HIL-2781).
 * 68 — peer_leader_command carries uncordon with the consent to end a drain; its nested reply names the drain,
 *      the readiness for work and the browser entrance of the node (HIL-2789).
 * 69 — hello, welcome and membership carry the sender's voter state (HIL-2783).
 * 70 — peer_request_vote names its stage (poll, election or handover) and the voter record it stands on;
 *      peer_vote_reply repeats the stage, the term and the record version it answers.
 *      peer_voter_record asks a master to save the record a leader wrote in its own term: the one it won with,
 *      one it changed by a vote, or the current one, for the state of a master that is to get a vote.
 *      peer_voter_record_status is nested in the outcome (HIL-2784).
 * 71 — connection RT carries translationRevision, translationGeneration and translationVariantId.
 *      Browser handshake_response carries the accepted translation revision when present.
 *      Numbered page and strings-group replies carry the revision of the decision they used.
 *      The socket adds translationOpening to those page replies. The hilos_strings_refresh request uses confirmed delivery (HIL-2994).
 * 72 — peer_leader_command carries cluster:vote:grant and cluster:vote:status with the voter set number and the
 *      change identifier; its nested reply names the accepted or refused change, the leader's voter record and the
 *      masters the candidate is not linked to (HIL-2792).
 * 73 — hilos_strings_refresh is now hilos_translated_group_refresh and also addresses the hilos_languages group,
 *      whose replies carry the revision of the decision they used. The hilos_languages_state update of that group
 *      carries TranslatedGroupSignalData, one edition per list with its readers, and the socket master sends each
 *      tab the one it reads (HIL-2995).
 * 74 — peer_leader_command carries cluster:vote:revoke with the fields of a grant; its nested reply can refuse it as
 *      last_vote, acting_leader or not_voter (HIL-2793).
 */
final class PeerProtocol
{
    /** @var int Current peer wire-protocol version */
    public const int VERSION = 74;

    /**
     * Reports whether a remote-declared protocol version can share this channel.
     *
     * @param int $version Protocol version reported by the remote peer
     * @return bool True when the version matches this node's protocol
     */
    public static function isCompatible(int $version): bool
    {
        return $version === self::VERSION;
    }

    /**
     * Decides which of two duplicate links to the same peer survives a collapse.
     *
     * When two nodes list each other as seeds and bootstrap at the same time they
     * dial each other simultaneously, so each ends up with two links to the same
     * peer — one it dialed, one it accepted. Both nodes must independently keep the
     * same connection, or they would either drop both or keep both. The shared rule
     * is to keep the link dialed by the lexicographically smaller node id: it is
     * deterministic, symmetric across the pair, and needs no coordination. Returns
     * true when the link this node dialed is the survivor.
     *
     * @param string $localNodeId This node's id
     * @param string $remoteNodeId The peer's id
     * @return bool True when the locally-dialed link is the one to keep
     */
    public static function dialedLinkWinsTieBreak(string $localNodeId, string $remoteNodeId): bool
    {
        return $localNodeId < $remoteNodeId;
    }
}
