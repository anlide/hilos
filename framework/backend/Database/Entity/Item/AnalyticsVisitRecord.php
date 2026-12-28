<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitRecords as EntityAnalyticsVisitRecords;
use Hilos\Database\PhpType;

/**
 * A numbered visit within one version of a browser session.
 *
 * @method static EntityAnalyticsVisitRecords get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitRecords getAll()
 */
class AnalyticsVisitRecord extends Entity
{
    public const string id = 'id';
    public const string snapshot_id = 'snapshot_id';
    public const string visit_no = 'visit_no';
    public const string participant_kind = 'participant_kind';
    public const string user_id = 'user_id';
    public const string subject_user_id = 'subject_user_id';
    public const string started_ts = 'started_ts';
    public const string last_present_ts = 'last_present_ts';
    public const string ended_by_ts = 'ended_by_ts';
    public const string ended_ts = 'ended_ts';
    public const string end_kind = 'end_kind';
    public const string incomplete = 'incomplete';
    public const string view_count = 'view_count';
    public const string action_count = 'action_count';

    public const string _table = 'hilos_analytics_visit_record';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::snapshot_id,
        self::visit_no,
        self::participant_kind,
        self::user_id,
        self::subject_user_id,
        self::started_ts,
        self::last_present_ts,
        self::ended_by_ts,
        self::ended_ts,
        self::end_kind,
        self::incomplete,
        self::view_count,
        self::action_count,
    ];
    public const array _moments = [self::started_ts, self::last_present_ts, self::ended_by_ts, self::ended_ts];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::snapshot_id => PhpType::INTEGER->value,
        self::visit_no => PhpType::INTEGER->value,
        self::participant_kind => PhpType::STRING->value,
        self::user_id => PhpType::INTEGER->value,
        self::subject_user_id => PhpType::INTEGER->value,
        self::started_ts => PhpType::INTEGER->value,
        self::last_present_ts => PhpType::INTEGER->value,
        self::ended_by_ts => PhpType::INTEGER->value,
        self::ended_ts => PhpType::INTEGER->value,
        self::end_kind => PhpType::STRING->value,
        self::incomplete => PhpType::BOOLEAN->value,
        self::view_count => PhpType::INTEGER->value,
        self::action_count => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::snapshot_id => AnalyticsVisitSnapshot::_table];
    public const array _indexes = [
        'uk_ha_visit_record_number' => [
            Entity::INDEX_COLUMNS => [self::snapshot_id, self::visit_no],
            Entity::INDEX_UNIQUE => true,
        ],
        'idx_ha_visit_record_number' => [
            Entity::INDEX_COLUMNS => [self::visit_no, self::snapshot_id],
        ],
        'idx_ha_visit_record_start' => [
            Entity::INDEX_COLUMNS => [self::started_ts, self::visit_no],
        ],
        'idx_ha_visit_record_user' => [
            Entity::INDEX_COLUMNS => [self::user_id, self::started_ts, self::visit_no],
        ],
    ];
    public const string _setVia = self::snapshot_id;
    public const bool _setRoot = true;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public int $snapshot_id;
    public int $visit_no;
    public string $participant_kind;
    public ?int $user_id = null;
    public ?int $subject_user_id = null;
    public int $started_ts;
    public int $last_present_ts;
    public ?int $ended_by_ts = null;
    public ?int $ended_ts = null;
    public string $end_kind;
    public bool $incomplete;
    public int $view_count;
    public int $action_count;
}
