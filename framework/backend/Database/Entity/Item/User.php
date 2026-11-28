<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\Entity\Collection\Users as EntityUsers;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\PhpType;

/**
 * Framework person row. Projects add columns by extending the whole ORM chain
 * under the users key (docs/agents/architecture/people-table.md).
 *
 * @method static EntityUsers get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityUsers getAll()
 */
class User extends Entity
{
    // Column name constants
    public const string id = 'id';
    public const string name = 'name';
    public const string admin = 'admin';
    public const string block = 'block';
    public const string last_activity = 'last_activity';
    public const string theme_pick = 'theme_pick';
    public const string theme_pick_initialized = 'theme_pick_initialized';
    public const string time_zone = 'time_zone';
    public const string last_browser_time_zone = 'last_browser_time_zone';
    public const string language_id = 'language_id';
    public const string locale_id = 'locale_id';

    // Table meta information
    public const string _table = 'hilos_user';
    public const bool _journaled = true;
    public const array _journalNoise = [self::last_activity => 'Changes on every user request'];
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::name,
        self::admin,
        self::block,
        self::last_activity,
        self::theme_pick,
        self::theme_pick_initialized,
        self::time_zone,
        self::last_browser_time_zone,
        self::language_id,
        self::locale_id,
    ];

    public const array _moments = [self::last_activity];

    // Column types
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::name => PhpType::STRING->value,
        self::admin => PhpType::BOOLEAN->value,
        self::block => PhpType::BOOLEAN->value,
        self::last_activity => PhpType::INTEGER->value,
        self::theme_pick => PhpType::STRING->value,
        self::theme_pick_initialized => PhpType::BOOLEAN->value,
        self::time_zone => PhpType::STRING->value,
        self::last_browser_time_zone => PhpType::STRING->value,
        self::language_id => PhpType::INTEGER->value,
        self::locale_id => PhpType::INTEGER->value,
    ];

    // Indexes
    public const array _indexes = [
        'idx_user_admin' => [Entity::INDEX_COLUMNS => [self::admin]],
        'idx_user_block' => [Entity::INDEX_COLUMNS => [self::block]],
        'idx_user_last_activity' => [Entity::INDEX_COLUMNS => [self::last_activity]],
        'idx_user_language' => [Entity::INDEX_COLUMNS => [self::language_id]],
    ];

    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = true;

    // A display name is derived from the primary key rather than masked, so a restored copy
    // still tells its people apart.
    public const array _pii = [
        self::name => AnonymizationStrategy::FAKE_NAME,
        self::time_zone => AnonymizationStrategy::NULLIFY,
        self::last_browser_time_zone => AnonymizationStrategy::NULLIFY,
        self::language_id => AnonymizationStrategy::NULLIFY,
        self::locale_id => AnonymizationStrategy::NULLIFY,
    ];

    public const array _piiNotPersonal = [
        self::id,
        self::admin,
        self::block,
        self::last_activity,
        self::theme_pick,
        self::theme_pick_initialized,
    ];

    // Properties
    public ?int $id = null;
    public string $name;
    public bool $admin = false;
    public bool $block = false;
    public ?int $last_activity = null;
    public ?string $theme_pick = null;
    public bool $theme_pick_initialized;
    public ?string $time_zone = null;
    public ?string $last_browser_time_zone = null;
    public ?int $language_id = null;
    public ?int $locale_id = null;
}
