<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Daemon\ActionPageDelivery;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Socket\Client\WebSocketClient;

/** Browser controls and exact return proofs of one open registration. */
final class PageOpeningRecovery
{
    public bool $enqueued = false;

    /** A control for the whole opening has started. */
    public bool $started = false;

    public bool $openingReturned = false;

    /** The first subscribe's publication was retired when its relay control was enqueued. */
    public bool $publicationRetired = false;

    /** Exact accepted request available to new actions after the first control starts. */
    public ?string $pendingActionDeliveryId = null;

    /** Exact NODE UPDATE that earned the queued frame's place. */
    public ?string $queuedNodeUpdateDeliveryId = null;

    /**
     * @var ?Closure(self, WebSocketClient): array{
     *     PageOpeningRecoveryBasis|RelayedPageRecovery|PolicyPageRecoverySource|null, bool, ?Closure(): void
     * } Source, writer wait, and optional readmission after the frame is discarded
     */
    public ?Closure $writerSource = null;

    public ?PolicyPageRecoverySource $policy = null;

    public bool $offeredByPolicy = false;

    private ?RelayedPageRecovery $relay = null;

    private ?RelayedPageRecovery $relayProof = null;

    /** @var array<string, PageOpeningRecoveryBasis> Live authority with the latest address per source node */
    private array $ready = [];

    /** @var array<string, PageOpeningRecoveryBasis> Exact pending returns awaiting placement or freeze */
    private array $waiting = [];

    /** @var array<string, PageOpeningRecoveryBasis> Settled FIFO proof per source node */
    private array $actionProofs = [];

    /**
     * @param string $page Page whose pending request returned
     * @param string $openingId Original subscribe token, shared across refinements
     */
    public function __construct(
        public readonly string $page,
        public readonly string $openingId,
    ) {
    }

    /**
     * @param WebSocketClient $client Original socket owning the opening
     * @param PageOpeningRecoveryBasis $basis Exact addressed return or local recovery fact
     * @param bool $ready Whether the return may release a browser control
     */
    public function remember(WebSocketClient $client, PageOpeningRecoveryBasis $basis, bool $ready): void
    {
        if ($this->started && $basis->action === null && !isset($this->waiting[$basis->deliveryId])) {
            return;
        }
        if ($ready) {
            if ($this->admitsBrowserBasis($client, $basis)) {
                self::rememberLatest($this->ready, $basis);
            }
            if ($basis->action !== null) {
                self::rememberLatest($this->actionProofs, $basis);
            }
            $this->forgetWaiting($basis->deliveryId);
        } else {
            $this->waiting[$basis->deliveryId] = $basis;
        }
        if (!$this->started && $basis->deliveryId === $this->openingId) {
            $this->openingReturned = true;
        }
    }

    /**
     * @param WebSocketClient $client Original socket owning the opening
     * @param RelayedPageRecovery $relay Live local authority admitted for this opening
     * @param bool $ready Whether the returned attempt was eligible for a browser control
     */
    public function rememberRelay(WebSocketClient $client, RelayedPageRecovery $relay, bool $ready): void
    {
        if ($ready && $this->admitsBrowserBasis($client, $relay)) {
            $this->relay = $relay;
        }
        if ($this->currentRelayAction()?->deliveryId !== $this->openingId) {
            $this->relayProof = $relay->action === null ? null : $relay;
        }
    }

    /** @return ?RelayedPageRecovery Local relay still confirmed by the owning registration and identity */
    public function currentRelay(): ?RelayedPageRecovery
    {
        if ($this->relay !== null && ($this->relay->currentParams)() === null) {
            $this->relay = null;
        }

        return $this->relay;
    }

    /** @return ?ActionPageDelivery Live local proof tied to an exact returned attempt */
    public function currentRelayAction(): ?ActionPageDelivery
    {
        if ($this->relayProof !== null && ($this->relayProof->currentParams)() === null) {
            $this->relayProof = null;
        }

        return $this->relayProof?->action;
    }

    /** @param string $deliveryId Exact request that no longer awaits a return */
    public function forgetWaiting(string $deliveryId): void
    {
        unset($this->waiting[$deliveryId]);
    }

    /**
     * @param string $deliveryId Original request whose peer return is waiting for placement or freeze
     * @return bool Whether that return still owns an unfinished request
     */
    public function hasWaitingReturn(string $deliveryId): bool
    {
        return isset($this->waiting[$deliveryId]) && ($this->waiting[$deliveryId]->currentParams)() !== null;
    }

    /**
     * Fixes the browser frame while the opening can still accept exact FIFO proofs.
     *
     * @param ?string $nodeUpdateDeliveryId Exact UPDATE being recovered, or null for a whole opening
     */
    public function startWrite(?string $nodeUpdateDeliveryId): void
    {
        $this->enqueued = false;
        $this->queuedNodeUpdateDeliveryId = null;
        $this->writerSource = null;
        if ($nodeUpdateDeliveryId === null) {
            $this->started = true;
            $this->policy = null;
        }
    }

