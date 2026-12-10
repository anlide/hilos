<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/** Local effect of a freeze decision, reported by the node that completed it. */
final class FreezeApplied extends FreezePayload
{
    public const string FIELD_FREEZE_ID = ProtectedModeQuiesceData::freezeId;
    public const string FIELD_PHASE = FreezeTarget::FIELD_PHASE;
    public const string FIELD_BARRIER_READY = 'barrierReady';

    public readonly string $freezeId;

    /**
     * @param string|FreezeScannedText $freezeId Generation installed locally, or lifted when inactive
     * @param string $phase Phase actually reached locally
     * @param bool $barrierReady Whether the full stop or the direct window has taken effect locally
     * @throws PeerTransportException When the generation or phase is invalid, or inactive is marked ready
     */
    public function __construct(
        string|FreezeScannedText $freezeId,
        public readonly string $phase,
        public readonly bool $barrierReady,
    ) {
        $inactive = $phase === ProtectedModeRuntime::PHASE_INACTIVE;
        $generation = FreezeScannedText::nonBlank($freezeId);
        if ($generation === null || (!$inactive && !in_array($phase, FreezeTarget::PHASES, true)) || ($inactive && $barrierReady)) {
            throw new PeerTransportException('Freeze applied requires a generation and a valid phase and readiness combination');
        }
        $this->freezeId = $generation;
    }

    public function __destruct()
    {
        FreezePayloadRetirement::releaseLongText($this, $this->freezeId);
    }

    /** @return array<string, mixed> Local fact on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_FREEZE_ID => $this->freezeId,
            self::FIELD_PHASE => $this->phase,
            self::FIELD_BARRIER_READY => $this->barrierReady,
        ];
    }

    /**
     * @param array<string, mixed> $data Local fact reported by the topic owner
     * @return static Restored applied fact
     * @throws PeerTransportException When the reported fields are missing or invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireString($data, self::FIELD_FREEZE_ID),
                self::requireString($data, self::FIELD_PHASE),
                self::requireBool($data, self::FIELD_BARRIER_READY),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
