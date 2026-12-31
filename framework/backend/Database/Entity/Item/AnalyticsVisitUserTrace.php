<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitUserTraces as EntityAnalyticsVisitUserTraces;
use Hilos\Database\PhpType;

/**
 * One person with a proven trace in an undecided version of a browser session.
 * The account number is a retained trace and outlives the account.
 *
 * @method static EntityAnalyticsVisitUserTraces get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitUserTraces getAll()
 */
class AnalyticsVisitUserTrace extends Entity
{
    public const string id = 'id';
    public const string snapshot_id = 'snapshot_id';
    public const string user_id = 'user_id';

    public const string _table = 'hilos_analytics_visit_user_trace';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::snapshot_id,
        self::user_id,
    ];
    public const array _moments = [];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::snapshot_id => PhpType::INTEGER->value,
        self::user_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::snapshot_id => AnalyticsVisitSnapshot::_table];
    public const array _indexes = [
        'uk_ha_visit_user_trace' => [
            Entity::INDEX_COLUMNS => [self::snapshot_id, self::user_id],
            Entity::INDEX_UNIQUE => true,
        ],
    ];
    public const string _setVia = self::snapshot_id;
    public const bool _setRoot = false;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public int $snapshot_id;
    public int $user_id;
}
