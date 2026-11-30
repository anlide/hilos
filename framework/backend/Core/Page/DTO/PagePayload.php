<?php

declare(strict_types=1);

namespace Hilos\Core\Page\DTO;

use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;

/**
 * PagePayload - The scope payload delivered to a subscribing client.
 *
 * Carries the page scope split by kind: `entities` (fragments per source key,
 * each with its id), plain `data`, `lists` (ordered item collections),
 * `tables` (row collections), `windows` (the first window of each viewport
 * table), and `refusedWindows` (the refusal of every viewport table whose first
 * window could not be built). A page contributes the entity/data sections from
 * AbstractPage::buildPagePayload(); the browser layer contributes lists/tables/
 * data from its kind-classified sources. The framework wraps the payload in a
 * PageResponseSignalData with the page key. Every section is a wire payload and
 * is omitted on serialization when empty, so the frontend never receives a JSON
 * array where it expects a map.
 * The optional dates are used to assemble the page copyright data.
 */
final class PagePayload
{
    public const string entities = 'entities';
    public const string data = 'data';
    public const string lists = 'lists';
    public const string tables = 'tables';

    /**
     * Fifth section: the first window of every viewport table the page declares (HIL-642).
     *
     * A window is not a row set but a slice with coordinates, and it is held by the window
     * controller rather than by the page scope, so it travels in a section of its own: put
     * inside `tables`, it would be stored twice and drift apart on the first delta.
     */
    public const string windows = 'windows';

    /**
     * Sixth section: the refusal of every viewport table whose first window could not be built — HIL-943.
     *
     * A refusal is not a window: it has no rows and no coordinates, so it does not travel inside
     * `windows`. A table stands in this section or in `windows`, never in both.
     */
    public const string refusedWindows = 'refusedWindows';

    /** Table section: the row set. */
    public const string rows = 'rows';

    /** List section: the ordered item set. */
    public const string items = 'items';

    /** A row's identity within a table. */
    public const string rowKey = 'rowKey';

    /** An item's identity within a list. */
    public const string itemKey = 'itemKey';

    /** Per-row/per-item source fragments, keyed by source key. */
    public const string slots = 'slots';

    /**
     * Source keys of a table row whose values stopped being kept up to date (HIL-800).
     *
     * A list of the same keys the row's `slots` are keyed by, and only the ones that froze;
     * a row every source of which is current carries no such key at all. Whoever assembled
     * the fragment names its freshness, because only they know what the fragment was read
     * from — a per-row runtime item for a declarative row, a summary over many for a typed one.
     */
    public const string staleSources = 'staleSources';

    /** Removed row/item keys in an incremental update. */
    public const string deleted = 'deleted';

    /** Truncate marker: when true, the list/table is cleared before items in the same payload apply. */
    public const string cleared = 'cleared';

    /**
     * @param array<string, array<string, mixed>|list<array<string, mixed>>> $entities Entity fragments per source key, each carrying its id
     * @param array<string, mixed> $data Plain page-data values per key
     * @param array<string, mixed> $lists Ordered list collections per list key
     * @param array<string, mixed> $tables Row collections per table key
     * @param array<string, mixed> $windows First window per viewport-table key
     * @param array<string, mixed> $refusedWindows Refusal of each viewport table whose first window could not be built
     * @param ?string $pageSubscriptionProof Proof attached to the page response envelope during assembly
     * @param ?PageDates $dates Calendar days for assembling the page copyright data
     */
    public function __construct(
        public readonly array $entities = [],
        public readonly array $data = [],
        public readonly array $lists = [],
        public readonly array $tables = [],
        public readonly array $windows = [],
        public readonly array $refusedWindows = [],
        public readonly ?string $pageSubscriptionProof = null,
        public readonly ?PageDates $dates = null,
    ) {
    }

    /**
     * Reports whether the payload carries no sections at all.
     *
     * @return bool True when every section is empty
     */
    public function isEmpty(): bool
    {
        return $this->entities === []
            && $this->data === []
            && $this->lists === []
            && $this->tables === []
            && $this->windows === []
            && $this->refusedWindows === [];
    }

    /**
     * Lays this payload over another one, section by section.
     *
     * A page's own part goes over its browser part (HIL-1236): one subscription is answered by one
     * frame, and this is the frame the client used to assemble out of two - the browser part
     * first, the page's own second, a key the page wrote replacing the browser's. Union rather
     * than merge, so within a section the key of this payload wins and nothing beneath it is
     * merged into it.
     *
     * @param PagePayload $under Payload this one is laid over
     * @return self Payload carrying every section of both, this one's keys winning
     */
    public function over(PagePayload $under): self
    {
        return new self(
            entities: $this->entities + $under->entities,
            data: $this->data + $under->data,
            lists: $this->lists + $under->lists,
            tables: $this->tables + $under->tables,
            windows: $this->windows + $under->windows,
            refusedWindows: $this->refusedWindows + $under->refusedWindows,
            dates: $this->dates ?? $under->dates,
        );
    }

    /**
     * Serializes the payload, omitting empty sections.
     *
     * Existing array-valued window filters become JSON objects at the root. The typed
     * worker reader preserves their nested object/list shape from the original JSON.
     *
     * @return array<string, mixed> Scope payload with only the present sections
     */
    public function toArray(): array
    {
        $payload = [];
        if ($this->entities !== []) {
            $payload[self::entities] = $this->entities;
        }
        if ($this->data !== []) {
            $payload[self::data] = $this->data;
        }
        if ($this->lists !== []) {
            $payload[self::lists] = $this->lists;
        }
        if ($this->tables !== []) {
            $payload[self::tables] = $this->tables;
        }
        if ($this->windows !== []) {
            $payload[self::windows] = $this->windows;
            foreach ($this->windows as $tableKey => $window) {
                if (is_array($window) && is_array($window[TableWindowDescriptorDTO::FILTER] ?? null)) {
                    $payload[self::windows][$tableKey][TableWindowDescriptorDTO::FILTER] = (object) $window[TableWindowDescriptorDTO::FILTER];
                }
            }
        }
        if ($this->refusedWindows !== []) {
            $payload[self::refusedWindows] = $this->refusedWindows;
        }

        return $payload;
    }
}
