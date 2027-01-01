<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitHolds as EntityAnalyticsVisitHolds;
use Hilos\Database\PhpType;

/**
 * One stored witness for a retained visit number. A visible hold makes the card and events unavailable
 * when that number has no visible visit record.
 *
 * @method static EntityAnalyticsVisitHolds get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitHolds getAll()
 */
class AnalyticsVisitHold extends Entity
{
    public const string id = 'id';
    public const string snapshot_id = 'snapshot_id';
    public const string visit_no = 'visit_no';
    public const string participant_kind = 'participant_kind';
    public const string user_id = 'user_id';
    public const string subject_user_id = 'subject_user_id';
    public const string connection_id = 'connection_id';
    public const string started_ts = 'started_ts';
    public const string last_present_ts = 'last_present_ts';
    public const string source_key = 'source_key';

    public const string _table = 'hilos_analytics_visit_hold';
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
        self::connection_id,
        self::started_ts,
        self::last_present_ts,
        self::source_key,
    ];
    public const array _moments = [self::started_ts, self::last_present_ts];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::snapshot_id => PhpType::INTEGER->value,
        self::visit_no => PhpType::INTEGER->value,
        self::participant_kind => PhpType::STRING->value,
        self::user_id => PhpType::INTEGER->value,
        self::subject_user_id => PhpType::INTEGER->value,
        self::connection_id => PhpType::INTEGER->value,
        self::started_ts => PhpType::INTEGER->value,
        self::last_present_ts => PhpType::INTEGER->value,
        self::source_key => PhpType::STRING->value,
    ];
    public const array _foreign = [self::snapshot_id => AnalyticsVisitSnapshot::_table];
    public const array _indexes = [
        'idx_ha_visit_hold_snapshot' => [
            Entity::INDEX_COLUMNS => [self::snapshot_id, self::id],
        ],
        'idx_ha_visit_hold_number' => [
            Entity::INDEX_COLUMNS => [self::visit_no, self::snapshot_id],
        ],
    ];
    public const string _setVia = self::snapshot_id;
    public const bool _setRoot = false;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public int $snapshot_id;
    public int $visit_no;
    public string $participant_kind;
    public ?int $user_id = null;
    public ?int $subject_user_id = null;
    public ?int $connection_id = null;
    public ?int $started_ts = null;
    public ?int $last_present_ts = null;
    public ?string $source_key = null;
}
