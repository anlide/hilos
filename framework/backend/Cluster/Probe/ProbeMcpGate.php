<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Closure;
use Exception;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\Exception\McpDeclarationException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpOperationReplyStatus;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/** One outgoing application Site MCP read reply held by the local peer server on a cluster stand. */
final class ProbeMcpGate
{
    public const string ARM = 'arm';
    public const string STATUS = 'status';
    public const string RELEASE = 'release';
    public const string CANCEL = 'cancel';

    public const string FIELD_OPERATION = 'operation';
    public const string FIELD_TOKEN = 'token';
    public const string FIELD_TARGET = 'target';
    public const string FIELD_PHASE = 'phase';
    public const string FIELD_CALL_ID = 'callId';

    public const string PHASE_ARMED = 'armed';
    public const string PHASE_HELD = 'held';
    public const string PHASE_RELEASED = 'released';
    public const string PHASE_CANCELED = 'canceled';

    /** Same token grammar as the signal gate. */
    private const string TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    /** Starting at arm leaves time to deliver the reply within Site's 30-second call budget. */
    private const int ARM_TIMEOUT_SECONDS = 20;

    private ?EventLoop $loop = null;
    private ?EventLoopTimer $timer = null;
    private ?float $deadline = null;
    private ?McpOperationDefinition $target = null;

    /** @var ?array{phase: string, token: string, nodeId?: string, callId?: string} Local command evidence */
    private ?array $evidence = null;

    /** @var ?Closure(Closure(?string, int): void): ?string The held send's original admission */
    private ?Closure $resume = null;

    /** @var ?Closure(PeerRequestOutcome): void Outcome owed while the send is outside transport */
    private ?Closure $onOutcome = null;

    /** @var Closure(): float Monotonic time in seconds */
    private readonly Closure $clock;

    /** @param ?Closure(): float $clock Monotonic clock override for deterministic tests */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Clears the slot and its evidence and reports any held reply as NotDelivered during rebinding or detach.
     *
     * @param ?EventLoop $loop Current peer loop, or null on detach or shutdown
     */
    public function bind(?EventLoop $loop): void
    {
        $onOutcome = $this->onOutcome;
        $this->clearActive();
        $this->evidence = null;
        $this->loop = $loop;
        $this->finishUnsent($onOutcome);
    }

    /**
     * @param PeerSignalDTO $frame Request about to enter the peer transport
     * @return ?McpOperationReplySignalData Matching reply if the armed slot is still empty
     */
    public function matchingReply(PeerSignalDTO $frame): ?McpOperationReplySignalData
    {
        if ($this->target === null || $this->resume !== null || $frame->placementRecoveryRelay
            || $frame->agentType !== HilosAgentType::HILOS_SITE_MCP || $frame->agentIndex !== null
            || ($this->clock)() >= $this->deadline) {
            return null;
        }

        $signal = $frame->signal;
        if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_SITE_MCP_REPLY
            || $signal->signalSource->getSource() !== SignalSource::AGENT
            || $signal->signalSource->getType() !== $this->target->agentType
            || $signal->signalSource->getIndex() !== null || !PeerRequestWire::confirmsSignal($signal)
            || !$signal->data instanceof AgentSignalData || !$signal->data->data instanceof McpOperationReplySignalData) {
            return null;
        }

