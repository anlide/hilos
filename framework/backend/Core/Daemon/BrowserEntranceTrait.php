<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\NodeLifecycleState;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\SignalName;
use Hilos\Hilos;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\WebSocket\DTO\ConnectionMoveSignalData;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/** This master's browser entrance: opening its port, withdrawing it for a drain and closing the browsers that stay. */
trait BrowserEntranceTrait
{
    /** @var int Longest a tab asked to move waits for the replies its socket is still owed, in milliseconds */
    private const int BROWSER_MOVE_REPLY_WAIT_MS = 10000;

    /**
     * @var float Seconds a withdrawn entrance gives its browsers to leave before the master closes them itself
     *
     * Held above what a move alone takes: a random delay of up to a second by default, then
     * BROWSER_MOVE_REPLY_WAIT_MS for the replies the tab is still owed. A session rotation that arrives during the
     * move brings its own wait of up to 10 seconds, so such a tab can still be here then and is closed like the rest.
     */
    private const float BROWSER_LEAVE_DEADLINE_SECONDS = 15.0;

    /** @var int Browsers the master closes in one loop portion once the leave deadline has passed */
    private const int BROWSER_CLOSES_PER_PORTION = 64;

    /** @var float Seconds between attempts to take the browser port again after a withdrawal was lifted */
    private const float BROWSER_ENTRANCE_RETRY_SECONDS = 5.0;

    /** @var bool True from withdraw() to restore(): a drain of this node keeps its browser port closed */
    private bool $browserEntranceWithdrawn = false;

    /** @var ?EventLoopTimer Deadline after which the master closes the browsers a withdrawal asked to move */
    private ?EventLoopTimer $browserLeaveTimer = null;

    /** @var ?ReadyWork Next portion of closing the browsers that outstayed the leave deadline */
    private ?ReadyWork $browserLeaveWork = null;

    /** @var ?Generator<int, ?WebSocketClientInterface> Browsers still to close after the deadline, null outside a walk */
    private ?Generator $browserLeavers = null;

    /** @var ?EventLoopTimer Next attempt to take the browser port after a lifted withdrawal found it busy */
    private ?EventLoopTimer $browserEntranceRetryTimer = null;

    /**
     * Closes this master's browser entrance for a drain and asks the browsers it holds to move.
     *
     * The port stops listening at once and the connected browsers stay. Each of them past its handshake is
     * sent one connection_move, and BROWSER_LEAVE_DEADLINE_SECONDS later the master closes whoever is still
     * here ({@see closeOutstayedBrowsers()}). The state is named before the method returns: leaving while a
     * socket is connected, closed when none is. On a node already on its way out nobody is asked and no
     * deadline is armed: shutdown says its own goodbye to the browsers. A repeated call changes nothing.
     *
     * Nothing leaves this method: each step is contained on its own, so a step that refuses neither stops the
     * ones behind it nor answers the caller that the drain did not begin. A deadline the native event loop
     * refuses to arm stops the node: nothing else would close the browsers that stay. So does an entropy
     * refusal met while naming the state.
     */
    public function withdraw(): void
    {
        if ($this->browserEntranceWithdrawn) {
            return;
        }
        $this->browserEntranceWithdrawn = true;
        $this->containBrowserEntranceStep('closing the port', function (): void {
            $this->cancelBrowserEntranceRetry();
            $this->closeBrowserEntrance();
        });
        $server = $this->findWebSocketServer();
        $connected = $server !== null && $server->getClients() !== [];
        if ($connected && !$this->shouldExit) {
            $this->containBrowserEntranceStep('asking the browsers to move', fn () => $this->askBrowsersToMove($server));
            $this->containBrowserEntranceStep('arming the leave deadline', $this->armBrowserLeaveDeadline(...));
        }
        $this->nameBrowserEntrance($connected ? BrowserEntranceState::Leaving : BrowserEntranceState::Closed);
    }

    /**
     * Takes browsers again after a withdrawal.
     *
     * The leave deadline and a closing still going in portions are dropped at once: the master tells no more
     * browsers to close, and one already told still closes. A tab already asked to move reconnects all the same:
     * no frame recalls the request. Before the readiness gate is passed the port stays closed and the entrance is
     * named starting again, for the gate to open. After it the port is opened and only then named open
     * ({@see reopenBrowserEntrance()}).
     *
     * Nothing leaves this method: a failure is logged. The node stops when the native event loop refuses to arm
     * the next attempt at a busy port, as nothing else would open it, and on an entropy refusal met while naming
     * the state.
     */
    public function restore(): void
    {
        $this->browserEntranceWithdrawn = false;
        $this->containBrowserEntranceStep('dropping the leave deadline', $this->cancelBrowserLeave(...));
        if (!$this->webSocketStarted) {
            $this->nameBrowserEntrance(BrowserEntranceState::Starting);
            return;
        }
        $this->containBrowserEntranceStep('opening the port', $this->reopenBrowserEntrance(...));
    }

