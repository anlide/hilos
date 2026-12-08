<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;

/** Master-local refusal permission carried with an ordinary browser action. */
class ActionRequestSource extends SignalSource
{
    /**
     * @param SignalSourceInterface $source Application source of the action
     * @param bool $refusalAllowed Whether the original route allows a synthetic refusal
     */
    public function __construct(SignalSourceInterface $source, public private(set) bool $refusalAllowed = false)
    {
        parent::__construct($source->getSource(), $source->getType(), $source->getIndex());
    }

    /** Records the socket node's verdict once its original route is resolved. */
    public function allowRefusal(): void
    {
        $this->refusalAllowed = true;
    }

    /**
     * @param SignalDTO $signal Original action envelope
     * @return ?WebSocketActionSignalDTO Ordinary browser action with a reply correlation
     */
    public static function trackedAction(SignalDTO $signal): ?WebSocketActionSignalDTO
    {
        $action = $signal->data;
        if (!$action instanceof WebSocketActionSignalDTO || $signal->signalType->getType() !== SignalTypeConstants::ACTION
            || $signal->signalSource->getSource() !== SignalSource::WEBSOCKET || $action->action !== $signal->signalName->getName()
            || $action->requestId === null || $action->requestId === '' || SignalDelivery::of($signal) === SignalDelivery::Unconfirmed
            || in_array($action->action, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL], true)) {
            return null;
        }
        return $action;
    }
}
