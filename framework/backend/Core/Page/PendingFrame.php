<?php

declare(strict_types=1);

namespace Hilos\Core\Page;

use Hilos\Core\Daemon\PageSubscriptionContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableFacetsSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRenderedSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRowFocusSignalDTO;
use SensitiveParameter;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;

/**
 * One frame held before its guards run, waiting to learn who is behind its connection (HIL-599).
 *
 * The connection is identified in the worker that owns the WebSocket lifecycle and judged
 * in the worker serving the page, so a frame can arrive before the identity crosses the RT
 * sync. Judging it then would call a signed-in person a guest and answer 401. The frame is
 * held here instead and dispatched again once the answer lands, or once the deadline says
 * it will not ({@see PageSignalRouter::releasePendingFrames}).
 *
 * A table viewport frame is also held here by the test-only table lag (HIL-1020), which
 * keeps it until that many milliseconds have passed since it arrived. The frame carries
 * when it arrived rather than when it may go, because the lag is read live: taking it off
 * lets the frame go at the next sweep instead of when the lag it came in under runs out.
 *
 * The record keeps the raw frame and, for a worker's parked subscribe, its original
 * page registration. A current frame resumes through the usual dispatch steps.
 */
final class PendingFrame
{
    /** Worker mirror registered for this parked subscribe after dispatch. */
    public ?PageSubscriptionContext $pageAnswer = null;

    /**
     * @param string $acceptKey Accept key of the connection whose identity is awaited
     * @param PendingFrameKind $kind Which door the frame was stopped at
     * @param WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO|WebSocketActionSignalDTO
     *     |WebSocketTableViewportSignalDTO|WebSocketTableFacetsSignalDTO|WebSocketTableRenderedSignalDTO
     *     |WebSocketTableRowFocusSignalDTO $data Frame as it arrived
     * @param string $source Signal source the frame was dispatched with
     * @param string $name Signal name the frame was dispatched with (page name for the page doors)
     * @param float $arrivedAt Unix seconds, with microseconds, when the frame arrived and was held
     * @param float $deadline Unix seconds after which the frame is judged whether or not the identity arrived
     * @param ?string $userActionKey Analytics attempt key for an action, or null
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly PendingFrameKind $kind,
        public readonly WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO
            |WebSocketActionSignalDTO|WebSocketTableViewportSignalDTO|WebSocketTableFacetsSignalDTO
            |WebSocketTableRenderedSignalDTO|WebSocketTableRowFocusSignalDTO $data,
        public readonly string $source,
        public readonly string $name,
        public readonly float $arrivedAt,
        public readonly float $deadline,
        #[SensitiveParameter] public readonly ?string $userActionKey = null,
    ) {
    }
}
