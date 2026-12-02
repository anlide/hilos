<?php

declare(strict_types=1);

namespace Hilos\DaemonSection\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;

/** A whole roster or changed node slots projected for the Integrations agent. */
final class IntegrationsEnvPortionSignalData extends BaseDTO implements SignalDataInterface
{
    public const string snapshot = 'snapshot';
    public const string nodes = 'nodes';
    public const string nodeId = 'nodeId';
    public const string nonEmptyStringKeys = DaemonNodePictureSignalData::nonEmptyStringKeys;

    /**
     * @param bool $snapshot Whether these are all known slots
     * @param list<IntegrationsEnvNodePresence> $nodes Node presence slots
     */
    public function __construct(public readonly bool $snapshot, public readonly array $nodes)
    {
    }

    /** @return array<string, mixed> Wire payload */
    public function toArray(): array
    {
        return [
            self::snapshot => $this->snapshot,
            self::nodes => array_map(static fn (IntegrationsEnvNodePresence $node): array => [
                self::nodeId => $node->nodeId,
                self::nonEmptyStringKeys => $node->nonEmptyStringKeys,
            ], $this->nodes),
        ];
    }

    /**
     * @param array<string, mixed> $data Wire payload
     * @return static Parsed snapshot or portion
     * @throws InvalidFormatException When a field is invalid or a node id or key is repeated
     */
    public static function fromArray(array $data): static
    {
        $snapshot = self::requireBool($data, self::snapshot);
        $rows = self::requireArray($data, self::nodes);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException('Integrations environment nodes must be a list');
        }

        $nodes = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists(self::nonEmptyStringKeys, $row)) {
                throw new InvalidFormatException('Integrations environment portion carries an incomplete node');
            }
            $nodeId = self::requireString($row, self::nodeId);
            if ($nodeId === '' || isset($seen[$nodeId])) {
                throw new InvalidFormatException('Integrations environment portion carries an empty or repeated node id');
            }

            $keys = self::optionalStringList($row, self::nonEmptyStringKeys);
            if ($keys !== null && count(array_unique($keys)) !== count($keys)) {
                throw new InvalidFormatException('Integrations environment node carries repeated string keys');
            }
            $seen[$nodeId] = true;
            $nodes[] = new IntegrationsEnvNodePresence($nodeId, $keys);
        }

        return new static($snapshot, $nodes);
    }
}
