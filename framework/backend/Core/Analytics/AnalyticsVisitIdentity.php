<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * Identity context and direct sign-out pairs for one calculation.
 *
 * @internal
 */
final class AnalyticsVisitIdentity
{
    public ?AnalyticsVisitParticipant $participant = null;
    public int $interval = 0;

    /** @var array<int, int> Source moments that bound the possible tail of an identity interval */
    public array $ends = [];

    private ?int $lastConfirmedBoundaryTs = null;
    private ?AnalyticsVisitFact $pendingSignOutConfirmation = null;

    /** @var array<string, list<AnalyticsVisitFact>> Direct sign-outs indexed by the matching stop tuple */
    private array $signOuts = [];

    /** @var array<string, true> Sign-outs that travel with their matching stop */
    private array $paired = [];

    /**
     * @param array<int, list<AnalyticsVisitFact>> $groups Facts grouped and ordered by source moment
     */
    public function __construct(array $groups)
    {
        $pending = [];
        foreach ($groups as $facts) {
            $boundaries = [];
            foreach ($facts as $fact) {
                if ($fact->isConnectionOpeningProven === null) {
                    $boundaries[self::boundaryKey($fact)][] = $fact;
                }
            }
            if ($boundaries === []) {
                continue;
            }

            $stops = [];
            foreach ($boundaries as $key => $copies) {
                $fact = $copies[0];
                if ($fact->kind === AnalyticsVisitEventKind::TakeoverStop && $fact->sessionId !== null) {
                    $stops[self::takeoverKey($fact)] = $key;
                }
            }
            foreach ($boundaries as $key => $copies) {
                $fact = $copies[0];
                if ($fact->kind !== AnalyticsVisitEventKind::SignOut || $fact->subjectUserId === null || $fact->sessionId === null) {
                    continue;
                }
                $takeover = self::takeoverKey($fact);
                $stop = $stops[$takeover] ?? $pending[$takeover] ?? null;
                if ($stop !== null) {
                    $this->signOuts[$stop] = $copies;
                    $this->paired[$key] = true;
                    unset($stops[$takeover]);
                }
            }
            $pending = count($boundaries) === 1 ? $stops : [];
        }
    }

    /**
     * @return string Stable source tuple for an identity boundary
     */
    public static function boundaryKey(AnalyticsVisitFact $fact): string
    {
        return implode(':', [
            $fact->ts,
            $fact->kind->value,
            $fact->sessionId,
            $fact->userId,
            $fact->subjectUserId,
        ]);
    }

    /**
     * Applies the cut at its effective moment and remembers any later confirmation of that cut.
     *
     * @param AnalyticsVisitIdentityChange $change Resolved transition
     * @param int $ts Effective cut moment
     */
    public function apply(AnalyticsVisitIdentityChange $change, int $ts): void
    {
        if ($change->changesParticipant) {
            $this->ends[$this->interval] = $ts;
            ++$this->interval;
        }
        $this->participant = $change->after;
        $this->lastConfirmedBoundaryTs = $ts;
        $this->pendingSignOutConfirmation = null;
        $close = $change->closing[0] ?? null;
        if ($close !== null) {
            $signOut = $this->signOuts[self::boundaryKey($close)][0] ?? null;
            if ($signOut !== null && $signOut->ts > $ts) {
                $this->pendingSignOutConfirmation = $signOut;
            }
        }
    }

    /**
     * Advances the confirmation of an applied direct sign-out when its source moment is reached.
     *
     * @param int $ts Source moment reached by the calculation
     */
    public function confirmSignOutThrough(int $ts): void
    {
        if ($this->pendingSignOutConfirmation !== null && $this->pendingSignOutConfirmation->ts <= $ts) {
            $this->lastConfirmedBoundaryTs = $this->pendingSignOutConfirmation->ts;
            $this->pendingSignOutConfirmation = null;
        }
    }

    /**
     * Drops context and any pending confirmation after an unresolved boundary.
     */
    public function forgetParticipant(): void
    {
        $this->participant = null;
        $this->lastConfirmedBoundaryTs = null;
        $this->pendingSignOutConfirmation = null;
    }

    /**
     * When the closing edge is also a cut, its confirmation may belong to the side after the last visit.
     *
     * @param ?AnalyticsVisitDraft $previous Last draft before a new opening
     * @return ?AnalyticsVisitParticipant Context confirmed independently of the preceding visit
     */
    public function confirmedAtOpening(?AnalyticsVisitDraft $previous): ?AnalyticsVisitParticipant
    {
        if ($previous === null) {
            return $this->participant;
        }

        $ts = $this->lastConfirmedBoundaryTs;
        $confirmedSincePrevious = $ts !== null && ($ts > $previous->lastPresentTs
            || ($ts === $previous->lastPresentTs && $this->interval !== $previous->identityInterval));

        return $confirmedSincePrevious ? $this->participant : null;
    }

