<?php

declare(strict_types=1);

namespace Hilos\Socket;

use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidFormatException;

/** A delivery refusal and the moment a busy agent expects to become available. */
final readonly class DeliveryRefusal
{
    /**
     * @param DeliveryRefusalReason $reason Reason the recipient refused the delivery
     * @param ?int $until End of a busy declaration in UTC epoch milliseconds, required only for Busy
     * @throws InvalidFormatException When the reason and the presence of the moment are inconsistent
     */
    public function __construct(public DeliveryRefusalReason $reason, public ?int $until = null)
    {
        if (($reason === DeliveryRefusalReason::Busy) !== ($until !== null)) {
            throw new InvalidFormatException('A busy refusal requires until and every other refusal omits it');
        }
    }

    /**
     * @param string $signalName Name of the original signal
     * @param ?string $addressee Addressed agent, absent for an unrouted signal
     * @return string Journal line shared by the master and the sender's worker
     */
    public function describe(string $signalName, ?string $addressee): string
    {
        $address = $addressee === null ? "Signal {$signalName}" : "Signal {$signalName} to {$addressee}";
        $message = "{$address} refused: {$this->reason->value}";
        if ($this->until === null) {
            return $message;
        }

        $seconds = intdiv($this->until, TimeConstants::MS_PER_SECOND);
        $milliseconds = $this->until % TimeConstants::MS_PER_SECOND;
        if ($milliseconds < 0) {
            --$seconds;
            $milliseconds += TimeConstants::MS_PER_SECOND;
        }
        return $message . ' until ' . gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $milliseconds);
    }
}
