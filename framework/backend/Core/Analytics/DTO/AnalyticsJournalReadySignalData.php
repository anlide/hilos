<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * {@see AnalyticsJournalAgent} → {@see AnalyticsWriterAgent}: come and read this node (HIL-1155).
 *
 * The node has a ready file, or waits for a key to report its progress under (HIL-2845).
 */
final class AnalyticsJournalReadySignalData extends BaseDTO implements SignalDataInterface
{
    public const string nodeId = 'nodeId';

    /**
     * @param string $nodeId Node whose journal is to be read
     */
    public function __construct(public readonly string $nodeId)
    {
    }

    /**
     * @return array<string, mixed> Notice as it goes to the writer
     */
    public function toArray(): array
    {
        return [self::nodeId => $this->nodeId];
    }

    /**
     * @param array<string, mixed> $data Wire form of the notice
     * @return static Restored notice
     * @throws InvalidFormatException When the node id has the wrong type
     */
    public static function fromArray(array $data): static
    {
        $nodeId = self::requireString($data, self::nodeId);
        if ($nodeId === '') {
            throw new InvalidFormatException('Analytics journal node id must not be empty');
        }

        return new static($nodeId);
    }
}
