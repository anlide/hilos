<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\Entity\Collection\ContactBlocks as EntityContactBlocks;
use Hilos\Database\PhpType;

/**
 * A named block on the public contacts page that groups contacts in display order.
 *
 * @method static EntityContactBlocks get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityContactBlocks getAll()
 */
class ContactBlock extends Entity
{
    public const string id = 'id';
    public const string title = 'title';
    public const string description = 'description';
    public const string position = 'position';

    public const string _table = 'hilos_contact_block';
    public const bool _journaled = true;
    public const array _journalSecrets = [];
    public const array _journalNoise = [];
    public const string _primary = self::id;
    public const array _columns = [self::id, self::title, self::description, self::position];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::title => PhpType::STRING->value,
        self::description => PhpType::STRING->value,
        self::position => PhpType::INTEGER->value,
    ];
    public const array _indexes = [
        'idx_contact_block_position' => [Entity::INDEX_COLUMNS => [self::position, self::id]],
    ];

    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = true;

    public const array _pii = [];
    public const array _piiNotPersonal = self::_columns;

    public ?int $id = null;
    public string $title;
    public ?string $description = null;
    public int $position;
}
