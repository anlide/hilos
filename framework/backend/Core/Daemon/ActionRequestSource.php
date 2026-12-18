<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;

/** Master-local page association and independent refusal authority for a browser action. */
class ActionRequestSource extends SignalSource
{
    /** Browser text for a refusal proved before handoff. */
    public const string UNDELIVERED_REASON = 'This action is not available right now; try again later';

    /**
     * @param SignalSourceInterface $source Application source of the action
     * @param bool $refusalAllowed Whether the original route allows a synthetic refusal
     * @param ?ActionPageDelivery $pageDelivery Original page attempt selected on this master
     */
    public function __construct(
        SignalSourceInterface $source,
        public private(set) bool $refusalAllowed = false,
        public private(set) ?ActionPageDelivery $pageDelivery = null,
    ) {
        parent::__construct($source->getSource(), $source->getType(), $source->getIndex());
    }

    /** @param ActionPageDelivery $delivery Proven original attempt at this action's address */
    public function bindPageDelivery(ActionPageDelivery $delivery): void
    {
        $this->pageDelivery ??= $delivery;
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

    /**
     * @param SignalDTO $signal Addressed application frame from a master
     * @param string $acceptKey Physical socket to which the refusal was addressed
     * @return bool Whether the daemon already settled a correlated transport refusal
     */
    public static function isUndeliveredRefusal(SignalDTO $signal, string $acceptKey): bool
    {
        $target = $signal->data;
        return $signal->signalSource->getSource() === SignalSource::DAEMON
            && $signal->signalType->getType() === SignalTypeConstants::WS_USER
            && $signal->signalName->getName() === SignalConstants::ACTION_ERROR
            && $target instanceof WebSocketSignalData && $target->targetAcceptKey === $acceptKey
            && $target->data instanceof PageActionErrorSignalData && $target->data->reason === self::UNDELIVERED_REASON
            && $target->data->requestId !== null && $target->data->requestId !== '';
    }
}
