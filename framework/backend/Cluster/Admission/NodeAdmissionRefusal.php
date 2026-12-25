<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

/**
 * Why an admission of a node was refused ({@see NodeAdmissionControl::admit()}).
 */
enum NodeAdmissionRefusal: string
{
    /** This node does not lead the cluster, and only the leader answers for the membership. */
    case NotLeader = 'not_leader';

    /** The leader sees no quorum of masters. */
    case NoQuorum = 'no_quorum';

    /**
     * The leader has no record of a node of this name and remembers no refusal of its handshake. A node
     * refused before its certificate vouched for the name leaves neither.
     */
    case UnknownNode = 'unknown_node';

    /**
     * The node is known, and the leader does not hold it online over its own working link now: the link or
     * the session is gone, the node announced its leave, or only its neighbors have named it.
     */
    case NodeOffline = 'node_offline';

    /** A handshake under this name was refused here, and the node has not come in since; the outcome carries the reason. */
    case HandshakeRefused = 'handshake_refused';
}
