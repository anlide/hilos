<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use stdClass;

/** One occupied generation, including the composition and state of its barrier. */
final class FreezeTarget extends FreezePayload
{
    public const string FIELD_PHASE = 'phase';
    public const string FIELD_ENTRY_MODE = 'entryMode';
    public const string FIELD_BARRIER_CLOSED = 'barrierClosed';
    public const string FIELD_BARRIER_NODE_IDS = 'barrierNodeIds';
    public const string FIELD_DESCRIPTOR = 'descriptor';
    public const string FIELD_WINDOW = 'window';
    public const string FIELD_PROGRESS_EPOCH = 'progressEpoch';
    public const string FIELD_PROGRESS_SEEN = 'progressSeen';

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

    public readonly ProtectedModeQuiesceData $descriptor;

    /** @internal Reused when a new target carries the same generation descriptor. */
    public readonly FreezePreparedDescriptor $preparedDescriptor;

    /** @var list<FreezeProgressSeen> Last accepted sequence for each source run */
    public array $progressSeen {
        get => iterator_to_array($this->progressPositions->entries());
    }

    public readonly FreezeProgressPositions $progressPositions;

    /**
     * @param string $phase Occupied phase of the target
     * @param string $entryMode Full freeze or direct verification window
     * @param bool $barrierClosed Whether the initial confirmations have closed
     * @param list<string>|FreezeBarrierRoster $barrierNodeIds Nodes expected for this generation's barrier
     * @param ProtectedModeQuiesceData|FreezePreparedDescriptor $descriptor Operation, initiator and generation
     * @param ?FreezeWindow $window Accepted window facts for this generation
     * @param ?string $progressEpoch Progress epoch for the current source path
     * @param list<FreezeProgressSeen>|FreezeWireStorage|FreezeProgressPositions $progressSeen Accepted source positions
     * @throws PeerTransportException When the target's fields or barrier and phase combination are invalid
     */
    public function __construct(
        public readonly string $phase,
        public readonly string $entryMode,
        public readonly bool $barrierClosed,
        array|FreezeBarrierRoster $barrierNodeIds,
        ProtectedModeQuiesceData|FreezePreparedDescriptor $descriptor,
        public readonly ?FreezeWindow $window = null,
        public readonly ?string $progressEpoch = null,
        array|FreezeWireStorage|FreezeProgressPositions $progressSeen = [],
    ) {
        $full = $entryMode === ProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $verifying = $phase === ProtectedModeRuntime::PHASE_VERIFYING;
        if (!in_array($phase, self::PHASES, true) || (!$full && $entryMode !== ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW)) {
            throw new PeerTransportException('Freeze target requires an occupied phase and entry mode');
        }
        $this->preparedDescriptor = $descriptor instanceof FreezePreparedDescriptor ? $descriptor : FreezePreparedDescriptor::fromLocal($descriptor);
        $this->descriptor = $this->preparedDescriptor->value;
        if ((!$verifying && !$full)
            || ($full && $barrierClosed !== ($phase !== ProtectedModeRuntime::PHASE_ACTIVATING))) {
            throw new PeerTransportException('Freeze target phase does not match the entry mode or barrier');
        }
        $roster = $barrierNodeIds instanceof FreezeBarrierRoster ? $barrierNodeIds : FreezeBarrierRoster::fromNodes($barrierNodeIds);
        if ($full && $roster->count() === 0) {
            throw new PeerTransportException('Freeze barrier requires at least one node for a full freeze');
        }
        $this->roster = $roster;
        $this->validateWindow();
        $this->progressPositions = $progressSeen instanceof FreezeProgressPositions ? $progressSeen : FreezeProgressPositions::fromPrepared(
            $progressSeen instanceof FreezeWireStorage ? $progressSeen->takeItems(FreezeWireShape::ProgressPositions)
                : self::ownProgressSeen($progressSeen),
        );
    }

    /**
     * @param ?FreezeWindow $window Accepted rights in the resulting phase
     * @param ?string $epoch Epoch assigned by the current authority
     * @param list<FreezeProgressSeen>|FreezeProgressPositions $seen Accepted progress positions
     * @return self Target carrying a new decision about this generation
     * @throws PeerTransportException When the accepted facts contradict the target phase
     */
    public function withWindow(?FreezeWindow $window, ?string $epoch, array|FreezeProgressPositions $seen): self
    {
        return new self($this->phase, $this->entryMode, $this->barrierClosed, $this->roster, $this->preparedDescriptor, $window, $epoch, $seen);
    }

    public function __destruct()
    {
        FreezePayloadRetirement::releaseLongText($this, $this->progressEpoch);
    }

