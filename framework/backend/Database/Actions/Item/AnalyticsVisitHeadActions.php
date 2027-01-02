<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Database\Object\Item\AnalyticsVisitHead as ObjectAnalyticsVisitHead;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitHead, ObjectAnalyticsVisitHead>
 * @property-read ObjectAnalyticsVisitHead $object
 */
class AnalyticsVisitHeadActions extends DbActions
{
    /**
     * @param AnalyticsVisitAuthority $owner Successor chosen under this head's lock
     * @throws HilosException When the installation, update grant or save fails
     */
    public function transferTo(AnalyticsVisitAuthority $owner): void
    {
        $this->ensureCanWrite();
        $this->object->installOwner($owner);
        $this->object->sync();
    }

    /**
     * Keep the previous publication for comparison. An attempt change excludes it from serving.
     *
     * @param int $ruleVersion Definition implemented by the writer
     * @throws HilosException When the update is refused or fails
     */
    public function beginBuild(int $ruleVersion): void
    {
        $this->ensureCanWrite();
        $head = $this->object;
        if ($head->ruleVersion !== $ruleVersion || $head->gapMs !== AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS) {
            $head->attempt = $head->attempt + 1;
            $head->ruleVersion = $ruleVersion;
            $head->gapMs = AnalyticsPresenceCalculator::RECONNECT_WINDOW_MS;
        }
        $head->buildGeneration = $head->buildGeneration + 1;
        $head->phase = AnalyticsVisitPublisher::BUILDING;
        $head->sync();
    }

    /**
     * @param int $count Fresh numbers needed by the connected group
     * @return int First free number before this reservation
     * @throws HilosException When the update is refused or fails
     */
    public function reserve(int $count): int
    {
        $this->ensureCanWrite();
        $first = $this->object->nextVisitNo;
        if ($count > 0) {
            $this->object->nextVisitNo = $first + $count;
            $this->object->sync();
        }
        return $first;
    }

    /**
     * @param int $cutoffId Last accepted mark of the whole pass
     * @param ?int $coveredThroughTs Independent proof of time coverage
     * @param int $throughLossId Highest loss counted by the pass, 0 without losses
     * @throws HilosException When the switch is refused or fails
     */
    public function publish(int $cutoffId, ?int $coveredThroughTs, int $throughLossId): void
    {
        $this->ensureCanWrite();
        $head = $this->object;
        $head->publishedGeneration = $head->buildGeneration;
        $head->publishedAttempt = $head->attempt;
        $head->throughInputId = $cutoffId;
        $head->coveredThroughTs = $coveredThroughTs;
        $head->throughLossId = $throughLossId;
        $head->phase = AnalyticsVisitPublisher::READY;
        $head->sync();
    }

    /** @throws HilosException When recording an unchanged pass fails */
    public function keepPublication(): void
    {
        $this->ensureCanWrite();
        $this->object->phase = AnalyticsVisitPublisher::READY;
        $this->object->sync();
    }

    /** @throws HilosException When recording a failed pass fails */
    public function failBuild(): void
    {
        $this->ensureCanWrite();
        $this->object->phase = AnalyticsVisitPublisher::FAILED;
        $this->object->sync();
    }
}
