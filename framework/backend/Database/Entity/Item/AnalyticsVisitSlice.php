<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitSlices as EntityAnalyticsVisitSlices;
use Hilos\Database\PhpType;

/**
 * One interval of validity for a visit sequence within a session version.
 *
 * @method static EntityAnalyticsVisitSlices get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitSlices getAll()
 */
class AnalyticsVisitSlice extends Entity
{
    public const string id = 'id';
    public const string snapshot_id = 'snapshot_id';
    public const string visit_seq = 'visit_seq';
    public const string started_ts = 'started_ts';
    public const string valid_from_ts = 'valid_from_ts';
    public const string valid_until_ts = 'valid_until_ts';
    public const string participant_group = 'participant_group';
    public const string end_kind = 'end_kind';
    public const string ended_ts = 'ended_ts';
    public const string last_present_ts = 'last_present_ts';
    public const string ended_by_ts = 'ended_by_ts';
    public const string incomplete = 'incomplete';

    public const string _table = 'hilos_analytics_visit_slice';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::snapshot_id,
        self::visit_seq,
        self::started_ts,
        self::valid_from_ts,
        self::valid_until_ts,
        self::participant_group,
        self::end_kind,
        self::ended_ts,
        self::last_present_ts,
        self::ended_by_ts,
        self::incomplete,
    ];
    public const array _moments = [
        self::started_ts,
        self::valid_from_ts,
        self::valid_until_ts,
        self::ended_ts,
        self::last_present_ts,
        self::ended_by_ts,
    ];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::snapshot_id => PhpType::INTEGER->value,
        self::visit_seq => PhpType::INTEGER->value,
        self::started_ts => PhpType::INTEGER->value,
        self::valid_from_ts => PhpType::INTEGER->value,
        self::valid_until_ts => PhpType::INTEGER->value,
        self::participant_group => PhpType::STRING->value,
        self::end_kind => PhpType::STRING->value,
        self::ended_ts => PhpType::INTEGER->value,
        self::last_present_ts => PhpType::INTEGER->value,
        self::ended_by_ts => PhpType::INTEGER->value,
        self::incomplete => PhpType::BOOLEAN->value,
    ];
    public const array _foreign = [self::snapshot_id => AnalyticsVisitSnapshot::_table];
    public const array _indexes = [
        'uk_ha_visit_slice_from' => [
            Entity::INDEX_COLUMNS => [self::snapshot_id, self::visit_seq, self::valid_from_ts],
            Entity::INDEX_UNIQUE => true,
        ],
        'idx_ha_visit_slice_read' => [
            Entity::INDEX_COLUMNS => [self::valid_from_ts, self::id],
        ],
    ];
    public const string _setVia = self::snapshot_id;
    public const bool _setRoot = false;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public int $snapshot_id;
    public int $visit_seq;
    public int $started_ts;
    public int $valid_from_ts;
    public ?int $valid_until_ts = null;
    public string $participant_group;
    public string $end_kind;
    public ?int $ended_ts = null;
    public ?int $last_present_ts = null;
    public ?int $ended_by_ts = null;
    public bool $incomplete;
}
