<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Hilos;
use PHPUnit\Framework\Assert;
use ReflectionProperty;

/** A real, registered peer server whose sender can observe the interval between a session's end and its replies. */
final readonly class PeerWaiterScenario
{
    private function __construct(
        public ScriptedPeerNetwork $network,
        private ScriptedPeerPipe $pipe,
        public PeerServer $server,
        public PeerSession $session,
    ) {
    }

    /**
     * @param DaemonManager $manager Master that owns the application's ordinary reply paths
     * @param Closure(self): void $case Scenario run with the sending master's facade installed
     */
    public static function run(DaemonManager $manager, Closure $case): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a', router: Hilos::$sr, rt: Hilos::$rt);
            $network->addNode('b');
            $pipe = $network->link('a', 'b');
            $network->run();
            $server = $network->server('a');
            $session = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($server)['b']->session;
            $network->registerMaster('a', $manager);
            $network->within('a', static function () use ($case, $network, $pipe, $server, $session): void {
                $pipe->hold('a');
                $case(new self($network, $pipe, $server, $session));
            });
        } finally {
            $network->close();
        }
    }

    /** Leave the generation alive without a writer. */
    public function cut(): void
    {
        $this->pipe->cut();
        $this->network->run();
        Assert::assertFalse($this->server->hasActiveLinkToNode('b'));
        Assert::assertNull($this->session->endReason());
    }

    /** Both windows are full before the subject acquires the first excess position on the live link. */
    public function fillWindows(): void
    {
        $this->pipe->release('a');
        $this->network->run();
        $this->pipe->hold('a');
        Assert::assertSame($this->session->counters()->sent, $this->session->counters()->acknowledged);
        $frame = new PeerStopAgentDTO('reader', null, 1, 'stop');
        $packed = str_pad($frame->toJson(), PeerSession::RESEND_LIMIT_BYTES);
        Assert::assertSame(PeerSendAdmission::Accepted, $this->session->send($packed, $frame->getType()));
        Assert::assertSame(PeerSendAdmission::Accepted, $this->session->send($packed, $frame->getType()));
    }

    /** @param SignalDTO $signal Waiter's original envelope */
    public function send(SignalDTO $signal): void
    {
        $before = $this->session->counters()->sent;
        Assert::assertTrue($this->server->sendSignalToNode('b', 'reader', null, $signal));
        Assert::assertSame($before + 1, $this->session->counters()->sent);
    }

    /** @param bool $overflow Whether the last send must already have ended the session */
    public function end(bool $overflow = false): void
    {
        Assert::assertSame($overflow ? PeerSessionEndReason::ResendBufferFull : null, $this->session->endReason());
        if (!$overflow) {
            $this->session->end(PeerSessionEndReason::Silence);
        }
        Assert::assertNull(Hilos::$sr->getNextQueuedSignal());
    }
}
