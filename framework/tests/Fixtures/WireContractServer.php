<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * The server's sending side for wire contract proofs: the frame text the daemon would write to a socket,
 * taken from the real {@see DaemonManager::prepareSignalFrame()} and its `json` field. Every coverage
 * test of a server frame goes through here, so none of them builds an encoder of its own.
 *
 * The manager is built without the daemon's constructor: that one installs a fresh signal router into
 * `Hilos::$sr`, and a proof still reads the queue of the router the test set up. The encoder touches no
 * state the constructor would have set.
 */
final class WireContractServer extends DaemonManager
{
    /** Leaves out the daemon's constructor and so its signal router; nothing here runs a daemon. */
    public function __construct()
    {
    }

    /**
     * @param SignalDTO $signal Signal as the server's real code built it
     * @return string Frame text the server would write to the socket
     */
    public static function frame(SignalDTO $signal): string
    {
        $frame = new self()->prepareSignalFrame($signal);
        if ($frame === null) {
            Assert::fail("The server refused to encode a {$signal->signalName->getName()} frame");
        }

        return $frame->json;
    }

    protected function createSignalRouter(): SignalRouter
    {
        throw new LogicException('The wire contract server never runs the daemon constructor that builds a signal router');
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        throw new LogicException('The wire contract server never runs the daemon constructor that builds an agent manager');
    }
}
