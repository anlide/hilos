<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Generator;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\Client\WebSocketClient;

/**
 * Outgoing queue of one TCP connection: application text waits out the delivery window, coalescing through
 * {@see DeliveryCoalescer}, and all of it is held while a page subscription is incomplete.
 */
final class DeliveryQueue
{
    /** Opening of the batch drain() wraps two or more envelopes in, written once for packing and counting. */
    private const string BATCH_OPEN = '{"' . SignalPayloadConstants::FIELD_TYPE . '":"' . SignalTypeConstants::SIGNAL_BATCH
        . '","' . SignalPayloadConstants::FIELD_DATA . '":{"' . SignalPayloadConstants::FIELD_FRAMES . '":[';
    private const string BATCH_SEPARATOR = ',';
    private const string BATCH_CLOSE = ']}}';

    private DeliveryCoalescer $coalescer;

    /** @var list<DeliveryFrame> Page-independent refusals and translations surviving canceled page holds */
    private array $independentFrames = [];

    private int $independentFrameBytes = 0;
    private int $independentPrefixCount = 0;
    private int $independentPrefixBytes = 0;

    private int $windowMs;
    private ?int $lastDeliveryAt = null;
    private ?int $nextDueAt = null;
    private ?int $immediateUntil = null;
    private bool $urgent = false;
    private ?string $subscriptionId = null;

    /** Initial frames held until the whole page and its completion have arrived. */
    private ?OpeningPagePacket $openingPacket = null;

    /** @var array<int, OpeningPagePacket> Opening packets at their first frame's position in the coalescer */
    private array $openingPackets = [];

    /** @var array<string, true> Master-minted pending update tokens */
    private array $updates = [];

    /**
     * Transport bytes of closed packages, frame headers included.
     * No merge reaches behind a package boundary, so they stay as counted until the frames go.
     */
    private int $closedPackageBytes = 0;

    /** Survivor text bytes inside the closed packages; the rest of the coalescer's is the open run. */
    private int $closedTextBytes = 0;

    /** Survivors inside the closed packages; the rest of the coalescer's are the open run. */
    private int $closedFrameCount = 0;

    /** Whether the open run already carries the authority of a numbered page response. */
    private bool $openRunHasTranslation = false;

    private DeliveryCleanup $cleanup;

    /** @var ?Generator<int, ?DeliveryPacket, ?string, void> Original packet with its captured survivors */
    private ?Generator $packing = null;

    /** Transport bytes still owned by packing, transferred once when a complete package leaves. */
    private int $packingBytes = 0;

    /**
     * @param int $windowMs Effective positive delivery window in milliseconds
     * @param ?DeliveryCleanup $cleanup Master's guarded owner, absent for standalone consuming queues
     * @throws InvalidFormatException When the window is not positive
     */
    public function __construct(int $windowMs = DeliverySettingsCatalog::DEFAULT_WINDOW_MS, ?DeliveryCleanup $cleanup = null)
    {
        $this->setWindowMs($windowMs);
        $this->cleanup = $cleanup ?? new DeliveryCleanup();
        $this->coalescer = new DeliveryCoalescer($this->cleanup);
    }

    /** @param DeliveryCleanup $cleanup Master's guarded cleanup owner */
    public function setCleanup(DeliveryCleanup $cleanup): void
    {
        $this->cleanup = $cleanup;
        $this->coalescer->setCleanup($cleanup);
    }

    /**
     * An already opened deadline or grace period keeps the value it was opened with.
     *
     * @param int $windowMs Effective positive delivery window in milliseconds
     * @throws InvalidFormatException When the window is not positive
     */
    public function setWindowMs(int $windowMs): void
    {
        if ($windowMs <= 0) {
            throw new InvalidFormatException('WebSocket delivery window must be positive');
        }
        $this->windowMs = $windowMs;
    }

    /** @return int Effective window in milliseconds */
    public function getWindowMs(): int
    {
        return $this->windowMs;
    }

