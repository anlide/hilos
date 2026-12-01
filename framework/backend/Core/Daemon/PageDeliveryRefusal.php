<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;

/** The address and kind of a subscription refusal, independent of the original request parameters. */
final readonly class PageDeliveryRefusal
{
    /**
     * @param string $acceptKey Connection that issued the request
     * @param string $page Requested page, resolved from the payload or the route
     * @param ?string $deliveryId Internal attempt token when tracked
     * @param bool $update Whether only a service completion is owed
     * @param ?PageHandoffIdentity $identity Connection identity for a terminal handoff refusal
     */
    private function __construct(
        public string $acceptKey,
        public string $page,
        public ?string $deliveryId,
        public bool $update,
        public ?PageHandoffIdentity $identity,
    ) {
    }

    /**
     * @param SignalDTO $signal Request considered for refusal by the sender
     * @return ?self Reply address when the signal is a subscription, tracked update or identity handoff
     */
    public static function forSignal(SignalDTO $signal): ?self
    {
        $data = $signal->data;
        $type = $signal->signalType->getType();
        if ($data instanceof WebSocketPageUpdateSubscriptionSignalDTO && $type === SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION) {
            return new self($data->acceptKey, $data->page ?? $signal->signalName->getName(), $data->deliveryId, true, null);
        }
        if (!$data instanceof WebSocketPageSubscribeSignalDTO) {
            return null;
        }
        $identity = $data->deliveryId === null ? null : PageHandoffIdentity::fromMeta($signal->meta);
        if ($identity === null && $type !== SignalTypeConstants::PAGE_SUBSCRIBE) {
            return null;
        }
        return new self($data->acceptKey, $data->page ?? $signal->signalName->getName(), $data->deliveryId, false, $identity);
    }
}
