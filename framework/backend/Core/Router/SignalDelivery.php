<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Closure;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Utils\Logger;

/** Delivery class declared by a signal payload and carried in its envelope. */
enum SignalDelivery: string
{
    case Confirmed = 'confirmed';
    case Unconfirmed = 'unconfirmed';

    public const string META_KEY = 'delivery';

    /**
     * @param SignalDTO $signal Queued or deserialized signal
     * @return self Delivery class, confirmed by default
     */
    public static function of(SignalDTO $signal): self
    {
        return ($signal->meta[self::META_KEY] ?? null) === self::Unconfirmed->value ? self::Unconfirmed : self::Confirmed;
    }

    /**
     * @param string $message Master's diagnostic for a signal it could not deliver
     * @param ?Closure(string): void $confirmedLog Usual writer at this boundary, warning by default
     */
    public function logDrop(string $message, ?Closure $confirmedLog = null): void
    {
        if ($this === self::Unconfirmed) {
            Logger::debug($message);
        } else {
            ($confirmedLog ?? Logger::warning(...))($message);
        }
    }

    /**
     * @param SignalDTO $signal Signal being delivered
     * @return bool Whether the transport expects a report from the agent handler
     */
    public static function confirms(SignalDTO $signal): bool
    {
        return self::usesAgentOrder($signal) && self::of($signal) === self::Confirmed;
    }

    /**
     * @param SignalDTO $signal Envelope entering the master-worker transport
     * @return bool Whether the signal joins ordinary agent address order
     */
    public static function usesAgentOrder(SignalDTO $signal): bool
    {
        return $signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL
            && !isset($signal->meta[PageHandoffIdentity::META_PROOF]);
    }
}
