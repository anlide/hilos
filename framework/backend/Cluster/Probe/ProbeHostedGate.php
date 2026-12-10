<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Closure;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;

/** One local test slot for the hosted reader of an exact peer session. */
final class ProbeHostedGate
{
    public const string FIELD_OPERATION = 'operation';
    public const string FIELD_TOKEN = 'token';

    private const string FIELD_PHASE = 'phase';
    private const string FIELD_REMOTE_START = 'remoteStart';
    private const string FIELD_FRESH = 'fresh';
    private const string TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';
    private const int ARM_TIMEOUT_SECONDS = 120;

    /** @var Closure(): float Monotonic time in seconds */
    private readonly Closure $clock;

    private ?EventLoop $loop = null;
    private ?EventLoopTimer $timer = null;
    private ?float $deadline = null;
    private ?PeerNodeSession $session = null;
    private ?string $token = null;
    private ?int $missedVersion = null;
    private bool $missedSnapshot = false;
    private bool $released = false;

    /**
     * @param Closure(string): ?PeerNodeSession $findSession Looks up a live logical session
     * @param ?Closure(): float $clock Monotonic clock override for deterministic tests
     */
    public function __construct(private readonly Closure $findSession, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /** @param ?EventLoop $loop Local peer loop, or null when disabling the gate */
    public function bind(?EventLoop $loop): void
    {
        $this->loop = $loop;
        $this->discard();
    }

    /** @param PeerNodeSession $ended Session whose topic and repair obligation are being retired */
    public function retire(PeerNodeSession $ended): void
    {
        if ($this->session === $ended) {
            $this->clear();
        }
    }

    /**
     * Drops one new change. The following change still reaches the reader and exposes the gap.
     * Once a version has been skipped, snapshots stay out of the reader until the gate opens.
     *
     * @param PeerNodeSession $source Exact session that accepted the transport position
     * @param PeerPlacementTopicSession $reader The session's ordinary topic reader
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Numbered publication about to reach the reader
     * @return bool Whether to suppress this publication
     */
    public function suppresses(
        PeerNodeSession $source, PeerPlacementTopicSession $reader, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame,
    ): bool {
        if ($frame->topic !== PeerTopicName::HostedAgents || $this->session !== $source || $this->deadline === null) {
            return false;
        }
        if (($this->clock)() >= $this->deadline) {
            $this->discard();
            return false;
        }
        if ($this->missedVersion === null && $frame instanceof PeerTopicChangeDTO && $frame->version > $reader->copyVersion()) {
            $this->missedVersion = $frame->version;
            return true;
        }
        if ($this->missedVersion !== null && $frame instanceof PeerTopicSnapshotDTO) {
            $this->missedVersion = max($this->missedVersion, $frame->version);
            $this->missedSnapshot = true;
            return true;
        }
        return false;
    }

    /**
     * @param CommandRequestDTO $request Local gate operation, source node and token
     * @return CommandReplyDTO Reader freshness and gate phase, or a refusal
     */
    public function answer(CommandRequestDTO $request): CommandReplyDTO
    {
        $operation = $request->payload[self::FIELD_OPERATION] ?? null;
        $nodeId = $request->payload[ClusterCommandConstants::FIELD_NODE_ID] ?? null;
        $token = $request->payload[self::FIELD_TOKEN] ?? null;
        if (!is_string($nodeId) || $nodeId === '' || !is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return CommandReplyDTO::error($request->correlationId, 'Expected a source node and a valid hosted gate token');
        }
        if ($this->deadline !== null && ($this->clock)() >= $this->deadline) {
            $this->discard();
        }
        $session = ($this->findSession)($nodeId);

        return match ($operation) {
            'arm' => $this->arm($request->correlationId, $session, $token),
            'status' => $this->report($request->correlationId, $session, $token),
            'release', 'cancel' => $this->open($request->correlationId, $session, $token, $operation === 'cancel'),
            default => CommandReplyDTO::error($request->correlationId, 'Expected arm, status, release or cancel'),
        };
    }

    /**
     * @param string $correlationId Local command correlation
     * @param ?PeerNodeSession $session Current source session
     * @param string $token Probe that will own the slot
     * @return CommandReplyDTO Armed slot or a refusal
     */
    private function arm(string $correlationId, ?PeerNodeSession $session, string $token): CommandReplyDTO
    {
        if ($this->loop === null || $session?->placementTopic(PeerTopicName::HostedAgents) === null) {
            return CommandReplyDTO::error($correlationId, 'The hosted gate needs an active peer loop and hosted reader');
        }
        if ($this->deadline !== null) {
            return CommandReplyDTO::error($correlationId, 'The hosted gate is occupied');
        }

        $deadline = ($this->clock)() + self::ARM_TIMEOUT_SECONDS;
        $timer = $this->loop->createTimer($this->discard(...));
        try {
            $timer->armAt($deadline);
        } catch (EventLoopException $failure) {
            $timer->close();
            return CommandReplyDTO::error($correlationId, $failure->getMessage());
        }
        $this->session = $session;
        $this->token = $token;
        $this->released = false;
        $this->deadline = $deadline;
        $this->timer = $timer;
        return $this->report($correlationId, $session, $token);
    }

    /**
     * @param string $correlationId Local command correlation
     * @param ?PeerNodeSession $session Current source session
     * @param string $token Probe whose slot is being inspected
     * @return CommandReplyDTO Phase and actual reader freshness
     */
    private function report(string $correlationId, ?PeerNodeSession $session, string $token): CommandReplyDTO
    {
        $owned = $session !== null && $session === $this->session;
        if ($owned && $token !== $this->token) {
            return CommandReplyDTO::error($correlationId, 'The hosted gate belongs to another token');
        }

        $fresh = $session?->placementTopic(PeerTopicName::HostedAgents)?->freshPicture() !== null;
        $phase = match (true) {
            !$owned => 'idle',
            $this->released => 'released',
            $this->missedVersion !== null && !$fresh => 'held',
            default => 'armed',
        };
        return CommandReplyDTO::ok($correlationId, [
            self::FIELD_PHASE => $phase,
            ClusterCommandConstants::FIELD_NODE_ID => $session?->nodeId,
            self::FIELD_TOKEN => $owned ? $this->token : null,
            ClusterCommandConstants::FIELD_SESSION_ID => $session?->id,
            self::FIELD_REMOTE_START => $session?->remoteStart,
            self::FIELD_FRESH => $fresh,
        ]);
    }

    /**
     * @param string $correlationId Local command correlation
     * @param ?PeerNodeSession $session Current source session
     * @param string $token Probe whose slot is opening
     * @param bool $cancel Whether to discard the slot instead of retaining release status
     * @return CommandReplyDTO Open phase or a refusal
     */
    private function open(string $correlationId, ?PeerNodeSession $session, string $token, bool $cancel): CommandReplyDTO
    {
        if ($cancel && $this->session === null) {
            return $this->report($correlationId, $session, $token);
        }
        if ($session === null || $session !== $this->session || $token !== $this->token) {
            return CommandReplyDTO::error($correlationId, 'No hosted gate on this session for this token');
        }

        if ($cancel) {
            $this->discard();
        } else {
            $this->released = true;
            $this->resumeReader();
        }
        return $this->report($correlationId, $session, $token);
    }

    /** Forgets the slot after opening recovery for any skipped publications. */
    private function discard(): void
    {
        try {
            $this->resumeReader();
        } finally {
            $this->clear();
        }
    }

    /** Reopens the ordinary request path with the floor from this slot's missed publications. */
    private function resumeReader(): void
    {
        $version = $this->missedVersion;
        $snapshot = $this->missedSnapshot;
        $this->clearHold();
        if ($version !== null) {
            $this->session?->placementTopic(PeerTopicName::HostedAgents)?->recoverMissedPublication($version, $snapshot);
        }
    }

    private function clear(): void
    {
        $this->clearHold();
        $this->session = null;
        $this->token = null;
        $this->released = false;
    }

    private function clearHold(): void
    {
        $this->timer?->close();
        $this->timer = null;
        $this->deadline = null;
        $this->missedVersion = null;
        $this->missedSnapshot = false;
    }
}
