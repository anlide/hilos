<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
use stdClass;

/** Container and entry validation shared by the placement topics. */
abstract class PlacementTopicPayload extends BaseDTO
{
    /**
     * @param array<string, mixed> $data Associatively decoded placement picture or change
     * @return static Restored placement payload
     * @throws PeerTransportException When the payload has invalid fields
     */
    abstract public static function fromArray(array $data): static;

    /**
     * @param PeerTopicName $topic Topic named in the envelope
     * @param string $json Original envelope before associative decoding
     * @param string $field Envelope key for the picture or change
     * @throws PeerTransportException When a placement body carries the wrong JSON container
     */
    public static function requireEnvelopeShape(PeerTopicName $topic, string $json, string $field): void
    {
        if ($topic === PeerTopicName::HostedAgents || $topic === PeerTopicName::PlacementView) {
            $wire = json_decode($json);
            self::requireBodyShape($wire->{$field} ?? null);
        }
    }

    /**
     * @param string $json Original placement picture or change
     * @return static Restored placement payload
     * @throws InvalidJsonException When the payload is not valid JSON
     * @throws NonArrayPayloadException When the payload is not a JSON container
     * @throws PeerTransportException When the payload has the wrong shape or invalid fields
     */
    public static function fromJson(string $json): static
    {
        $data = static::decodePayload($json);
        self::requireBodyShape(json_decode($json));
        return static::fromArray($data);
    }

    /**
     * @param mixed $entries Wire list of hosted entries
     * @return list<PeerPlacedAgentEntry> Entries in report order
     * @throws PeerTransportException When the value is not a list or an entry is malformed
     */
    public static function readEntries(mixed $entries): array
    {
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new PeerTransportException('Peer placement agents must be a list');
        }

        return array_map(self::readEntry(...), $entries);
    }

    /**
     * @param mixed $entry Wire entry
     * @return PeerPlacedAgentEntry Restored hosted entry
     * @throws PeerTransportException When the entry is malformed
     */
    protected static function readEntry(mixed $entry): PeerPlacedAgentEntry
    {
        if (!is_array($entry)) {
            throw new PeerTransportException('Peer placed-agent entry must be an object');
        }
        try {
            self::optionalString($entry, PeerPlacedAgentEntry::FIELD_AGENT_INDEX);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        return PeerPlacedAgentEntry::fromArray($entry);
    }

    /**
     * @param mixed $wire Body decoded with JSON objects intact
     * @throws PeerTransportException When the body or its agent containers have the wrong JSON shape
     */
    private static function requireBodyShape(mixed $wire): void
    {
        if (!$wire instanceof stdClass) {
            throw new PeerTransportException('Peer placement topic body must be a JSON object');
        }
        if (property_exists($wire, HostedAgentsPicture::FIELD_AGENTS) && !is_array($wire->{HostedAgentsPicture::FIELD_AGENTS})) {
            throw new PeerTransportException('Hosted agents must be a JSON list');
        }

        if (property_exists($wire, HostedAgentsPicture::FIELD_FAILURES) && !is_array($wire->{HostedAgentsPicture::FIELD_FAILURES})) {
            throw new PeerTransportException('Hosted agent failures must be a JSON list');
        }

        $view = $wire->{PlacementViewPicture::FIELD_VIEW} ?? null;
        if ($view === null) {
            return;
        }
        $agents = $view->{PlacementView::FIELD_AGENTS} ?? null;
        if (!$view instanceof stdClass || !$agents instanceof stdClass) {
            throw new PeerTransportException('Peer placement view agents must be a JSON object');
        }
        foreach ($agents as $entries) {
            if (!is_array($entries)) {
                throw new PeerTransportException('Peer placement view node entries must be a JSON list');
            }
        }
    }
}
