<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Closure;
use Exception;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/** One local probe hold or its release evidence, owned by the sending peer server. */
final class ProbeSignalGate
{
    public const string FIELD_OPERATION = 'operation';

    private const string FIELD_PHASE = 'phase';
    private const string FIELD_ACCEPTED = 'accepted';
    private const string PHASE_RELEASED = 'released';
    private const string ARM = 'arm';
    private const string STATUS = 'status';
    private const string RELEASE = 'release';
    private const string CANCEL = 'cancel';

    /** Covers the harness cutting an island between hold and release: on a loaded box that cut took up to 59 s. */
    private const int ARM_TIMEOUT_SECONDS = 120;

    /** Same token grammar as {@see ProbePingSignalData}; the gate has no index or hold time. */
    private const string TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    /** @var Closure(): float Monotonic time in seconds */
    private readonly Closure $clock;

    private ?EventLoop $loop = null;
    private ?EventLoopTimer $timer = null;
    private ?float $deadline = null;
    private ?string $armedToken = null;
    private ?PeerSignalDTO $held = null;

    private int $generation = 0;

    /**
     * The retained local status reply contains only scalar evidence.
     *
     * @var ?array{phase: string, token: string, nodeId: string, sendId: int, sessionId: ?string,
     *     requestId: int, accepted?: bool, outcome?: string, reason?: ?string}
     */
    private ?array $released = null;

    /** @var ?Closure(Closure(?string, int): void, Closure(PeerRequestOutcome, bool): void): ?string Ordinary peer request continuation */
    private ?Closure $resume = null;

    /** @var ?Closure(PeerRequestOutcome): void Ordinary reply to the sending worker */
    private ?Closure $onOutcome = null;

    /** @param ?Closure(): float $clock Monotonic clock override for deterministic tests */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /** @param ?EventLoop $loop The master's current loop, or null when detaching or stopping */
    public function bind(?EventLoop $loop): void
    {
        $this->discard();
        $this->loop = $loop;
    }

    /**
     * @param PeerSignalDTO $frame Confirmed request about to enter the peer transport
     * @return bool Whether the one armed slot is waiting for this exact probe
     */
    public function matches(PeerSignalDTO $frame): bool
    {
        if ($this->armedToken === null || $this->held !== null || $frame->placementRecoveryRelay
            || $frame->agentType !== HilosAgentType::HILOS_PROBE_ADDRESSEE || ($this->clock)() >= $this->deadline) {
            return false;
        }

        $signal = $frame->signal;
        return $signal->signalName->getName() === HilosSignalConstants::HILOS_PROBE_PING
            && PeerRequestWire::confirmsSignal($signal)
            && $signal->signalSource->getSource() === SignalSource::AGENT
            && $signal->signalSource->getType() === HilosAgentType::HILOS_PROBE_SENDER
            && $signal->signalSource->getIndex() === null
            && $signal->localSend?->hasOrigin() === true
            && $signal->data instanceof AgentSignalData
            && $signal->data->data instanceof ProbePingSignalData
            && $signal->data->data->holdMs === 0
            && $signal->data->data->token === $this->armedToken;
    }

    /**
     * @param PeerSignalDTO $frame Matching resolved attempt checked in this same master turn
     * @param Closure(Closure(?string, int): void, Closure(PeerRequestOutcome, bool): void): ?string $resume Observed request continuation
     * @param Closure(PeerRequestOutcome): void $onOutcome Original outcome callback
     */
    public function hold(PeerSignalDTO $frame, Closure $resume, Closure $onOutcome): void
    {
        $this->held = $frame;
        $this->resume = $resume;
        $this->onOutcome = $onOutcome;
    }

    /**
     * @param CommandRequestDTO $request Local gate operation and token
     * @return CommandReplyDTO Phase and its correlation facts, or a refusal
     * @throws RandomException When the transport cannot obtain entropy while releasing the held request
     */
    public function answer(CommandRequestDTO $request): CommandReplyDTO
    {
        $operation = $request->payload[self::FIELD_OPERATION] ?? null;
        $token = $request->payload[ProbePingSignalData::token] ?? null;
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return CommandReplyDTO::error($request->correlationId, 'Invalid probe ping token');
        }

        if ($this->deadline !== null && ($this->clock)() >= $this->deadline) {
            $this->discard();
        }

