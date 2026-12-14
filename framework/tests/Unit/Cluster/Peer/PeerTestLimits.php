<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerHandshakeLimits;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;

/** Transport limits sent by the hand-built peers in unit fixtures. */
final class PeerTestLimits
{
    /** @return PeerHandshakeLimits Default effective transport ceilings */
    public static function onWire(): PeerHandshakeLimits
    {
        $catalog = EnvCatalogStub::getCatalog();
        return new PeerHandshakeLimits(
            $catalog[EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name][EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE],
            $catalog[EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name][EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE],
            $catalog[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name][EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE],
        );
    }
}
