<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\PeerProtocol;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for peer wire-protocol version compatibility (HIL-178).
 */
final class PeerProtocolTest extends TestCase
{
    /** The published release can share the peer channel. */
    public function testCurrentVersionIsCompatible(): void
    {
        $this->assertSame(74, PeerProtocol::VERSION);
        $this->assertTrue(PeerProtocol::isCompatible(74));
    }

    /** Retain the older examples, including the last release. */
    public function testOtherVersionsAreIncompatible(): void
    {
        $this->assertFalse(PeerProtocol::isCompatible(PeerProtocol::VERSION + 1));
        $this->assertFalse(PeerProtocol::isCompatible(0));
        $this->assertFalse(PeerProtocol::isCompatible(53));
        $this->assertFalse(PeerProtocol::isCompatible(55));
        $this->assertFalse(PeerProtocol::isCompatible(57));
        $this->assertFalse(PeerProtocol::isCompatible(58));
        $this->assertFalse(PeerProtocol::isCompatible(59));
        $this->assertFalse(PeerProtocol::isCompatible(60));
        $this->assertFalse(PeerProtocol::isCompatible(61));
        $this->assertFalse(PeerProtocol::isCompatible(62));
        $this->assertFalse(PeerProtocol::isCompatible(63));
        $this->assertFalse(PeerProtocol::isCompatible(64));
        $this->assertFalse(PeerProtocol::isCompatible(65));
        $this->assertFalse(PeerProtocol::isCompatible(66));
        $this->assertFalse(PeerProtocol::isCompatible(67));
        $this->assertFalse(PeerProtocol::isCompatible(68));
        $this->assertFalse(PeerProtocol::isCompatible(69));
        $this->assertFalse(PeerProtocol::isCompatible(70));
        $this->assertFalse(PeerProtocol::isCompatible(71));
        $this->assertFalse(PeerProtocol::isCompatible(72));
        $this->assertFalse(PeerProtocol::isCompatible(73));
    }

    public function testDialedLinkWinsTieBreakKeepsTheSmallerIdsDial(): void
    {
        // The smaller node id keeps the link it dialed; the larger keeps the one it accepted.
        $this->assertTrue(PeerProtocol::dialedLinkWinsTieBreak('node-a', 'node-b'));
        $this->assertFalse(PeerProtocol::dialedLinkWinsTieBreak('node-b', 'node-a'));
    }

    public function testDialedLinkTieBreakIsSymmetricAcrossThePair(): void
    {
        // Both ends must reach opposite keep/drop verdicts, or the pair drops both or keeps both.
        $localId = 'alpha';
        $remoteId = 'omega';

        $this->assertNotSame(
            PeerProtocol::dialedLinkWinsTieBreak($localId, $remoteId),
            PeerProtocol::dialedLinkWinsTieBreak($remoteId, $localId),
        );
    }
}
