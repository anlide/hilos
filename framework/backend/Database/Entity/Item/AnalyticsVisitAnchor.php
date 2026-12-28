<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitAnchors as EntityAnalyticsVisitAnchors;
use Hilos\Database\PhpType;

/**
 * A connection that contributes proven presence to a visit, even one without events.
 *
 * @method static EntityAnalyticsVisitAnchors get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitAnchors getAll()
 */
class AnalyticsVisitAnchor extends Entity
{
    public const string id = 'id';
    public const string record_id = 'record_id';
    public const string connection_id = 'connection_id';
    // Both bounds are null on anchors published before connection intervals were stored.
    public const string started_ts = 'started_ts';
    public const string last_present_ts = 'last_present_ts';

    public const string _table = 'hilos_analytics_visit_anchor';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::record_id,
        self::connection_id,
        self::started_ts,
        self::last_present_ts,
    ];
    public const array _moments = [self::started_ts, self::last_present_ts];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::record_id => PhpType::INTEGER->value,
        self::connection_id => PhpType::INTEGER->value,
        self::started_ts => PhpType::INTEGER->value,
        self::last_present_ts => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::record_id => AnalyticsVisitRecord::_table];
    public const array _indexes = [
        'uk_ha_visit_anchor_connection' => [
            Entity::INDEX_COLUMNS => [self::record_id, self::connection_id],
            Entity::INDEX_UNIQUE => true,
        ],
        'idx_ha_visit_anchor_connection' => [
            Entity::INDEX_COLUMNS => [self::connection_id, self::record_id],
        ],
    ];
    public const string _setVia = self::record_id;
    public const bool _setRoot = false;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public int $record_id;
    public int $connection_id;
    public ?int $started_ts = null;
    public ?int $last_present_ts = null;
}
