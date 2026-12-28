<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitEvents as EntityAnalyticsVisitEvents;
use Hilos\Database\PhpType;

/**
 * An event in visit order, with the source coordinates for its kind.
 *
 * @method static EntityAnalyticsVisitEvents get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitEvents getAll()
 */
class AnalyticsVisitEvent extends Entity
{
    public const string id = 'id';
    public const string record_id = 'record_id';
    public const string position = 'position';
    public const string created_ts = 'created_ts';
    public const string kind = 'kind';
    public const string action_key = 'action_key';
    public const string action_name = 'action_name';
    public const string page_key = 'page_key';
    public const string view_no = 'view_no';
    public const string page_opening_key = 'page_opening_key';
    public const string page_name = 'page_name';
    public const string session_id = 'session_id';
    public const string user_id = 'user_id';
    public const string subject_user_id = 'subject_user_id';
    public const string occurrence = 'occurrence';

    public const string _table = 'hilos_analytics_visit_event';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::record_id,
        self::position,
        self::created_ts,
        self::kind,
        self::action_key,
        self::action_name,
        self::page_key,
        self::view_no,
        self::page_opening_key,
        self::page_name,
        self::session_id,
        self::user_id,
        self::subject_user_id,
        self::occurrence,
    ];
    public const array _moments = [self::created_ts];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::record_id => PhpType::INTEGER->value,
        self::position => PhpType::INTEGER->value,
        self::created_ts => PhpType::INTEGER->value,
        self::kind => PhpType::STRING->value,
        self::action_key => PhpType::STRING->value,
        self::action_name => PhpType::STRING->value,
        self::page_key => PhpType::STRING->value,
        self::view_no => PhpType::INTEGER->value,
        self::page_opening_key => PhpType::STRING->value,
        self::page_name => PhpType::STRING->value,
        self::session_id => PhpType::INTEGER->value,
        self::user_id => PhpType::INTEGER->value,
        self::subject_user_id => PhpType::INTEGER->value,
        self::occurrence => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::record_id => AnalyticsVisitRecord::_table];
    public const array _indexes = [
        'uk_ha_visit_event_position' => [
            Entity::INDEX_COLUMNS => [self::record_id, self::position],
            Entity::INDEX_UNIQUE => true,
        ],
        'idx_ha_visit_event_action' => [
            Entity::INDEX_COLUMNS => [self::action_key, self::record_id],
        ],
        'idx_ha_visit_event_view' => [
            Entity::INDEX_COLUMNS => [self::page_key, self::view_no],
        ],
        'idx_ha_visit_event_time' => [
            Entity::INDEX_COLUMNS => [self::record_id, self::created_ts, self::position],
        ],
    ];
    public const string _setVia = self::record_id;
    public const bool _setRoot = false;
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public ?int $id = null;
    public int $record_id;
    public int $position;
    public int $created_ts;
    public string $kind;
    public ?string $action_key = null;
    public ?string $action_name = null;
    public ?string $page_key = null;
    public ?int $view_no = null;
    public ?string $page_opening_key = null;
    public ?string $page_name = null;
    public ?int $session_id = null;
    public ?int $user_id = null;
    public ?int $subject_user_id = null;
    public ?int $occurrence = null;
}
