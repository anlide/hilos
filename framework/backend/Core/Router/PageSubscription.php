<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Hilos\Cluster\Placement\PageMirrorBasis;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PageReleaseAddress;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use WeakReference;

/**
 * A client's page subscription on the socket master or its serving worker.
 * The socket record keeps the address for release. The worker may retain a
 * confirmed mirror for the start that follows an in-place restart on its IPC.
 *
 * Params arrive from the subscribe signal DTO and survive a worker -> daemon
 * IPC roundtrip, so their values are not statically guaranteed to be strings;
 * the narrowing helpers below own that concern.
 */
final class PageSubscription
{
    /** Worker-local evidence of the identity admitted for this exact delivery. */
    public ?PageHandoffIdentity $admittedIdentity = null;

    /** Whether the original worker kept this mirror through a stop and still owes it a confirmed start. */
    public bool $retainedForRestart = false;

    /** Whether this exact delivery is waiting for its connection source to confirm the admitted identity again. */
    public bool $awaitingIdentityConfirmation = false;

    /** Whether the worker registered this mirror while its first whole response was parked. */
    public bool $awaitingFirstAnswer = false;

    /** Last full response admitted at worker exit for this opening. */
    public private(set) ?int $translationRevision = null;

    /** Historical recipient of this opening, captured on the socket master when the peer took it. */
    public ?PageReleaseAddress $releaseAddress = null;

    /** @var ?WeakReference<PageAnswerAttempt> In-flight answer, owned by the worker queue */
    private ?WeakReference $pendingTranslation = null;

    /** Worker-local evidence for a first answer superseded before its exit. */
    private ?PageOpeningRetry $openingRetry = null;

    /** Original record of an ordinary subscription whose serving agent was bound. */
    private ?self $registration = null;

    /** First record of this registration at its serving address. */
    private ?self $servingRegistration = null;

    /** Original page return generation, retained across parameter updates at this address. */
    private ?self $pageReturnRegistration = null;

    /** Basis of the FULL delivered for the original registration at this address. */
    private ?PageMirrorBasis $mirrorBasis = null;

    /** A probe captured the first FULL and it still awaits a position for delivery to the peer. */
    private bool $probeOpeningHeld = false;

    /**
     * @param string $page Page identifier the client is subscribed to
     * @param array<string, mixed> $params Route params from the subscribe signal
     * @param ?string $agentType Agent type serving this subscription; null until the master binds one
     * @param ?string $agentIndex Instance index of the serving agent, null when it is served unindexed
     * @param ?string $agentNode Node hosting the serving replica, or null for placement routing
     * @param ?string $deliveryId Socket authority for an identity-routed subscription
     * @param ?string $handoffServingNode Historical peer retained for release by the socket master
     * @param ?string $socketDeliveryId Original socket subscription, also valid after its initial answer completes
     */
    public function __construct(
        public readonly string $page,
        public readonly array $params = [],
        public readonly ?string $agentType = null,
        public readonly ?string $agentIndex = null,
        public readonly ?string $agentNode = null,
        public readonly ?string $deliveryId = null,
        public ?string $handoffServingNode = null,
        public readonly ?string $socketDeliveryId = null,
    ) {
    }

    /**
     * Returns the socket opening token for this subscription, whether identity-routed or ordinary.
     *
     * @return ?string Opening token, or null when the registration carries none
     */
    public function openingToken(): ?string
    {
        return $this->deliveryId ?? $this->socketDeliveryId;
    }

    /** @param PageAnswerAttempt $attempt Numbered answer awaiting worker admission */
    public function expectTranslation(PageAnswerAttempt $attempt): void
    {
        $this->pendingTranslation = WeakReference::create($attempt);
        if ($this->openingRetry !== null && $attempt->holdsMainFrame(PageAnswerOutcome::Error)) {
            $this->openingRetry->decision = $attempt->translation;
        }
    }

