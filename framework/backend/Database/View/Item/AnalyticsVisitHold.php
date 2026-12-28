<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsPresenceSegment;
use Hilos\Core\Analytics\AnalyticsVisitHoldPlan;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Actions\Item\AnalyticsVisitHoldActions;
use Hilos\Database\Object\Item\AnalyticsVisitHold as ObjectAnalyticsVisitHold;
use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectAnalyticsVisitHold>
 * @method __construct(ObjectAnalyticsVisitHold $object)
 * @property-read AnalyticsVisitHoldActions $actions
 * @property-read ?int $id
 * @property-read int $snapshotId
 * @property-read int $visitNo
 * @property-read string $participantKind
 * @property-read ?int $userId
 * @property-read ?int $subjectUserId
 * @property-read ?int $connectionId
 * @property-read ?int $startedTs
 * @property-read ?int $lastPresentTs
 * @property-read ?string $sourceKey
 */
class AnalyticsVisitHold extends DbItem
{
    /**
     * @return AnalyticsVisitHoldPlan Original participant and one source witness
     * @throws HilosException When the stored row cannot represent one witness
     */
    public function plan(): AnalyticsVisitHoldPlan
    {
        $kind = AnalyticsActionActorKind::tryFrom($this->participantKind);
        $participant = $kind === null ? null : AnalyticsVisitParticipant::tryCreate($kind, $this->userId, $this->subjectUserId);
        if ($participant === null && ($this->participantKind !== ObjectAnalyticsVisitRecord::UNKNOWN_PARTICIPANT
            || $this->userId !== null || $this->subjectUserId !== null)) {
            throw new ValidationException('A held visit has an inconsistent participant.');
        }
        if ($this->sourceKey === null && $this->connectionId !== null && $this->startedTs !== null && $this->lastPresentTs !== null) {
            $witness = new AnalyticsPresenceSegment($this->connectionId, $this->startedTs, $this->lastPresentTs);
        } elseif ($this->sourceKey !== null && $this->connectionId === null && $this->startedTs === null && $this->lastPresentTs === null) {
            $witness = $this->sourceKey;
        } else {
            throw new ValidationException('A held visit requires exactly one connection interval or event key.');
        }
        return new AnalyticsVisitHoldPlan($this->visitNo, $participant, $witness);
    }

    /**
     * @param string $name Scalar field or inherited item property
     * @return mixed Stored value or inherited property
     * @throws HilosException When the property cannot be read
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectAnalyticsVisitHold::id => $this->_object->id,
            ObjectAnalyticsVisitHold::snapshotId => $this->_object->snapshotId,
            ObjectAnalyticsVisitHold::visitNo => $this->_object->visitNo,
            ObjectAnalyticsVisitHold::participantKind => $this->_object->participantKind,
            ObjectAnalyticsVisitHold::userId => $this->_object->userId,
            ObjectAnalyticsVisitHold::subjectUserId => $this->_object->subjectUserId,
            ObjectAnalyticsVisitHold::connectionId => $this->_object->connectionId,
            ObjectAnalyticsVisitHold::startedTs => $this->_object->startedTs,
            ObjectAnalyticsVisitHold::lastPresentTs => $this->_object->lastPresentTs,
            ObjectAnalyticsVisitHold::sourceKey => $this->_object->sourceKey,
            default => parent::__get($name),
        };
    }
}
