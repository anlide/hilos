<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** Historical release waiting behind earlier writes to its recipient. */
final readonly class ConnectionsPageReleaseRequest
{
    /**
     * @param string $start Authenticated start of the original recipient
     * @param string $acceptKey Connection that opened the page
     * @param ConnectionsPageRelease $release Exact opening at the recipient
     */
    public function __construct(public string $start, public string $acceptKey, public ConnectionsPageRelease $release)
    {
    }

    /**
     * @param int $id Next number at publication
     * @param string $nodeId Recipient of the original opening
     * @return ConnectionsOrder Addressed release with the original start
     * @throws PeerTransportException When the address or order number is invalid
     */
    public function bind(int $id, string $nodeId): ConnectionsOrder
    {
        return new ConnectionsOrder($id, $nodeId, $this->start, ConnectionsOrderKind::ReleasePage, $this->acceptKey, pageRelease: $this->release);
    }
}
