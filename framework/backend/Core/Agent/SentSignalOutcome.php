<?php

declare(strict_types=1);

namespace Hilos\Core\Agent;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;

/** Terminal delivery of one signal sent by an agent on this worker. */
final readonly class SentSignalOutcome
{
    /**
     * @param int $sendId Worker-local number returned to the sender
     * @param string $signalName Name of the signal the agent sent
     * @param ?string $addressee Address chosen by the router, absent before routing
     * @param DeliveryOutcome $outcome Terminal delivery outcome
     * @param ?DeliveryRefusal $refusal Reason and busy deadline for a refused delivery
     * @throws InvalidFormatException When the number or the refusal details are inconsistent
     */
    public function __construct(
        public int $sendId,
        public string $signalName,
        public ?string $addressee,
        public DeliveryOutcome $outcome,
        public ?DeliveryRefusal $refusal = null,
    ) {
        if ($sendId < 1 || ($outcome === DeliveryOutcome::Refused) !== ($refusal !== null)) {
            throw new InvalidFormatException('An agent signal outcome requires a positive sendId and a reason only for refused');
        }
    }

    /** @return string Journal entry for this send */
    public function describe(): string
    {
        if ($this->refusal !== null) {
            return $this->refusal->describe($this->signalName, $this->addressee);
        }
        $address = $this->addressee === null ? '' : " to {$this->addressee}";
        return "Signal {$this->signalName}{$address}: {$this->outcome->value}";
    }
}
