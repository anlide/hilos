<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;

/** The receiving master's single timer for held requests and confirmed signals still waiting for handoff. */
final class PeerSignalDeadlines
{
    private const int WAITS_PER_PORTION = 64;

    private SignalHoldIndex $deadlines;
    /** @var array<int, array<int, PeerRequestReply>> Exact replies grouped by their wire deadline */
    private array $waiting = [];
    private ?EventLoopTimer $timer = null;
    private ?ReadyWork $ready = null;
    private ?int $armedAt = null;
    private ?PeerRequestReply $unarmed = null;
    private bool $updating = false;

    /** @param Closure(): int $nowMs Recipient's UTC request clock */
    public function __construct(private readonly Closure $nowMs)
    {
        $this->deadlines = new SignalHoldIndex();
    }

    /** @param ?EventLoop $loop Master's native loop, absent during detach */
    public function bind(?EventLoop $loop): void
    {
        $this->timer?->close();
        $this->ready?->close();
        $this->armedAt = null;
        $this->unarmed = null;
        $this->ready = $loop?->createReadyWork($this->advance(...));
        $this->timer = $loop?->createTimer(function (): void {
            $this->armedAt = null;
            $this->advance();
        });
        $this->armNext();
    }

    /** Drop the retiring receiver's indexes. Remaining local owners can still check their wire deadline. */
    public function retire(): void
    {
        $this->bind(null);
        $this->waiting = [];
        $this->deadlines = new SignalHoldIndex();
    }

    /** @param PeerRequestReply $reply Request before dispatch or confirmed signal before its first local delivery step */
    public function add(PeerRequestReply $reply): void
    {
        $at = $reply->signalDeadlineAtMs;
        $this->deadlines->add($at);
        $this->waiting[$at][spl_object_id($reply)] = $reply;
        $this->armNext();
    }

    /**
     * @param int $at UTC deadline from the request envelope
     * @return bool Whether the recipient's clock has reached the deadline
     */
    public function isDue(int $at): bool
    {
        return ($this->nowMs)() >= $at;
    }

    /** @param PeerRequestReply $reply Signal whose first byte, relay admission or terminal outcome ended the wait */
    public function remove(PeerRequestReply $reply): void
    {
        $at = $reply->signalDeadlineAtMs;
        $id = spl_object_id($reply);
        if (($this->waiting[$at][$id] ?? null) !== $reply) {
            return;
        }
        unset($this->waiting[$at][$id]);
        if ($this->waiting[$at] === []) {
            unset($this->waiting[$at]);
            $this->deadlines->remove($at);
        }
        if ($this->unarmed === $reply) {
            $this->unarmed = null;
        }
        $this->armNext();
    }

    /**
     * @param PeerRequestReply $reply Exact waiting signal at the effect or native timer boundary
     * @return ?DeliveryOutcome Pre-write terminal, absent while this wait may continue
     */
    public function terminal(PeerRequestReply $reply): ?DeliveryOutcome
    {
        if ($this->isDue($reply->signalDeadlineAtMs)) {
            return DeliveryOutcome::Expired;
        }
        return $this->unarmed === $reply ? DeliveryOutcome::Refused : null;
    }

    /** Bind only the nearest distinct deadline. A failed arm gives that waiting request a finite refusal. */
    private function armNext(): void
    {
        if ($this->timer === null || $this->updating || $this->unarmed !== null) {
            return;
        }
        $at = $this->deadlines->successor(null);
        if ($at === $this->armedAt) {
            return;
        }
        $remaining = $at === null ? null : $at - ($this->nowMs)();
        $when = null;
        if ($remaining > 0) {
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $when = $now + $remaining / TimeConstants::MS_PER_SECOND;
        }
        $timer = $this->timer;
        $first = $at === null ? null : key($this->waiting[$at]);
        $reply = $first === null ? null : $this->waiting[$at][$first];
        $this->updating = true;
        try {
            $timer->armAt($when);
            if ($timer === $this->timer) {
                $this->armedAt = $when === null ? null : $at;
            }
        } catch (EventLoopException $failure) {
            Logger::warning("Could not arm the incoming peer signal deadline: {$failure->getMessage()}");
            if ($timer === $this->timer) {
                $this->armedAt = null;
                if ($reply !== null && ($this->waiting[$at][$first] ?? null) === $reply) {
                    $this->unarmed = $reply;
                }
            }
        } finally {
            $this->updating = false;
        }
        if ($this->deadlines->successor(null) !== $this->armedAt) {
            $this->ready?->markReady();
        }
    }

    /** Consume a bounded number of exact waits, re-reading the head after each withdrawal. */
    private function advance(): void
    {
        $generation = $this->ready;
        $this->updating = true;
        try {
            for ($step = 0; $step < self::WAITS_PER_PORTION && $this->ready === $generation; ++$step) {
                $at = $this->deadlines->successor(null);
                if ($at === null) {
                    break;
                }
                $reply = $this->unarmed ?? $this->waiting[$at][key($this->waiting[$at])];
                if (!$reply->withdrawSignalIfDue()) {
                    break;
                }
            }
        } finally {
            $this->updating = false;
            $this->armNext();
        }
    }
}