    /** @return ?int Fixed monotonic deadline from the last nonempty delivery */
    public function getNextDueAt(): ?int
    {
        return $this->nextDueAt;
    }

    /**
     * An admitted packet continues through a later hold; a new packet follows drainPortion's admission.
     * Reading this deadline neither captures a packet nor opens a delivery window.
     *
     * @param int $nowMs Caller-supplied monotonic milliseconds
     * @param bool $force Whether graceful close is releasing completed work
     * @return ?int Actionable packing/admission moment, absent for an empty or held queue
     */
    public function nextWorkAt(int $nowMs, bool $force = false): ?int
    {
        if ($this->packing !== null) {
            return $nowMs;
        }
        if ($this->isHeld() || !$this->hasFrames()) {
            return null;
        }
        if (!$force && !$this->urgent
            && ($this->immediateUntil === null || $nowMs >= $this->immediateUntil)
            && $this->lastDeliveryAt !== null && $nowMs < $this->nextDueAt
        ) {
            return $this->nextDueAt;
        }

        return $nowMs;
    }

    /** @return bool Whether an incomplete subscription blocks all application text */
    public function isHeld(): bool
    {
        return $this->subscriptionId !== null;
    }

    /** @return bool Whether application text is waiting */
    public function hasFrames(): bool
    {
        return $this->packing !== null || $this->independentPrefixCount > 0 || $this->coalescer->hasFrames();
    }

    /** @return bool Whether the original packet has runnable packing work, independent of a later subscription hold */
    public function hasPendingPacking(): bool
    {
        return $this->packing !== null;
    }

    /**
     * Counted as the queue changes, so asking walks nothing: the closed packages plus the open run
     * measured from the coalescer's survivors.
     *
     * @return int Transport bytes drain() would hand the socket for everything held now, a held
     *             subscription included, with batch wrappers, separators and frame headers
     */
    public function getPendingBytes(): int
    {
        return $this->packingBytes + $this->independentPrefixBytes + $this->closedPackageBytes + self::packageBytes(
            $this->coalescer->getFrameCount() - $this->closedFrameCount,
            $this->coalescer->getHeldBytes() - $this->closedTextBytes,
        ) + self::openingBytes($this->openingPacket);
    }

    /**
     * @param DeliveryFrame $frame Prepared immutable broadcast frame
     * @param int $nowMs Caller-supplied monotonic milliseconds
     * @param bool $numberedOpening Whether the socket can receive numbered opening answers
     * @throws InvalidFormatException When a merged envelope cannot be encoded
     */
    public function enqueue(DeliveryFrame $frame, int $nowMs, bool $numberedOpening = false): void
    {
        if ($numberedOpening && $this->isOpeningPacketPart($frame)) {
            // Each whole answer owns its own guard and queue position.
            if ($frame->translation !== null && $this->openingPacket?->hasOutcome()) {
                $this->sealOpeningPacket();
            }
            if ($this->openingPacket === null) {
                // Reserve a position private to this insert, even if the prepared frame is shared.
                $position = clone $frame;
                $this->coalescer->append($position, barrier: true);
                $this->closeOpenRun($position, true);
                $this->closedPackageBytes -= self::packageBytes(1, strlen($position->json));
                $this->openingPacket = $this->openingPackets[spl_object_id($position)] = new OpeningPagePacket($this->subscriptionId);
            }
            $this->openingPacket->append($frame);
            if ($frame->isUrgent()) {
                $this->acceptRequest($nowMs);
            }
            return;
        }

        $this->coalescer->append(
            $frame,
            barrier: $frame->recovery || $frame->translation !== null
                || ($this->isHeld() && $frame->getType() === SignalTypeConstants::PAGE_RESPONSE),
        );
        $standalone = self::standsAlone($frame);
        if ($standalone || ($this->openRunHasTranslation && $frame->translation !== null)) {
            $this->closeOpenRun($frame, $standalone);
        }
        if ($frame->translation !== null && !$standalone) {
            $this->openRunHasTranslation = true;
        }
        // The socket's decision and its translated groups' joins outlive an incomplete page packet.
        if ($frame->subscriptionIndependentRefusal || $frame->translation?->group !== null || $frame->retainedHandshake !== null) {
            $this->independentFrames[] = $frame;
            $this->independentFrameBytes += WebSocketClient::frameHeaderBytes(strlen($frame->json)) + strlen($frame->json);
        }
        if ($frame->isUrgent()) {
            $this->acceptRequest($nowMs);
        }
    }