    /**
     * Hands the cluster the port to this master's browser entrance and names the entrance as not open yet.
     *
     * Only a master of a cluster has an entrance to name. A worker node never opens its browser port, so it
     * registers no port and names no state, and off-cluster nobody would hear either.
     */
    private function registerBrowserEntrance(): void
    {
        $state = $this->resolveLifecycleState();
        if ($state === NodeLifecycleState::Standalone || $state === NodeLifecycleState::Slave) {
            return;
        }

        Hilos::$cluster?->registerBrowserEntrance($this);
        $this->nameBrowserEntrance(BrowserEntranceState::Starting);
    }

    /**
     * Tells the cluster which state this master's browser entrance is in.
     *
     * Silent on a node that registered no port. The entropy refusal the announcement may meet stops the node
     * here, so no caller on the port's side has to carry it.
     *
     * @param BrowserEntranceState $state State the entrance has just reached
     */
    private function nameBrowserEntrance(BrowserEntranceState $state): void
    {
        if (Hilos::$cluster?->browserEntrance() !== $this) {
            return;
        }

        try {
            Hilos::$cluster->noteBrowserEntrance($state);
        } catch (RandomException $refusal) {
            $this->requestEntropyStop($refusal);
        }
    }

    /**
     * Runs one step of withdrawing or restoring the entrance and keeps its failure from the caller.
     *
     * The port is called from a handler that has already changed the drain record, and the steps do not
     * depend on each other: a failure is logged and the next step runs. A refusal of the native event loop also
     * asks the node to stop, with the outcome of {@see requestEntropyStop()}: the timer that was to close the
     * browsers or to try the port again does not exist, and nothing would replace it.
     *
     * @param string $step What the step does, for the log line
     * @param Closure(): void $operation The step
     */
    private function containBrowserEntranceStep(string $step, Closure $operation): void
    {
        try {
            $operation();
        } catch (EventLoopException $refusal) {
            Logger::error(sprintf('Browser entrance: %s refused by the event loop; stopping this node: %s', $step, $refusal->getMessage()));
            $this->departure = DaemonDeparture::Failed;
            $this->shouldExit = true;
        } catch (Throwable $failure) {
            $this->logException(sprintf('Browser entrance: %s failed: %s - %s', $step, get_class($failure), $failure->getMessage()));
        }
    }

    /**
     * Queues one connection_move for every browser of this master that has finished its handshake.
     *
     * A handshake that completes after this call is not asked: the leave deadline closes it.
     *
     * @param WebSocketServer $server Browser server of this master
     * @throws InvalidArgumentException When the signal cannot be named
     */
    private function askBrowsersToMove(WebSocketServer $server): void
    {
        Hilos::$sr?->queueLocalClientSignals($server->localClientSignals(
            new SignalName(SignalTypeConstants::CONNECTION_MOVE),
            new ConnectionMoveSignalData(self::BROWSER_MOVE_REPLY_WAIT_MS),
            static fn (WebSocketClient $client): bool => true,
        ));
    }

    /** @throws EventLoopException When the native deadline cannot be armed */
    private function armBrowserLeaveDeadline(): void
    {
        $this->browserLeaveWork = $this->eventLoop->createReadyWork($this->closeOutstayedBrowsers(...));
        $this->browserLeaveTimer = $this->eventLoop->createTimer($this->closeOutstayedBrowsers(...));
        $this->browserLeaveTimer->armAt(
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND + self::BROWSER_LEAVE_DEADLINE_SECONDS,
        );
    }

    /**
     * Closes one portion of the browsers that outstayed the leave deadline and cues the next portion itself.
     *
     * The roster is captured when the deadline fires: whoever is connected then is closed, whether or not it
     * heard the request. A handshake that never finished is closed at once. Every other browser stops being
     * read and closes once what it was sent is written; one that takes nothing more is closed by the silence
     * timeout of its own socket.
     *
     * @throws EventLoopException When a browser's protocol deadline cannot be armed
     */
    private function closeOutstayedBrowsers(): void
    {
        $this->browserLeavers ??= $this->findWebSocketServer()?->clientCandidates();
        for ($closed = 0; $closed < self::BROWSER_CLOSES_PER_PORTION && $this->browserLeavers?->valid() === true; ++$closed) {
            $client = $this->browserLeavers->current();
            $this->browserLeavers->next();
            if ($client === null) {
                continue;
            }
            if ($client instanceof WebSocketClient && $client->acceptKey === '') {
                $client->markShouldClose();
                continue;
            }
            $client->stopReading();
            $client->closeOnceWritten();
        }
        if ($this->browserLeavers?->valid() === true) {
            $this->browserLeaveWork?->markReady();
            return;
        }

        $this->cancelBrowserLeave();
    }

