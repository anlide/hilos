<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\InvalidArgumentException;

/** One witness for a previously issued number, ready for a new snapshot. */
final readonly class AnalyticsVisitHoldPlan
{
    private const string SOURCE_KEY = '/\A(?:action:[a-f0-9]{32}|view:[a-f0-9]{32}:[0-9]{1,10}'
        . '|boundary:-?[0-9]{1,19}:(?:' . AnalyticsPersonEvent::SIGN_IN . '|' . AnalyticsPersonEvent::SIGN_OUT
        . '|' . AnalyticsPersonEvent::TAKEOVER_START . '|' . AnalyticsPersonEvent::TAKEOVER_STOP
        . '):[0-9]{0,20}:[0-9]{1,20}:[0-9]{0,20}:[0-9]{1,20})\z/';

    /**
     * @param int $visitNo Issued visit number
     * @param ?AnalyticsVisitParticipant $participant Participant of the numbered record, null if unknown
     * @param AnalyticsPresenceSegment|string $evidence Clipped connection interval or complete matcher key
     * @throws InvalidArgumentException When the number, interval or source key is invalid
     */
    public function __construct(
        public int $visitNo,
        public ?AnalyticsVisitParticipant $participant,
        public AnalyticsPresenceSegment|string $evidence,
    ) {
        if ($visitNo < 1) {
            throw new InvalidArgumentException('A hold requires an issued visit number.');
        }
        if ($evidence instanceof AnalyticsPresenceSegment) {
            if ($evidence->connectionId < 1 || $evidence->startedTs > $evidence->lastPresentTs) {
                throw new InvalidArgumentException('A held connection requires its id and an ordered interval.');
            }
        } elseif (preg_match(self::SOURCE_KEY, $evidence) !== 1) {
            throw new InvalidArgumentException('A held event requires an action, view or boundary occurrence key.');
        }
    }

    /** @return string Identity within one snapshot, independent of insertion order and generated ids */
    public function key(): string
    {
        return implode(':', [
            $this->visitNo, $this->participant?->kind->value, $this->participant?->userId, $this->participant?->subjectUserId,
            $this->evidence instanceof AnalyticsPresenceSegment
                ? implode(':', [$this->evidence->connectionId, $this->evidence->startedTs, $this->evidence->lastPresentTs])
                : $this->evidence,
        ]);
    }
}