    /**
     * Only validated, accepted browser requests call this door; it affects this queue alone.
     *
     * @param int $nowMs Caller-supplied monotonic milliseconds
     */
    public function acceptRequest(int $nowMs): void
    {
        $this->urgent = $this->hasFrames();
        $this->immediateUntil = $nowMs + $this->windowMs;
    }

    /**
     * Replacing an unfinished subscription discards its incomplete packet.
     *
     * @param string $deliveryId Nonempty master-minted token, never browser input
     * @param int $nowMs Caller-supplied monotonic milliseconds
     * @throws InvalidFormatException When the token is empty
     */
    public function beginSubscription(string $deliveryId, int $nowMs): void
    {
        self::requireDeliveryId($deliveryId);
        if ($this->subscriptionId !== null) {
            $this->cancelDelivery($this->subscriptionId);
        }
        $this->cleanup->retire($this->updates);
        $this->subscriptionId = $deliveryId;
        $this->acceptRequest($nowMs);
    }

    /**
     * An internal handoff replaces the hold on the same open page. Packing still
     * rejects retired scoped responses and keeps their independent neighbors.
     *
     * @param string $deliveryId New master-minted handoff token
     * @param int $nowMs Caller-supplied monotonic milliseconds
     * @throws InvalidFormatException When the token is empty
     */
    public function holdPageHandoff(string $deliveryId, int $nowMs): void
    {
        self::requireDeliveryId($deliveryId);
        if ($this->subscriptionId !== $deliveryId) {
            $this->sealOpeningPacket();
        }
        $this->subscriptionId = $deliveryId;
        $this->acceptRequest($nowMs);
    }

    /**
     * Updates are correlated without holding unrelated application delivery.
     *
     * @param string $deliveryId Nonempty master-minted update token
     * @param int $nowMs Caller-supplied monotonic milliseconds
     * @throws InvalidFormatException When the token is empty
     */
    public function beginUpdate(string $deliveryId, int $nowMs): void
    {
        self::requireDeliveryId($deliveryId);
        $this->updates[$deliveryId] = true;
        $this->acceptRequest($nowMs);
    }

    /**
     * Retires the page parts whose whole answer was refused before enqueue. The
     * completion still ends the hold, including for any facets already on their way.
     *
     * @param string $deliveryId Scope of the refused whole page
     */
    public function refuseOpeningPage(string $deliveryId): void
    {
        if ($this->subscriptionId === $deliveryId) {
            if ($this->openingPacket?->answered) {
                $this->sealOpeningPacket();
            }
            $this->openingPacket ??= new OpeningPagePacket($deliveryId);
            $this->openingPacket->refuse();
        }
    }

    /**
     * Old, canceled and duplicate completions cannot release a newer hold or reopen grace.
     *
     * @param string $deliveryId Token from the internal completion signal
     * @param int $nowMs Completion time, also the origin of delayed-reply grace
     */
    public function completeDelivery(string $deliveryId, int $nowMs): void
    {
        if ($this->subscriptionId === $deliveryId) {
            $this->sealOpeningPacket();
            $this->subscriptionId = null;
        } elseif (isset($this->updates[$deliveryId])) {
            unset($this->updates[$deliveryId]);
        } else {
            return;
        }
        $this->acceptRequest($nowMs);
    }