        $reply = $signal->data->data;
        return $reply->status === McpOperationReplyStatus::OK && $reply->operation === $this->target->name ? $reply : null;
    }

    /**
     * @param string $nodeId Original request destination
     * @param string $callId Site's correlation id from the matched reply
     * @param Closure(Closure(?string, int): void): ?string $resume Original request admission
     * @param Closure(PeerRequestOutcome): void $onOutcome Original outcome callback
     */
    public function hold(string $nodeId, string $callId, Closure $resume, Closure $onOutcome): void
    {
        $this->evidence[self::FIELD_PHASE] = self::PHASE_HELD;
        $this->evidence[CommandConstants::FIELD_NODE_ID] = $nodeId;
        $this->evidence[self::FIELD_CALL_ID] = $callId;
        $this->resume = $resume;
        $this->onOutcome = $onOutcome;
    }

    /**
     * Handles the slot command. Release, cancel, and expiry continue any held reply through its original admission.
     *
     * @param CommandRequestDTO $request Local gate command
     * @return CommandReplyDTO Phase and its correlation facts, or a refusal
     * @throws RandomException When transport cannot obtain entropy while resuming a reply on release, cancel, or expiry
     */
    public function answer(CommandRequestDTO $request): CommandReplyDTO
    {
        $operation = $request->payload[self::FIELD_OPERATION] ?? null;
        $token = $request->payload[self::FIELD_TOKEN] ?? null;
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return CommandReplyDTO::error($request->correlationId, 'Invalid probe MCP token');
        }
        if ($this->deadline !== null && ($this->clock)() >= $this->deadline) {
            $this->expire();
        }
        if ($operation === self::ARM) {
            return $this->arm($request->correlationId, $token, $request->payload[self::FIELD_TARGET] ?? null);
        }
        if (($this->evidence[self::FIELD_TOKEN] ?? null) !== $token) {
            return CommandReplyDTO::error($request->correlationId, 'No probe MCP gate slot for this token');
        }

        return match ($operation) {
            self::STATUS => CommandReplyDTO::ok($request->correlationId, $this->evidence),
            self::RELEASE => $this->resume === null
                ? CommandReplyDTO::error($request->correlationId, 'No held probe MCP reply for this token')
                : $this->finishCommand($request->correlationId, self::PHASE_RELEASED),
            self::CANCEL => $this->finishCommand($request->correlationId, self::PHASE_CANCELED),
            default => CommandReplyDTO::error($request->correlationId, 'Expected arm, status, release or cancel'),
        };
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $token Owner of the new slot
     * @param mixed $name Target operation name from the command
     * @return CommandReplyDTO Armed slot or a refusal
     */
    private function arm(string $correlationId, string $token, mixed $name): CommandReplyDTO
    {
        if ($this->loop === null) {
            return CommandReplyDTO::error($correlationId, 'The probe MCP gate has no active peer loop');
        }
        if ($this->target !== null) {
            return CommandReplyDTO::error($correlationId, 'The probe MCP gate is occupied');
        }

        try {
            $target = is_string($name) ? Hilos::mcpOperations()->find($name) : null;
        } catch (McpDeclarationException $failure) {
            return CommandReplyDTO::error($correlationId, $failure->getMessage());
        }
        if ($target?->level !== McpLevel::READ || $target->isService() || !$target->isOfferedAt(McpAddress::SITE)) {
            return CommandReplyDTO::error($correlationId, 'Expected a declared application Site MCP read operation');
        }

        $deadline = ($this->clock)() + self::ARM_TIMEOUT_SECONDS;
        $timer = $this->loop->createTimer($this->expire(...));
        try {
            $timer->armAt($deadline);
        } catch (EventLoopException $failure) {
            $timer->close();
            return CommandReplyDTO::error($correlationId, $failure->getMessage());
        }
        $this->target = $target;
        $this->timer = $timer;
        $this->deadline = $deadline;
        $this->evidence = [self::FIELD_PHASE => self::PHASE_ARMED, self::FIELD_TOKEN => $token];

        return CommandReplyDTO::ok($correlationId, $this->evidence);
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $phase Terminal phase requested by the caller
     * @return CommandReplyDTO Terminal phase or a transport failure
     * @throws RandomException When transport cannot obtain entropy while resuming a reply on release or cancel
     */
    private function finishCommand(string $correlationId, string $phase): CommandReplyDTO
    {
        $failure = $this->finish($phase);
        return $failure === null
            ? CommandReplyDTO::ok($correlationId, $this->evidence)
            : CommandReplyDTO::error($correlationId, $failure);
    }

    /**
     * Lets any captured reply continue at the end of the watchdog window.
     *
     * @throws RandomException When transport cannot obtain entropy while resuming a reply on expiry
     */
    private function expire(): void
    {
        $failure = $this->finish(self::PHASE_CANCELED);
        if ($failure !== null) {
            Logger::warning($failure);
        }
    }

    /**
     * Ends the hold before admitting the original send so it can only be admitted once.
     *
     * @param string $phase Terminal phase to retain for status
     * @return ?string Admission failure, or null once the hold ended normally
     * @throws RandomException When transport cannot obtain entropy during the original admission
     */
    private function finish(string $phase): ?string
    {
        $resume = $this->resume;
        $onOutcome = $this->onOutcome;
        $this->clearActive();
        $this->evidence[self::FIELD_PHASE] = $phase;
        if ($phase === self::PHASE_CANCELED) {
            unset($this->evidence[CommandConstants::FIELD_NODE_ID], $this->evidence[self::FIELD_CALL_ID]);
        }
        if ($resume === null) {
            return null;
        }

        $opened = false;
        try {
            $resume(static function (?string $sessionId, int $requestId) use (&$opened): void {
                $opened = true;
            });
        } catch (Throwable $failure) {
            // Once opened, the transport owns the outcome, even when no session was selected.
            if ($opened) {
                throw $failure;
            }
            $this->evidence = null;
            $this->finishUnsent($onOutcome);
            if ($failure instanceof RandomException || !$failure instanceof Exception) {
                throw $failure;
            }
            return "Could not release probe MCP reply: {$failure->getMessage()}";
        }
        return null;
    }

    /** @param ?Closure(PeerRequestOutcome): void $onOutcome Callback of a send that never reached transport */
    private function finishUnsent(?Closure $onOutcome): void
    {
        try {
            $onOutcome?->__invoke(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        } catch (Throwable $failure) {
            Logger::warning("Probe MCP outcome handler failed: {$failure->getMessage()}");
        }
    }

    /** Closing the timer invalidates queued timer work and releases its callback before the next arm. */
    private function clearActive(): void
    {
        $this->timer?->close();
        $this->timer = null;
        $this->deadline = null;
        $this->target = null;
        $this->resume = null;
        $this->onOutcome = null;
    }
}