        return match ($operation) {
            self::ARM => $this->arm($request->correlationId, $token),
            self::STATUS => $this->report($request->correlationId, $token),
            self::RELEASE => $this->release($request->correlationId, $token),
            self::CANCEL => $this->cancel($request->correlationId, $token),
            default => CommandReplyDTO::error($request->correlationId, 'Expected arm, status, release or cancel'),
        };
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $token Probe to hold
     * @return CommandReplyDTO Armed slot or a refusal
     */
    private function arm(string $correlationId, string $token): CommandReplyDTO
    {
        if ($this->loop === null) {
            return CommandReplyDTO::error($correlationId, 'The probe signal gate has no active peer loop');
        }
        if ($this->armedToken !== null) {
            return CommandReplyDTO::error($correlationId, 'The probe signal gate is occupied');
        }

        $deadline = ($this->clock)() + self::ARM_TIMEOUT_SECONDS;
        $timer = $this->loop->createTimer($this->discard(...));
        try {
            $timer->armAt($deadline);
        } catch (EventLoopException $failure) {
            $timer->close();
            return CommandReplyDTO::error($correlationId, $failure->getMessage());
        }
        ++$this->generation;
        $this->released = null;
        $this->deadline = $deadline;
        $this->timer = $timer;
        $this->armedToken = $token;

        return CommandReplyDTO::ok($correlationId, [self::FIELD_PHASE => 'armed', ProbePingSignalData::token => $token]);
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $token Probe whose slot is being inspected
     * @return CommandReplyDTO Phase and any retained release evidence for this token, or a refusal
     */
    private function report(string $correlationId, string $token): CommandReplyDTO
    {
        if (($this->released[ProbePingSignalData::token] ?? null) === $token) {
            return CommandReplyDTO::ok($correlationId, $this->released);
        }
        if ($this->armedToken !== $token) {
            return CommandReplyDTO::error($correlationId, 'No probe signal gate slot for this token');
        }
        if ($this->held === null) {
            return CommandReplyDTO::ok($correlationId, [self::FIELD_PHASE => 'armed', ProbePingSignalData::token => $token]);
        }

        return CommandReplyDTO::ok($correlationId, [
            self::FIELD_PHASE => 'held',
            ProbePingSignalData::token => $token,
            CommandConstants::FIELD_NODE_ID => $this->held->targetNodeId,
            WorkerAgentMessageDTO::SEND_ID => $this->held->signal->localSend->sendId,
        ]);
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $token Probe whose request is being released
     * @return CommandReplyDTO Released attempt with its actual session, or a refusal
     * @throws RandomException When the transport cannot obtain entropy while releasing the held request
     */
    private function release(string $correlationId, string $token): CommandReplyDTO
    {
        if ($this->armedToken !== $token || $this->held === null) {
            return CommandReplyDTO::error($correlationId, 'No held probe signal for this token');
        }

        $nodeId = $this->held->targetNodeId;
        $sendId = $this->held->signal->localSend->sendId;
        $generation = $this->generation;
        $resume = $this->resume;
        $onOutcome = $this->onOutcome;
        $this->clear();

        $opened = false;
        try {
            $sessionId = $resume(
                function (?string $sessionId, int $requestId) use (&$opened, $generation, $token, $nodeId, $sendId): void {
                    $opened = true;
                    if ($this->generation === $generation) {
                        $this->released = [
                            self::FIELD_PHASE => self::PHASE_RELEASED,
                            ProbePingSignalData::token => $token,
                            CommandConstants::FIELD_NODE_ID => $nodeId,
                            WorkerAgentMessageDTO::SEND_ID => $sendId,
                            ClusterCommandConstants::FIELD_SESSION_ID => $sessionId,
                            PeerRequestWire::FIELD_REQUEST_ID => $requestId,
                        ];
                    }
                },
                function (PeerRequestOutcome $result, bool $accepted) use ($generation): void {
                    if ($this->generation === $generation && $this->released !== null) {
                        $this->released[self::FIELD_PHASE] = 'settled';
                        $this->released[self::FIELD_ACCEPTED] = $accepted;
                        $this->released[PeerRequestOutcomeDTO::FIELD_OUTCOME] = $result->outcome->value;
                        $this->released[PeerRequestOutcomeDTO::FIELD_REASON] = $result->reason?->value;
                    }
                },
            );
        } catch (Throwable $failure) {
            // Opening transfers the outcome to the transport, including when there was no session.
            if ($opened) {
                throw $failure;
            }
            $this->finishUnsent($onOutcome);
            if ($failure instanceof RandomException || !$failure instanceof Exception) {
                throw $failure;
            }
            return CommandReplyDTO::error($correlationId, "Could not release probe signal: {$failure->getMessage()}");
        }

        return CommandReplyDTO::ok($correlationId, [
            self::FIELD_PHASE => self::PHASE_RELEASED,
            ProbePingSignalData::token => $token,
            CommandConstants::FIELD_NODE_ID => $nodeId,
            WorkerAgentMessageDTO::SEND_ID => $sendId,
            ClusterCommandConstants::FIELD_SESSION_ID => $sessionId,
        ]);
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $token Probe whose slot is being canceled
     * @return CommandReplyDTO Canceled phase, or a refusal when a different token owns the slot
     */
    private function cancel(string $correlationId, string $token): CommandReplyDTO
    {
        $owner = $this->armedToken ?? $this->released[ProbePingSignalData::token] ?? null;
        if ($owner !== null && $owner !== $token) {
            return CommandReplyDTO::error($correlationId, 'The probe signal gate belongs to another token');
        }

        $this->discard();
        return CommandReplyDTO::ok($correlationId, [self::FIELD_PHASE => 'canceled', ProbePingSignalData::token => $token]);
    }

    /** Retires the slot and finishes a still-held probe through its original callback. */
    private function discard(): void
    {
        $onOutcome = $this->onOutcome;
        $this->clear();
        $this->released = null;
        ++$this->generation;
        $this->finishUnsent($onOutcome);
    }

    /** @param ?Closure(PeerRequestOutcome): void $onOutcome Original outcome for a probe still outside the transport */
    private function finishUnsent(?Closure $onOutcome): void
    {
        if ($onOutcome !== null) {
            try {
                $onOutcome(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            } catch (Throwable $failure) {
                Logger::warning("Probe signal outcome handler failed: {$failure->getMessage()}");
            }
        }
    }

    /** Releases the active timer and every reference to the held attempt. */
    private function clear(): void
    {
        $this->timer?->close();
        $this->timer = null;
        $this->deadline = null;
        $this->armedToken = null;
        $this->held = null;
        $this->resume = null;
        $this->onOutcome = null;
    }
}
