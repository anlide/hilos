<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Hilos\Cluster\Peer\DTO\PeerVisitClaimDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestWorkingDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;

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
     * @param SignalDTO $signal Application signal before wrapping or after unwrapping the peer frame
     * @return bool Whether ordinary agent delivery owes an outcome, outside a link-bound upload
     */
    public static function confirmsSignal(SignalDTO $signal): bool
    {
        return SignalDelivery::confirms($signal);
    }

    /**
     * @param mixed $type Peer frame type, including an unvalidated wire value
     * @return bool Whether this application frame uses the request envelope
     */
    public static function isApplicationRequest(mixed $type): bool
    {
        return $type === PeerPlacementRequestDTO::MESSAGE_TYPE || $type === PeerAgentRestartDTO::MESSAGE_TYPE
            || $type === PeerVisitClaimDTO::MESSAGE_TYPE
            || $type === PeerStopAgentDTO::MESSAGE_TYPE || $type === PeerPlaceAgentDTO::MESSAGE_TYPE
            || $type === PeerPlacementModeDTO::MESSAGE_TYPE || $type === PeerLeaderCommandDTO::MESSAGE_TYPE
            || $type === PeerNodeDrainDTO::MESSAGE_TYPE || $type === PeerVoterRecordDTO::MESSAGE_TYPE
            || $type === PeerProtectedModeEnableDTO::MESSAGE_TYPE || $type === PeerProtectedModeDisableDTO::MESSAGE_TYPE;
    }

    /**
     * @param PeerDTO $request Request to encode before session numbering
     * @return string Request line with its transport coordinates
     * @throws PeerTransportException If the frame does not support a request envelope or cannot be encoded
     */
    public function line(PeerDTO $request): string
    {
        if (!self::isApplicationRequest($request->getType()) && !$request instanceof PeerSignalDTO) {
            throw new PeerTransportException('Unexpected request coordinates on a peer frame');
        }
        $fields = [
            PeerDTO::TYPE => $request->getType(),
            self::FIELD_REQUEST_ID => $this->requestId,
            self::FIELD_DEADLINE_AT_MS => $this->deadlineAtMs,
        ] + $request->toArray();
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new PeerTransportException('Cannot encode peer request');
        }
        return $json;
    }

    /**
     * @param array<string, mixed> $data Decoded peer frame
     * @return ?self Request coordinates, or null for a frame sent without a request envelope
     * @throws PeerTransportException When the required pair is malformed or a frame carries unexpected coordinates
     */
    public static function envelopeOf(array $data): ?self
    {
        $type = $data[PeerDTO::TYPE] ?? null;
        $hasId = array_key_exists(self::FIELD_REQUEST_ID, $data);
        $hasDeadline = array_key_exists(self::FIELD_DEADLINE_AT_MS, $data);
        if (!$hasId && !$hasDeadline && $type === PeerSignalDTO::MESSAGE_TYPE) {
            return null;
        }
        if (!self::isApplicationRequest($type) && $type !== PeerSignalDTO::MESSAGE_TYPE) {
            // These DTOs validate the request number they refer to.
            if ($hasDeadline || ($hasId && $type !== PeerRequestOutcomeDTO::MESSAGE_TYPE && $type !== PeerRequestWorkingDTO::MESSAGE_TYPE)) {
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