    /**
     * A canceled subscription's packet is incomplete and must never be delivered as success.
     *
     * @param string $deliveryId Subscription or update token being abandoned
     */
    public function cancelDelivery(string $deliveryId): void
    {
        unset($this->updates[$deliveryId]);
        if ($this->subscriptionId === $deliveryId) {
            $this->subscriptionId = null;
            $this->openingPacket = null;
            $this->coalescer->clear();
            $this->forgetClosedPackages();
            $this->independentPrefixCount = count($this->independentFrames);
            $this->independentPrefixBytes = $this->independentFrameBytes;
            $this->urgent = $this->independentPrefixCount > 0;
            $this->immediateUntil = null;
        }
    }

    /** Invalidates every pending completion while preserving completed, unrelated application text. */
    public function cancelPending(): void
    {
        if ($this->subscriptionId !== null) {
            $this->cancelDelivery($this->subscriptionId);
        }
        $this->cleanup->retire($this->updates);
    }

    /**
     * Quiet first delivery happens here, never during enqueue. Even forced shutdown cannot
     * release an incomplete subscription. Opaque text and prebuilt batches split packages.
     *
     * @param int $nowMs Caller-supplied monotonic milliseconds
     * @param bool $force Drain completed work before a graceful transport close
     * @return list<string> Ready text packages, empty when held, not due, or empty
     */
    public function drain(int $nowMs, bool $force = false): array
    {
        return $this->drainPortion($nowMs, PHP_INT_MAX, $force);
    }

    /**
     * Captures one due packet before advancing it. Deadlines and urgency move at that original
     * decision, so later input keeps its own cadence and cannot join a half-packed batch.
     * Each step visits one survivor or emits one COMPLETE package. String bytes, PHP buffer
     * growth and eventual decoded-frame destruction remain separate costs.
     *
     * @param int $nowMs Caller-supplied monotonic milliseconds of this drain decision
     * @param int $steps Maximum survivor or package transitions
     * @param bool $force Drain completed work before graceful close
     * @param ?string $pageDeliveryId Current authority of this socket, if it has an open page
     * @return list<string> Complete text packages for consumers without a pending transport write
     */
    public function drainPortion(int $nowMs, int $steps, bool $force = false, ?string $pageDeliveryId = null): array
    {
        return array_map(
            static fn (DeliveryPacket $packet): string => $packet->text,
            $this->drainPackets($nowMs, $steps, $force, $pageDeliveryId),
        );
    }

    /**
     * @param int $nowMs Caller-supplied monotonic milliseconds of this drain decision
     * @param int $steps Maximum survivor or package transitions
     * @param bool $force Drain completed work before graceful close
     * @param ?string $pageDeliveryId Current authority of this socket, if it has an open page
     * @return list<DeliveryPacket> Complete packages with scope retained for the transport boundary
     */
    public function drainPackets(int $nowMs, int $steps, bool $force, ?string $pageDeliveryId): array
    {
        if ($steps <= 0) {
            return [];
        }
        if ($this->packing === null) {
            if ($this->isHeld() || !$this->hasFrames()) {
                return [];
            }
            if (!$force && !$this->urgent
                && ($this->immediateUntil === null || $nowMs >= $this->immediateUntil)
                && $this->lastDeliveryAt !== null && $nowMs < $this->nextDueAt
            ) {
                return [];
            }
            $this->packingBytes = $this->getPendingBytes();
            $this->packing = self::packetDelivery(
                $this->coalescer->takeFrames(), $this->cleanup, $this->independentFrames, $this->independentPrefixCount, $this->openingPackets,
            );
            $this->independentFrames = [];
            $this->independentFrameBytes = $this->independentPrefixBytes = $this->independentPrefixCount = 0;
            $this->openingPackets = [];
            $this->forgetClosedPackages();
            $this->urgent = false;
            $this->lastDeliveryAt = $nowMs;
            $this->nextDueAt = $nowMs + $this->windowMs;
        }

        $packages = [];
        $this->packing->valid();
        for ($step = 0; $step < $steps && $this->packing !== null; $step++) {
            $this->packing->send($pageDeliveryId);
            if (!$this->packing->valid()) {
                $this->packing = null;
                $this->packingBytes = 0;
                break;
            }
            $package = $this->packing->current();
            if ($package !== null) {
                $packages[] = $package;
                $this->packingBytes -= WebSocketClient::frameHeaderBytes(strlen($package->text)) + strlen($package->text);
            }
        }

        return $packages;
    }

