<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Item\AnalyticsVisitEvent as StoredVisitEvent;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * One synchronous step for the dedicated visit writer. No transaction spans calculation or a return to the loop.
 */
final class AnalyticsVisitBuild
{
    /**
     * @param AnalyticsVisitInput $input Captured bounds for this pass
     * @param int $candidate Any live or absorbed session on the input page
     * @param int $publishedGeneration Previous publication selected by the owner, zero before the first
     * @param ?int $coveredThroughTs Inclusive proof across all nodes, null without that proof
     * @param ?int $buildGeneration When publishing, skip a group already committed through another candidate
     * @return ?AnalyticsVisitBuildResult Whole group with retained numbers, null for a repeated candidate
     * @throws Throwable When the snapshot, source evidence or prior version cannot be read or calculated
     */
    public function calculate(
        AnalyticsVisitInput $input,
        int $candidate,
        int $publishedGeneration,
        ?int $coveredThroughTs = null,
        ?int $buildGeneration = null,
    ): ?AnalyticsVisitBuildResult {
        $matcher = new AnalyticsVisitNumberMatcher();
        $previous = [];
        $readings = [];
        $userIds = [];
        $group = Database::readSnapshot(DatabaseNames::PRIMARY, function () use (
            $input, $candidate, $publishedGeneration, $buildGeneration, $matcher, &$readings, &$userIds, &$previous, &$observed,
        ): ?AnalyticsVisitGroup {
            $observed = AnalyticsVisitInput::latestId();
            $group = $input->group($candidate, $publishedGeneration);
            $survivor = $group->absorbed[$candidate] ?? null;
            if ($buildGeneration !== null && $survivor !== null
                && Hilos::$db->analyticsVisitSnapshots->forSession($survivor, $buildGeneration)?->fromGeneration === $buildGeneration) {
                return null;
            }
            if ($publishedGeneration > 0) {
                foreach ([...$group->sessions, ...array_keys($group->absorbed)] as $sessionId) {
                    $version = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $publishedGeneration);
                    if ($version !== null) {
                        $previous[$sessionId] = $version->id;
                        $this->indexPublished($matcher, $sessionId, $version->id);
                    }
                }
            }

            $streams = new AnalyticsVisitFactReader();
            foreach ($group->sessions as $sessionId) {
                $readings[$sessionId] = $this->read($sessionId, $streams);
            }
            // Matching can withhold parts of any surviving history after the snapshot closes.
            foreach ($streams->participantPairs($group->sessions) as $sessionId => $userId) {
                $userIds[$sessionId][] = $userId;
            }

            return $group;
        });
        if ($group === null) {
            return null;
        }

        $timelines = [];
        $visits = [];
        foreach ($readings as $sessionId => $reading) {
            $presence = (new AnalyticsPresenceCalculator())->calculate($sessionId, $coveredThroughTs, ...$reading->connections);
            $timeline = (new AnalyticsVisitCalculator())->calculate($presence, ...$reading->facts);
            $timelines[$sessionId] = $timeline;
            foreach ($timeline as $visit) {
                $visits[] = $visit;
            }
        }

        $numbers = $matcher->match(...$visits);
        $histories = [];
        $index = 0;
        $fresh = 0;
        foreach ($timelines as $sessionId => $timeline) {
            $plans = [];
            $holds = [];
            $undecided = false;
            $provisional = false;
            foreach ($timeline as $visit) {
                $position = $index++;
                $provisional = $provisional || $visit->end === AnalyticsVisitEnd::PROVISIONAL;
                if (!array_key_exists($position, $numbers)) {
                    $undecided = true;
                    foreach ($matcher->holds($position) as $hold) {
                        $holds[$hold->key()] = $hold;
                    }
                    continue;
                }
                $number = $numbers[$position];
                $plans[] = new AnalyticsVisitPlan($visit, $number);
                if ($number === null) {
                    ++$fresh;
                }
            }
            $histories[$sessionId] = new AnalyticsVisitHistory(
                $sessionId, $timeline->incomplete, $undecided, $readings[$sessionId]->needsLiveness, $provisional, $plans, $holds,
                $undecided ? ($userIds[$sessionId] ?? []) : [],
            );
        }

