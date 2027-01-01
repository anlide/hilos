<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\PageRerouteRefusalSource;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\PageSubscription;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\Socket\WebSocket\DTO\PageSubscriptionProof;
use JsonException;
use stdClass;

/** Immutable application text prepared once per broadcast and shared by recipient queues. */
final class DeliveryFrame
{
    /** Page refusal recognized by the socket and its coalescer. */
    public const string PAGE_FRAME_ERROR = 'subscription_page_error';

    public const string outcome = 'outcome';
    public const string time = 'time';
    public const string translationOpening = 'translationOpening';

    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * @param string $json Prepared text, reused unchanged until a payload is merged
     * @param ?stdClass $envelope Recognized application envelope, otherwise an opaque text boundary
     * @param bool $subscriptionResponse Full subscription answer, never a mergeable patch
     * @param bool $urgent Explicit server-side response correlation
     * @param ?string $pageDeliveryId Exact subscription token, when stamped by the page producer
     * @param bool $recovery Whether the socket accepted this control under a recovery lifetime
     * @param ?PageRerouteRefusalSource $reroute Registration owed a refusal while the frame waits for the socket
     * @param bool $subscriptionIndependentRefusal Whether a master already proved this correlated refusal
     * @param ?Closure(): ?PageSubscription $nodeRecovery NODE registration while its original recovery scope still holds
     * @param bool $nodeUpdateRecovery Whether the guard also requires the exact lost NODE update
     * @param ?Closure(): bool $groupAuthority Original group membership to check at the socket
     * @param ?TranslationDelivery $translation Original language decision checked before starting this frame
     * @param ?TranslationDelivery $retainedHandshake Authority for a decision rescued from a canceled page packet
     */
    private function __construct(
        public readonly string $json,
        private readonly ?stdClass $envelope,
        public readonly bool $subscriptionResponse,
        private readonly bool $urgent,
        public readonly ?string $pageDeliveryId,
        public readonly bool $recovery = false,
        public readonly ?PageRerouteRefusalSource $reroute = null,
        public readonly bool $subscriptionIndependentRefusal = false,
        public readonly ?Closure $nodeRecovery = null,
        public readonly bool $nodeUpdateRecovery = false,
        public readonly ?Closure $groupAuthority = null,
        public readonly ?TranslationDelivery $translation = null,
        public readonly ?TranslationDelivery $retainedHandshake = null,
    ) {
    }

    /**
     * Arbitrary public sendFrame text remains an ordered compatibility boundary.
     * JSON is decoded once at this preparation boundary, never on queue insertion or release.
     *
     * @param string $json Prepared transport text
     * @param bool $subscriptionResponse Whether this is a complete initial page response
     * @param bool $urgent Whether the sender correlated a response to an accepted request
     * @param ?string $pageDeliveryId Exact subscription token for an addressed page frame
     * @return self Immutable prepared frame
     */
    public static function fromJson(
        string $json, bool $subscriptionResponse = false, bool $urgent = false, ?string $pageDeliveryId = null,
    ): self {
        $envelope = json_decode($json);
        if (!$envelope instanceof stdClass
            || !isset($envelope->{SignalPayloadConstants::FIELD_TYPE})
            || !is_string($envelope->{SignalPayloadConstants::FIELD_TYPE})
            || !property_exists($envelope, SignalPayloadConstants::FIELD_DATA)
        ) {
            $envelope = null;
        }

        return new self($json, $envelope, $subscriptionResponse, $urgent, $pageDeliveryId);
    }

    /**
     * @param array<string, mixed>|stdClass $envelope Existing wire envelope; objects retain JSON map identity
     * @param bool $subscriptionResponse Whether this is a complete initial page response
     * @param bool $urgent Whether the sender correlated a response to an accepted request
     * @param ?string $pageDeliveryId Subscription token retained when coalescing page frames
     * @return self Prepared frame detached from the caller's mutable objects
     * @throws InvalidFormatException When the envelope cannot be encoded as JSON
     */
    public static function fromEnvelope(
        array|stdClass $envelope, bool $subscriptionResponse = false, bool $urgent = false, ?string $pageDeliveryId = null,
    ): self {
        try {
            return self::fromJson(json_encode($envelope, self::JSON_FLAGS), $subscriptionResponse, $urgent, $pageDeliveryId);
        } catch (JsonException $exception) {
            throw new InvalidFormatException('Delivery envelope cannot be encoded', previous: $exception);
        }
    }

