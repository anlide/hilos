<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\Entity\Collection\I18nCatalogUpdates as EntityI18nCatalogUpdates;
use Hilos\Database\PhpType;

/**
 * One external update attempt or built-in language and country catalog event.
 *
 * @method static EntityI18nCatalogUpdates get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityI18nCatalogUpdates getAll()
 */
class I18nCatalogUpdate extends Entity
{
    public const string id = 'id';
    public const string kind = 'kind';
    public const string run_id = 'run_id';
    public const string trigger = 'trigger';
    public const string names = 'names';
    public const string countries = 'countries';
    public const string flags = 'flags';
    public const string cldr_version = 'cldr_version';
    public const string flag_icons_version = 'flag_icons_version';
    public const string catalog_fingerprint = 'catalog_fingerprint';
    public const string started_at = 'started_at';
    public const string finished_at = 'finished_at';
    public const string outcome = 'outcome';
    public const string exit_code = 'exit_code';

    public const string _table = 'hilos_i18n_catalog_update';
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::kind,
        self::run_id,
        self::trigger,
        self::names,
        self::countries,
        self::flags,
        self::cldr_version,
        self::flag_icons_version,
        self::catalog_fingerprint,
        self::started_at,
        self::finished_at,
        self::outcome,
        self::exit_code,
    ];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::kind => PhpType::STRING->value,
        self::run_id => PhpType::STRING->value,
        self::trigger => PhpType::STRING->value,
        self::names => PhpType::BOOLEAN->value,
        self::countries => PhpType::BOOLEAN->value,
        self::flags => PhpType::BOOLEAN->value,
        self::cldr_version => PhpType::STRING->value,
        self::flag_icons_version => PhpType::STRING->value,
        self::catalog_fingerprint => PhpType::STRING->value,
        self::started_at => PhpType::INTEGER->value,
        self::finished_at => PhpType::INTEGER->value,
        self::outcome => PhpType::STRING->value,
        self::exit_code => PhpType::INTEGER->value,
    ];
    public const array _moments = [self::started_at, self::finished_at];
    public const array _indexes = [
        'uq_i18n_catalog_update_run' => [Entity::INDEX_UNIQUE => true, Entity::INDEX_COLUMNS => [self::run_id]],
        'idx_i18n_catalog_update_finished' => [Entity::INDEX_COLUMNS => [self::kind, self::finished_at, self::id]],
    ];
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;
    public const array _pii = [];
    public const array _piiNotPersonal = [
        self::id,
        self::kind,
        self::run_id,
        self::trigger,
        self::names,
        self::countries,
        self::flags,
        self::cldr_version,
        self::flag_icons_version,
        self::catalog_fingerprint,
        self::started_at,
        self::finished_at,
        self::outcome,
        self::exit_code,
    ];

    public ?int $id = null;
    public string $kind;
    public ?string $run_id = null;
    public ?string $trigger = null;
    public ?bool $names = null;
    public ?bool $countries = null;
    public ?bool $flags = null;
    public ?string $cldr_version = null;
    public ?string $flag_icons_version = null;
    public ?string $catalog_fingerprint = null;
    public int $started_at;
    public ?int $finished_at = null;
    public ?string $outcome = null;
    public ?int $exit_code = null;
}
