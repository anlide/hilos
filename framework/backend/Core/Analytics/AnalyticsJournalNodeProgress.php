<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * How far the journal of one required node is proven to be loaded, as {@see AnalyticsJournalProgress} read it.
 *
 * Unknown and behind are different answers: a node without {@see self::$coveredThroughTs} has proven
 * nothing, and one that has it is complete through that moment however long ago it was.
 */
final readonly class AnalyticsJournalNodeProgress
{
    /**
     * @param string $nodeId Node of the journal
     * @param bool $online Whether the node is reachable now; false as well for one the register no longer lists
     * @param ?int $coveredThroughTs Inclusive moment on the node's clock, in milliseconds, or null when nothing is proven
     * @param ?int $confirmedTs Moment the proof was taken, in milliseconds, or null without a proof
     * @param ?bool $quiet Whether the journal was empty at the proven moment, and at no other; null without a proof
     * @param ?string $gapFile File that vanished without a receipt and holds the proven moment back, or null when none did
     * @param ?int $lossCount Losses registered for the node, or null in a reading that did not count them
     * @param ?int $lostEvents Events those losses count together, or null in a reading that did not count them
     */
    public function __construct(
        public string $nodeId,
        public bool $online,
        public ?int $coveredThroughTs,
        public ?int $confirmedTs,
        public ?bool $quiet,
        public ?string $gapFile,
        public ?int $lossCount = null,
        public ?int $lostEvents = null,
    ) {
    }

    /**
     * @param int $atMs Moment to measure from, in milliseconds
     * @return ?int Milliseconds the proof is behind that moment, or null when nothing is proven
     */
    public function lagMs(int $atMs): ?int
    {
        return $this->coveredThroughTs === null ? null : max(0, $atMs - $this->coveredThroughTs);
    }
}