    /** @param Closure $owner Receiver of the accepted window's retired storage */
    public function deferWindowRelease(Closure $owner): void
    {
        FreezePayloadRetirement::bind($this, $owner);
        $this->progressPositions->deferRelease($owner);
        if ($this->window !== null) {
            FreezePayloadRetirement::bind($this->window, $owner);
            if ($this->window->circle !== null) {
                FreezePayloadRetirement::bind($this->window->circle, $owner);
            }
        }
    }

    /** @return array<string, mixed> Target carrying the accepted window and progress */
    public function toArray(): array
    {
        return [
            ...$this->targetFields(),
            self::FIELD_WINDOW => $this->window?->toArray(),
            self::FIELD_PROGRESS_EPOCH => $this->progressEpoch,
            self::FIELD_PROGRESS_SEEN => array_map(static fn(FreezeProgressSeen $position): array => $position->toArray(), $this->progressSeen),
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded target with accepted window and progress
     * @return static Restored target
     * @throws PeerTransportException When the target or its accepted facts are malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $window = self::requireNullableArray($data, self::FIELD_WINDOW);
            $progressSeen = self::requireArray($data, self::FIELD_PROGRESS_SEEN);
            if (!array_is_list($progressSeen)) {
                throw new PeerTransportException('Accepted freeze progress must form a list');
            }
            return self::restoreTarget(
                $data,
                $window === null ? null : FreezeWindow::fromArray($window),
                self::requireNullableString($data, self::FIELD_PROGRESS_EPOCH),
                array_map(self::readProgressSeen(...), $progressSeen),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }

    /** @return array<string, mixed> Target and barrier fields */
    private function targetFields(): array
    {
        return [
            self::FIELD_PHASE => $this->phase,
            self::FIELD_ENTRY_MODE => $this->entryMode,
            self::FIELD_BARRIER_CLOSED => $this->barrierClosed,
            self::FIELD_BARRIER_NODE_IDS => $this->barrierNodeIds,
            self::FIELD_DESCRIPTOR => $this->descriptor->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded target fields
     * @param ?FreezeWindow $window Accepted window
     * @param ?string $progressEpoch Progress epoch for the current source path
     * @param list<FreezeProgressSeen> $progressSeen Accepted source positions
     * @return static Restored target
     * @throws InvalidFormatException When a common target field has the wrong type
     * @throws PeerTransportException When the target cannot be occupied as described
     */
    private static function restoreTarget(
        array $data,
        ?FreezeWindow $window,
        ?string $progressEpoch,
        array $progressSeen,
    ): static {
        return new static(
            self::requireString($data, self::FIELD_PHASE),
            self::requireString($data, self::FIELD_ENTRY_MODE),
            self::requireBool($data, self::FIELD_BARRIER_CLOSED),
            self::requireArray($data, self::FIELD_BARRIER_NODE_IDS),
            ProtectedModeQuiesceData::fromArray(self::requireArray($data, self::FIELD_DESCRIPTOR)),
            $window,
            $progressEpoch,
            $progressSeen,
        );
    }

    /** @throws PeerTransportException When the accepted window contradicts the phase */
    private function validateWindow(): void
    {
        if (match ($this->phase) {
            ProtectedModeRuntime::PHASE_ACTIVATING => $this->window !== null,
            ProtectedModeRuntime::PHASE_ACTIVE => $this->window !== null && ($this->window->circle === null
                || $this->window->passHashes !== [] || $this->window->admittedSessionTokenHashes !== []),
            ProtectedModeRuntime::PHASE_VERIFYING => $this->window === null,
        }) {
            throw new PeerTransportException('Freeze target accepted window does not match the phase');
        }
    }

    /**
     * @param array<array-key, mixed> $positions Last sequences accepted from the sources
     * @return list<FreezeProgressSeen> Positions in the supplied order
     * @throws PeerTransportException When the list or a source run is invalid
     */
    private static function ownProgressSeen(array $positions): array
    {
        if (!array_is_list($positions)) {
            throw new PeerTransportException('Accepted freeze progress must form a list');
        }
        $seen = [];
        $owned = [];
        foreach ($positions as $position) {
            if (!$position instanceof FreezeProgressSeen || isset($seen[$position->nodeId][$position->start])) {
                throw new PeerTransportException('Accepted freeze progress requires distinct source runs');
            }
            $seen[$position->nodeId][$position->start] = true;
            $owned[] = $position;
        }
        return $owned;
    }

    /**
     * @param mixed $value Decoded element of the accepted progress list
     * @return FreezeProgressSeen Restored source position
     * @throws PeerTransportException When the position is malformed
     */
    private static function readProgressSeen(mixed $value): FreezeProgressSeen
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            throw new PeerTransportException('Accepted freeze progress must be a record');
        }
        return FreezeProgressSeen::fromArray((array) $value);
    }
}
