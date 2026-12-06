<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
use stdClass;

/** @internal JSON shape recovery shared by freeze values and their peer envelopes. */
abstract class FreezePayload extends BaseDTO
{
    /**
     * @param array<string, mixed> $data Decoded freeze payload
     * @return static Restored freeze value
     * @throws PeerTransportException When the freeze payload is malformed
     */
    abstract public static function fromArray(array $data): static;

    /**
     * @param array<string, mixed> $data Associatively decoded topic envelope
     * @param string $json Original JSON of the same envelope
     * @param string $field Envelope key for the picture or change
     * @return array<string, mixed> Envelope with the freeze payload's original container shapes
     * @throws PeerTransportException When the freeze payload or release map is not an object
     */
    public static function restoreEnvelope(array $data, string $json, string $field): array
    {
        if (($data[PeerTopicSnapshotDTO::FIELD_TOPIC] ?? null) === PeerTopicName::Freeze->value) {
            $wire = json_decode($json);
            $data[$field] = self::readObject($wire->{$field} ?? null);
        }
        return $data;
    }

    /**
     * @param string $json JSON-encoded freeze value
     * @return static Restored freeze value with its container shapes
     * @throws InvalidJsonException When the payload is not valid JSON
     * @throws NonArrayPayloadException When the payload is not a JSON container
     * @throws PeerTransportException When the payload or release map is not an object
     */
    public static function fromJson(string $json): static
    {
        parent::decodePayload($json);
        return static::fromArray(self::readObject(json_decode($json)));
    }

    /**
     * @param mixed $wire Decoded JSON value
     * @return array<string, mixed> Object converted to the array expected by the value readers
     * @throws PeerTransportException When the payload or release map is not an object
     */
    private static function readObject(mixed $wire): array
    {
        if (!$wire instanceof stdClass) {
            throw new PeerTransportException('Freeze payload must be a JSON object');
        }
        $data = [];
        foreach ($wire as $key => $value) {
            if ($key === FreezeIntent::FIELD_RELEASED_THROUGH) {
                if (!$value instanceof stdClass) {
                    throw new PeerTransportException('Freeze releasedThrough must be a JSON object');
                }
            } elseif ($value instanceof stdClass && !array_is_list((array) $value)) {
                // Keep list-shaped objects distinct so a list reader can refuse them.
                $value = self::readObject($value);
            }
            $data[$key] = $value;
        }
        return $data;
    }
}
