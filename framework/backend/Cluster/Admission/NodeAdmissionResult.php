<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

/**
 * How the leader answered an admission of a node ({@see NodeAdmissionControl::admit()}).
 *
 * The first three are an acceptance of the run the answer names; the last two accept nothing.
 */
enum NodeAdmissionResult: string
{
    /** The first run this leader sees of a node its startup configuration does not know is accepted. */
    case Admitted = 'admitted';

    /** This very run of the node is already in: an earlier admission accepted it, or the startup configuration knows the node. */
    case AlreadyAdmitted = 'already_admitted';

    /** The node is back with another run than the one this leader saw or accepted before, and that run is accepted. */
    case Rejoined = 'rejoined';

    /** The handshake with the node is still going on; asking again later gives the answer. */
    case Pending = 'pending';

    /** The node is not accepted ({@see NodeAdmissionRefusal}). */
    case Refused = 'refused';
}
