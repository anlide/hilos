<?php

declare(strict_types=1);

namespace Hilos\DaemonSection;

use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Core\Exception\InvalidFormatException;

/** One master's last known view of its election and saved-set quorum. */
final readonly class DaemonConsensusPicture
{
    /**
     * @param ConsensusRole $role Local election role
     * @param int $term Local election term
     * @param ?string $leaderId Leader this node recognises
     * @param int $onlineMasters Live voter pairs seen at the last observation
     * @param int $masters Saved voter-set size
     * @param int $quorumSize Majority threshold
     * @throws InvalidFormatException When the term, leader, or quorum counts are invalid
     */
    public function __construct(
        public ConsensusRole $role,
        public int $term,
        public ?string $leaderId,
        public int $onlineMasters,
        public int $masters,
        public int $quorumSize,
    ) {
        if ($term < 0 || $leaderId === '' || $onlineMasters < 0 || $masters < 1 || $quorumSize < 1
            || $onlineMasters > $masters || $quorumSize > $masters) {
            throw new InvalidFormatException('Daemon consensus picture carries an invalid term, leader, or quorum');
        }
    }

    /**
     * @param ConsensusInspection $consensus Master's live election view
     * @return ?self The saved-set picture once the master has a usable voter set
     * @throws InvalidFormatException When the measured state violates the picture contract
     */
    public static function fromInspection(ConsensusInspection $consensus): ?self
    {
        $online = $consensus->onlineMasterCount();
        $masters = $consensus->masterSetSize();
        $quorum = $consensus->quorumSize();
        if ($online === null || $masters === null || $quorum === null) {
            return null;
        }
        return new self($consensus->consensusRole(), $consensus->term(), $consensus->leaderId(), $online, $masters, $quorum);
    }
}
