<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;

/** Transport fields carried beside the payload of a peer request. */
final readonly class PeerRequestWire
{
    public const string FIELD_REQUEST_ID = 'requestId';
    public const string FIELD_DEADLINE_AT_MS = 'deadlineAtMs';

    /**
     * @param int $requestId Request number within the sender's master start
     * @param int $deadlineAtMs Absolute deadline in UTC milliseconds on the sender's clock
     * @throws PeerTransportException When either coordinate is outside its wire range
     */
    public function __construct(public int $requestId, public int $deadlineAtMs)
    {
        if ($requestId < 1 || $deadlineAtMs < 1) {
            throw new PeerTransportException('Peer request requires positive requestId and deadlineAtMs');
        }
    }

    /**
     * @param PeerPlacementRequestDTO $request Request to encode before session numbering
     * @return string Request line with its transport coordinates
     * @throws PeerTransportException If the request payload cannot be encoded
     */
    public function line(PeerPlacementRequestDTO $request): string
    {
        $fields = [
            PeerDTO::TYPE => $request->getType(),
            self::FIELD_REQUEST_ID => $this->requestId,
            self::FIELD_DEADLINE_AT_MS => $this->deadlineAtMs,
        ] + $request->toArray();
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new PeerTransportException('Cannot encode peer request');
        }
        return $json;
    }

    /**
     * @param array<string, mixed> $data Decoded peer frame
     * @return ?self Coordinates for a placement request, or null for a type without a request deadline
     * @throws PeerTransportException When the required pair is malformed or a frame carries unexpected coordinates
     */
    public static function envelopeOf(array $data): ?self
    {
        $type = $data[PeerDTO::TYPE] ?? null;
        if ($type !== PeerPlacementRequestDTO::MESSAGE_TYPE) {
            // The outcome reader validates the number it answers.
            if (array_key_exists(self::FIELD_DEADLINE_AT_MS, $data)
                || ($type !== PeerRequestOutcomeDTO::MESSAGE_TYPE && array_key_exists(self::FIELD_REQUEST_ID, $data))) {
                throw new PeerTransportException('Unexpected request coordinates on a peer frame');
            }
            return null;
        }

        $requestId = $data[self::FIELD_REQUEST_ID] ?? null;
        $deadlineAtMs = $data[self::FIELD_DEADLINE_AT_MS] ?? null;
        if (!is_int($requestId) || !is_int($deadlineAtMs)) {
            throw new PeerTransportException('Peer request requires integer requestId and deadlineAtMs');
        }
        return new self($requestId, $deadlineAtMs);
    }
}
