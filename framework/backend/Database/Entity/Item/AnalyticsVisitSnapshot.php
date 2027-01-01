<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitSnapshots as EntityAnalyticsVisitSnapshots;
use Hilos\Database\PhpType;

/**
 * One version of a browser session, or a generation marker when the session id is null.
 *
 * @method static EntityAnalyticsVisitSnapshots get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitSnapshots getAll()
 */
class AnalyticsVisitSnapshot extends Entity
{
    public const string id = 'id';
    public const string browser_session_id = 'browser_session_id';
    public const string from_generation = 'from_generation';
    public const string until_generation = 'until_generation';
    public const string observed_input_id = 'observed_input_id';
    public const string incomplete = 'incomplete';
    public const string undecided = 'undecided';
    public const string needs_liveness = 'needs_liveness';
    public const string has_provisional = 'has_provisional';
    public const string user_trace_count = 'user_trace_count';
    public const string cube_slice_count = 'cube_slice_count';

    public const string _table = 'hilos_analytics_visit_snapshot';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::browser_session_id,
        self::from_generation,
        self::until_generation,
        self::observed_input_id,
        self::incomplete,
        self::undecided,
        self::needs_liveness,
        self::has_provisional,
        self::user_trace_count,
        self::cube_slice_count,
    ];
    public const array _moments = [];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::browser_session_id => PhpType::INTEGER->value,
        self::from_generation => PhpType::INTEGER->value,
        self::until_generation => PhpType::INTEGER->value,
        self::observed_input_id => PhpType::INTEGER->value,
        self::incomplete => PhpType::BOOLEAN->value,
        self::undecided => PhpType::BOOLEAN->value,
        self::needs_liveness => PhpType::BOOLEAN->value,
        self::has_provisional => PhpType::BOOLEAN->value,
        self::user_trace_count => PhpType::INTEGER->value,
        self::cube_slice_count => PhpType::INTEGER->value,
    ];
    public const array _foreign = [];
    public const array _indexes = [
        'uk_ha_visit_snapshot_session' => [
            Entity::INDEX_COLUMNS => [self::browser_session_id, self::from_generation],
            Entity::INDEX_UNIQUE => true,
        ],
        'idx_ha_visit_snapshot_from' => [
            Entity::INDEX_COLUMNS => [self::from_generation, self::browser_session_id],
        ],
        'idx_ha_visit_snapshot_until' => [
            Entity::INDEX_COLUMNS => [self::until_generation, self::id],
        ],
        'idx_ha_visit_snapshot_liveness' => [
            Entity::INDEX_COLUMNS => [self::needs_liveness, self::browser_session_id],
        ],
        'idx_ha_visit_snapshot_provisional' => [
            Entity::INDEX_COLUMNS => [self::has_provisional, self::browser_session_id],
        ],
    ];
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = true;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public ?int $browser_session_id = null;
    public int $from_generation;
    public ?int $until_generation = null;
    public int $observed_input_id;
    public bool $incomplete;
    public bool $undecided;
    public bool $needs_liveness;
    public bool $has_provisional;

    /** @var ?int Distinct people stored for an undecided session version, zero when proven empty, null when not collected or not needed */
    public ?int $user_trace_count = null;

    public ?int $cube_slice_count = null;
}
