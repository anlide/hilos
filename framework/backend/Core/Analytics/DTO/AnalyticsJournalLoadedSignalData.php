<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalCheckpoint;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * {@see AnalyticsWriterAgent} → the {@see AnalyticsJournalAgent} of a node: this ready file is in the database (HIL-1154).
 *
 * {@see self::$nodeId} is the address ({@see AgentSignalConfigKey::NODE_FIELD}), as on the read.
 * {@see self::$watchKey} repeats the key of the read; the journal takes a confirmation of its
 * current exchange only (HIL-2845).
 */
final class AnalyticsJournalLoadedSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key: node whose journal holds the file. */
    public const string nodeId = 'nodeId';

    /** Payload key: the ready file the writer loaded. */
    public const string file = 'file';

    /** Payload key: key of the exchange the file was read in, left out when the read carried none. */
    public const string watchKey = 'watchKey';

    /**
     * @param string $nodeId Node whose journal holds the file
     * @param string $file Ready file the writer loaded
     * @param ?string $watchKey Key of the exchange the file was read in, or null when the read carried none
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $file,
        public readonly ?string $watchKey = null,
    ) {
    }

    /**
     * @return array<string, mixed> Confirmation as it goes out to the journal agent
     */
    public function toArray(): array
    {
        $data = [
            self::nodeId => $this->nodeId,
            self::file => $this->file,
        ];
        if ($this->watchKey !== null) {
            $data[self::watchKey] = $this->watchKey;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data Wire form of one confirmation
     * @return static Restored payload
     * @throws InvalidFormatException When a required field is absent, a field is of the wrong type or the key is malformed
     */
    public static function fromArray(array $data): static
    {
        $nodeId = self::requireString($data, self::nodeId);
        if ($nodeId === '') {
            throw new InvalidFormatException('Analytics journal node id must not be empty');
        }

        $watchKey = self::optionalString($data, self::watchKey);
        if ($watchKey !== null && !AnalyticsJournalCheckpoint::isWatchKey($watchKey)) {
            throw new InvalidFormatException('Analytics journal watch key must be 32 lowercase hex digits');
        }

        return new static(
            nodeId: $nodeId,
            file: self::requireString($data, self::file),
            watchKey: $watchKey,
        );
    }
}
