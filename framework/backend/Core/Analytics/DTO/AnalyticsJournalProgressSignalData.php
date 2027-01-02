<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalCheckpoint;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\UnconfirmedSignalData;

/**
 * The {@see AnalyticsJournalAgent} of a node → {@see AnalyticsWriterAgent}: what this journal had accepted is in the database (HIL-2845).
 *
 * {@see self::$nodeId} is the source, not an address: the writer is one per cluster.
 * Unconfirmed: a report covers everything up to its moment, so the next one replaces a lost one.
 */
final class AnalyticsJournalProgressSignalData extends BaseDTO implements UnconfirmedSignalData
{
    /** Payload key: node whose journal reports. */
    public const string nodeId = 'nodeId';

    /** Payload key: key of the exchange the report belongs to, as the writer's read carried it. */
    public const string watchKey = 'watchKey';

    /** Payload key: moment of the cut on the node's clock, in milliseconds, inclusive. */
    public const string throughTs = 'throughTs';

    /** Payload key: whether the journal was empty at that moment. */
    public const string quiet = 'quiet';

    /**
     * @param string $nodeId Node whose journal reports
     * @param string $watchKey Key of the exchange the report belongs to
     * @param int $throughTs Moment of the cut on the node's clock, in milliseconds, inclusive
     * @param bool $quiet Whether the journal was empty at that moment; false when its files were loaded first
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $watchKey,
        public readonly int $throughTs,
        public readonly bool $quiet,
    ) {
    }

    /**
     * @return array<string, mixed> Report as it goes to the writer
     */
    public function toArray(): array
    {
        return [
            self::nodeId => $this->nodeId,
            self::watchKey => $this->watchKey,
            self::throughTs => $this->throughTs,
            self::quiet => $this->quiet,
        ];
    }

    /**
     * @param array<string, mixed> $data Wire form of one report
     * @return static Restored payload
     * @throws InvalidFormatException When a field is absent or of the wrong type, the node id is empty or the key is malformed
     */
    public static function fromArray(array $data): static
    {
        $nodeId = self::requireString($data, self::nodeId);
        if ($nodeId === '') {
            throw new InvalidFormatException('Analytics journal node id must not be empty');
        }

        $watchKey = self::requireString($data, self::watchKey);
        if (!AnalyticsJournalCheckpoint::isWatchKey($watchKey)) {
            throw new InvalidFormatException('Analytics journal watch key must be 32 lowercase hex digits');
        }

        return new static(
            nodeId: $nodeId,
            watchKey: $watchKey,
            throughTs: self::requireInt($data, self::throughTs),
            quiet: self::requireBool($data, self::quiet),
        );
    }
}
