<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;

/** Terminal result of one enable or disable request from an agent. */
final readonly class ProtectedModeRequestOutcome
{
    /**
     * @param DeliveryOutcome $outcome Recipient decision or transport result
     * @param ?DeliveryRefusal $refusal Reason and any busy deadline
     * @param ?string $freezeId Generation for a successful clustered enable
     */
    public function __construct(
        public DeliveryOutcome $outcome,
        public ?DeliveryRefusal $refusal = null,
        public ?string $freezeId = null,
    ) {
    }
}
