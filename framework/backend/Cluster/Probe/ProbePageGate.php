<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;

/** One test slot on the browser's master, bound to an exact tab and logical peer session. */
final class ProbePageGate
{
    public const string FIELD_OPERATION = 'operation';
    public const string FIELD_TOKEN = 'token';
    public const string FIELD_SESSION_TOKEN_HASH = 'sessionTokenHash';
    public const string FIELD_PAGE = 'page';
    public const string FIELD_KIND = 'kind';
    public const string FIELD_PHASE = 'phase';
    public const string FIELD_DELIVERY_ID = 'deliveryId';

    public const string ARM = 'arm';
    public const string STATUS = 'status';
    public const string RELEASE = 'release';
    public const string CANCEL = 'cancel';

    public const string PHASE_ARMED = 'armed';
    public const string PHASE_HELD = 'held';
    public const string PHASE_RELEASED = 'released';
    public const string PHASE_RETIRED = 'retired';
    public const string PHASE_EXPIRED = 'expired';
    public const string PHASE_CANCELED = 'canceled';

    private const string TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';
    private const string SESSION_HASH_PATTERN = '/\A[0-9a-f]{64}\z/';
    private const int ARM_FIELDS = 6;
    private const int CONTROL_FIELDS = 2;
    private const int ARM_TIMEOUT_SECONDS = 120;
    private const string RELEASE_REFUSED = 'The peer refused the page attempt before accepting it';

    /** @var Closure(): float Monotonic time in seconds */
    private readonly Closure $clock;

    private ?EventLoop $loop = null;
    private ?EventLoopTimer $timer = null;
    private ?float $deadline = null;
    private int $generation = 0;
    private ?BrowserDeliveryTarget $target = null;
    private ?PeerNodeSession $session = null;
    private ?PendingPageIndex $pages = null;
    private ?int $sourceId = null;

    /** @var ?Closure(): bool The exact tab still belongs to the selected browser session */
    private ?Closure $sessionGuard = null;

    /** @var ?Closure(): bool The original page attempt still owns its delivery */
    private ?Closure $current = null;

    /** @var ?Closure(): ProbePageReleaseOutcome Ordinary send of the original attempt */
    private ?Closure $resume = null;

    /** @var ?array<string, string> Scalar report for the active slot or its most recent completion */
    private ?array $report = null;

    /** Owner of a completed release that received a command-channel refusal. */
    private ?string $refusedToken = null;