    /**
     * Opens the port of an entrance that is no longer withdrawn, and tries again later when it cannot.
     *
     * Runs from restore() and from its own retry timer. A port that refuses - an exception or a start
     * that reports failure - is logged, closed again if it half-opened, and does not rename the entrance: one
     * still leaving becomes closed with its last socket all the same ({@see nameEmptiedBrowserEntrance()}). The
     * next attempt comes BROWSER_ENTRANCE_RETRY_SECONDS later, until the port opens, a new withdrawal or
     * shutdown. A node on its way out opens nothing and arms nothing.
     *
     * @throws EventLoopException When the next attempt cannot be armed
     */
    private function reopenBrowserEntrance(): void
    {
        if ($this->shouldExit) {
            return;
        }

        try {
            $this->openBrowserEntrance();
        } catch (Throwable $failure) {
            $this->logException(sprintf('Opening the browser entrance failed: %s - %s', get_class($failure), $failure->getMessage()));
            // A port that came up and then failed must refuse connections, not hold them unanswered.
            $this->closeBrowserEntrance();
        }
        if ($this->findWebSocketServer()?->isRunning() === true) {
            $this->cancelBrowserEntranceRetry();
            return;
        }

        $this->browserEntranceRetryTimer ??= $this->eventLoop->createTimer($this->reopenBrowserEntrance(...));
        $this->browserEntranceRetryTimer->armAt(
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND + self::BROWSER_ENTRANCE_RETRY_SECONDS,
        );
    }

    /**
     * Opens the browser port and names the entrance open once the port listens.
     *
     * @throws SocketException When the WebSocket socket cannot be created, bound or listened on
     */
    private function openBrowserEntrance(): void
    {
        $this->startWebSocketServer();
        if ($this->findWebSocketServer()?->isRunning() === true) {
            $this->nameBrowserEntrance(BrowserEntranceState::Open);
        }
    }

    /** @return bool Whether an entrance named leaving has no socket left, a handshake included */
    private function hasEmptiedBrowserEntrance(): bool
    {
        return Hilos::$cluster?->localBrowserEntrance() === BrowserEntranceState::Leaving
            && ($this->findWebSocketServer()?->getClients() ?? []) === [];
    }

    /**
     * Names a leaving entrance closed once its last socket is gone.
     *
     * The withdrawal may be lifted by then: an entrance whose port is still busy keeps the name leaving.
     * Judged by the whole roster of the browser server, not by the keyed browsers the connections diff
     * announces: the last one to go may be a handshake that never finished.
     */
    private function nameEmptiedBrowserEntrance(): void
    {
        if ($this->hasEmptiedBrowserEntrance()) {
            $this->nameBrowserEntrance(BrowserEntranceState::Closed);
        }
    }

    /** Releases the leave deadline and a closing still going in portions; browsers already told to close still do. */
    private function cancelBrowserLeave(): void
    {
        $this->browserLeaveTimer?->close();
        $this->browserLeaveTimer = null;
        $this->browserLeaveWork?->close();
        $this->browserLeaveWork = null;
        $this->browserLeavers = null;
    }

    /** Drops the next attempt to take the browser port. */
    private function cancelBrowserEntranceRetry(): void
    {
        $this->browserEntranceRetryTimer?->close();
        $this->browserEntranceRetryTimer = null;
    }

    /** Releases the entrance's deadline, portioned closing and port retry before shutdown or unbinding. */
    private function detachBrowserEntranceEventLoop(): void
    {
        $this->cancelBrowserLeave();
        $this->cancelBrowserEntranceRetry();
    }

    /**
     * Stop admitting browsers on a departing node or at a withdrawn entrance; connected ones stay.
     *
     * A tab dropped elsewhere reconnects within a second; accepting it here would read it
     * again and hold departure to the timeout. Detach the listening socket before closing it,
     * in the same order as {@see ClientSocketDetacher}. A port that is not open is left alone.
     */
    private function closeBrowserEntrance(): void
    {
        $server = $this->findWebSocketServer();
        if ($server === null || !$server->isRunning()) {
            return;
        }

        $socket = $server->getSocket();
        if ($socket !== null) {
            $this->eventLoop->unregister($socket);
        }

        $server->stop();
    }

    /**
     * Passes the readiness gate once and records the fact for any future leader heartbeat.
     *
     * The port opens here unless a drain holds the entrance withdrawn: then it stays closed and its state
     * stays as the withdrawal named it, while the gate still counts as passed. A leader withdrawn before its
     * readiness would otherwise never tell its followers to open theirs.
     *
     * @throws SocketException When opening the WebSocket server fails
     */
    private function openReadyWebSocket(): void
    {
        if (!$this->browserEntranceWithdrawn) {
            $this->openBrowserEntrance();
        }
        $this->webSocketStarted = true;
        $this->detachReadinessEventLoop();
        Hilos::$cluster?->noteWebSocketOpen();
    }
}
