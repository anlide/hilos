<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** Arguments of a page release, flattened into its addressed topic record. */
final readonly class ConnectionsPageRelease
{
    public const string FIELD_AGENT_ID = 'agentId';
    public const string FIELD_PAGE = 'page';
    public const string FIELD_DELIVERY_ID = 'deliveryId';

    /**
     * @param string $agentId Full agent id including its index when present
     * @param string $page Page opened on the addressed agent
     * @param string $deliveryId Delivery id issued by the socket master for the original opening
     * @throws PeerTransportException When a page release argument is empty
     */
    public function __construct(public string $agentId, public string $page, public string $deliveryId)
    {
        if ($agentId === '' || $page === '' || $deliveryId === '') {
            throw new PeerTransportException('A page release requires a nonempty agentId, page, and deliveryId');
        }
    }

    /** @return int Useful bytes carried by the release arguments */
    public function usefulBytes(): int
    {
        return strlen($this->agentId) + strlen($this->page) + strlen($this->deliveryId);
    }

    /** @return array<string, string> Flat page release fields of an addressed order */
    public function toArray(): array
    {
        return [
            self::FIELD_AGENT_ID => $this->agentId,
            self::FIELD_PAGE => $this->page,
            self::FIELD_DELIVERY_ID => $this->deliveryId,
        ];
    }
}