    /**
     * Keeps the source copies of each tuple together and moves a direct sign-out to its stop.
     *
     * @param list<AnalyticsVisitFact> $facts Facts at one source moment
     * @return array<string, list<AnalyticsVisitFact>> Effective boundaries at that moment
     */
    public function boundaries(array $facts): array
    {
        $boundaries = [];
        foreach ($facts as $fact) {
            if ($fact->isConnectionOpeningProven !== null) {
                continue;
            }
            $key = self::boundaryKey($fact);
            if (!isset($this->paired[$key])) {
                $boundaries[$key][] = $fact;
            }
        }
        foreach ($boundaries as $key => $copies) {
            if (isset($this->signOuts[$key])) {
                $boundaries[$key] = [...$copies, ...$this->signOuts[$key]];
            }
        }

        return $boundaries;
    }

    /**
     * Uses applicable local actor evidence when it is newer than the last boundary confirmation.
     *
     * @param array<string, list<AnalyticsVisitFact>> $boundaries Effective boundaries keyed by source tuple
     * @param ?AnalyticsVisitDraft $previous Last visit draft, available to the first boundary in the gap
     * @return ?AnalyticsVisitIdentityChange The transition when it is unambiguous
     */
    public function resolveInGap(array $boundaries, ?AnalyticsVisitDraft $previous): ?AnalyticsVisitIdentityChange
    {
        $evidenceTs = $previous?->participantEvidenceTs;
        if ($evidenceTs !== null && ($this->lastConfirmedBoundaryTs === null || $evidenceTs > $this->lastConfirmedBoundaryTs)) {
            return $this->resolve($boundaries, $previous->participant, beforeDisputed: $previous->participant === null);
        }

        return $this->resolve($boundaries, $this->participant);
    }

    /**
     * Resolves a single boundary or a sign-out followed by a sign-in with a proven starting context.
     * A standalone account sign-out can establish the guest context with its departure still disputed.
     *
     * @param array<string, list<AnalyticsVisitFact>> $boundaries Effective boundaries keyed by source tuple
     * @param ?AnalyticsVisitParticipant $before Context proven independently before the boundaries
     * @param ?AnalyticsVisitParticipant $carried Context from an earlier part that can corroborate a departure
     * @param bool $beforeDisputed Whether applicable local actor evidence establishes a conflict
     * @return ?AnalyticsVisitIdentityChange The transition when it is unambiguous
     */
    public function resolve(
        array $boundaries,
        ?AnalyticsVisitParticipant $before,
        ?AnalyticsVisitParticipant $carried = null,
        bool $beforeDisputed = false,
    ): ?AnalyticsVisitIdentityChange {
        $closing = [];
        $opening = [];
        foreach ($boundaries as $copies) {
            $fact = $copies[0];
            if ($fact->kind === AnalyticsVisitEventKind::SignOut || $fact->kind === AnalyticsVisitEventKind::TakeoverStop) {
                if ($closing !== []) {
                    return null;
                }
                $closing = $copies;
            } else {
                if ($opening !== []) {
                    return null;
                }
                $opening = $copies;
            }
        }

        $close = $closing[0] ?? null;
        $open = $opening[0] ?? null;
        $directSignOut = $close !== null && isset($this->signOuts[self::boundaryKey($close)]);
        $departureUndecided = false;
        if ($close !== null) {
            $departure = $this->actor($close);
            if ($before === null && $open !== null && $carried == $departure) {
                $before = $carried;
            }
            $departureUndecided = $beforeDisputed || ($before !== null && $before != $departure);
            if ($departure === null
                || ($departureUndecided && ($open !== null || $close->kind !== AnalyticsVisitEventKind::SignOut || $close->subjectUserId !== null))
            ) {
                return null;
            }
            if ($open !== null && ($before === null || $open->kind !== AnalyticsVisitEventKind::SignIn
                || ($close->kind !== AnalyticsVisitEventKind::SignOut && !$directSignOut)
                || $this->actor($open) == $departure)
            ) {
                return null;
            }
            $before = $departureUndecided ? null : $departure;
        }
        if ($open?->kind === AnalyticsVisitEventKind::TakeoverStart) {
            $administrator = AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Account, $open->userId, null);
            if ($beforeDisputed || ($before !== null && $before != $administrator)) {
                return null;
            }
            $before = $administrator;
        }

        $after = match (true) {
            $open !== null => $this->actor($open),
            $close?->kind === AnalyticsVisitEventKind::TakeoverStop && !$directSignOut =>
                AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Account, $close->userId, null),
            default => AnalyticsVisitParticipant::tryCreate(AnalyticsActionActorKind::Guest, null, null),
        };

        return $after === null ? null : new AnalyticsVisitIdentityChange(
            $before,
            $after,
            $closing,
            $opening,
            $closing !== [] || $before != $after,
            $departureUndecided,
        );
    }

    private static function takeoverKey(AnalyticsVisitFact $fact): string
    {
        return implode(':', [$fact->sessionId, $fact->userId, $fact->subjectUserId]);
    }

    private function actor(AnalyticsVisitFact $fact): ?AnalyticsVisitParticipant
    {
        $kind = match ($fact->kind) {
            AnalyticsVisitEventKind::TakeoverStart, AnalyticsVisitEventKind::TakeoverStop => AnalyticsActionActorKind::Takeover,
            AnalyticsVisitEventKind::SignOut => $fact->subjectUserId === null
                ? AnalyticsActionActorKind::Account
                : AnalyticsActionActorKind::Takeover,
            default => AnalyticsActionActorKind::Account,
        };

        return AnalyticsVisitParticipant::tryCreate($kind, $fact->userId, $fact->subjectUserId);
    }
}
