<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Core\Exception\InvalidFormatException;

/** Terminal hosting fact the node retains until the leader's picture accounts for it. */
final class HostedAgentFailure extends BaseDTO
{
    public const string FIELD_REASON = 'reason';

    /**
     * @param HostedAgentFailureKey $key Failed local order
     * @param string $reason Original diagnosis from the worker or executor
     * @param int $authorityTerm Authority recognized when the order failed
     * @param bool $workerStarted Whether the worker had confirmed that exact order
     */
    public function __construct(
        public readonly HostedAgentFailureKey $key,
        public readonly string $reason,
        public readonly int $authorityTerm,
        public readonly bool $workerStarted,
    ) {
    }

    /**
     * @param array<string, mixed> Wire fact from the host
     * @return static Restored failure
     * @throws PeerTransportException When the identity or diagnosis is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $reason = self::requireString($data, self::FIELD_REASON);
            $term = self::requireInt($data, PeerDTO::FIELD_AUTHORITY_TERM);
            $started = self::requireBool($data, PlacementRecord::FIELD_WORKER_STARTED);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if ($term < 0) {
            throw new PeerTransportException('Hosted agent failure requires a nonnegative authority term');
        }

        return new static(HostedAgentFailureKey::fromArray($data), $reason, $term, $started);
    }

    /** @return array<string, mixed> Exact order and original diagnosis */
    public function toArray(): array
    {
        return $this->key->toArray() + [
            self::FIELD_REASON => $this->reason,
            PeerDTO::FIELD_AUTHORITY_TERM => $this->authorityTerm,
            PlacementRecord::FIELD_WORKER_STARTED => $this->workerStarted,
        ];
    }
}
