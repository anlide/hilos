<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * What is proven about the life of one WebSocket connection at the moment it was read.
 *
 * Moments are UTC epoch milliseconds of the source node. The two bounds of an unknown end stay
 * apart: neither of them is the moment the visitor left.
 */
final readonly class AnalyticsWsConnectionEvidence
{
    /**
     * @param int $connectionId Row number of the connection, the cursor of the next page
     * @param ?int $openedTs Proven opening, or null when only an attachment or a close is loaded
     * @param ?int $lastPresentTs Last moment the connection is proven to be there, or null without a proven opening
     * @param ?int $closedTs Recorded close, or null when none is loaded
     * @param ?int $endedByTs Moment by which its master launch had ended, or null when unknown or contradicted
     * @param AnalyticsWsConnectionState $state What these facts and the current runtime prove
     * @param bool $incomplete Whether a part of this history is missing or contradicts another
     * @param ?int $contradictedFromTs First source moment at which the recorded bounds disagree
     * @param ?int $recordedRunEndTs Original run bound when contradicted by later presence or close
     */
    public function __construct(
        public int $connectionId,
        public ?int $openedTs,
        public ?int $lastPresentTs,
        public ?int $closedTs,
        public ?int $endedByTs,
        public AnalyticsWsConnectionState $state,
        public bool $incomplete,
        public ?int $contradictedFromTs = null,
        public ?int $recordedRunEndTs = null,
    ) {
    }
}
