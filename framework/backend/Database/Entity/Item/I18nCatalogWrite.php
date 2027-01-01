<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\Entity\Collection\I18nCatalogWrites as EntityI18nCatalogWrites;
use Hilos\Database\PhpType;

/**
 * Storage for one catalog history write witness.
 *
 * @method static EntityI18nCatalogWrites get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityI18nCatalogWrites getAll()
 */
class I18nCatalogWrite extends Entity
{
    public const string id = 'id';
    public const string operation_id = 'operation_id';
    public const string kind = 'kind';
    public const string history_id = 'history_id';
    public const string holder_id = 'holder_id';

    public const string _table = 'hilos_i18n_catalog_write';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::operation_id, self::kind, self::history_id, self::holder_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::operation_id => PhpType::STRING->value,
        self::kind => PhpType::STRING->value,
        self::history_id => PhpType::INTEGER->value,
        self::holder_id => PhpType::STRING->value,
    ];
    public const array _indexes = [
        'uq_i18n_catalog_write_operation' => [Entity::INDEX_UNIQUE => true, Entity::INDEX_COLUMNS => [self::operation_id]],
        'idx_i18n_catalog_write_history' => [Entity::INDEX_COLUMNS => [self::history_id, self::id]],
    ];
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;
    public const bool _journaled = false;
    public const array _pii = [];
    public const array _piiNotPersonal = [self::id, self::operation_id, self::kind, self::history_id, self::holder_id];

    public int $id;
    public string $operation_id;
    public string $kind;
    public ?int $history_id = null;
    public ?string $holder_id = null;
}
