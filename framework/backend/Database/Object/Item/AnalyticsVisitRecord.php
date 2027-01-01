<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitPlan;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitRecord as EntityAnalyticsVisitRecord;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitRecords as ObjectAnalyticsVisitRecords;

/**
 * @extends Object_<EntityAnalyticsVisitRecord>
 * @property-read ?int $id
 * @property int $snapshotId
 * @property int $visitNo
 * @property string $participantKind
 * @property ?int $userId
 * @property ?int $subjectUserId
 * @property int $startedTs
 * @property int $lastPresentTs
 * @property ?int $endedByTs
 * @property ?int $endedTs
 * @property string $endKind
 * @property bool $incomplete
 * @property int $viewCount
 * @property int $actionCount
 */
class AnalyticsVisitRecord extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitRecord::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitRecords::class;
    public const string UNKNOWN_PARTICIPANT = 'unknown';
    public const string END_LIVE = AnalyticsVisitEnd::LIVE_KIND;
    public const string END_UNCERTAIN = 'uncertain';

    public const string id = 'id';
    public const string snapshotId = 'snapshotId';
    public const string visitNo = 'visitNo';
    public const string participantKind = 'participantKind';
    public const string userId = 'userId';
    public const string subjectUserId = 'subjectUserId';
    public const string startedTs = 'startedTs';
    public const string lastPresentTs = 'lastPresentTs';
    public const string endedByTs = 'endedByTs';
    public const string endedTs = 'endedTs';
    public const string endKind = 'endKind';
    public const string incomplete = 'incomplete';
    public const string viewCount = 'viewCount';
    public const string actionCount = 'actionCount';

    /**
     * @param int $snapshotId Session version
     * @param int $visitNo Retained or reserved visit number
     * @param AnalyticsVisitPlan $plan Definite part of the timeline
     * @return static Record draft with the exact disconnect even on a provisional end
     * @throws DatabaseException When the draft cannot be bound
     */
    public static function fromPlan(int $snapshotId, int $visitNo, AnalyticsVisitPlan $plan): static
    {
        $visit = $plan->visit;
        $row = static::create();
        $row->snapshotId = $snapshotId;
        $row->visitNo = $visitNo;
        $row->participantKind = $visit->participant?->kind->value ?? self::UNKNOWN_PARTICIPANT;
        $row->userId = $visit->participant?->userId;
        $row->subjectUserId = $visit->participant?->subjectUserId;
        $row->startedTs = $visit->startedTs;
        $row->lastPresentTs = $visit->lastPresentTs;
        $row->endedByTs = $visit->endedByTs;
        $row->endedTs = $visit->endedTs;
        $row->endKind = match ($visit->end) {
            AnalyticsVisitEnd::LIVE => self::END_LIVE,
            AnalyticsVisitEnd::PROVISIONAL => 'provisional',
            AnalyticsVisitEnd::CLOSED => 'closed',
            AnalyticsVisitEnd::UNCERTAIN => self::END_UNCERTAIN,
            AnalyticsVisitEnd::IDENTITY_CHANGE => 'identity',
        };
        $row->incomplete = $visit->incomplete;
        $row->viewCount = $plan->viewCount;
        $row->actionCount = $plan->actionCount;
        return $row;
    }

    /**
     * @param string $property Scalar property name
     * @return mixed Stored value
     * @throws DatabaseException When the entity is misconfigured
     * @throws PropertyNotAccessibleException When the property is unknown
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::snapshotId => $this->entity->snapshot_id,
            self::visitNo => $this->entity->visit_no,
            self::participantKind => $this->entity->participant_kind,
            self::userId => $this->entity->user_id,
            self::subjectUserId => $this->entity->subject_user_id,
            self::startedTs => $this->entity->started_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
            self::endedByTs => $this->entity->ended_by_ts,
            self::endedTs => $this->entity->ended_ts,
            self::endKind => $this->entity->end_kind,
            self::incomplete => $this->entity->incomplete,
            self::viewCount => $this->entity->view_count,
            self::actionCount => $this->entity->action_count,
            default => parent::__get($property),
        };
    }

    /**
     * @param string $property Writable scalar property name
     * @param mixed $value Value of the declared field type
     * @throws DatabaseException When the property cannot be written
     */
    public function __set(string $property, mixed $value): void
    {
        match ($property) {
            self::snapshotId => $this->entity->snapshot_id = $value,
            self::visitNo => $this->entity->visit_no = $value,
            self::participantKind => $this->entity->participant_kind = $value,
            self::userId => $this->entity->user_id = $value,
            self::subjectUserId => $this->entity->subject_user_id = $value,
            self::startedTs => $this->entity->started_ts = $value,
            self::lastPresentTs => $this->entity->last_present_ts = $value,
            self::endedByTs => $this->entity->ended_by_ts = $value,
            self::endedTs => $this->entity->ended_ts = $value,
            self::endKind => $this->entity->end_kind = $value,
            self::incomplete => $this->entity->incomplete = $value,
            self::viewCount => $this->entity->view_count = $value,
            self::actionCount => $this->entity->action_count = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::snapshotId => $this->entity->snapshot_id,
            self::visitNo => $this->entity->visit_no,
            self::participantKind => $this->entity->participant_kind,
            self::userId => $this->entity->user_id,
            self::subjectUserId => $this->entity->subject_user_id,
            self::startedTs => $this->entity->started_ts,
            self::lastPresentTs => $this->entity->last_present_ts,
            self::endedByTs => $this->entity->ended_by_ts,
            self::endedTs => $this->entity->ended_ts,
            self::endKind => $this->entity->end_kind,
            self::incomplete => $this->entity->incomplete,
            self::viewCount => $this->entity->view_count,
            self::actionCount => $this->entity->action_count,
        ];
    }
}
