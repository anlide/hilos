<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/** One occupied generation, including the composition and state of its barrier. */
final class FreezeTarget extends FreezePayload
{
    public const string FIELD_PHASE = 'phase';
    public const string FIELD_ENTRY_MODE = 'entryMode';
    public const string FIELD_BARRIER_CLOSED = 'barrierClosed';
    public const string FIELD_BARRIER_NODE_IDS = 'barrierNodeIds';
    public const string FIELD_DESCRIPTOR = 'descriptor';
    public const string FIELD_SLAVE_WINDOW = 'slaveWindow';

    public const array PHASES = [
        ProtectedModeRuntime::PHASE_ACTIVATING,
        ProtectedModeRuntime::PHASE_ACTIVE,
        ProtectedModeRuntime::PHASE_VERIFYING,
    ];

    /** @var list<string> Participants as carried on the wire */
    public array $barrierNodeIds {
        get => $this->roster->nodeIds;
    }

    public readonly FreezeBarrierRoster $roster;

    /**
     * @param string $phase Occupied phase of the target
     * @param string $entryMode Full freeze or direct verification window
     * @param bool $barrierClosed Whether the initial confirmations have closed
     * @param list<string>|FreezeBarrierRoster $barrierNodeIds Nodes expected for this generation's barrier
     * @param ProtectedModeQuiesceData $descriptor Operation, initiator and generation
     * @param ?FreezeWindowSnapshot $slaveWindow Window rights for slave catch-up during verification
     * @throws PeerTransportException When the target's fields or barrier and phase combination are invalid
     */
    public function __construct(
        public readonly string $phase,
        public readonly string $entryMode,
        public readonly bool $barrierClosed,
        array|FreezeBarrierRoster $barrierNodeIds,
        public readonly ProtectedModeQuiesceData $descriptor,
        public readonly ?FreezeWindowSnapshot $slaveWindow,
    ) {
        $full = $entryMode === ProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $verifying = $phase === ProtectedModeRuntime::PHASE_VERIFYING;
        if (!in_array($phase, self::PHASES, true) || (!$full && $entryMode !== ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW)
            || $descriptor->freezeId === null || trim($descriptor->freezeId) === ''
            || trim($descriptor->operation) === '' || trim($descriptor->initiatorAgentType) === '') {
            throw new PeerTransportException('Freeze target requires an occupied phase, entry mode and generation descriptor');
        }
        if ((!$verifying && (!$full || $slaveWindow !== null))
            || ($full && $barrierClosed !== ($phase !== ProtectedModeRuntime::PHASE_ACTIVATING))) {
            throw new PeerTransportException('Freeze target phase does not match the entry mode, barrier or slave window');
        }
        $roster = $barrierNodeIds instanceof FreezeBarrierRoster ? $barrierNodeIds : FreezeBarrierRoster::fromNodes($barrierNodeIds);
        if ($full && $roster->count() === 0) {
            throw new PeerTransportException('Freeze barrier requires at least one node for a full freeze');
        }
        $this->roster = $roster;
    }

    /** @return array<string, mixed> Target and barrier on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_PHASE => $this->phase,
            self::FIELD_ENTRY_MODE => $this->entryMode,
            self::FIELD_BARRIER_CLOSED => $this->barrierClosed,
            self::FIELD_BARRIER_NODE_IDS => $this->barrierNodeIds,
            self::FIELD_DESCRIPTOR => $this->descriptor->toArray(),
            self::FIELD_SLAVE_WINDOW => $this->slaveWindow?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Target declared by the topic owner
     * @return static Restored target
     * @throws PeerTransportException When the target is missing required fields or has an invalid combination
     */
    public static function fromArray(array $data): static
    {
        try {
            $window = self::requireNullableArray($data, self::FIELD_SLAVE_WINDOW);
            return new static(
                self::requireString($data, self::FIELD_PHASE),
                self::requireString($data, self::FIELD_ENTRY_MODE),
                self::requireBool($data, self::FIELD_BARRIER_CLOSED),
                self::requireArray($data, self::FIELD_BARRIER_NODE_IDS),
                ProtectedModeQuiesceData::fromArray(self::requireArray($data, self::FIELD_DESCRIPTOR)),
                $window === null ? null : FreezeWindowSnapshot::fromArray($window),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