    /**
     * @param PageAnswerAttempt $attempt First verdict queued before registration or after a parked subscribe resumes
     * @param WebSocketPageSubscribeSignalDTO $opening Request for this exact socket opening
     */
    public function rememberOpening(PageAnswerAttempt $attempt, WebSocketPageSubscribeSignalDTO $opening): void
    {
        if ($this->pendingTranslation?->get() !== $attempt || $opening->deliveryId === null || $opening->deliveryId !== $this->openingToken()) {
            return;
        }
        $refused = $attempt->holdsMainFrame(PageAnswerOutcome::Error);
        if ($refused || ($attempt->hasAcceptedResponse() && $opening->tableWindows !== [])) {
            $this->openingRetry = new PageOpeningRetry($attempt->translation, $opening->tableWindows, $refused);
        }
    }

    /**
     * @param string $acceptKey Connection whose grouped language fact is being served
     * @return bool Whether a newer decision superseded an unreported refusal for this same recipient
     */
    public function owesOpeningRefusal(string $acceptKey): bool
    {
        return $this->openingRetry?->refused && $this->openingRetry->decision?->hasNewerDecision($acceptKey) === true;
    }

    /**
     * @param string $acceptKey Connection whose opening is being rebuilt
     * @param string $tableKey Table with no window in the mirror
     * @return ?TableWindowDescriptorDTO Original report for a retry under a newer decision of the same recipient
     */
    public function openingWindow(string $acceptKey, string $tableKey): ?TableWindowDescriptorDTO
    {
        return isset($this->openingRetry->windows[$tableKey]) && $this->openingRetry->decision?->hasNewerDecision($acceptKey)
            ? $this->openingRetry->windows[$tableKey] : null;
    }

    /** Retire the request after a current outcome leaves, independently of any remaining page debt. */
    public function finishOpening(): void
    {
        $this->openingRetry?->finish();
        $this->openingRetry = null;
        $this->awaitingFirstAnswer = false;
    }

    /** @param int $revision Decision on the full frame admitted at worker exit */
    public function confirmTranslation(int $revision): void
    {
        $this->translationRevision = $revision;
        $this->finishOpening();
    }

    /**
     * @param int $revision Final decision of the grouped connection fact
     * @return bool Whether this opening still needs a whole answer for that revision
     */
    public function needsTranslation(int $revision): bool
    {
        if ($this->translationRevision === $revision || ($this->awaitingFirstAnswer && $this->pendingTranslation === null)) {
            return false;
        }
        $pending = $this->pendingTranslation?->get();

        return $pending === null || $pending->isDecided() || !$pending->hasAcceptedResponse()
            || $pending->translation?->revision !== $revision;
    }

    /**
     * Returns a copy of this subscription with $params merged over the current params.
     *
     * The bound address survives the merge: an update is a param change inside the same
     * page, and re-resolving the address there would hand a live subscription to a
     * different instance mid-flight ({@see SubscriptionRegistry::bindPageAgent}).
     *
     * @param array<string, mixed> $params Params to merge on top of the current ones
     * @return self Subscription with merged params
     */
    public function withMergedParams(array $params): self
    {
        $updated = new self(
            $this->page,
            array_merge($this->params, $params),
            $this->agentType,
            $this->agentIndex,
            $this->agentNode,
            $this->deliveryId,
            $this->handoffServingNode,
            $this->socketDeliveryId,
        );
        $updated->pageReturnRegistration = $this->pageReturnRegistration ?? $this;
        $updated->releaseAddress = $this->releaseAddress;
        $updated->admittedIdentity = $this->admittedIdentity;
        $updated->retainedForRestart = $this->retainedForRestart;
        $updated->awaitingIdentityConfirmation = $this->awaitingIdentityConfirmation;
        $updated->awaitingFirstAnswer = $this->awaitingFirstAnswer;
        $updated->translationRevision = $this->translationRevision;
        $updated->pendingTranslation = $this->pendingTranslation;
        if (!$this->openingRetry?->refused || $updated->params === $this->params) {
            $updated->openingRetry = $this->openingRetry;
        }

        return $updated;
    }