    /**
     * @param PendingPageIndex $pages Original address boundaries of this socket master
     * @param WebSocketClient $client Original socket owning the opening
     * @param ?string $queuedUpdate Exact UPDATE allowed to use an existing position, or null for a new selection
     * @return array{PageOpeningRecoveryBasis|RelayedPageRecovery|PolicyPageRecoverySource|null, list<int>, bool} Source and waits
     */
    public function readySource(PendingPageIndex $pages, WebSocketClient $client, ?string $queuedUpdate = null): array
    {
        $current = fn (PageOpeningRecoveryBasis|RelayedPageRecovery $source): bool => $this->admitsBrowserBasis($client, $source);
        $boundaries = [];
        $available = static function (PageOpeningRecoveryBasis|RelayedPageRecovery $source) use ($pages, $queuedUpdate, &$boundaries): bool {
            if ($queuedUpdate !== null && $source->deliveryId !== $queuedUpdate) {
                return false;
            }
            $boundary = $source->sourceId === null ? null : $pages->blockingNodeAddress($source->nodeId, $source->sourceId);
            if ($boundary !== null) {
                $boundaries[$boundary] = true;
            }
            return $boundary === null;
        };
        $basis = self::firstLive($this->ready, $available, $current);
        if ($basis !== null) {
            return [$basis, [], false];
        }
        $relay = $this->currentRelay();
        if ($relay !== null && !$current($relay)) {
            $this->relay = $relay = null;
        }
        if ($relay !== null && $available($relay)) {
            return [$relay, [], false];
        }
        if ($queuedUpdate !== null) {
            return [null, array_keys($boundaries), false];
        }
        if ($this->policy !== null && ($this->policy->currentParams)() === null) {
            $this->policy = null;
        }
        // A written exact UPDATE covers this address. An accepted refinement can wake the same mirror.
        if ($this->policy !== null && $boundaries === [] && !$client->coversWrittenNodeUpdate()) {
            if (($this->policy->currentProof)() === null) {
                // Discard the unstarted frame and keep the opening eligible on the next usable proof.
                $this->policy->awaitProof();
                return [null, [], false];
            }
            return $this->policy->ready($pages, $client->acceptKey, $this->page) ? [$this->policy, [], false] : [null, [], true];
        }
        return [null, array_keys($boundaries), false];
    }

    /** @return bool Whether a ready or temporarily held return still owns the opening's recovery */
    public function hasLiveBasis(): bool
    {
        return self::firstLive($this->ready, null) !== null || self::firstLive($this->waiting, null) !== null || $this->currentRelay() !== null;
    }

    /** @return ?ActionPageDelivery Proven placement return for a newly parsed action */
    public function currentAction(): ?ActionPageDelivery
    {
        $provesReturn = static fn (PageOpeningRecoveryBasis $basis): bool => $basis->action !== null;

        return (self::firstLive($this->actionProofs, null) ?? self::firstLive($this->waiting, $provesReturn))?->action
            ?? $this->currentRelayAction();
    }

    /**
     * @param array<string, mixed> $params Full accepted address at the moment of writing
     * @return ?string Encoded control while its address can be drawn
     */
    public function encode(array $params): ?string
    {
        try {
            $control = new PageResubscribeSignalData($this->page, $params);
        } catch (InvalidFormatException) {
            return null;
        }
        $json = json_encode([
            SignalPayloadConstants::FIELD_TYPE => SignalConstants::PAGE_RESUBSCRIBE,
            SignalPayloadConstants::FIELD_DATA => $control->toArray(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }

    /**
     * @param WebSocketClient $client Original socket owning the opening
     * @param PageOpeningRecoveryBasis|RelayedPageRecovery $source Exact return under consideration
     * @return bool Whether the candidate can still supply a browser control
     */
    private function admitsBrowserBasis(WebSocketClient $client, PageOpeningRecoveryBasis|RelayedPageRecovery $source): bool
    {
        return !$this->started && $client->admitsOpeningRecoveryBasis($this, $source);
    }

    /**
     * @param array<string, PageOpeningRecoveryBasis> Live authority under one purpose per source node
     * @param PageOpeningRecoveryBasis $basis Exact return that can advance that authority
     */
    private static function rememberLatest(array &$bases, PageOpeningRecoveryBasis $basis): void
    {
        $key = ($basis->session === null ? 'local:' : 'peer:') . $basis->nodeId;
        $previous = $bases[$key] ?? null;
        if ($previous === null || $previous->session !== $basis->session
            || $basis->sourceId === null || ($previous->sourceId !== null && $previous->sourceId <= $basis->sourceId)
            || ($previous->currentParams)() === null) {
            $bases[$key] = $basis;
        }
    }

    /**
     * @param array<string, PageOpeningRecoveryBasis> $bases Candidate returns owned by this opening
     * @param ?Closure(PageOpeningRecoveryBasis): bool $available Whether the caller can use the live basis yet
     * @param ?Closure(PageOpeningRecoveryBasis): bool $current Whether the basis still owns its browser obligation
     * @return ?PageOpeningRecoveryBasis First usable basis after removing expired authority
     */
    private static function firstLive(array &$bases, ?Closure $available, ?Closure $current = null): ?PageOpeningRecoveryBasis
    {
        foreach ($bases as $key => $basis) {
            if (($current !== null && !$current($basis)) || $basis->session?->session->endReason() !== null || ($basis->currentParams)() === null) {
                unset($bases[$key]);
            } elseif ($available === null || $available($basis)) {
                return $basis;
            }
        }

        return null;
    }
}
