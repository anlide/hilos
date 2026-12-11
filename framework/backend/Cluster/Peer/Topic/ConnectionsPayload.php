<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
use stdClass;

/** List and record readers shared by the browser connections picture and change. */
abstract class ConnectionsPayload extends BaseDTO
{
    /** @var array<string, bool> List fields keyed by name, true for lists of records */
    protected const array LIST_FIELDS = [];

    /**
     * @param string $json Original topic envelope
     * @param string $field Key holding the picture or change
     * @throws PeerTransportException When the JSON uses the wrong container
     */
    public static function requireEnvelopeShape(string $json, string $field): void
    {
        $wire = json_decode($json);
        static::requireBodyShape($wire->{$field} ?? null);
    }

    /**
     * @param string $json Original picture or change
     * @return static Restored topic body
     * @throws InvalidJsonException When the payload is not valid JSON
     * @throws NonArrayPayloadException When the payload is not a JSON container
     * @throws PeerTransportException When the body has the wrong shape or invalid fields
     */
    public static function fromJson(string $json): static
    {
        $data = static::decodePayload($json);
        static::requireBodyShape(json_decode($json));
        return static::fromArray($data);
    }

    /**
     * @param array<string, mixed> $data Associatively decoded picture or change
     * @return static Restored topic body
     * @throws PeerTransportException When the body cannot be restored
     */
    abstract public static function fromArray(array $data): static;

    /**
     * @param array<string, mixed> $data Topic body
     * @param string $field Required list field
     * @return list<mixed> Entries in wire order
     * @throws PeerTransportException When the list is missing or malformed
     */
    protected static function readList(array $data, string $field): array
    {
        try {
            $entries = self::requireArray($data, $field);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (!array_is_list($entries)) {
            throw new PeerTransportException("Peer connections field '{$field}' must be a list");
        }

        return $entries;
    }

    /**
     * @template T of ConnectionsOrder|ConnectionsApplied
     * @param array<string, mixed> $data Topic body
     * @param string $field Required list of records
     * @param class-string<T> $recordType Type of record carried in the list
     * @return list<T> Typed records in wire order
     * @throws PeerTransportException When the list or any record is malformed
     */
    protected static function readRecords(array $data, string $field, string $recordType): array
    {
        $records = [];
        foreach (self::readList($data, $field) as $record) {
            if (!is_array($record) || array_is_list($record)) {
                throw new PeerTransportException("Peer connections field '{$field}' must contain records");
            }
            $records[] = $recordType::fromArray($record);
        }

        return $records;
    }

    /**
     * @param mixed $body Body decoded with JSON objects intact
     * @throws PeerTransportException When the body, a list or a record uses the wrong JSON container
     */
    private static function requireBodyShape(mixed $body): void
    {
        if (!$body instanceof stdClass) {
            throw new PeerTransportException('Peer connections topic body must be a JSON object');
        }

        foreach (static::LIST_FIELDS as $field => $records) {
            if (!property_exists($body, $field)) {
                continue;
            }
            if (!is_array($body->{$field})) {
                throw new PeerTransportException("Peer connections field '{$field}' must be a JSON list");
            }
            if ($records) {
                foreach ($body->{$field} as $record) {
                    if (!$record instanceof stdClass) {
                        throw new PeerTransportException("Peer connections field '{$field}' must contain JSON objects");
                    }
                }
            }
        }
    }
}
