<?php

declare(strict_types=1);

namespace Demo\Polls\Tests\Integration;

use Demo\Polls\Agents\PollsAgent;
use Demo\Polls\Constants\PollsSignalConstants;
use Demo\Polls\Hilos;
use Demo\Polls\Runtime\View\Context\PollsRtContext;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\HilosException;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * What one tab's sign-in does to the other tabs of its browser session.
 *
 * The real sessions library decides who the session is and queues its frames; the agent that holds
 * the sockets takes them in the order they were queued.
 *
 * Requires the test DB reset (composer run test:db-reset).
 */
final class PollsConnectingTabIdentityTest extends IntegrationTestCase
{
    private const string TEST_AGENT_ID = 'test-agent';
    private const string SIGNING_IN_TAB = 'polls-signing-in-ak';
    private const string OPEN_TAB = 'polls-open-ak';
    private const string CONNECTING_TAB = 'polls-connecting-ak';

    private ?SignalRouter $previousRouter = null;

    private GroupSocketFixture $socket;

    private PollsAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        RtTruthSourceRegistry::register(PollsRtContext::connections, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        Hilos::$rt->connections->actions->clear();
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->agent = new PollsAgent();
        $this->socket = new GroupSocketFixture();
    }

    protected function tearDown(): void
    {
        $this->socket->close();
        $this->underAgent($this->sessionsLibrary(), static function (): void {
            foreach (Hilos::$rt->hilosSessionRotations as $rotation) {
                Hilos::$rt->hilosSessionRotations->actions->forget($rotation->ticket);
            }
        });
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt->connections->actions->clear();
        parent::tearDown();
    }

    /**
     * Two tabs are open as one person and a third is connecting when the first signs in as another person.
     * The session leaves its token with the first tab, so the guest frame the connecting one gets is about
     * the token the second tab still stands on - and is no word about that tab.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testASignInLeavesTheOpenTabAloneAndTheConnectingOneAGuest(): void
    {
        $token = RandomHelper::hex(16);
        $previousId = (int)Hilos::$db->users->actions->createWithName('Open tab person')->id;
        $personId = (int)Hilos::$db->users->actions->createWithName('Signing in person')->id;
        $session = Hilos::$db->sessions->actions->createAnonymous($token);
        $session->actions->bindUser($previousId);
        $sessionId = $session->id;
        $this->deliverHandshake($this->agent, self::tabHandshake(self::SIGNING_IN_TAB, $token));
        $this->deliverHandshake($this->agent, self::tabHandshake(self::OPEN_TAB, $token));
        $this->told();
        self::assertSame([$previousId, $sessionId, $token], self::identityOf(self::OPEN_TAB));

        $library = $this->sessionsLibrary();
        $connecting = self::tabHandshake(self::CONNECTING_TAB, $token);
        $signIn = new AgentSignalData(new SessionRebindSignalData($token, $personId, initiatorAcceptKey: self::SIGNING_IN_TAB));
        $this->underAgent($library, static fn () => $library->onSignalHandshake($connecting, '', ''));
        $this->underAgent($library, static fn () => $library->onSignalAgent($signIn, '', HilosSignalConstants::HILOS_SESSION_REBIND));
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $frames[] = $signal->data->data;
            }
        }
        $rotated = Hilos::$db->sessions[$sessionId]->token;
        self::assertNotSame($token, $rotated);
        self::assertSame(
            [
                [$token, [self::CONNECTING_TAB], $previousId],
                [$rotated, [self::SIGNING_IN_TAB], $personId],
                [$token, [self::CONNECTING_TAB], null],
            ],
            array_map(
                static fn (SessionStateSignalData $frame): array => [$frame->sessionToken, $frame->acceptKeys, $frame->userId],
                $frames,
            ),
        );

        foreach ($frames as $frame) {
            $this->agent->onSignalAgent(new AgentSignalData($frame), '', HilosSignalConstants::HILOS_SESSION_STATE);
        }
        $told = $this->told();

        self::assertSame([$personId, $sessionId, $rotated], self::identityOf(self::SIGNING_IN_TAB));
        self::assertSame([$previousId, $sessionId, $token], self::identityOf(self::OPEN_TAB));
        self::assertSame([null, null, $token], self::identityOf(self::CONNECTING_TAB));
        self::assertSame([
            self::SIGNING_IN_TAB => [[PollsSignalConstants::HANDSHAKE_RESPONSE, $personId], [HilosSignalConstants::HILOS_SESSION_ROTATE, null]],
            self::OPEN_TAB => [],
            self::CONNECTING_TAB => [[PollsSignalConstants::GUEST_IDENTITY, null], [PollsSignalConstants::HANDSHAKE_RESPONSE, null]],
        ], $told);
    }

    /**
     * Runs the worker queue to its end the way a worker does - tick, dispatch, receipts of the socket
     * master - and reads what each tab was told meanwhile. A frame the worker would refuse at its exit tells nobody.
     *
     * @return array<string, list<array{string, ?int}>> Signal names sent to each tab in order, with the person a handshake names
     */
    private function told(): array
    {
        $library = $this->sessionsLibrary();
        $told = [self::SIGNING_IN_TAB => [], self::OPEN_TAB => [], self::CONNECTING_TAB => []];
        foreach (array_keys($told) as $acceptKey) {
            $this->socket->open($acceptKey);
        }
        while (true) {
            $this->agent->onTick();
            $pass = [];
            while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
                $pass[] = $signal;
            }
            if ($pass === []) {
                return $told;
            }
            foreach ($pass as $signal) {
                if ($signal instanceof GroupOperationDispatch) {
                    $receipt = $this->socket->apply($signal);
                    $signal->complete?->__invoke($receipt->groupResult, $receipt->groupOperationId);
                } elseif ($signal->data instanceof GroupLeaveAllSignalData) {
                    $this->socket->cutoff($signal->data);
                } elseif ($signal->data instanceof RtSyncCreatedSignalData) {
                    // The library names a tab by itself until it hears of the tab's row, as its own worker would tell it.
                    $this->underAgent($library, static fn () => $library->onSignalRtSyncCreated(
                        $signal->data,
                        SignalSource::RT,
                        SignalConstants::RT_SYNC_CREATED,
                    ));
                } elseif ($signal->data instanceof WebSocketSignalData && $signal->data->targetAcceptKey !== null
                    && Hilos::$sr->isSignalApplicable($signal)) {
                    $payload = $signal->data->data;
                    $told[$signal->data->targetAcceptKey][] = [
                        $signal->signalName->getName(),
                        $payload instanceof HandshakeResponseSignalData ? $payload->selfId : null,
                    ];
                }
            }
        }
    }

    /**
     * @param string $acceptKey Accept key of a registered tab
     * @return array{?int, ?int, ?string} Person, session row and token its connection row names
     */
    private static function identityOf(string $acceptKey): array
    {
        $connection = Hilos::$rt->connections[$acceptKey];
        self::assertNotNull($connection, "$acceptKey has no connection row");

        return [$connection->userId, $connection->sessionId, $connection->sessionToken];
    }

    /**
     * @param string $acceptKey Accept key of the tab
     * @param string $token Session token its cookie carries
     * @return WebSocketHandshakeSignalDTO Handshake the way the daemon hands it on
     */
    private static function tabHandshake(string $acceptKey, string $token): WebSocketHandshakeSignalDTO
    {
        return new WebSocketHandshakeSignalDTO(
            headers: [],
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(),
            sessionToken: $token,
        );
    }
}