    /** Discard all socket-local delivery state; the effective setting remains configured. */
    public function close(): void
    {
        $this->packing = null;
        $this->packingBytes = 0;
        $this->coalescer->clear();
        $this->cleanup->retire($this->independentFrames);
        $this->independentFrameBytes = $this->independentPrefixBytes = $this->independentPrefixCount = 0;
        $this->forgetClosedPackages();
        $this->openingPacket = null;
        $this->subscriptionId = null;
        $this->cleanup->retire($this->updates);
        $this->lastDeliveryAt = null;
        $this->nextDueAt = null;
        $this->immediateUntil = null;
        $this->urgent = false;
    }

    /**
     * @param string $deliveryId Token owned by the transport integration
     * @throws InvalidFormatException When the token is empty
     */
    private static function requireDeliveryId(string $deliveryId): void
    {
        if ($deliveryId === '') {
            throw new InvalidFormatException('Delivery token must be nonempty');
        }
    }

    /**
     * @param DeliveryFrame $frame Exact addressed frame about to be queued
     * @return bool Whether the held opening supplies the lifetime of this part
     */
    private function isOpeningPacketPart(DeliveryFrame $frame): bool
    {
        if ($this->subscriptionId === null || self::standsAlone($frame)) {
            return false;
        }
        $type = $frame->getType();
        if ($frame->pageDeliveryId !== $this->subscriptionId) {
            return $frame->pageDeliveryId === null && $type === SignalTypeConstants::RT_STALENESS && !$this->coalescer->hasFrames();
        }

        return match ($type) {
            SignalTypeConstants::PAGE_RESPONSE => $frame->translation !== null || !$this->openingPacket?->hasOutcome(),
            DeliveryFrame::PAGE_FRAME_ERROR, SignalConstants::PAGE_MOVED,
            SignalTypeConstants::TABLE_WINDOW, SignalTypeConstants::TABLE_WINDOW_REFUSED,
            SignalTypeConstants::TABLE_VIEWPORT_DELTA, SignalTypeConstants::TABLE_VIEWPORT_FROZEN,
            SignalTypeConstants::TABLE_VIEWPORT_COUNT, SignalTypeConstants::TABLE_VIEWPORT_APPEND,
            SignalTypeConstants::TABLE_VIEWPORT_OWN_CREATE, SignalTypeConstants::TABLE_VIEWPORT_ANNOUNCE,
            SignalTypeConstants::TABLE_VIEWPORT_UNANNOUNCE, SignalTypeConstants::TABLE_PROGRESS => false,
            default => true,
        };
    }

    /** Transfers the completed opening's byte count to its original position in the coalescer. */
    private function sealOpeningPacket(): void
    {
        if ($this->openingPacket !== null) {
            $this->openingPacket->seal($this->cleanup);
            $this->closedPackageBytes += self::openingBytes($this->openingPacket);
            $this->openingPacket = null;
        }
    }

    /**
     * @param DeliveryFrame $frame Survivor about to be packed
     * @return bool Whether the frame is opaque, already packed, or needs its own publication check
     */
    private static function standsAlone(DeliveryFrame $frame): bool
    {
        return $frame->getType() === null || $frame->getType() === SignalTypeConstants::SIGNAL_BATCH
            || $frame->recovery || $frame->reroute !== null || $frame->subscriptionIndependentRefusal || $frame->groupAuthority !== null
            || ($frame->translation !== null && ($frame->getType() !== SignalTypeConstants::PAGE_RESPONSE || $frame->pageDeliveryId === null));
    }

