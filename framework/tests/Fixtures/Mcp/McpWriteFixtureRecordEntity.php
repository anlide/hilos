<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\PhpType;

/** Journaled row the fixture operations change and delete. */
final class McpWriteFixtureRecordEntity extends Entity
{
    public const string id = 'id';
    public const string label = 'label';

    public const string _table = 'mcp_fixture_record';
    public const bool _journaled = true;
    public const string _primary = self::id;
    public const array _columns = [self::id, self::label];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::label => PhpType::STRING->value,
    ];

    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;

    public const array _pii = [];
    public const array _piiNotPersonal = self::_columns;

    public ?int $id = null;
    public string $label;
}
