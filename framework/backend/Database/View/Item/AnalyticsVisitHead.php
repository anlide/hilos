<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Core\Analytics\VisitRestore;
use Hilos\Database\Actions\Item\AnalyticsVisitHeadActions;
use Hilos\Database\Object\Item\AnalyticsVisitHead as ObjectAnalyticsVisitHead;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitHead>
 * @method __construct(ObjectAnalyticsVisitHead $object)
 * @property-read AnalyticsVisitHeadActions $actions
 * @property-read int $id
 * @property-read ?string $leaderNodeId
 * @property-read ?int $placementTerm
 * @property-read ?int $placementSequence
 * @property-read ?string $masterStart
 * @property-read int $startSequence
 * @property-read int $ownerEpoch
 * @property-read string $ownerKey
 * @property-read int $attempt
 * @property-read int $ruleVersion
 * @property-read int $gapMs
 * @property-read string $phase
 * @property-read int $buildGeneration
 * @property-read ?int $publishedGeneration
 * @property-read ?int $publishedAttempt
 * @property-read ?int $throughInputId
 * @property-read ?int $coveredThroughTs
 * @property-read ?int $throughLossId
 * @property-read int $nextVisitNo
 * @property-read ?string $restoreAttemptId
 * @property-read ?string $restoreFreezeId
 */
class AnalyticsVisitHead extends DbItem
{
    /**
     * @param ?VisitRestore $restore Expected accepted round, null before the first acceptance
     * @return bool Whether both persisted coordinates match exactly
     */
    public function matchesRestore(?VisitRestore $restore): bool
    {
        return $this->restoreAttemptId === $restore?->freezeAttemptId && $this->restoreFreezeId === $restore?->freezeId;
    }

    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitHead::id => $this->_object->id,
            ObjectAnalyticsVisitHead::leaderNodeId => $this->_object->leaderNodeId,
            ObjectAnalyticsVisitHead::placementTerm => $this->_object->placementTerm,
            ObjectAnalyticsVisitHead::placementSequence => $this->_object->placementSequence,
            ObjectAnalyticsVisitHead::masterStart => $this->_object->masterStart,
            ObjectAnalyticsVisitHead::startSequence => $this->_object->startSequence,
            ObjectAnalyticsVisitHead::ownerEpoch => $this->_object->ownerEpoch,
            ObjectAnalyticsVisitHead::ownerKey => $this->_object->ownerKey,
            ObjectAnalyticsVisitHead::attempt => $this->_object->attempt,
            ObjectAnalyticsVisitHead::ruleVersion => $this->_object->ruleVersion,
            ObjectAnalyticsVisitHead::gapMs => $this->_object->gapMs,
            ObjectAnalyticsVisitHead::phase => $this->_object->phase,
            ObjectAnalyticsVisitHead::buildGeneration => $this->_object->buildGeneration,
            ObjectAnalyticsVisitHead::publishedGeneration => $this->_object->publishedGeneration,
            ObjectAnalyticsVisitHead::publishedAttempt => $this->_object->publishedAttempt,
            ObjectAnalyticsVisitHead::throughInputId => $this->_object->throughInputId,
            ObjectAnalyticsVisitHead::coveredThroughTs => $this->_object->coveredThroughTs,
            ObjectAnalyticsVisitHead::throughLossId => $this->_object->throughLossId,
            ObjectAnalyticsVisitHead::nextVisitNo => $this->_object->nextVisitNo,
            ObjectAnalyticsVisitHead::restoreAttemptId => $this->_object->restoreAttemptId,
            ObjectAnalyticsVisitHead::restoreFreezeId => $this->_object->restoreFreezeId,
            default => parent::__get($name),
        };
    }
}