    /**
     * @param array<int, DeliveryFrame> $frames Original sparse survivors, transferred without array_values()
     * @param DeliveryCleanup $cleanup Existing owner of the detached packet after packing or cancellation
     * @param list<DeliveryFrame> $independentFrames Page-independent frames retained in their original order
     * @param int $independentPrefixCount Retained frames from canceled packets, before the surviving ordinary frames
     * @param array<int, OpeningPagePacket> Completed opening packets indexed by queue position
     * @return Generator<int, ?DeliveryPacket, ?string, void> One survivor or complete packet per step, resumed with the current token
     */
    private static function packetDelivery(
        array $frames, DeliveryCleanup $cleanup, array $independentFrames, int $independentPrefixCount, array $openingPackets,
    ): Generator {
        $text = null;
        $count = 0;
        $unscopedText = null;
        $unscopedCount = 0;
        $scope = null;
        $translation = null;
        try {
            $current = yield null;
            for ($position = 0; $position < $independentPrefixCount; ++$position) {
                $retained = $independentFrames[$position];
                $current = yield new DeliveryPacket(
                    $retained->json, subscriptionIndependentRefusal: $retained->subscriptionIndependentRefusal,
                    groupAuthority: $retained->groupAuthority, translation: $retained->retainedHandshake ?? $retained->translation,
                );
            }
            foreach ($frames as $frame) {
                $opening = $openingPackets[spl_object_id($frame)] ?? null;
                $standalone = $opening !== null || self::standsAlone($frame);
                if ($text !== null && ($standalone || ($translation !== null && $frame->translation !== null))) {
                    $current = yield self::finishRun($text, $count, $unscopedText, $unscopedCount, $scope, $current, $translation);
                    $text = $unscopedText = $scope = $translation = null;
                    $count = $unscopedCount = 0;
                }
                if ($opening !== null) {
                    $current = yield from self::packOpening($opening, $current);
                    continue;
                }
                if ($standalone) {
                    $current = yield $frame->recovery || $frame->pageDeliveryId === null || $frame->pageDeliveryId === $current
                        ? new DeliveryPacket(
                            $frame->json, $frame->pageDeliveryId, recovery: $frame->recovery, reroute: $frame->reroute,
                            subscriptionIndependentRefusal: $frame->subscriptionIndependentRefusal,
                            nodeRecovery: $frame->nodeRecovery, nodeUpdateRecovery: $frame->nodeUpdateRecovery,
                            groupAuthority: $frame->groupAuthority, translation: $frame->translation,
                        )
                        : null;
                    continue;
                }
                if ($frame->pageDeliveryId !== null) {
                    if ($frame->pageDeliveryId !== $current) {
                        $current = yield null;
                        continue;
                    }
                    // Later enqueues cannot join this packet. Only its original token can
                    // expire, so one unscoped variant preserves the neighbors in order.
                    if ($scope === null) {
                        $scope = $frame->pageDeliveryId;
                        $unscopedText = $text;
                        $unscopedCount = $count;
                    }
                    $translation ??= $frame->translation;
                } elseif ($scope !== null) {
                    self::appendPackedText($unscopedText, $unscopedCount++, $frame->json);
                }
                self::appendPackedText($text, $count++, $frame->json);
                $current = yield null;
            }
            if ($text !== null) {
                yield self::finishRun($text, $count, $unscopedText, $unscopedCount, $scope, $current, $translation);
            }
        } finally {
            $cleanup->retire($independentFrames);
            $cleanup->retire($frames);
            $cleanup->retire($openingPackets);
        }
    }

    /**
     * @param OpeningPagePacket $opening Completed opening at its queue position
     * @param ?string $current Current scope at entry
     * @return Generator<int, ?DeliveryPacket, ?string, ?string> Bounded steps and current scope after the packet
     */
    private static function packOpening(OpeningPagePacket $opening, ?string $current): Generator
    {
        $current = yield null;
        $text = null;
        $count = 0;
        foreach ($opening->parts as $json) {
            self::appendPackedText($text, $count++, $json);
            $current = yield null;
        }
        if ($text !== null) {
            $current = yield $opening->answered
                ? self::finishRun(
                    $text, $count, $opening->staleness, (int)($opening->staleness !== null), $opening->deliveryId, $current, $opening->translation,
                )
                : new DeliveryPacket($text);
        }
        return $current;
    }

