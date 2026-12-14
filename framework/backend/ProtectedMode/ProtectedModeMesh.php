<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Exception\PeerTransportException;
use Random\RandomException;
use Closure;
use Generator;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;

use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Environment\Exception\EnvException;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;

/** Peer authority, freeze facts and initiator traffic used by the local coordinator. */
interface ProtectedModeMesh
{
    /**
     * @return list<string> Authenticated working master and slave peers excluding self,
     *                      whose installed facts the leader awaits
     */
    public function followerNodeIds(): array;

    /** @return iterable<?PeerNodeSession> Finite original session slots, checked for a working route by the visitor */
    public function freezeObserverCandidates(): iterable;

    /**
     * @param Closure(Generator<int, ?int>): void $retire Retirement on the entry coordinator's budget
     * @return iterable<string> Ordered participants with working routes at generation entry
     */
    public function freezeEntryCandidates(Closure $retire): iterable;

    /**
     * @return ?string Node id of the current leader an initiator addresses its request to, or null
     *                 when leadership is unknown
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function leaderNodeId(): ?string;

    /**
     * @return ?string Current freeze authority, including when its logical session has no writer
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function freezeAuthorityId(): ?string;

    /** @return ?int Current positive authority term, or null without authority */
    public function freezeTerm(): ?int;

    /** @return NodeRole Local role, which determines whether to import slave window rights */
    public function localFreezeNodeRole(): NodeRole;

    /**
     * @param string $nodeId Peer owner
     * @return ?PeerNodeSession Exact current session while its facts are usable
     */
    public function freezeSession(string $nodeId): ?PeerNodeSession;

    /**
     * @param string $nodeId Proposed destination of a new enable
     * @return ?PeerNodeSession Current session with a working writer
     */
    public function workingFreezeSession(string $nodeId): ?PeerNodeSession;

    /**
     * @param PeerNodeSession $held Exact peer owner session
     * @return ?FreezePicture Fresh picture, or null without one
     */
    public function freezePicture(PeerNodeSession $held): ?FreezePicture;

    /**
     * @param ?FreezeIntent $intent Current authority, target and release evidence
     * @param ?Closure(int): void $onAccepted Registers the assigned version before fan-out
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishFreezeIntent(?FreezeIntent $intent, ?Closure $onAccepted = null): void;

    /**
     * @param ?FreezeApplied $applied Installed local fact, or null awaiting a local effect
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishFreezeApplied(?FreezeApplied $applied): void;

    /** @return string Start identifier of this master, shared by its outgoing sessions */
    public function localStart(): string;

    /** @return ?FreezeWindowInput Current facts retained by this node for its own window */
    public function localFreezeWindowInput(): ?FreezeWindowInput;

    /**
     * @param ?FreezeWindowInput $input This node's facts, or null when their generation ends
     * @throws PeerTransportException When the local input cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function retainLocalFreezeWindowInput(?FreezeWindowInput $input): void;

    /**
     * @param PeerNodeSession $held Exact ready recipient
     * @param FreezeIntent $intent Closed decision being signalled
     * @return bool Whether the intent has taken a position before ready on the exact session
     */
    public function hasPositionedFreezeIntent(PeerNodeSession $held, FreezeIntent $intent): bool;

    /**
     * Finds the agent using the same placement lookup as signal routing.
     *
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @return AgentLocation Current placement of the initiator
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function locateAgent(string $agentType, ?int $agentIndex): AgentLocation;

    /**
     * @param PeerNodeSession $held Exact working session of the current leader
     * @param int $term Authority seen when the initiator opened the request
     * @param ProtectedModeEnableSignalData $data Initiator identity and operation
     * @param Closure(PeerRequestOutcome): void $onOutcome Completion on the initiator master
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function sendEnable(
        PeerNodeSession $held, int $term, ProtectedModeEnableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void;

    /**
     * @param PeerNodeSession $held Exact working session of the current leader
     * @param int $term Authority seen when the initiator opened the request
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param Closure(PeerRequestOutcome): void $onOutcome Completion on the initiator master
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function sendDisable(
        PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void;
}