    /**
     * Returns a copy of this subscription served by the named agent.
     *
     * @param string $agentType Agent type serving this subscription
     * @param ?string $agentIndex Instance index, or null to serve the subscription unindexed
     * @param ?string $agentNode Node hosting a node-scoped replica
     * @return self Subscription carrying the address
     */
    public function withPageAgent(string $agentType, ?string $agentIndex, ?string $agentNode = null): self
    {
        $bound = new self(
            $this->page, $this->params, $agentType, $agentIndex, $agentNode, $this->deliveryId, $this->handoffServingNode, $this->socketDeliveryId,
        );
        $bound->awaitingFirstAnswer = $this->awaitingFirstAnswer;
        $bound->translationRevision = $this->translationRevision;
        $bound->pendingTranslation = $this->pendingTranslation;
        $sameAddress = $this->agentType === $agentType && $this->agentIndex === $agentIndex && $this->agentNode === $agentNode;
        if ($this->agentType === null || $sameAddress) {
            $bound->openingRetry = $this->openingRetry;
        }
        $bound->releaseAddress = $this->releaseAddress;
        if ($sameAddress) {
            $bound->pageReturnRegistration = $this->pageReturnRegistration ?? $this;
        }
        if ($this->deliveryId === null) {
            $bound->registration = $this->registration ?? $this;
            if ($this->agentType === null || $sameAddress) {
                $bound->servingRegistration = $this->servingRegistration ?? $this;
            }
        }

        return $bound;
    }

    /**
     * @param self $other Record to compare
     * @return bool Whether both records come from the same registration, allowing ordinary agent binds
     */
    public function isSameRegistration(self $other): bool
    {
        return ($this->registration ?? $this) === ($other->registration ?? $other);
    }

    /**
     * @param self $other Current record for the connection
     * @return bool Whether the original serving address was held continuously through ordinary binds
     */
    public function isSameServingRegistration(self $other): bool
    {
        return ($this->servingRegistration ?? $this) === ($other->servingRegistration ?? $other);
    }

    /**
     * @param self $other Current record for this connection
     * @return bool Whether the page has continuously used the same serving registration
     */
    public function isSamePageReturnRegistration(self $other): bool
    {
        return ($this->pageReturnRegistration ?? $this) === ($other->pageReturnRegistration ?? $other);
    }

    /** @param bool $held Whether a captured FULL still awaits a delivery position on a live registration */
    public function markProbeOpeningHeld(bool $held): void
    {
        $registration = $this->pageReturnRegistration ?? $this;
        $registration->probeOpeningHeld = $held;
    }

    /** @return bool Whether this registration still has a captured FULL without a peer delivery position */
    public function isProbeOpeningHeld(): bool
    {
        return ($this->pageReturnRegistration ?? $this)->probeOpeningHeld;
    }

    /** @return ?PageMirrorBasis Serving basis of the completed FULL for this opening */
    public function mirrorBasis(): ?PageMirrorBasis
    {
        return ($this->pageReturnRegistration ?? $this)->mirrorBasis;
    }

    /** @param PageMirrorBasis $basis Serving basis of the original FULL */
    public function rememberMirrorBasis(PageMirrorBasis $basis): void
    {
        $registration = $this->pageReturnRegistration ?? $this;
        $registration->mirrorBasis = $basis;
    }

    /**
     * @param string $acceptKey Connection whose current identity is needed
     * @return bool Whether this record may serve a page answer now
     */
    public function admitsPageAnswer(string $acceptKey): bool
    {
        return !$this->retainedForRestart && !$this->awaitingIdentityConfirmation
            && ($this->admittedIdentity === null || $this->admittedIdentity == PageHandoffIdentity::current($acceptKey));
    }

    /**
     * Whether a route param equals the expected value, compared as a string.
     *
     * Mirrors the legacy (string) comparison: an absent param compares as the
     * empty string, and an array-valued param never matches.
     *
     * @param string $key Route param key
     * @param string $value Expected value
     * @return bool Whether the param matches
     */
    public function paramEquals(string $key, string $value): bool
    {
        $actual = $this->params[$key] ?? null;
        if (is_array($actual)) {
            return false;
        }

        return (string) $actual === $value;
    }

    /**
     * Route params narrowed to scalar string values for browser config reference resolution.
     *
     * @return array<string, string> String-keyed string params
     */
    public function stringParams(): array
    {
        $result = [];
        foreach ($this->params as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            if (is_string($value) || is_int($value)) {
                $result[$key] = (string) $value;
            }
        }

        return $result;
    }
}
