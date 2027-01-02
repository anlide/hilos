<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\AnalyticsVisitHeads as ObjectAnalyticsVisitHeads;

/**
 * @extends Object_<EntityAnalyticsVisitHead>
 * @property int $id
 * @property ?string $leaderNodeId
 * @property ?int $placementTerm
 * @property ?int $placementSequence
 * @property ?string $masterStart
 * @property int $startSequence
 * @property int $ownerEpoch
 * @property string $ownerKey
 * @property int $attempt
 * @property int $ruleVersion
 * @property int $gapMs
 * @property string $phase
 * @property int $buildGeneration
 * @property ?int $publishedGeneration
 * @property ?int $publishedAttempt
 * @property ?int $throughInputId
 * @property ?int $coveredThroughTs
 * @property ?int $throughLossId
 * @property int $nextVisitNo
 * @property ?string $restoreAttemptId
 * @property ?string $restoreFreezeId
 */
class AnalyticsVisitHead extends Object_
{
    public const string ENTITY_CLASS = EntityAnalyticsVisitHead::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitHeads::class;

    public const string id = 'id';
    public const string leaderNodeId = 'leaderNodeId';
    public const string placementTerm = 'placementTerm';
    public const string placementSequence = 'placementSequence';
    public const string masterStart = 'masterStart';
    public const string startSequence = 'startSequence';
    public const string ownerEpoch = 'ownerEpoch';
    public const string ownerKey = 'ownerKey';
    public const string attempt = 'attempt';
    public const string ruleVersion = 'ruleVersion';
    public const string gapMs = 'gapMs';
    public const string phase = 'phase';
    public const string buildGeneration = 'buildGeneration';
    public const string publishedGeneration = 'publishedGeneration';
    public const string publishedAttempt = 'publishedAttempt';
    public const string throughInputId = 'throughInputId';
    public const string coveredThroughTs = 'coveredThroughTs';
    public const string throughLossId = 'throughLossId';
    public const string nextVisitNo = 'nextVisitNo';
    public const string restoreAttemptId = 'restoreAttemptId';
    public const string restoreFreezeId = 'restoreFreezeId';

    /**
     * @param AnalyticsVisitAuthority $owner Installation issued for the insert or locked transfer
     * @throws WriteNotAllowedException When the installation has already been used
     */
    public function installOwner(AnalyticsVisitAuthority $owner): void
    {
        $owner->consumeInstallation();
        $this->leaderNodeId = $owner->placementId?->leaderNodeId;
        $this->placementTerm = $owner->placementId?->term;
        $this->placementSequence = $owner->placementId?->sequence;
        $this->masterStart = $owner->masterStart;
        $this->startSequence = $owner->startSequence;
        $this->ownerEpoch = $owner->ownerEpoch;
        $this->ownerKey = $owner->ownerKey;
        $this->restoreAttemptId = $owner->acceptedRestore?->freezeAttemptId;
        $this->restoreFreezeId = $owner->acceptedRestore?->freezeId;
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
            self::leaderNodeId => $this->entity->leader_node_id,
            self::placementTerm => $this->entity->placement_term,
            self::placementSequence => $this->entity->placement_sequence,
            self::masterStart => $this->entity->master_start,
            self::startSequence => $this->entity->start_sequence,
            self::ownerEpoch => $this->entity->owner_epoch,
            self::ownerKey => $this->entity->owner_key,
            self::attempt => $this->entity->attempt,
            self::ruleVersion => $this->entity->rule_version,
            self::gapMs => $this->entity->gap_ms,
            self::phase => $this->entity->phase,
            self::buildGeneration => $this->entity->build_generation,
            self::publishedGeneration => $this->entity->published_generation,
            self::publishedAttempt => $this->entity->published_attempt,
            self::throughInputId => $this->entity->through_input_id,
            self::coveredThroughTs => $this->entity->covered_through_ts,
            self::throughLossId => $this->entity->through_loss_id,
            self::nextVisitNo => $this->entity->next_visit_no,
            self::restoreAttemptId => $this->entity->restore_attempt_id,
            self::restoreFreezeId => $this->entity->restore_freeze_id,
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
            self::id => $this->entity->id = $value,
            self::leaderNodeId => $this->entity->leader_node_id = $value,
            self::placementTerm => $this->entity->placement_term = $value,
            self::placementSequence => $this->entity->placement_sequence = $value,
            self::masterStart => $this->entity->master_start = $value,
            self::startSequence => $this->entity->start_sequence = $value,
            self::ownerEpoch => $this->entity->owner_epoch = $value,
            self::ownerKey => $this->entity->owner_key = $value,
            self::attempt => $this->entity->attempt = $value,
            self::ruleVersion => $this->entity->rule_version = $value,
            self::gapMs => $this->entity->gap_ms = $value,
            self::phase => $this->entity->phase = $value,
            self::buildGeneration => $this->entity->build_generation = $value,
            self::publishedGeneration => $this->entity->published_generation = $value,
            self::publishedAttempt => $this->entity->published_attempt = $value,
            self::throughInputId => $this->entity->through_input_id = $value,
            self::coveredThroughTs => $this->entity->covered_through_ts = $value,
            self::throughLossId => $this->entity->through_loss_id = $value,
            self::nextVisitNo => $this->entity->next_visit_no = $value,
            self::restoreAttemptId => $this->entity->restore_attempt_id = $value,
            self::restoreFreezeId => $this->entity->restore_freeze_id = $value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar visit fields */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::leaderNodeId => $this->entity->leader_node_id,
            self::placementTerm => $this->entity->placement_term,
            self::placementSequence => $this->entity->placement_sequence,
            self::masterStart => $this->entity->master_start,
            self::startSequence => $this->entity->start_sequence,
            self::ownerEpoch => $this->entity->owner_epoch,
            self::ownerKey => $this->entity->owner_key,
            self::attempt => $this->entity->attempt,
            self::ruleVersion => $this->entity->rule_version,
            self::gapMs => $this->entity->gap_ms,
            self::phase => $this->entity->phase,
            self::buildGeneration => $this->entity->build_generation,
            self::publishedGeneration => $this->entity->published_generation,
            self::publishedAttempt => $this->entity->published_attempt,
            self::throughInputId => $this->entity->through_input_id,
            self::coveredThroughTs => $this->entity->covered_through_ts,
            self::throughLossId => $this->entity->through_loss_id,
            self::nextVisitNo => $this->entity->next_visit_no,
            self::restoreAttemptId => $this->entity->restore_attempt_id,
            self::restoreFreezeId => $this->entity->restore_freeze_id,
        ];
    }
}
