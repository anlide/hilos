<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Socket\Client\AbstractClient;
use PHPUnit\Framework\Assert;
use ReflectionMethod;
use ReflectionProperty;
use Socket;
use Hilos\Socket\DeliveryClass;

/** Session offers and receive positions for tests that drive a peer socket by hand. */
final class PeerTestSession
{
    /** @var array<string, int> Last numbered frame actually read by each simulated peer */
    private array $receivedThrough = [];
    /** @var array<string, int> Last outbound position of each simulated peer session */
    private array $sentThrough = [];

    /**
     * @param PeerLink $link Writer driven by the fixture
     * @param Socket $far Nonblocking socket that receives its physical write portions
     * @return string All available bytes, including data admitted as the previous portion drained
     */
    public static function drainWriter(PeerLink $link, Socket $far): string
    {
        $bytes = '';
        do {
            $link->write();
            $before = strlen($bytes);
            while (($read = socket_read($far, 65536)) !== false && $read !== '') {
                $bytes .= $read;
            }
        } while (strlen($bytes) !== $before && $link->hasPendingWrite());
        return $bytes;
    }

    /**
     * Run the same buffered continuations a ready reader would receive from its loop.
     *
     * @param PeerLink $link Reader whose socket just received a complete relay batch
     */
    public static function readAvailable(PeerLink $link): void
    {
        $continuation = new ReflectionProperty(AbstractClient::class, 'readBufferReady');
        for ($turn = 0; $turn < 64; ++$turn) {
            $link->read();
            if (!$continuation->getValue($link)) {
                return;
            }
        }
        Assert::fail('The relayed input must finish its buffered parser work');
    }

    /**
     * @param PeerLink $link Connection on which the simulated peer writes
     * @param PeerDTO ...$frames Frames for one read, in wire order
     * @return string Newline-delimited frames with this session's positions
     */
    public function lines(PeerLink $link, PeerDTO ...$frames): string
    {
        $bytes = '';
        foreach ($frames as $frame) {
            $delivery = $frame->frameDelivery();
            $json = PeerSessionWire::packAfter($frame->toJson(), $delivery, 0);
            if ($delivery->lane === PeerLane::Control && $delivery->deliveryClass !== DeliveryClass::Unguaranteed) {
                $json = $this->numberedLine($link, $json);
            }
            $bytes .= $json . "\n";
        }
        return $bytes;
    }

    /** Encode a numbered request for the fixture's simulated peer. */
    public function requestLine(PeerLink $link, PeerDTO $frame, PeerRequestWire $wire): string
    {
        $json = PeerSessionWire::packAfter($wire->line($frame), $frame->frameDelivery(), 0);
        return $this->numberedLine($link, $json) . "\n";
    }

    private function numberedLine(PeerLink $link, string $json): string
    {
        $id = $link->sessionPlan()->id;
        $this->sentThrough[$id] = ($this->sentThrough[$id] ?? 0) + 1;
        return PeerSessionWire::line(PeerSessionEnvelope::numbered($this->sentThrough[$id], $this->receivedThrough[$id] ?? 0, $json));
    }

    /**
     * @param PeerLink $link Link whose far socket the fixture drained
     * @param string $wire Complete lines taken from that socket
     */
    public function record(PeerLink $link, string $wire): void
    {
        $id = $link->sessionPlan()?->id;
        if ($id === null) {
            return;
        }
        foreach (explode("\n", trim($wire)) as $line) {
            $sequence = json_decode($line, true)[PeerSessionWire::FIELD_SEQUENCE] ?? 0;
            $this->receivedThrough[$id] = max($sequence, $this->receivedThrough[$id] ?? 0);
        }
    }

    /**
     * @param PeerServer $server Server with which the simulated peer negotiated its session
     * @param string $nodeId Simulated peer id
     * @return ?PeerHandshakeSession Claim including just the prefix the fixture read
     */
    public function claimFor(PeerServer $server, string $nodeId): ?PeerHandshakeSession
    {
        $session = $server->sessionClaimFor($nodeId);
        return $session === null ? null : new PeerHandshakeSession($session->id, $this->receivedThrough[$session->id] ?? 0);
    }

    /**
     * Completes a kept resume with a simulated dialer, leaving any replay on the wire for the caller.
     *
     * @param PeerLink $link Acceptor that has read the hello
     * @param Socket $far Simulated dialer's nonblocking socket
     */
    public static function confirmResume(PeerLink $link, Socket $far): void
    {
        $plan = $link->sessionPlan();
        if (!$plan?->resume || $link->candidateIdentity() === null) {
            return;
        }
        $link->write();
        $welcome = PeerDTO::fromWire(socket_read($far, 65536, PHP_NORMAL_READ));
        Assert::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        Assert::assertTrue($welcome->keepNew);
        Assert::assertSame($plan->id, $welcome->session->id);
        $confirm = new PeerResumeConfirmDTO($plan->id)->toJson() . "\n";
        Assert::assertSame(strlen($confirm), socket_write($far, $confirm));
        self::readAvailable($link);

        $link->write();
        $decision = PeerDTO::fromWire(socket_read($far, 65536, PHP_NORMAL_READ));
        Assert::assertInstanceOf(PeerResumeDecisionDTO::class, $decision);
        Assert::assertTrue($decision->accepted);
        Assert::assertSame($plan->id, $decision->sessionId);
        if ($link->candidateIdentity() !== null) {
            $pong = new PeerPongDTO()->toJson() . "\n";
            Assert::assertSame(strlen($pong), socket_write($far, $pong));
            self::readAvailable($link);
        }
    }

    /**
     * @param PeerServer $server Server whose handshake agreement is being applied
     * @param PeerLink $link Already activated fixture endpoint
     */
    public static function attach(PeerServer $server, PeerLink $link): void
    {
        $node = $link->remoteIdentity()->nodeId;
        $plan = $server->planAcceptedSession($node, PeerTestStart::SAME, null);
        new ReflectionMethod($server, 'applySession')->invoke($server, $link, $node, PeerTestStart::SAME, $plan);
    }

    /** @return PeerHandshakeSession Fixed identity with an empty receive prefix */
    public static function fresh(): PeerHandshakeSession
    {
        return new PeerHandshakeSession('00000000000000a1', 0);
    }

    /**
     * The node's session waited out its whole window without a writer: the check its timer runs, at the deadline itself.
     * A closed link is no departure; this is the end of the session that departs the node. Run it in the server's turn.
     *
     * @param PeerServer $server Server holding the session
     * @param string $nodeId Node whose session waits for its writer
     */
    public static function outlast(PeerServer $server, string $nodeId): void
    {
        Closure::bind(function () use ($nodeId): void {
            $held = $this->sessions[$nodeId];
            $this->expireSession($held, $held->disconnectGeneration, $held->disconnectDeadline);
        }, $server, PeerServer::class)();
    }
}