    /**
     * @param Closure(string): ?BrowserDeliveryTarget $findTarget Exact tab for an unambiguous browser session
     * @param Closure(string): ?PeerNodeSession $findSession Live logical session of a remote node
     * @param ?Closure(): float $clock Monotonic clock override for deterministic tests
     */
    public function __construct(
        private readonly Closure $findTarget,
        private readonly Closure $findSession,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /** @param ?EventLoop $loop Master's peer loop, or null on detach or shutdown */
    public function bind(?EventLoop $loop): void
    {
        $this->clearSlot();
        $this->report = null;
        $this->refusedToken = null;
        $this->loop = $loop;
    }

    /** @param BrowserDeliveryTarget $target Exact tab address that ended */
    public function retireTarget(BrowserDeliveryTarget $target): void
    {
        if ($this->target === $target) {
            $this->finish(self::PHASE_RETIRED, sendHeld: false);
        }
    }

    /** @param PeerNodeSession $session Exact logical peer session that ended */
    public function retireSession(PeerNodeSession $session): void
    {
        if ($this->session === $session) {
            $this->finish(self::PHASE_RETIRED, sendHeld: false);
        }
    }

    /**
     * @param PendingPageIndex $pages Ledger of the retiring attempt
     * @param ?int $sourceId Exact retired source, or null after immediate invalidation of a ledger scope
     */
    public function retireSource(PendingPageIndex $pages, ?int $sourceId = null): void
    {
        $held = $this->sourceId;
        if ($this->pages === $pages && $held !== null
            && ($sourceId === $held || ($sourceId === null && $pages->candidate($held) === null))) {
            $this->finish(self::PHASE_RETIRED, sendHeld: false);
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Exact tab accepting a later update
     * @param string $page Page of the accepted update
     * @return ?int Original source while the held update still owns its send
     */
    public function heldUpdateSource(BrowserDeliveryTarget $target, string $page): ?int
    {
        return $this->target === $target && $this->sourceId !== null
            && $this->report[self::FIELD_KIND] === SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION
            && $this->report[self::FIELD_PAGE] === $page && ($this->sessionGuard)() && ($this->current)()
            ? $this->sourceId : null;
    }

    /**
     * @param BrowserDeliveryTarget $target Exact resolved browser address
     * @param PeerNodeSession $session Exact selected peer session
     * @param string $page Page of the pending attempt
     * @param string $kind Page subscribe or page subscription update
     * @return bool Whether to prepare a continuation for this armed address
     */
    public function matches(BrowserDeliveryTarget $target, PeerNodeSession $session, string $page, string $kind): bool
    {
        return $this->target === $target && $this->session === $session
            && $this->report[self::FIELD_PHASE] === self::PHASE_ARMED
            && $this->report[self::FIELD_PAGE] === $page && $this->report[self::FIELD_KIND] === $kind;
    }

    /**
     * @param BrowserDeliveryTarget $target Exact resolved browser address
     * @param PeerNodeSession $session Exact selected peer session
     * @param string $page Page of the pending attempt
     * @param string $kind Page subscribe or page subscription update
     * @param string $deliveryNumber Socket sequence of the original attempt
     * @param PendingPageIndex $pages Ledger of the captured attempt
     * @param int $sourceId Original selected-address generation in the ledger
     * @param Closure(): bool $current Whether the pending delivery still owns this attempt
     * @param Closure(): ProbePageReleaseOutcome $resume Ordinary send of this attempt to its selected peer
     * @return bool Whether the caller must leave the send parked in this slot
     */
    public function captures(
        BrowserDeliveryTarget $target,
        PeerNodeSession $session,
        string $page,
        string $kind,
        string $deliveryNumber,
        PendingPageIndex $pages,
        int $sourceId,
        Closure $current,
        Closure $resume,
    ): bool {
        if (!$this->matches($target, $session, $page, $kind)) {
            return false;
        }
        $phase = $this->duePhase();
        if ($phase !== null) {
            $this->finish($phase, sendHeld: $phase === self::PHASE_EXPIRED);
            return false;
        }
        if (!$current()) {
            return false;
        }
        $this->report[self::FIELD_PHASE] = self::PHASE_HELD;
        $this->report[self::FIELD_DELIVERY_ID] = $deliveryNumber;
        $this->pages = $pages;
        $this->sourceId = $sourceId;
        $this->current = $current;
        $this->resume = $resume;
        return true;
    }

    /**
     * @param CommandRequestDTO $request Local command with the operation and its arguments
     * @return CommandReplyDTO Phase for the caller's token or a refusal
     */
    public function answer(CommandRequestDTO $request): CommandReplyDTO
    {
        $payload = $request->payload;
        $operation = $payload[self::FIELD_OPERATION] ?? null;
        $token = $payload[self::FIELD_TOKEN] ?? null;
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return CommandReplyDTO::error($request->correlationId, 'Expected a valid page gate token');
        }
        if ($operation === self::ARM) {
            return $this->arm($request, $token);
        }
        if (count($payload) !== self::CONTROL_FIELDS || !in_array($operation, [self::STATUS, self::RELEASE, self::CANCEL], true)) {
            return CommandReplyDTO::error($request->correlationId, 'Expected status, release or cancel and a token');
        }
        if ($this->loop === null) {
            return CommandReplyDTO::error($request->correlationId, 'The page gate needs an active peer loop');
        }
        if ($token === $this->refusedToken) {
            if ($operation === self::CANCEL) {
                $this->refusedToken = null;
                return $this->canceled($request->correlationId, $token);
            }
            return CommandReplyDTO::error($request->correlationId, self::RELEASE_REFUSED);
        }
        if ($this->report === null || $token !== $this->report[self::FIELD_TOKEN]) {
            if ($operation === self::CANCEL && $this->report === null && $this->refusedToken === null) {
                return $this->canceled($request->correlationId, $token);
            }
            return CommandReplyDTO::error($request->correlationId, 'No page gate for this token');
        }

        $phase = $this->duePhase();
        if ($operation === self::CANCEL) {
            $this->finish(self::PHASE_CANCELED, sendHeld: $phase !== self::PHASE_RETIRED);
            return $this->canceled($request->correlationId, $token);
        }
        if ($phase !== null) {
            return CommandReplyDTO::ok($request->correlationId, $this->finish($phase, sendHeld: $phase === self::PHASE_EXPIRED));
        }
        if ($operation === self::RELEASE) {
            if ($this->report[self::FIELD_PHASE] === self::PHASE_ARMED) {
                return CommandReplyDTO::error($request->correlationId, 'The page gate has not captured an attempt');
            }
            if (($resume = $this->resume) !== null) {
                $report = $this->report;
                $this->clearSlot();
                $this->report = null;
                $outcome = $resume();
                if ($outcome === ProbePageReleaseOutcome::Refused) {
                    $this->refusedToken = $token;
                    return CommandReplyDTO::error($request->correlationId, self::RELEASE_REFUSED);
                }
                $report[self::FIELD_PHASE] = $outcome === ProbePageReleaseOutcome::Transferred
                    ? self::PHASE_RELEASED : self::PHASE_RETIRED;
                $this->report = $report;
            }
        }
        return CommandReplyDTO::ok($request->correlationId, $this->report);
    }

    /**
     * @param CommandRequestDTO $request Local arm operation
     * @param string $token Validated owner of the slot
     * @return CommandReplyDTO Armed slot or a refusal
     */
    private function arm(CommandRequestDTO $request, string $token): CommandReplyDTO
    {
        $payload = $request->payload;
        $hash = $payload[self::FIELD_SESSION_TOKEN_HASH] ?? null;
        $page = $payload[self::FIELD_PAGE] ?? null;
        $kind = $payload[self::FIELD_KIND] ?? null;
        $nodeId = $payload[CommandConstants::FIELD_NODE_ID] ?? null;
        if (count($payload) !== self::ARM_FIELDS
            || !is_string($hash) || preg_match(self::SESSION_HASH_PATTERN, $hash) !== 1
            || !is_string($page) || $page === ''
            || !in_array($kind, [SignalTypeConstants::PAGE_SUBSCRIBE, SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION], true)
            || !is_string($nodeId) || $nodeId === '') {
            return CommandReplyDTO::error($request->correlationId, 'Expected a session hash, page, page attempt kind and remote node');
        }
        if ($this->loop === null) {
            return CommandReplyDTO::error($request->correlationId, 'The page gate needs an active peer loop');
        }
        if ($this->target !== null) {
            return CommandReplyDTO::error($request->correlationId, 'The page gate is occupied');
        }
        $target = ($this->findTarget)($hash);
        $guard = $target?->sessionGuard($hash);
        if ($guard === null || !$guard()) {
            return CommandReplyDTO::error($request->correlationId, 'Expected exactly one live keyed browser tab for the session');
        }
        $session = ($this->findSession)($nodeId);
        if ($session === null) {
            return CommandReplyDTO::error($request->correlationId, 'The page gate needs a live remote node session');
        }

        $generation = $this->generation + 1;
        $deadline = ($this->clock)() + self::ARM_TIMEOUT_SECONDS;
        $timer = $this->loop->createTimer(function () use ($generation): void {
            if ($this->generation === $generation && $this->deadline !== null) {
                $phase = $this->duePhase(timerFired: true);
                $this->finish($phase, sendHeld: $phase === self::PHASE_EXPIRED);
            }
        });
        try {
            $timer->armAt($deadline);
        } catch (EventLoopException $failure) {
            $timer->close();
            return CommandReplyDTO::error($request->correlationId, $failure->getMessage());
        }

        $this->generation = $generation;
        $this->timer = $timer;
        $this->deadline = $deadline;
        $this->target = $target;
        $this->session = $session;
        $this->sessionGuard = $guard;
        $this->refusedToken = null;
        $this->report = [
            self::FIELD_PHASE => self::PHASE_ARMED,
            self::FIELD_TOKEN => $token,
            self::FIELD_PAGE => $page,
            self::FIELD_KIND => $kind,
            CommandConstants::FIELD_NODE_ID => $session->nodeId,
        ];
        return CommandReplyDTO::ok($request->correlationId, $this->report);
    }

    /**
     * @param bool $timerFired Whether the native deadline has already fired
     * @return ?string Terminal phase if an active slot is stale or overdue
     */
    private function duePhase(bool $timerFired = false): ?string
    {
        if ($this->deadline === null) {
            return null;
        }
        if (!($this->sessionGuard)() || $this->session->session->endReason() !== null
            || ($this->current !== null && !($this->current)())) {
            return self::PHASE_RETIRED;
        }
        return $timerFired || ($this->clock)() >= $this->deadline ? self::PHASE_EXPIRED : null;
    }

    /**
     * Drops ownership before invoking the ordinary continuation, so reentry cannot send twice.
     *
     * @param string $phase Final disposition of the slot
     * @param bool $sendHeld Whether a held continuation should run
     * @return array<string, string> Final report for this command
     */
    private function finish(string $phase, bool $sendHeld): array
    {
        $resume = $this->resume;
        $report = $this->report;
        $report[self::FIELD_PHASE] = $phase;
        $this->clearSlot();
        $this->report = $phase === self::PHASE_CANCELED ? null : $report;
        if ($sendHeld) {
            $resume?->__invoke();
        }
        return $report;
    }

    private function clearSlot(): void
    {
        $this->timer?->close();
        $this->timer = null;
        $this->deadline = null;
        $this->target = null;
        $this->session = null;
        $this->pages = null;
        $this->sourceId = null;
        $this->sessionGuard = null;
        $this->current = null;
        $this->resume = null;
    }

    /**
     * @param string $correlationId Local command correlation
     * @param string $token Probe whose cleanup was requested
     * @return CommandReplyDTO Idempotent cleanup receipt
     */
    private function canceled(string $correlationId, string $token): CommandReplyDTO
    {
        return CommandReplyDTO::ok($correlationId, [self::FIELD_PHASE => self::PHASE_CANCELED, self::FIELD_TOKEN => $token]);
    }
}
