<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Exception\PeerTransportException;
use Random\RandomException;
use Closure;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeCirclePosition;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePicture;

use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Environment\Exception\EnvException;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;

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
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishFreezeIntent(?FreezeIntent $intent): void;

    /**
     * @param ?FreezeApplied $applied Installed local fact, or null awaiting a local effect
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishFreezeApplied(?FreezeApplied $applied): void;

    /**
     * @param PeerNodeSession $held Exact ready recipient
     * @param FreezeIntent $intent Closed decision being signalled
     * @return bool Whether the intent has taken a position before ready on the exact session
     */
    public function hasPositionedFreezeIntent(PeerNodeSession $held, FreezeIntent $intent): bool;

    /**
     * @param PeerNodeSession $held Exact session of the dependent frame
     * @param int $term Authority for the dependent frame
     * @param string $generation Round for which the photograph is needed
     * @return ?FreezeCirclePosition Preceding obligation and position, if owed or offered to this session
     */
    public function freezeCirclePosition(PeerNodeSession $held, int $term, string $generation): ?FreezeCirclePosition;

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
     */
    public function sendDisable(
        PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void;

    /**
     * Forwards this initiator node's request to open the verification window to the leader.
     *
     * @param PeerNodeSession $held Exact authority session for the verify
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $freezeId Local generation whose already queued photograph precedes verify
     * @param Closure(): bool $isCurrent Authority still permitting this verify at numbering
     */
    public function sendVerify(PeerNodeSession $held, string $agentType, ?int $agentIndex, string $freezeId, Closure $isCurrent): void;

    /**
     * Broadcasts the verification window to every follower node.
     *
     * The phase has to reach every node, because a verifier may land on any of them and each node
     * decides admission against its own copy of the row.
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param ?string $freezeId Local generation whose already queued photograph precedes verify
     * @param Closure(): bool $isCurrent Authority still permitting the verifying publication
     * @throws PeerTransportException When the window frame cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function broadcastVerify(string $agentType, ?int $agentIndex, ?string $freezeId, Closure $isCurrent): void;

    /**
     * Forwards this initiator node's progress mark to the leader.
     *
     * The one freeze frame with no broadcast beside it: the mark exists to be read by the
     * watchdog, and the watchdog runs on the leader alone.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function sendProgress(string $leaderNodeId, string $agentType, ?int $agentIndex): void;

    /**
     * Forwards this initiator node's minted pass to the leader.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $passHash SHA-256 of the minted pass
     */
    public function sendPass(string $leaderNodeId, string $agentType, ?int $agentIndex, string $passHash): void;

    /**
     * Broadcasts one minted pass to every follower node.
     *
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $passHash SHA-256 of the minted pass
     * @param Closure(): bool $isCurrent Authority still permitting this action
     * @throws PeerTransportException When the window frame cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function broadcastPass(string $agentType, ?int $agentIndex, string $passHash, Closure $isCurrent): void;

    /**
     * Forwards a code admission from the 101 master to the leader (HIL-1305).
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     */
    public function sendAdmit(string $leaderNodeId, string $passHash, string $sessionTokenHash): void;

    /**
     * Broadcasts a code admission from the leader to every follower node (HIL-1305).
     *
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     * @param Closure(): bool $isCurrent Authority still permitting this action
     * @throws PeerTransportException When the window frame cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function broadcastAdmit(string $passHash, string $sessionTokenHash, Closure $isCurrent): void;

    /**
     * Forwards the circle photographed on this initiator node to the leader.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param VerifierCircleSnapshot $snapshot The circle as this node photographed it
     * @param ?Closure(): bool $isCurrent Authority still permitting this offer when it takes its turn
     */
    public function sendCircle(
        string $leaderNodeId, string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot, ?Closure $isCurrent = null,
    ): void;

    /**
     * Broadcasts the photographed circle to every follower node.
     *
     * Every node, for the reason {@see broadcastVerify()} names: a member of the circle may land
     * on any of them, and each decides admission against its own copy of the row.
     *
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param VerifierCircleSnapshot $snapshot The circle as the initiator's node photographed it
     * @param Closure(): bool $isCurrent Authority still permitting this action
     * @param ?Closure(): void $afterFanOut Notifies the caller when the cohort has taken its send turns
     * @throws PeerTransportException When the window frame cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function broadcastCircle(
        string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot, Closure $isCurrent, ?Closure $afterFanOut = null,
    ): void;

    /**
     * @param PeerNodeSession $held Exact recipient whose closed target has a position
     * @param ProtectedModeQuiesceData $freeze Generation and initiator of that window
     * @param VerifierCircleSnapshot $snapshot Accepted photograph
     * @param Closure(): bool $isCurrent Admission guard for the current term and window
     */
    public function sendCircleToSession(
        PeerNodeSession $held, ProtectedModeQuiesceData $freeze, VerifierCircleSnapshot $snapshot, Closure $isCurrent,
    ): void;

    /**
     * Forwards this initiator node's request to close back out of the window to the leader.
     *
     * @param string $leaderNodeId Node id of the current leader
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     */
    public function sendRefreeze(string $leaderNodeId, string $agentType, ?int $agentIndex): void;
}