    /**
     * @internal The budgeted protected-mode encoder already owns the same typed payload.
     * @param string $json Fully prepared application frame
     * @param array<string, string|bool|null> $state Scalar protected-mode fields from the prepared envelope
     * @return self Prepared ordinary control frame with its known envelope
     */
    public static function fromPreparedProtectedMode(string $json, array $state): self
    {
        $envelope = (object)[
            SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::PROTECTED_MODE,
            SignalPayloadConstants::FIELD_DATA => (object)$state,
        ];

        return new self($json, $envelope, false, false, null);
    }

    /**
     * @param string $scope Socket-local scope of a terminal page answer
     * @param ?PageRerouteRefusalSource $reroute Original registration when a synthetic subscribe is refused
     * @return self Prepared text with the scope admitted by the socket
     */
    public function withPageScope(string $scope, ?PageRerouteRefusalSource $reroute = null): self
    {
        // A numbered answer already carries the opening that produced it. A later scope cannot replace it.
        if ($this->numberedPage() !== null && $scope !== $this->pageDeliveryId) {
            return $this;
        }

        return new self($this->json, $this->envelope, $this->subscriptionResponse, $this->urgent, $scope, reroute: $reroute);
    }

    /** @return ?string Original page of a numbered whole answer, refusal or move */
    public function numberedPage(): ?string
    {
        if (!in_array($this->getType(), [
            SignalTypeConstants::PAGE_RESPONSE, self::PAGE_FRAME_ERROR, SignalConstants::PAGE_MOVED,
        ], true)) {
            return null;
        }
        $data = $this->envelope->{SignalPayloadConstants::FIELD_DATA};
        if (!$data instanceof stdClass || !isset($data->{PageResponseSignalData::translationRevision})) {
            return null;
        }

        $page = $data->{PageResponseSignalData::page} ?? null;

        return is_string($page) ? $page : null;
    }

    /**
     * @param int $opening Browser subscribe ordinal of the admitted socket opening
     * @return self Addressed copy retaining the transport conditions and the shape of nested JSON
     * @throws InvalidFormatException When the ordinal or resulting envelope cannot travel on the wire
     */
    public function withTranslationOpening(int $opening): self
    {
        if (!TabTranslationDecision::isSafeNumber($opening) || $this->numberedPage() === null) {
            throw new InvalidFormatException('Expected a numbered page answer and a positive safe opening');
        }
        $envelope = clone $this->envelope;
        $data = clone $envelope->{SignalPayloadConstants::FIELD_DATA};
        $data->{self::translationOpening} = $opening;
        $envelope->{SignalPayloadConstants::FIELD_DATA} = $data;
        try {
            $json = json_encode($envelope, self::JSON_FLAGS);
        } catch (JsonException $exception) {
            throw new InvalidFormatException('Numbered page answer cannot be encoded', previous: $exception);
        }

        return new self(
            $json, $envelope, $this->subscriptionResponse, $this->urgent, $this->pageDeliveryId,
            $this->recovery, $this->reroute, $this->subscriptionIndependentRefusal, $this->nodeRecovery,
            $this->nodeUpdateRecovery, $this->groupAuthority, $this->translation,
        );
    }

    /**
     * @param TranslationDelivery $translation Decision tied to this physical recipient
     * @return self Addressed copy retaining the original scope and group authority
     */
    public function withTranslation(TranslationDelivery $translation): self
    {
        return new self(
            $this->json, $this->envelope, $this->subscriptionResponse, $this->urgent, $this->pageDeliveryId,
            $this->recovery, $this->reroute, $this->subscriptionIndependentRefusal, $this->nodeRecovery,
            $this->nodeUpdateRecovery, $this->groupAuthority, $translation,
        );
    }