    /**
     * @param ?string $text Partial run
     * @param int $count Envelopes already in the run
     * @param string $json Next complete envelope
     */
    private static function appendPackedText(?string &$text, int $count, string $json): void
    {
        if ($count === 0) {
            $text = $json;
        } elseif ($count === 1) {
            $text = self::BATCH_OPEN . $text . self::BATCH_SEPARATOR . $json;
        } else {
            $text .= self::BATCH_SEPARATOR;
            $text .= $json;
        }
    }

    /**
     * @param string $text Run including answers admitted earlier
     * @param int $count Envelopes in the original run
     * @param ?string $unscopedText Run without subscription-scoped answers
     * @param int $unscopedCount Envelopes that survive a subscription change
     * @param ?string $scope Token of the scoped answers
     * @param ?string $current Current token at the emission boundary
     * @param ?TranslationDelivery $translation Authority of the one full numbered answer in the run
     * @return ?DeliveryPacket Finalized run, or null when nothing survives
     */
    private static function finishRun(
        string $text, int $count, ?string $unscopedText, int $unscopedCount, ?string $scope, ?string $current, ?TranslationDelivery $translation,
    ): ?DeliveryPacket {
        $fallback = $unscopedCount > 1 ? $unscopedText . self::BATCH_CLOSE : $unscopedText;
        if ($scope !== null && $scope !== $current) {
            return $fallback === null ? null : new DeliveryPacket($fallback);
        }

        return new DeliveryPacket($count > 1 ? $text . self::BATCH_CLOSE : $text, $scope, $fallback, translation: $translation);
    }

    /**
     * @param ?OpeningPagePacket $opening Parts of the held opening
     * @return int Serialized bytes reserved at the opening's queue position
     */
    private static function openingBytes(?OpeningPagePacket $opening): int
    {
        return $opening === null ? 0 : self::packageBytes(count($opening->parts), $opening->textBytes);
    }

    /**
     * @param int $frames Survivors drain() packs together, or the one that stands alone
     * @param int $textBytes Their prepared text bytes
     * @return int Transport bytes of the package drain() makes of them, its frame header included; none for no survivor
     */
    private static function packageBytes(int $frames, int $textBytes): int
    {
        if ($frames === 0) {
            return 0;
        }
        $packageBytes = $frames === 1
            ? $textBytes
            : strlen(self::BATCH_OPEN) + $textBytes + ($frames - 1) * strlen(self::BATCH_SEPARATOR) + strlen(self::BATCH_CLOSE);

        return WebSocketClient::frameHeaderBytes($packageBytes) + $packageBytes;
    }

    /**
     * Closes the run before the boundary just appended. A standalone frame also closes its own package.
     *
     * @param DeliveryFrame $frame The coalescer's last survivor, appended as a boundary
     * @param bool $standalone Whether the frame itself is a closed package
     */
    private function closeOpenRun(DeliveryFrame $frame, bool $standalone): void
    {
        $textBytes = strlen($frame->json);
        $this->closedPackageBytes += self::packageBytes(
            $this->coalescer->getFrameCount() - $this->closedFrameCount - 1,
            $this->coalescer->getHeldBytes() - $this->closedTextBytes - $textBytes,
        );
        $this->closedTextBytes = $this->coalescer->getHeldBytes() - $textBytes;
        $this->closedFrameCount = $this->coalescer->getFrameCount() - 1;
        $this->openRunHasTranslation = false;
        if ($standalone) {
            $this->closedPackageBytes += self::packageBytes(1, $textBytes);
            $this->closedTextBytes += $textBytes;
            $this->closedFrameCount++;
        }
    }

    /** The coalescer has just let every survivor go, so no package is left to count. */
    private function forgetClosedPackages(): void
    {
        $this->closedPackageBytes = 0;
        $this->closedTextBytes = 0;
        $this->closedFrameCount = 0;
        $this->openRunHasTranslation = false;
        $this->cleanup->retire($this->openingPackets);
    }
}
