<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use ReflectionMethod;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Socket\Server\AbstractServer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use SplQueue;

/** A departing master holds its peer links until queued frames are written (HIL-1207). */
final class PeerServerShutdownReadinessTest extends TestCase
{
    public function testPeerServerWaitsForQueuedOutputOnItsLinks(): void
    {
        $server = new PeerServer(
            '127.0.0.1', 0, NodeIdentity::of('a', 'Node A', NodeRole::Master, []), [], PeerTestTls::unread(), PeerTestMarkers::shared(),
        );
        $link = new ReflectionClass(PeerLink::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(PeerLink::class, 'server')->setValue($link, $server);
        new ReflectionProperty(PeerLink::class, 'outboundSegments')->setValue($link, new SplQueue());
        new ReflectionProperty(PeerLink::class, 'stagedOutbound')->setValue($link, new SplQueue());
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($server, $link);

        $this->assertTrue($server->isReadyToShutdown());

        $link->sendEncodedFrame('{}');
        $this->assertFalse($server->isReadyToShutdown());

        $server->removeClient($link);
        $this->assertTrue($server->isReadyToShutdown());
    }
}
