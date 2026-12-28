<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Tests\Integration;

use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Hilos;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\HilosException;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * Proves what the handshake leaves behind in a demo whose visitors stay nameless.
 *
 * The session is the framework's and the socket is this demo's: the cases drive the handshake
 * the way the daemon does - with a token it has already resolved - and read back the
 * connection row and the handshake response. A visitor gets no account and no name; a
 * session that carries an account binds its socket to that account and says who it is.
 *
 * Requires the test DB reset (composer run test:db-reset).
 */
final class OnlineTestingAgentHandshakeTest extends IntegrationTestCase
{
    private const string TEST_AGENT_ID = 'test-agent';

    private ?SignalRouter $previousRouter = null;

    protected function setUp(): void
    {
        parent::setUp();
        RtTruthSourceRegistry::register(
            OnlineTestingRtContext::connections,
            TruthSourceKeys::all(),
            self::TEST_AGENT_ID,
        );
        Hilos::$rt->connections->actions->clear();
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt->connections->actions->clear();
        parent::tearDown();
    }

    /**
     * A new cookie gets an anonymous connection, no account, and a response without one.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testAnonymousHandshakeMintsNoUserAndAnswersWithoutAnAccount(): void
    {
        $token = RandomHelper::hex(16);
        $usersBefore = count(Hilos::$db->users->listAll());

        $this->handshake($token, 'online-testing-anon-ak');

        self::assertCount($usersBefore, Hilos::$db->users->listAll(), 'A visitor mints no user');

        $connection = Hilos::$rt->connections['online-testing-anon-ak'];
        self::assertNotNull($connection);
        self::assertNull($connection->userId);
        self::assertSame($token, $connection->sessionToken);

        $response = $this->lastHandshakeResponseFor('online-testing-anon-ak');
        self::assertNotNull($response, 'The handshake is answered even for a visitor');
        self::assertNull($response->selfId);
        self::assertNull($response->selfName);
    }

    /**
     * A session that gained an account binds its next socket to it and names it.
     *
     * The account is bound the way `admin:create` binds it - onto the session row - and the next
     * handshake on the same cookie is what carries it onto the socket and into the response.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testHandshakeOfAnAccountBindsTheConnectionAndNamesThePerson(): void
    {
        $token = RandomHelper::hex(16);

        $this->handshake($token, 'online-testing-bind-ak-1');
        $this->drainSignals();

        $admin = Hilos::$db->users->actions->registerAdmin();
        Hilos::$db->sessions->findByToken($token)?->actions->bindUser((int)$admin->id);

        $this->handshake($token, 'online-testing-bind-ak-2');

        $connection = Hilos::$rt->connections['online-testing-bind-ak-2'];
        self::assertNotNull($connection);
        self::assertSame((int)$admin->id, $connection->userId);

        $response = $this->lastHandshakeResponseFor('online-testing-bind-ak-2');
        self::assertNotNull($response);
        self::assertSame((int)$admin->id, $response->selfId);
        self::assertSame($admin->name, $response->selfName);
    }

    /** A sign-in overtakes the first frame of a third tab while its neighbor already has a guest row. */
    public function testTheFirstFrameOnTheOldTokenLeavesTheConnectingTabForItsGuestAnswer(): void
    {
        $initiator = 'sign-in-tab';
        $neighbor = 'registered-tab';
        $connecting = 'connecting-tab';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $initiator);
        $this->handshake($token, $neighbor);
        $neighborRow = Hilos::$rt->connections[$neighbor];
        self::assertNotNull($neighborRow);
        $sessionId = $neighborRow->sessionId;
        self::assertNotNull($sessionId);
        $before = $neighborRow->toArray();
        $userId = (int)Hilos::$db->users->actions->registerAdmin()->id;
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => $library->onSignalCommand(
            new CommandRequestDTO('connecting-country', CliCommands::I18N_TEST_CONNECTION_COUNTRY, [
                I18nTestCommandConstants::FIELD_COUNTRY => 'UA',
            ]),
            '', '',
        ));
        $this->drainSignals();
        $handshake = new WebSocketHandshakeSignalDTO(
            headers: [HttpConstants::HEADER_ACCEPT_LANGUAGE => 'uk-UA,uk;q=0.9', HttpConstants::HEADER_ORIGIN => 'https://de.example.org'],
            acceptKey: $connecting,
            cookies: [],
            clientIp: '127.0.0.1',
            sessionToken: $token,
        );
        $this->underAgent($library, static fn () => $library->onSignalHandshake($handshake, '', ''));
        $opening = $this->takeSessionFrames();
        self::assertCount(1, $opening);
        $first = $opening[0]->data->data;
        self::assertSame([[$connecting], $sessionId, null, $token], [$first->acceptKeys, $first->sessionId, $first->userId, $first->sessionToken]);
        self::assertNull(Hilos::$rt->connections[$connecting]);

        $this->underAgent($library, static fn () => $library->onSignalAgent(
            new AgentSignalData(new SessionRebindSignalData($token, $userId, initiatorAcceptKey: $initiator)),
            '', HilosSignalConstants::HILOS_SESSION_REBIND,
        ));
        $signIn = $this->takeSessionFrames();
        self::assertCount(2, $signIn);
        $bound = $signIn[0]->data->data;
        $guest = $signIn[1]->data->data;
        self::assertNotNull($bound->rotationTicket);
        $hosts = EnvConstants::HILOS_LANGUAGE_HOSTS->name;
        $mainHost = EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name;
        $previousHosts = getenv($hosts);
        $previousMainHost = getenv($mainHost);
        putenv($hosts . '=de=de.example.org');
        putenv($mainHost . '=example.org');
        try {
            self::assertSame([$initiator], $bound->acceptKeys);
            self::assertNotSame($token, $bound->sessionToken);
            self::assertTrue(Hilos::$db->sessions->matchesStoredIdentity($sessionId, $userId, $bound->sessionToken));
            self::assertSame([[$connecting], null, null, $token], [$guest->acceptKeys, $guest->sessionId, $guest->userId, $guest->sessionToken]);
            $holder = new OnlineTestingAgent();
            Hilos::$sr->queueSignalEnvelope($opening[0]);
            $this->deliverLibraryFrames($holder);
            self::assertNull(Hilos::$rt->connections[$connecting]?->toArray(), 'The old token no longer represents the stored session');
            self::assertNull($this->lastHandshakeResponseFor($connecting));

            foreach ($signIn as $signal) {
                Hilos::$sr->queueSignalEnvelope($signal);
            }
            $this->deliverLibraryFrames($holder);
            $response = $this->lastHandshakeResponseFor($connecting);
            self::assertNotNull($response);
            self::assertNull($response->selfId);
            $row = Hilos::$rt->connections[$connecting];
            self::assertNotNull($row);
            self::assertSame([null, null, $token], [$row->sessionId, $row->userId, $row->sessionToken]);
            self::assertSame(['uk-UA,uk', 'UA', 'de'], [$row->browserLanguages, $row->connectionCountry, $row->addressLanguage]);
            self::assertSame($before, Hilos::$rt->connections[$neighbor]->toArray());
            self::assertSame($bound->sessionToken, Hilos::$rt->connections[$initiator]->sessionToken);
            self::assertSame($userId, Hilos::$rt->connections[$initiator]->userId);
        } finally {
            putenv($previousHosts === false ? $hosts : $hosts . '=' . $previousHosts);
            putenv($previousMainHost === false ? $mainHost : $mainHost . '=' . $previousMainHost);
            Hilos::$rt->hilosSessionRotations->actions->forget($bound->rotationTicket);
        }
    }

    /** @return list<SignalDTO> Session state envelopes in the order the library sent them */
    private function takeSessionFrames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $frames[] = $signal;
            }
        }
        return $frames;
    }

    /**
     * Drives one handshake, the way the daemon does once it has resolved the token.
     *
     * @param string $sessionToken Session token the handshake carries
     * @param string $acceptKey Accept key of the socket shaking hands
     * @throws HilosException On database or runtime failure
     */
    private function handshake(string $sessionToken, string $acceptKey): void
    {
        $this->deliverHandshake(new OnlineTestingAgent(), new WebSocketHandshakeSignalDTO(
            headers: [],
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(),
            sessionToken: $sessionToken,
        ));
    }
}
