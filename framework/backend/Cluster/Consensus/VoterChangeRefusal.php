<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

/**
 * Why a change of the voter set was refused ({@see VoterSetControl}), in the order the leader checks.
 *
 * One check stands out of that order: a removal looks for the pair first, so {@see self::NotVoter} comes
 * before {@see self::LastVote} and {@see self::ActingLeader}. No command meets it together with either of
 * them, because the only vote and the vote of the leader are always in its record. A vote for a name the
 * record holds is one check with three reasons, told apart by the live file of that master:
 * {@see self::AlreadyVoter}, {@see self::VoterUnavailable} and {@see self::VoterFileReplaced}.
 */
enum VoterChangeRefusal: string
{
    /** This node does not lead with a live majority of its record. */
    case NotLeader = 'not_leader';

    /** The leader has not heard from a majority that they saved the record it wrote when it won this term. */
    case LeaderUnconfirmed = 'leader_unconfirmed';

    /** Another change of this leader is on its way: its candidate is being asked, or its record is not accepted yet. */
    case ChangeInFlight = 'change_in_flight';

    /** The command starts from another voter set number than the current one. */
    case StaleNumber = 'stale_number';

    /** The change would remove the only vote. */
    case LastVote = 'last_vote';

    /** The change would remove the vote of the leader that is asked to make it. */
    case ActingLeader = 'acting_leader';

    /** The master that is to get a vote has it already: the voter set holds its name with the live file it has now. */
    case AlreadyVoter = 'already_voter';

    /**
     * The voter set holds the name that is to get a vote, and the leader sees no live file of that master: it has
     * no working link, came back in another role or reports a conflict of its voter record.
     */
    case VoterUnavailable = 'voter_unavailable';

    /** The voter set holds the name that is to get a vote with a former file: that pair is removed first. */
    case VoterFileReplaced = 'voter_file_replaced';

    /** The voter set holds no pair with the name that is to lose its vote. */
    case NotVoter = 'not_voter';

    /** Fewer exact pairs of the changed voter set are linked to the leader than its majority needs. */
    case NoMajority = 'no_majority';

    /**
     * The master that is to get a vote has no live link to the leader, did not answer with its state, has
     * not saved the leader's record in the file it is linked with, or brings the file of another voter.
     */
    case CandidateNotReady = 'candidate_not_ready';

    /** The master that is to get a vote is not linked to every master; the outcome names the missing ones. */
    case CandidateNotLinked = 'candidate_not_linked';
}
