<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Utils\Logger;

/** The same browser refusal before numbering and on a never-handed position. */
final class PeerUploadActionReply
{
    /**
     * @param WebSocketActionSignalDTO $action Original browser address, action name and request id
     * @return PeerFrameReply One-shot outcome owned by the queue and then by its numbered position
     */
    public static function forAction(WebSocketActionSignalDTO $action): PeerFrameReply
    {
        $error = self::refusal($action);
        return new PeerFrameReply(PeerSignalDTO::MESSAGE_TYPE, static function () use ($error): void {
            try {
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
                    new SignalName(SignalConstants::ACTION_ERROR), $error);
            } catch (InvalidArgumentException $failure) {
                Logger::warning('Could not queue an upload action refusal: ' . $failure->getMessage());
            }
        });
    }

    /**
     * @param WebSocketActionSignalDTO $action Action whose admission was refused
     * @return WebSocketSignalData Error addressed to the socket that made this request
     */
    public static function refusal(WebSocketActionSignalDTO $action): WebSocketSignalData
    {
        return new WebSocketSignalData(new PageActionErrorSignalData(
            $action->action, 'The upload action could not be delivered. Please try again.', $action->requestId,
        ), targetAcceptKey: $action->acceptKey);
    }
}
