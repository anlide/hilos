<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** @internal Finite readers of a node's reverse index, with bounded retention on removal. */
final class RtReplicaCohort
{
    /** @var RtStalenessBacking<array{string, string}> Row coordinates in admission order */
    private readonly RtStalenessBacking $rows;

    /** @var RtStalenessBacking<true> Original nonempty collections */
    private readonly RtStalenessBacking $collections;

    /** @var array<string, int> Current row counts by collection */
    private array $counts = [];

    public function __construct()
    {
        $this->rows = new RtStalenessBacking();
        $this->collections = new RtStalenessBacking();
    }

    /**
     * @param string $collection Replica collection
     * @param string $id Newly admitted row
     */
    public function add(string $collection, string $id): void
    {
        $this->rows->write(self::key($collection, $id), [$collection, $id]);
        $count = $this->counts[$collection] ?? 0;
        $this->counts[$collection] = $count + 1;
        if ($count === 0) {
            $this->collections->write($collection, true);
        }
    }

    /**
     * @param string $collection Replica collection
     * @param string $id Row leaving this origin
     */
    public function remove(string $collection, string $id): void
    {
        $this->rows->write(self::key($collection, $id), null);
        if (--$this->counts[$collection] === 0) {
            unset($this->counts[$collection]);
            $this->collections->write($collection, null);
        }
    }

    /** @return RtReplicaCohortRead Original collection and row membership */
    public function capture(): RtReplicaCohortRead
    {
        return new RtReplicaCohortRead($this->collections->capture(), $this->rows->capture());
    }

    /**
     * @param string $collection Replica collection
     * @param string $id Replica row
     * @return string Unambiguous key for these two independently named coordinates
     */
    private static function key(string $collection, string $id): string
    {
        return strlen($collection) . ':' . $collection . $id;
    }
}