        return new AnalyticsVisitBuildResult($group, $observed, $previous, $histories, $fresh);
    }

    /**
     * @param int $sessionId Surviving browser session
     * @param AnalyticsVisitFactReader $streams Source reader for the group
     * @return AnalyticsVisitReading Connection evidence, identity boundaries, attempts and views for the timeline
     * @throws HilosException When a source or runtime read fails
     */
    private function read(int $sessionId, AnalyticsVisitFactReader $streams): AnalyticsVisitReading
    {
        $reader = new AnalyticsWsConnectionReader();
        $connections = [];
        $liveness = false;
        $after = 0;
        while (($page = $reader->forSession($sessionId, $after)) !== []) {
            foreach ($page as $connection) {
                $after = $connection->connectionId;
                $connections[] = $connection;
                $liveness = $liveness || $connection->state === AnalyticsWsConnectionState::Live
                    || $connection->state === AnalyticsWsConnectionState::Unknown;
            }
        }

        $facts = [];
        foreach ([$streams->boundaries(...), $streams->actions(...), $streams->views(...)] as $stream) {
            $after = 0;
            while (($page = $stream($sessionId, $after))->lastId !== null) {
                array_push($facts, ...$page->facts);
                $after = $page->lastId;
            }
        }

        return new AnalyticsVisitReading($connections, $facts, $liveness);
    }

    /**
     * @param AnalyticsVisitNumberMatcher $matcher Shared index for the connected histories
     * @param int $sessionId Browser session in the prior publication
     * @param int $snapshotId Version selected for that session
     * @throws HilosException When a stored record or source identity cannot be read
     */
    private function indexPublished(AnalyticsVisitNumberMatcher $matcher, int $sessionId, int $snapshotId): void
    {
        foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($snapshotId) as $hold) {
            $matcher->rememberHold($hold->plan());
        }
        foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($snapshotId) as $record) {
            $actorKind = AnalyticsActionActorKind::tryFrom($record->participantKind);
            $participant = $actorKind === null ? null : AnalyticsVisitParticipant::tryCreate($actorKind, $record->userId, $record->subjectUserId);
            foreach (Hilos::$db->analyticsVisitAnchors->forRecord($record->id) as $anchor) {
                if ($anchor->startedTs === null || $anchor->lastPresentTs === null) {
                    continue;
                }
                $matcher->rememberConnection(
                    $record->visitNo,
                    new AnalyticsPresenceSegment($anchor->connectionId, $anchor->startedTs, $anchor->lastPresentTs),
                    $participant,
                );
            }
            foreach (Hilos::$db->analyticsVisitEvents->forRecord($record->id) as $event) {
                $kind = AnalyticsVisitEventKind::from($event->kind);
                $matcher->rememberEvent($record->visitNo, $kind, $this->sourceKey($sessionId, $kind, $event), $event->occurrence ?? 0, $participant);
            }
        }
    }

    /**
     * @param int $sessionId Browser session in the prior publication
     * @param AnalyticsVisitEventKind $kind Stored source kind
     * @param StoredVisitEvent $event One published event
     * @return string Stable source key in the calculator's format
     * @throws HilosException When a published event lacks its source coordinates
     */
    private function sourceKey(int $sessionId, AnalyticsVisitEventKind $kind, StoredVisitEvent $event): string
    {
        if ($kind === AnalyticsVisitEventKind::Action) {
            return $event->actionKey ?? throw new ValidationException('A published attempt requires its source key.');
        }
        if ($kind === AnalyticsVisitEventKind::PageOpen || $kind === AnalyticsVisitEventKind::PageUpdate) {
            if ($event->pageKey === null || $event->viewNo === null) {
                throw new ValidationException('A published view requires its subscription and view number.');
            }
            return $event->pageKey . ':' . $event->viewNo;
        }
        if ($event->userId === null || $event->occurrence === null) {
            throw new ValidationException('A published identity boundary requires its actor and occurrence.');
        }

        return AnalyticsVisitIdentity::boundaryKey(AnalyticsVisitFact::boundary(
            $sessionId, $event->createdTs, $kind, $event->sessionId, $event->userId, $event->subjectUserId,
        ));
    }
}
