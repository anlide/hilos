<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitHeads as EntityAnalyticsVisitHeads;
use Hilos\Database\PhpType;

/**
 * Ownership, calculation basis, publication pointers and next visit number for this installation.
 *
 * @method static EntityAnalyticsVisitHeads get(array|string $filters = [], array|string $filtersParam = [], array|string $orderBy = [])
 * @method static EntityAnalyticsVisitHeads getAll()
 */
class AnalyticsVisitHead extends Entity
{
    public const int ROW_ID = 1;

    public const string id = 'id';
    public const string leader_node_id = 'leader_node_id';
    public const string placement_term = 'placement_term';
    public const string placement_sequence = 'placement_sequence';
    public const string master_start = 'master_start';
    public const string start_sequence = 'start_sequence';
    public const string owner_epoch = 'owner_epoch';
    public const string owner_key = 'owner_key';
    public const string attempt = 'attempt';
    public const string rule_version = 'rule_version';
    public const string gap_ms = 'gap_ms';
    public const string phase = 'phase';
    public const string build_generation = 'build_generation';
    public const string published_generation = 'published_generation';
    public const string published_attempt = 'published_attempt';
    public const string through_input_id = 'through_input_id';
    public const string covered_through_ts = 'covered_through_ts';
    // Highest settled loss counted by the publication. Zero: no losses. Null: no agreed pass yet.
    public const string through_loss_id = 'through_loss_id';
    public const string next_visit_no = 'next_visit_no';
    // Last restore accepted at writer handover.
    public const string restore_attempt_id = 'restore_attempt_id';
    public const string restore_freeze_id = 'restore_freeze_id';

    public const string _table = 'hilos_analytics_visit_head';
    public const string _database = DatabaseNames::PRIMARY;
    public const bool _journaled = false;
    public const string _primary = self::id;
    public const array _columns = [
        self::id,
        self::leader_node_id,
        self::placement_term,
        self::placement_sequence,
        self::master_start,
        self::start_sequence,
        self::owner_epoch,
        self::owner_key,
        self::attempt,
        self::rule_version,
        self::gap_ms,
        self::phase,
        self::build_generation,
        self::published_generation,
        self::published_attempt,
        self::through_input_id,
        self::covered_through_ts,
        self::through_loss_id,
        self::next_visit_no,
        self::restore_attempt_id,
        self::restore_freeze_id,
    ];
    public const array _moments = [self::covered_through_ts];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::leader_node_id => PhpType::STRING->value,
        self::placement_term => PhpType::INTEGER->value,
        self::placement_sequence => PhpType::INTEGER->value,
        self::master_start => PhpType::STRING->value,
        self::start_sequence => PhpType::INTEGER->value,
        self::owner_epoch => PhpType::INTEGER->value,
        self::owner_key => PhpType::STRING->value,
        self::attempt => PhpType::INTEGER->value,
        self::rule_version => PhpType::INTEGER->value,
        self::gap_ms => PhpType::INTEGER->value,
        self::phase => PhpType::STRING->value,
        self::build_generation => PhpType::INTEGER->value,
        self::published_generation => PhpType::INTEGER->value,
        self::published_attempt => PhpType::INTEGER->value,
        self::through_input_id => PhpType::INTEGER->value,
        self::covered_through_ts => PhpType::INTEGER->value,
        self::through_loss_id => PhpType::INTEGER->value,
        self::next_visit_no => PhpType::INTEGER->value,
        self::restore_attempt_id => PhpType::STRING->value,
        self::restore_freeze_id => PhpType::TEXT->value,
    ];
    public const array _foreign = [];
    public const array _indexes = [];
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;
    public const array _pii = [];
    public const array _piiNotPersonal = self::_columns;

    public int $id;
    public ?string $leader_node_id = null;
    public ?int $placement_term = null;
    public ?int $placement_sequence = null;
    public ?string $master_start = null;
    public int $start_sequence;
    public int $owner_epoch;
    public string $owner_key;
    public int $attempt;
    public int $rule_version;
    public int $gap_ms;
    public string $phase;
    public int $build_generation;
    public ?int $published_generation = null;
    public ?int $published_attempt = null;
    public ?int $through_input_id = null;
    public ?int $covered_through_ts = null;
    public ?int $through_loss_id = null;
    public int $next_visit_no;
    public ?string $restore_attempt_id = null;
    public ?string $restore_freeze_id = null;
}
