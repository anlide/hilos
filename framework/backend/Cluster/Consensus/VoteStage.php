<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

/**
 * What a candidate asks its voters for, and so what their answer commits them to.
 *
 * The stage travels in the request and comes back in the reply: an answer counts
 * only for the attempt that asked for it.
 */
enum VoteStage: string
{
    /** Would the voters grant a vote in the term named? Nobody's term, vote, file or timer changes. */
    case Poll = 'poll';

    /** A vote in the term the candidate has already saved, asked after a poll found a majority. */
    case Election = 'election';

    /** A vote for the successor the leaving leader named, asked without a poll and past the refusal that protects a live leader. */
    case Handover = 'handover';
}
