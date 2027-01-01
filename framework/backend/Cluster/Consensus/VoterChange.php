<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Closure;

/**
 * The one change of the voter set a leader has on its way: first the question to the candidate, then the record.
 *
 * It belongs to the leadership whose count it names. Until the record is written that is the count
 * of the record the change starts from, afterwards the count of the record the change wrote.
 *
 * @internal Bookkeeping of {@see VoterSetControl}
 */
final class VoterChange
{
    /** @var bool Whether this leader has saved the record of the change */
    public bool $written = false;

    /**
     * @param bool $grants Whether the change gives a vote, false when it removes one
     * @param string $nodeId Master whose vote changes
     * @param string $changeId Identifier of the command that asked for the change
     * @param VoterRecordConfirmation $count Count of the leadership the change belongs to
     * @param Closure(VoterChangeOutcome): void $onOutcome Caller that is owed the terminal answer
     */
    public function __construct(
        public readonly bool $grants,
        public readonly string $nodeId,
        public readonly string $changeId,
        public VoterRecordConfirmation $count,
        public readonly Closure $onOutcome,
    ) {
    }
}
