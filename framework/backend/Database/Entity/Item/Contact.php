<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\Entity\Collection\Contacts as EntityContacts;
use Hilos\Database\PhpType;

/**
 * A single contact link belonging to a contact block on the public contacts page.
 *
 * @method static EntityContacts get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityContacts getAll()
 */
class Contact extends Entity
{
    public const string id = 'id';
    public const string block_id = 'block_id';
    public const string type = 'type';
    public const string label = 'label';
    public const string value = 'value';
    public const string position = 'position';
    public const string visible = 'visible';

    public const string _table = 'hilos_contact';
    public const bool _journaled = true;
    public const array _journalSecrets = [];
    public const array _journalNoise = [];
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::block_id,
        self::type,
        self::label,
        self::value,
        self::position,
        self::visible,
    ];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::block_id => PhpType::INTEGER->value,
        self::type => PhpType::STRING->value,
        self::label => PhpType::STRING->value,
        self::value => PhpType::STRING->value,
        self::position => PhpType::INTEGER->value,
        self::visible => PhpType::BOOLEAN->value,
    ];
    public const array _foreign = [
        self::block_id => ContactBlock::_table,
    ];
    public const array _indexes = [
        'idx_contact_block_position' => [
            Entity::INDEX_COLUMNS => [self::block_id, self::position, self::id],
        ],
    ];

    public const string _setVia = self::block_id;
    public const bool _setRoot = false;

    public const array _pii = [];
    public const array _piiNotPersonal = self::_columns;

    public ?int $id = null;
    public int $block_id;
    public string $type;
    public ?string $label = null;
    public string $value;
    public int $position;
    public bool $visible = true;
}
