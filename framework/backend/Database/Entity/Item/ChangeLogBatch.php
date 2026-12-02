<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\ChangeLogBatches as EntityChangeLogBatches;
use Hilos\Database\PhpType;

/**
 * @method static EntityChangeLogBatches get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityChangeLogBatches getAll()
 */
class ChangeLogBatch extends Entity
{
    public const string month = 'month';
    public const string state = 'state';
    public const string protected_from_night = 'protected_from_night';
    public const string entries = 'entries';
    public const string database_bytes = 'database_bytes';
    public const string file_bytes = 'file_bytes';
    public const string file_version = 'file_version';
    public const string file_sha256 = 'file_sha256';
    public const string open_receipts = 'open_receipts';
    public const string return_refusal = 'return_refusal';
    public const string return_manifest_sha256 = 'return_manifest_sha256';

    public const string _table = 'hilos_change_log_batch';
    public const string _database = DatabaseNames::CHANGE_LOG;
    public const string _primary = self::month;
    public const array _columns = [
        self::month,
        self::state,
        self::protected_from_night,
        self::entries,
        self::database_bytes,
        self::file_bytes,
        self::file_version,
        self::file_sha256,
        self::open_receipts,
        self::return_refusal,
        self::return_manifest_sha256,
    ];

    public const array _types = [
        self::month => PhpType::STRING->value,
        self::state => PhpType::STRING->value,
        self::protected_from_night => PhpType::BOOLEAN->value,
        self::entries => PhpType::INTEGER->value,
        self::database_bytes => PhpType::INTEGER->value,
        self::file_bytes => PhpType::INTEGER->value,
        self::file_version => PhpType::INTEGER->value,
        self::file_sha256 => PhpType::STRING->value,
        self::open_receipts => PhpType::JSON->value,
        self::return_refusal => PhpType::STRING->value,
        self::return_manifest_sha256 => PhpType::STRING->value,
    ];

    public const bool _journaled = false;
    public const bool _externalWriter = false;
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;

    public const array _pii = [];

    public const array _piiNotPersonal = [
        self::month,
        self::state,
        self::protected_from_night,
        self::entries,
        self::database_bytes,
        self::file_bytes,
        self::file_version,
        self::file_sha256,
        self::open_receipts,
        self::return_refusal,
        self::return_manifest_sha256,
    ];

    public string $month;
    public string $state;
    public bool $protected_from_night;
    public int $entries;
    public int $database_bytes;
    public ?int $file_bytes = null;
    public int $file_version;
    public ?string $file_sha256 = null;
    public string $open_receipts;
    public ?string $return_refusal = null;
    public ?string $return_manifest_sha256 = null;
}
