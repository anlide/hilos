<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * The server's side of wire contract proofs. Sending: the frame text the daemon would write to a socket,
 * taken from the real {@see DaemonManager::prepareSignalFrame()} and its `json` field. Every coverage
 * test of a server frame goes through here, so none of them builds an encoder of its own. Receiving: a
 * browser action fed through the real socket reader of one connection, and the one signal it queues.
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

    /**
     * @param SignalDTO $signal Signal the server queued for a browser
     * @param string $acceptKey Connection it must be addressed to
     * @return string Frame text the server would write to that connection
     */
    public static function addressed(SignalDTO $signal, string $acceptKey): string
    {
        Assert::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        Assert::assertSame($acceptKey, $signal->data->targetAcceptKey);

        return self::frame($signal);
    }

    /**
     * @param iterable<SignalDTO> $signals Signals the server queued while it handled an action
     * @param string $acceptKey Connection the answer must be addressed to
     * @return string Frame text of the one action answer among them, success or error
     */
    public static function actionReply(iterable $signals, string $acceptKey): string
    {
        $replies = [];
        foreach ($signals as $signal) {
            if (in_array($signal->signalName->getName(), [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR], true)) {
                $replies[] = $signal;
            }
        }
        Assert::assertCount(1, $replies);

        return self::addressed($replies[0], $acceptKey);
    }

    /**
     * The queue is read whole; signals other than page responses are left out.
     *
     * @param string $acceptKey Connection that subscribed
     * @param string $page Page it subscribed to
     * @return SignalDTO The one page_response in the queue, addressed to that connection and answering that page
     */
    public static function pageResponse(string $acceptKey, string $page): SignalDTO
    {
        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                $responses[] = $signal;
            }
        }
        Assert::assertCount(1, $responses);
        $response = $responses[0];
        Assert::assertInstanceOf(WebSocketSignalData::class, $response->data);
        Assert::assertSame($acceptKey, $response->data->targetAcceptKey);
        Assert::assertInstanceOf(PageResponseSignalData::class, $response->data->data);
        Assert::assertSame($page, $response->data->data->pageKey);

        return $response;
    }

    /**
     * The queue is read whole: the action is the one signal the reader queued, and nothing follows it.
     *
     * @param string $json Frame text the browser sends
     * @param string $acceptKey Connection the frame arrives on
     * @param list<string> $acceptedActions Actions the connection accepts
     * @return SignalDTO The action signal the reader queued, its request read on that connection
     */
    public static function receiveActionSignal(string $json, string $acceptKey, array $acceptedActions): SignalDTO
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = $acceptKey;
        $client->acceptedActions = $acceptedActions;
        $client->acceptJson($json);

        $signal = Hilos::$sr->getNextQueuedSignal();
        Assert::assertNotNull($signal);
        Assert::assertNull(Hilos::$sr->getNextQueuedSignal());
        Assert::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        Assert::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        Assert::assertSame($acceptKey, $signal->data->acceptKey);

        return $signal;
    }

    /**
     * @param string $json Frame text the browser sends
     * @param string $acceptKey Connection the frame arrives on
     * @param list<string> $acceptedActions Actions the connection accepts
     * @return WebSocketActionSignalDTO The request the reader queued on that connection
     */
    public static function receiveAction(string $json, string $acceptKey, array $acceptedActions): WebSocketActionSignalDTO
    {
        $request = self::receiveActionSignal($json, $acceptKey, $acceptedActions)->data;
        Assert::assertInstanceOf(WebSocketActionSignalDTO::class, $request);

        return $request;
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
