<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\PeerPageOpeningAdmission;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Socket\Client\WorkerClient;
use WeakReference;

/** Master-local witness of one opening, retained by its original IPC after handoff. */
final class PeerPageOpening extends SignalSource
{
    /** Temporary permission on the master receiving a relay, cleared at the first worker byte. */
    public ?PageRelayAttempt $relay = null;

    /** @var ?WeakReference<WorkerClient> Execution that took the relay and can ask the independent worker question */
    public ?WeakReference $relayWorker = null;

    /** @var ?WeakReference<AgentDaemonInterface> Agent incarnation selected on that channel */
    public ?WeakReference $relayAgent = null;

    /** A current publisher view confirmed the loss of this socket. */
    public bool $socketClosed = false;

    /** One release line shared by topic delivery and confirmed socket retirement. */
    public ?ConnectionOrderWrite $releaseWrite = null;

    private bool $released = false;

    /**
     * @param SignalSourceInterface $source Application source carried by the frame
     * @param string $originNode Original socket master
     * @param ?string $originStart Authenticated start when known
     * @param string $acceptKey Original socket
     * @param string $agentId Full agent id named by the opening
     * @param string $page Requested page
     * @param string $deliveryId Original opening token
     * @param ?PeerPageOpeningAdmission $admission Shared pre-write authority for this socket
     * @param bool $identityRouted Whether the worker stores an identity delivery token
     */
    public function __construct(
        SignalSourceInterface $source,
        public readonly string $originNode,
        public readonly ?string $originStart,
        public readonly string $acceptKey,
        public readonly string $agentId,
        public readonly string $page,
        public readonly string $deliveryId,
        private ?PeerPageOpeningAdmission $admission,
        public readonly bool $identityRouted,
    ) {
        parent::__construct($source->getSource(), $source->getType(), $source->getIndex());
        $admission?->remember($this);
    }

    /**
     * @param SignalSourceInterface $source Source of the locally dispatched signal
     * @return ?self Original opening if this signal came from an authenticated peer
     */
    public static function fromSource(SignalSourceInterface $source): ?self
    {
        return $source instanceof PeerPageRequestSource ? $source->opening : ($source instanceof self ? $source : null);
    }

    /**
     * @param ConnectionsOrder $order Release naming one exact opening
     * @param ConnectionsApplied $identity Authenticated publisher of the order
     * @return bool Whether the order names this attempt
     */
    public function matches(ConnectionsOrder $order, ConnectionsApplied $identity): bool
    {
        $release = $order->pageRelease;
        return $release !== null && $identity->originNodeId === $this->originNode && $identity->originStart === $this->originStart
            && $order->acceptKey === $this->acceptKey && $release->agentId === $this->agentId
            && $release->page === $this->page && $release->deliveryId === $this->deliveryId;
    }

    /** Remember an accepted release before its dispatch effect runs. */
    public function release(): void
    {
        $this->released = true;
        $this->finishAdmission();
    }

    /** @return bool Whether a topic fact forbids an unwritten opening or grant */
    public function isRevoked(): bool
    {
        return $this->released || $this->socketClosed || ($this->admission?->closed ?? false);
    }

    /** Keep an identity opening revocable while the worker can still ask for a grant. */
    public function finishAdmission(): void
    {
        $relay = $this->relay;
        $this->relay = null;
        if (!$this->released && $relay?->worker !== null && $relay->agent !== null) {
            $this->relayWorker = WeakReference::create($relay->worker);
            $this->relayAgent = WeakReference::create($relay->agent);
        } elseif ($this->released || !$this->identityRouted) {
            $this->admission?->forget($this);
            $this->admission = null;
        }
        $relay?->finish($this->released);
    }

    /** Drop the weak lookup when the last owner of the opening lets go. */
    public function __destruct()
    {
        $this->finishAdmission();
        $this->admission?->forget($this);
    }
}
