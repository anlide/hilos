<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Database\Entity\Collection\WebauthnRps as EntityWebauthnRps;
use Hilos\Database\PhpType;

/**
 * The domain this installation registers passkeys under, and the environment it was recorded in (HIL-2819).
 *
 * One row, id always 1; the database refuses a second one.
 *
 * @method static EntityWebauthnRps get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityWebauthnRps getAll()
 */
class WebauthnRp extends Entity
{
    public const int ROW_ID = 1;

    public const string id = 'id';
    public const string rp_id = 'rp_id';
    public const string environment = 'environment';

    public const string _table = 'hilos_webauthn_rp';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::rp_id, self::environment];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::rp_id => PhpType::STRING->value,
        self::environment => PhpType::STRING->value,
    ];

    // The record of the installation's own domain belongs to nobody's set.
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;

    public const bool _journaled = false;

    // Emptied together with the credentials it belongs to: an anonymized copy keeps no key of the
    // source installation, so it has no reason to keep the domain those keys answered to.
    public const AnonymizationStrategy _pii = AnonymizationStrategy::PURGE;

    public int $id;
    public string $rp_id;
    public string $environment;
}
