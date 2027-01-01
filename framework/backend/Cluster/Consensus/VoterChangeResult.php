<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

/**
 * What the leader tells of one change of the voter set ({@see VoterSetControl}).
 */
enum VoterChangeResult: string
{
    /** A majority of the new voter set has saved the record that carries the change. */
    case Accepted = 'accepted';

    /** The change is on its way: its candidate is being asked, or its record is not saved by a majority yet. */
    case InFlight = 'in_flight';

    /**
     * The leader's record does not carry the change, and its number is the current one or has not been chosen yet:
     * the change was canceled or never started.
     */
    case NotStarted = 'not_started';

    /** The change is not carried out and the voter set stays as it was ({@see VoterChangeRefusal}). */
    case Refused = 'refused';

    /** This node wrote the record and lost its leadership before a majority saved it; the next leader completes or cancels it. */
    case Unknown = 'unknown';
}
