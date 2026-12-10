<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeJsonContainer;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\DeliveryClass;

/** Diagnostic snapshot only; the authenticated link supplies the sender identity. */
final class PeerProtectedModeNodeReportDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_protected_mode_node_report';
    public const string phase = 'phase';
    public const string term = 'term';
    public const string quiesceNodeIds = 'quiesceNodeIds';
    public const string pendingNodeIds = 'pendingNodeIds';
    public const string initiatorNodeId = 'initiatorNodeId';

    /** @var ?list<string> Native wire list, copied from the local selection only for array readers */
    public ?array $quiesceNodeIds {
        get => $this->participants instanceof FreezeBarrierRoster ? $this->participants->nodeIds : $this->participants;
    }

    /** @var ?list<string> Wire list exposed to synchronous readers */
    public ?array $pendingNodeIds {
        get => $this->pending instanceof FreezeBarrierRoster ? $this->pending->nodeIds : $this->pending;
    }

    /** @var FreezeBarrierRoster|list<string>|null Validated local selection or incoming diagnostic list */
    private readonly FreezeBarrierRoster|array|null $participants;
    /** @var FreezeBarrierRoster|list<string>|null Validated outstanding selection */
    private readonly FreezeBarrierRoster|array|null $pending;

    /**
     * @param ?string $phase Sender's own phase, null when it holds no runtime state
     * @param ?int $term Sender's consensus term, null without consensus inspection
     * @param FreezeBarrierRoster|list<string>|null $quiesceNodeIds Full current leader round, null outside a round
     * @param FreezeBarrierRoster|list<string>|null $pendingNodeIds Outstanding participants, prepared after a subset check or given as a native list
     * @param ?string $initiatorNodeId Initiator named by the current leader, null outside a round
     * @throws PeerTransportException When the phase or participant lists are malformed
     */
    public function __construct(
        public readonly ?string $phase,
        public readonly ?int $term,
        FreezeBarrierRoster|array|null $quiesceNodeIds,
        FreezeBarrierRoster|array|null $pendingNodeIds,
        public readonly ?string $initiatorNodeId,
    ) {
        if ($phase !== null && !in_array($phase, [
            ProtectedModeRuntime::PHASE_INACTIVE,
            ProtectedModeRuntime::PHASE_ACTIVATING,
            ProtectedModeRuntime::PHASE_ACTIVE,
            ProtectedModeRuntime::PHASE_VERIFYING,
            ProtectedModeRuntime::PHASE_DEACTIVATING,
        ], true)) {
            throw new PeerTransportException('Peer protected-mode node report carries an unknown phase');
        }
        $this->participants = $quiesceNodeIds;
        $this->pending = $pendingNodeIds;
        if (!$quiesceNodeIds instanceof FreezeBarrierRoster) {
            self::validateNodeIds($quiesceNodeIds);
        }
        if (is_array($pendingNodeIds)) {
            self::validateNodeIds($pendingNodeIds);
            $outsideRound = $quiesceNodeIds instanceof FreezeBarrierRoster
                ? array_any($pendingNodeIds, static fn (string $nodeId): bool => !$quiesceNodeIds->contains($nodeId))
                : $quiesceNodeIds === null || array_diff($pendingNodeIds, $quiesceNodeIds) !== [];
            if ($outsideRound) {
                throw new PeerTransportException('Peer protected-mode pending nodes are not a subset of the participants');
            }
        }
        if ($initiatorNodeId === '') {
            throw new PeerTransportException('Peer protected-mode initiator node id is empty');
        }
    }

    /** Releases long scalar storage on the same budget as the prepared lists. */
    public function __destruct()
    {
        FreezePayloadRetirement::releaseLongText($this, $this->initiatorNodeId);
    }

    /** @param Closure(Generator<int, ?int>): void $retire Stable owner of diagnostic storage */
    public function deferRelease(Closure $retire): void
    {
        FreezePayloadRetirement::bind($this, $retire);
    }

    /** @return string Diagnostic message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return iterable<string> Ordered participants for projection without copying a local roster */
    public function participants(): iterable
    {
        return $this->participants instanceof FreezeBarrierRoster ? $this->participants->participants() : $this->participants ?? [];
    }

    /** @return bool Whether both lists can describe the complete recognized round */
    public function hasPendingList(): bool
    {
        return $this->pending !== null;
    }

    /** @return iterable<string> Outstanding participants in wire order without materialization */
    public function pending(): iterable
    {
        return $this->pending instanceof FreezeBarrierRoster ? $this->pending->participants() : $this->pending ?? [];
    }

    /**
     * @param string $nodeId Node in the outgoing diagnostic projection
     * @return Generator<int, int, mixed, array{bool, bool}> Membership and pending status
     */
    public function inspectNode(string $nodeId): Generator
    {
        $inRound = yield from self::findNode($this->participants, $nodeId);
        return [$inRound, $inRound && (yield from self::findNode($this->pending, $nodeId))];
    }

    /** @return array<string, mixed> Same diagnostic wire fields, with lazy participant lists for the native writer */
    public function wireFields(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::phase => $this->phase,
            self::term => $this->term,
            self::quiesceNodeIds => $this->participants === null ? null : new FreezeJsonContainer($this->participants(), false),
            self::pendingNodeIds => $this->pending === null ? null : new FreezeJsonContainer($this->pending(), false),
            self::initiatorNodeId => $this->initiatorNodeId,
        ];
    }

    /**
     * @param self $previous Last complete report on this exact link
     * @return Generator<int, int, mixed, bool> Ordered list comparison without copying either report
     */
    public function sameFacts(self $previous): Generator
    {
        yield 0;
        if ($previous->phase !== $this->phase || $previous->term !== $this->term) {
            return false;
        }
        $oldInitiator = $previous->initiatorNodeId;
        $newInitiator = $this->initiatorNodeId;
        if ($oldInitiator === null || $newInitiator === null ? $oldInitiator !== $newInitiator
            : !(yield from FreezeScannedText::equal($oldInitiator, $newInitiator))) {
            return false;
        }
        return (yield from self::sameList($this->participants, $previous->participants))
            && (yield from self::sameList($this->pending, $previous->pending));
    }

    /**
     * @param FreezeBarrierRoster|list<string>|null $left New list or absent round
     * @param FreezeBarrierRoster|list<string>|null $right Previously accepted list or absent round
     * @return Generator<int, int, mixed, bool> Exact ordered equality, spending work on entries that are compared
     */
    private static function sameList(FreezeBarrierRoster|array|null $left, FreezeBarrierRoster|array|null $right): Generator
    {
        if ($left === null || $right === null || (is_object($left) && $left === $right)) {
            return $left === $right;
        }
        $length = $left instanceof FreezeBarrierRoster ? $left->count() : count($left);
        if ($length !== ($right instanceof FreezeBarrierRoster ? $right->count() : count($right))) {
            return false;
        }
        $first = $left instanceof FreezeBarrierRoster ? $left->participants() : (static function () use ($left): Generator {
            yield from $left;
        })();
        $second = $right instanceof FreezeBarrierRoster ? $right->participants() : $right;
        foreach ($second as $nodeId) {
            yield 0;
            if (!(yield from FreezeScannedText::equal($first->current(), $nodeId))) {
                return false;
            }
            $first->next();
        }
        return true;
    }

    /**
     * @return Generator<int, int> Checks that every prepared pending node belongs to the prepared roster
     * @throws PeerTransportException When the pending list cannot belong to this round
     */
    public function checkPendingSubset(): Generator
    {
        if ($this->pending !== null && $this->participants === null) {
            throw new PeerTransportException('Peer protected-mode pending nodes are not a subset of the participants');
        }
        foreach ($this->pending() as $nodeId) {
            if (!(yield from self::findNode($this->participants, $nodeId))) {
                throw new PeerTransportException('Peer protected-mode pending nodes are not a subset of the participants');
            }
        }
    }

    /**
     * @param FreezeBarrierRoster|list<string>|null $nodes List being examined
     * @param string $nodeId Exact node to find
     * @return Generator<int, int, mixed, bool> Paid comparisons or indexed membership
     */
    private static function findNode(FreezeBarrierRoster|array|null $nodes, string $nodeId): Generator
    {
        if ($nodes instanceof FreezeBarrierRoster) {
            return yield from $nodes->lookup($nodeId);
        }
        foreach ($nodes ?? [] as $candidate) {
            if (yield from FreezeScannedText::equal($candidate, $nodeId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $nodeId Node in the diagnostic projection
     * @return bool Whether the leader selected this node
     */
    public function includesParticipant(string $nodeId): bool
    {
        return $this->participants instanceof FreezeBarrierRoster
            ? $this->participants->contains($nodeId)
            : in_array($nodeId, $this->participants ?? [], true);
    }

    /**
     * @return PeerFrameDelivery Delivery of the protected mode node report frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return array<string, mixed> Complete nullable wire snapshot */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::phase => $this->phase,
            self::term => $this->term,
            self::quiesceNodeIds => $this->quiesceNodeIds,
            self::pendingNodeIds => $this->pendingNodeIds,
            self::initiatorNodeId => $this->initiatorNodeId,
        ];
    }

    /**
     * @param array<string, mixed> $data Complete diagnostic frame
     * @return static Validated snapshot
     * @throws PeerTransportException When a nullable key is absent or the snapshot is malformed
     */
    public static function fromArray(array $data): static
    {
        foreach ([self::phase, self::term, self::quiesceNodeIds, self::pendingNodeIds, self::initiatorNodeId] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new PeerTransportException("Peer protected-mode node report is missing '{$field}'");
            }
        }
        try {
            return new static(
                self::optionalString($data, self::phase),
                self::optionalInt($data, self::term),
                self::optionalArray($data, self::quiesceNodeIds),
                self::optionalArray($data, self::pendingNodeIds),
                self::optionalString($data, self::initiatorNodeId),
            );
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer protected-mode node report is malformed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param ?array<array-key, mixed> $nodeIds Nullable participant list
     * @throws PeerTransportException When a list contains duplicate, empty or non-string ids
     */
    private static function validateNodeIds(?array $nodeIds): void
    {
        if ($nodeIds === null) {
            return;
        }
        if (!array_is_list($nodeIds)) {
            throw new PeerTransportException('Peer protected-mode node report carries a non-list of node ids');
        }
        foreach ($nodeIds as $nodeId) {
            if (!is_string($nodeId) || $nodeId === '') {
                throw new PeerTransportException('Peer protected-mode node report carries a malformed node id');
            }
        }
        if (count(array_unique($nodeIds)) !== count($nodeIds)) {
            throw new PeerTransportException('Peer protected-mode node report carries duplicate node ids');
        }
    }
}
