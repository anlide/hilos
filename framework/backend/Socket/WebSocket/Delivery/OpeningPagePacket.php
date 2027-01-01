<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Hilos\Constants\SignalTypeConstants;

/** Parts collected on one socket between the opening hold and its completion. */
final class OpeningPagePacket
{
    /** @var list<string> Prepared envelopes in their order within the opening */
    public private(set) array $parts = [];

    public private(set) int $textBytes = 0;
    public private(set) ?TranslationDelivery $translation = null;
    public private(set) ?string $staleness = null;
    public private(set) bool $answered = false;
    private bool $refused = false;

    /** @param string $deliveryId Scope of the original held opening */
    public function __construct(public readonly string $deliveryId)
    {
    }

    /** @param DeliveryFrame $frame Admitted part of this held opening */
    public function append(DeliveryFrame $frame): void
    {
        if ($this->refused) {
            return;
        }
        $this->parts[] = $frame->json;
        $this->textBytes += strlen($frame->json);
        if ($frame->getType() === SignalTypeConstants::PAGE_RESPONSE) {
            $this->answered = true;
            $this->translation = $frame->translation;
        } elseif ($frame->pageDeliveryId === null) {
            $this->staleness = $frame->json;
        }
    }

    /** @return bool Whether the socket accepted or refused the whole answer of this run */
    public function hasOutcome(): bool
    {
        return $this->answered || $this->refused;
    }

    /** The numbered whole answer failed admission before reaching the queue. */
    public function refuse(): void
    {
        $this->refused = true;
    }

    /** @param DeliveryCleanup $cleanup Owner of retired packet contents */
    public function seal(DeliveryCleanup $cleanup): void
    {
        if ($this->answered && !$this->refused) {
            return;
        }

        $parts = $this->parts;
        $this->parts = $this->staleness === null ? [] : [$this->staleness];
        $this->textBytes = $this->staleness === null ? 0 : strlen($this->staleness);
        $this->translation = null;
        $this->answered = false;
        $cleanup->retire($parts);
    }
}