    /**
     * @param TranslationDelivery $decision Original socket decision to recheck if a page cancellation would discard the handshake
     * @return self Unchanged session reply with authority to survive the page hold
     */
    public function withRetainedHandshake(TranslationDelivery $decision): self
    {
        return new self($this->json, $this->envelope, false, $this->urgent, null, retainedHandshake: $decision);
    }

    /**
     * @param string $deliveryId Exact request or opening authorizing the recovery control
     * @param ?Closure(): ?PageSubscription $nodeRecovery Live registration for an exact NODE bind
     * @param bool $nodeUpdateRecovery Whether the guard requires the exact lost NODE update
     * @return self Prepared text with the local lifetime of the accepted recovery
     */
    public function withRecoveryScope(string $deliveryId, ?Closure $nodeRecovery = null, bool $nodeUpdateRecovery = false): self
    {
        return new self(
            $this->json, $this->envelope, $this->subscriptionResponse, $this->urgent, $deliveryId,
            recovery: true, nodeRecovery: $nodeRecovery, nodeUpdateRecovery: $nodeUpdateRecovery,
        );
    }

    /** @return self Correlated transport refusal that remains owed if a held subscription is canceled */
    public function withSubscriptionIndependentRefusal(): self
    {
        return new self($this->json, $this->envelope, false, $this->urgent, null, subscriptionIndependentRefusal: true);
    }

    /**
     * @param Closure(): bool $current Whether the original membership still owns this delivery
     * @return self Prepared text that keeps the original membership through socket packing
     */
    public function withGroupAuthority(Closure $current): self
    {
        return new self($this->json, $this->envelope, $this->subscriptionResponse, $this->urgent, null, groupAuthority: $current);
    }

    /** @return ?string Signal name, or null for opaque text */
    public function getType(): ?string
    {
        return $this->envelope?->{SignalPayloadConstants::FIELD_TYPE};
    }

    /** @return ?stdClass Detached wire envelope, retaining empty maps and lists */
    public function getEnvelope(): ?stdClass
    {
        return self::copyValue($this->envelope);
    }

    /** @return ?string Proof attached to the page response, if any */
    public function pageSubscriptionProof(): ?string
    {
        $data = $this->envelope?->{SignalPayloadConstants::FIELD_DATA};

        return $data instanceof stdClass ? PageSubscriptionProof::read($data->{PageSubscriptionProof::pageSubscriptionProof} ?? null) : null;
    }

    /** @return bool Whether metadata makes this an independently observable event */
    public function isEvent(): bool
    {
        $data = $this->envelope?->{SignalPayloadConstants::FIELD_DATA};
        foreach ([SignalPayloadConstants::FIELD_REQUEST_ID, self::outcome] as $key) {
            if (($this->envelope !== null && property_exists($this->envelope, $key))
                || ($data instanceof stdClass && property_exists($data, $key))
            ) {
                return true;
            }
        }

        return $this->subscriptionResponse || $this->groupAuthority !== null || $this->numberedPage() !== null;
    }

    /** @return bool Whether this response starts a fresh immediate window */
    public function isUrgent(): bool
    {
        if ($this->urgent || in_array($this->getType(), [SignalTypeConstants::TABLE_WINDOW, SignalTypeConstants::TABLE_WINDOW_REFUSED], true)) {
            return true;
        }

        return in_array($this->getType(), [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR], true)
            && $this->envelope !== null
            && (isset($this->envelope->{SignalPayloadConstants::FIELD_REQUEST_ID})
                || isset($this->envelope->{SignalPayloadConstants::FIELD_DATA}->{SignalPayloadConstants::FIELD_REQUEST_ID}));
    }

    /**
     * @param mixed $value JSON value copied without a serialization roundtrip
     * @return mixed Detached JSON value
     */
    private static function copyValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $copy = new stdClass();
            foreach (get_object_vars($value) as $key => $child) {
                $copy->{$key} = self::copyValue($child);
            }

            return $copy;
        }
        if (is_array($value)) {
            return array_map(self::copyValue(...), $value);
        }

        return $value;
    }
}
