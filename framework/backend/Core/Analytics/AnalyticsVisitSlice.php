<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** What a cutoff in [validFromTs, validUntilTs) sees of one contribution to a session version. */
final readonly class AnalyticsVisitSlice
{
    public const string UNKNOWN = 'unknown';
    public const string GUEST = 'guest';
    public const string SIGNED_IN = 'signed_in';

    public const string OPEN = 'open';
    public const string CLOSED = 'closed';
    public const string UNCERTAIN = 'uncertain';
    public const string UNDECIDED = 'undecided';

    /**
     * @param int $visitSeq Positive sequence local to the session version, including disputed openings
     * @param int $startedTs Original opening or proven start of the corresponding disputed part
     * @param int $validFromTs Inclusive start of this state, possibly delayed by a gap before proof
     * @param ?int $validUntilTs Exclusive end, finite also for a dispute or a return superseded by a join
     * @param 'unknown'|'guest'|'signed_in' $participantGroup Group proven by this moment
     * @param 'open'|'closed'|'uncertain'|'undecided' $endKind End status or an undecided join
     * @param ?int $endedTs Exact disconnect or participant change
     * @param ?int $lastPresentTs Lower bound for an uncertain end or an ended disputed part
     * @param ?int $endedByTs Proven upper bound when applicable
     * @param bool $incomplete Whether the evidence for this state is incomplete
     */
    public function __construct(
        public int $visitSeq,
        public int $startedTs,
        public int $validFromTs,
        public ?int $validUntilTs,
        public string $participantGroup,
        public string $endKind,
        public ?int $endedTs,
        public ?int $lastPresentTs,
        public ?int $endedByTs,
        public bool $incomplete,
    ) {
    }

    /**
     * @param list<self> $states Consecutive states in sequence and source order
     * @return list<self> Adjacent equal intervals combined within each contribution
     */
    public static function distinct(array $states): array
    {
        $distinct = [];
        foreach ($states as $state) {
            $last = $distinct === [] ? null : $distinct[array_key_last($distinct)];
            if ($last !== null && $last->visitSeq === $state->visitSeq && $last->startedTs === $state->startedTs
                && $last->validUntilTs === $state->validFromTs && $last->participantGroup === $state->participantGroup
                && $last->incomplete === $state->incomplete && $last->endKind === $state->endKind && $last->endedTs === $state->endedTs
                && $last->lastPresentTs === $state->lastPresentTs && $last->endedByTs === $state->endedByTs) {
                array_pop($distinct);
                $state = new self(
                    $state->visitSeq, $state->startedTs, $last->validFromTs, $state->validUntilTs, $state->participantGroup,
                    $state->endKind, $state->endedTs, $state->lastPresentTs, $state->endedByTs, $state->incomplete,
                );
            }
            $distinct[] = $state;
        }
        return $distinct;
    }
}
