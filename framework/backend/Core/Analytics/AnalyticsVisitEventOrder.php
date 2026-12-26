<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use SplMinHeap;

/**
 * Orders facts after the calculator has determined their membership.
 *
 * @internal
 */
final class AnalyticsVisitEventOrder
{
    /**
     * @return string Stable source key, or the source tuple for an unnamed occurrence
     */
    public static function sourceKey(AnalyticsVisitFact $fact): string
    {
        return match ($fact->kind) {
            AnalyticsVisitEventKind::Action => $fact->actionKey ?? serialize([$fact->ts, $fact->actionName, $fact->pageKey, $fact->pageName]),
            AnalyticsVisitEventKind::PageOpen, AnalyticsVisitEventKind::PageUpdate => $fact->pageKey . ':' . $fact->viewNo,
            default => AnalyticsVisitIdentity::boundaryKey($fact),
        };
    }

    /**
     * Orders source facts for indexing, including a deterministic order for copies with different evidence.
     */
    public static function compareFacts(AnalyticsVisitFact $a, AnalyticsVisitFact $b): int
    {
        return ($a->ts <=> $b->ts)
            ?: strcmp($a->kind->value, $b->kind->value)
            ?: self::compareNullable($a->actionKey, $b->actionKey)
            ?: self::compareNullable($a->actionName, $b->actionName)
            ?: self::compareNullable($a->pageKey, $b->pageKey)
            ?: self::compareNullable($a->viewNo, $b->viewNo)
            ?: self::compareNullable($a->sessionId, $b->sessionId)
            ?: self::compareNullable($a->userId, $b->userId)
            ?: self::compareNullable($a->subjectUserId, $b->subjectUserId)
            ?: self::compareNullable($a->pageName, $b->pageName)
            ?: self::compareNullable($a->pageOpeningKey, $b->pageOpeningKey)
            ?: self::compareNullable($a->participant?->userId, $b->participant?->userId)
            ?: self::compareNullable($a->participant?->subjectUserId, $b->participant?->subjectUserId)
            ?: (($a->participant !== null) <=> ($b->participant !== null))
            ?: ($a->hasActorConflict <=> $b->hasActorConflict)
            ?: ($a->hasPageMatch <=> $b->hasPageMatch)
            ?: ($a->isConnectionOpeningProven <=> $b->isConnectionOpeningProven);
    }

    /**
     * A confirmed cut orders its two sides, and puts the closing and opening facts at their edges.
     * Frame edges within a side order view numbers and the physical opening before matched actions.
     *
     * @param array<int, list<AnalyticsVisitFact>> $byVisit Facts of one millisecond, in visit order
     * @param bool $hasIdentityChange Whether a confirmed transition has a boundary at this millisecond
     * @return Generator<int, AnalyticsVisitEvent> Events in their common position order, keyed by visit index
     */
    public function atMoment(array $byVisit, bool $hasIdentityChange): Generator
    {
        $position = 0;
        $copies = [];
        foreach ($byVisit as $visit => $facts) {
            foreach ($this->cutOrder($facts, $hasIdentityChange) as $fact) {
                $key = self::sourceKey($fact);
                $occurrence = $copies[$fact->kind->value][$key] ?? 0;
                $copies[$fact->kind->value][$key] = $occurrence + 1;
                yield $visit => new AnalyticsVisitEvent($fact, $key, $occurrence, $position++);
            }
        }
    }

    private static function compareNullable(int|string|null $a, int|string|null $b): int
    {
        if ($a === null || $b === null) {
            return ($a !== null) <=> ($b !== null);
        }

        return is_string($a) && is_string($b) ? strcmp($a, $b) : $a <=> $b;
    }

    /**
     * @param list<AnalyticsVisitFact> $facts Facts of one visit at one moment
     * @return Generator<int, AnalyticsVisitFact> Facts in causal order
     */
    private function cutOrder(array $facts, bool $hasIdentityChange): Generator
    {
        usort($facts, self::compareFacts(...));
        if (!$hasIdentityChange) {
            yield from $this->frameOrder($facts);
            return;
        }

        $activity = [];
        $stops = [];
        $exits = [];
        foreach ($facts as $fact) {
            switch ($fact->kind) {
                case AnalyticsVisitEventKind::SignIn:
                case AnalyticsVisitEventKind::TakeoverStart:
                    yield $fact;
                    break;
                case AnalyticsVisitEventKind::TakeoverStop:
                    $stops[] = $fact;
                    break;
                case AnalyticsVisitEventKind::SignOut:
                    $exits[] = $fact;
                    break;
                default:
                    $activity[] = $fact;
                    break;
            }
        }
        yield from $this->frameOrder($activity);
        yield from $stops;
        yield from $exits;
    }

    /**
     * @param list<AnalyticsVisitFact> $facts Independent candidates in source-key order
     * @return Generator<int, AnalyticsVisitFact> Topological order with the lowest available source rank first
     */
    private function frameOrder(array $facts): Generator
    {
        $views = [];
        $after = [];
        $incoming = array_fill(0, count($facts), 0);
        foreach ($facts as $rank => $fact) {
            if ($fact->viewNo !== null) {
                $views[$fact->pageKey][$fact->viewNo] = $rank;
            }
        }
        foreach ($views as $subscription) {
            ksort($subscription);
            $previous = null;
            foreach ($subscription as $rank) {
                if ($previous !== null) {
                    $after[$previous][] = $rank;
                    ++$incoming[$rank];
                }
                $previous = $rank;
            }
        }
        foreach ($facts as $rank => $fact) {
            if ($fact->hasPageMatch && isset($views[$fact->pageKey][0])) {
                $after[$views[$fact->pageKey][0]][] = $rank;
                ++$incoming[$rank];
            }
        }

        $available = new SplMinHeap();
        foreach ($incoming as $rank => $count) {
            if ($count === 0) {
                $available->insert($rank);
            }
        }
        while (!$available->isEmpty()) {
            $rank = $available->extract();
            yield $facts[$rank];
            foreach ($after[$rank] ?? [] as $successor) {
                if (--$incoming[$successor] === 0) {
                    $available->insert($successor);
                }
            }
        }
    }
}
