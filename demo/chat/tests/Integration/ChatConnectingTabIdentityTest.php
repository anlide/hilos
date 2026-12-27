<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Constants\PageConstants;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Runtime\View\Item\HilosSessionRotation;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * A tab whose session changes identity between its accepted handshake and its connection row (HIL-3030).
 *
 * The library has accepted the handshake and its frame is still on the queue, so no row names the
 * tab yet. The session then changes, and the queue reaches the chat agent in the order it was
 * filled: the first frame describes a session that is no longer so, and the tab has to be brought
 * to the session's final identity by what the library says after it.
 *
 * Requires test DB to be reset before run (composer run test:db-reset).
 */
final class ChatConnectingTabIdentityTest extends IntegrationTestCase
{
    private const string TEST_AGENT_ID = 'test-agent';
    private const string CONNECTING_TAB = 'connecting-ak';
    private const string NEIGHBOR_TAB = 'neighbor-ak';
    private const string REGISTERED_TAB = 'registered-ak';

    private ChatAgent $agent;
    private string $token;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        $this->clearRuntime();
        Hilos::initSignalRouter(new ChatSignalRouter());
        Hilos::initBrowser();
        Hilos::$sr->subscribeToPage(PageConstants::MAIN, new WebSocketPageSubscribeSignalDTO('listener-ak', PageConstants::MAIN, []));

        $this->agent = new ChatAgent();
        $this->token = RandomHelper::hex(16);
        $this->userId = (int)Hilos::$db->users->actions->createWithName('Connecting tab person')->id;
    }

    protected function tearDown(): void
    {
        $this->clearRuntime();
        parent::tearDown();
    }

    public function testATabConnectingDuringANeighborsSignOutBecomesAGuestOnTheNewToken(): void
    {
        $sessionId = $this->openPersonSession();
        $this->deliverHandshake($this->agent, $this->handshake(self::NEIGHBOR_TAB));
        $this->acceptConnectingTab();

        $this->rebindSession($this->agent, new SessionRebindSignalData(
            sessionToken: $this->token,
            userId: null,
            initiatorAcceptKey: self::NEIGHBOR_TAB,
        ));

        $rotation = $this->rotation();
        self::assertNotNull($rotation);
        self::assertNotSame($this->token, $rotation->sessionToken);
        $this->assertConnectingTabRow(userId: null, sessionToken: $rotation->sessionToken, sessionId: $sessionId);
        self::assertSame([self::CONNECTING_TAB], $rotation->acceptKeysToDrop);
        self::assertSame([null], $this->identitiesToldToConnectingTab());
    }

    public function testATabConnectingDuringANeighborsSignInIsAnsweredAsAGuestAndQueuedForTheDrop(): void
    {
        $this->deliverHandshake($this->agent, $this->handshake(self::NEIGHBOR_TAB));
        $this->acceptConnectingTab();

        $this->authenticateSession($this->agent, $this->token, $this->userId, self::NEIGHBOR_TAB);

        $rotation = $this->rotation();
        self::assertNotNull($rotation);
        self::assertSame($this->userId, Hilos::$rt->connections[self::NEIGHBOR_TAB]->userId);
        $this->assertConnectingTabRow(userId: null, sessionToken: $this->token, sessionId: null);
        self::assertSame([self::CONNECTING_TAB], $rotation->acceptKeysToDrop);
        self::assertSame([null], $this->identitiesToldToConnectingTab());
    }

    /**
     * The tab signing in is told first, and so leaves the old token before a guest frame about that token goes out.
     */
    public function testASignInTellsItsOwnTabBeforeTheConnectingOneAndNamesNoRegisteredNeighbor(): void
    {
        $this->deliverHandshake($this->agent, $this->handshake(self::NEIGHBOR_TAB));
        $this->deliverHandshake($this->agent, $this->handshake(self::REGISTERED_TAB));
        self::assertSame($this->token, Hilos::$rt->connections[self::REGISTERED_TAB]?->sessionToken);
        $this->acceptConnectingTab();

        $frames = $this->framesOfRebind(new SessionRebindSignalData(
            sessionToken: $this->token,
            userId: $this->userId,
            initiatorAcceptKey: self::NEIGHBOR_TAB,
        ));

        $rotation = $this->rotation();
        self::assertNotNull($rotation);
        self::assertNotSame($this->token, $rotation->sessionToken);
        self::assertSame(
            [
                [$rotation->sessionToken, [self::NEIGHBOR_TAB], $this->userId],
                [$this->token, [self::CONNECTING_TAB], null],
            ],
            array_map(
                static fn (SessionStateSignalData $frame): array => [$frame->sessionToken, $frame->acceptKeys, $frame->userId],
                $frames,
            ),
        );
        self::assertSame([self::REGISTERED_TAB, self::CONNECTING_TAB], $rotation->acceptKeysToDrop);
    }

    public function testATabConnectingDuringASignInWithoutAnInitiatorIsSignedInWithItsOwnBrowserLanguages(): void
    {
        $this->deliverHandshake($this->agent, $this->handshake(self::NEIGHBOR_TAB, 'de'));
        $this->acceptConnectingTab('uk-UA,uk;q=0.9');

        $this->authenticateSession($this->agent, $this->token, $this->userId, null);

        self::assertNull($this->rotation());
        $this->assertConnectingTabRow(
            userId: $this->userId,
            sessionToken: $this->token,
            sessionId: Hilos::$db->sessions->findByToken($this->token)?->id,
        );
        self::assertSame('uk-UA,uk', Hilos::$rt->connections[self::CONNECTING_TAB]->browserLanguages);
        self::assertSame('de', Hilos::$rt->connections[self::NEIGHBOR_TAB]->browserLanguages);
        self::assertSame([$this->userId], $this->identitiesToldToConnectingTab());
    }

    /** The card of a lifted block gives the browser back to its person at the next handshake, on a new token. */
    public function testATabConnectingWhileItsBrowserIsGivenBackAfterAnUnblockIsAnsweredAsAGuest(): void
    {
        $this->acceptConnectingTab();
        Hilos::$db->sessions->findByToken($this->token)?->actions->holdBlockedNotice($this->userId, true);

        $this->deliverHandshake($this->agent, $this->handshake(self::NEIGHBOR_TAB));

        $rotation = $this->rotation();
        self::assertNotNull($rotation);
        self::assertSame($this->userId, Hilos::$rt->connections[self::NEIGHBOR_TAB]->userId);
        self::assertSame($rotation->sessionToken, Hilos::$rt->connections[self::NEIGHBOR_TAB]->sessionToken);
        $this->assertConnectingTabRow(userId: null, sessionToken: $this->token, sessionId: null);
        self::assertSame([self::CONNECTING_TAB], $rotation->acceptKeysToDrop);
        self::assertSame([null], $this->identitiesToldToConnectingTab());
    }

    public function testTheOnlyTabOfASessionEndedElsewhereWhileItConnectsBecomesAGuestAndHoldsTheTicket(): void
    {
        $sessionId = $this->openPersonSession();
        $this->acceptConnectingTab();

        $this->deauthenticateSession($this->agent, $this->token);
        $this->confirmGuestSessionHandshakes(self::CONNECTING_TAB);
        $this->agent->onTick();

        $rotation = $this->rotation();
        self::assertNotNull($rotation, 'The only tab of the session was handed no ticket');
        $this->assertConnectingTabRow(userId: null, sessionToken: $rotation->sessionToken, sessionId: $sessionId);
        self::assertSame([], $rotation->acceptKeysToDrop);
        $tickets = [];
        self::assertSame([null], $this->identitiesToldToConnectingTab($tickets));
        self::assertSame([$rotation->ticket], $tickets);
    }

    /**
     * The row arrives on the token of the first frame while the session has moved on: the library goes
     * on naming the tab by the token it told last, and lets it go once the row catches up.
     */
    public function testTheLibraryNamesATabItselfUntilItsRowCatchesUpWithTheLastToken(): void
    {
        $this->openPersonSession();
        $this->acceptConnectingTab('uk');
        $this->applyUnannounced($this->takeStateFrames());
        self::assertSame($this->token, Hilos::$rt->connections[self::CONNECTING_TAB]->sessionToken);

        $signedOut = $this->framesOfRebind(new SessionRebindSignalData(sessionToken: $this->token, userId: null));
        $guestToken = $this->rotation()?->sessionToken;
        self::assertNotNull($guestToken);
        self::assertSame([[$guestToken, [self::CONNECTING_TAB], 'uk']], $this->addressesOf($signedOut));

        $this->relayConnectionRow(new RtSyncCreatedSignalData(ChatRtContext::connections, self::CONNECTING_TAB, []));
        $signedIn = $this->framesOfRebind(new SessionRebindSignalData(sessionToken: $guestToken, userId: $this->userId));
        self::assertSame([[$guestToken, [self::CONNECTING_TAB], 'uk']], $this->addressesOf($signedIn));

        $this->applyUnannounced([...$signedOut, ...$signedIn]);
        self::assertSame($guestToken, Hilos::$rt->connections[self::CONNECTING_TAB]->sessionToken);
        $this->relayConnectionRow(new RtSyncUpdatedSignalData(ChatRtContext::connections, self::CONNECTING_TAB, []));
        $restated = $this->framesOfRebind(new SessionRebindSignalData(sessionToken: $guestToken, userId: $this->userId));
        self::assertSame([[$guestToken, [self::CONNECTING_TAB], null]], $this->addressesOf($restated));
    }

    /**
     * A tab that comes back on the cookie the session has left is given a new session, and the tabs of the
     * old cookie are queued for the drop: one already told the later token is not among them.
     */
    public function testATabToldALaterTokenIsNotListedUnderTheOneItsRowStillNames(): void
    {
        $this->openPersonSession();
        $this->acceptConnectingTab();
        $this->applyUnannounced($this->takeStateFrames());
        self::assertCount(1, $this->framesOfRebind(new SessionRebindSignalData(sessionToken: $this->token, userId: null)));
        self::assertSame($this->token, Hilos::$rt->connections[self::CONNECTING_TAB]->sessionToken);
        Hilos::$rt->hilosSessionRotations->actions->forget($this->rotation()->ticket);

        $library = $this->sessionsLibrary();
        $late = $this->handshake(self::NEIGHBOR_TAB, cookies: [SessionCookieName::resolve() => $this->token]);
        $this->underAgent($library, static fn () => $library->onSignalHandshake($late, '', ''));

        self::assertSame([], $this->rotation()?->acceptKeysToDrop);
    }

    public function testTheLibraryForgetsAConnectingTabWhoseRowIsGone(): void
    {
        $this->acceptConnectingTab('uk');
        $bind = new SessionRebindSignalData(sessionToken: $this->token, userId: $this->userId);
        self::assertSame([[$this->token, [self::CONNECTING_TAB], 'uk']], $this->addressesOf($this->framesOfRebind($bind)));

        $this->relayConnectionRow(new RtSyncDeletedSignalData(ChatRtContext::userStates, self::CONNECTING_TAB, []));
        self::assertSame([[$this->token, [self::CONNECTING_TAB], 'uk']], $this->addressesOf($this->framesOfRebind($bind)));

        $this->relayConnectionRow(new RtSyncDeletedSignalData(ChatRtContext::connections, self::CONNECTING_TAB, []));
        self::assertSame([[$this->token, [], null]], $this->addressesOf($this->framesOfRebind($bind)));
    }

    /** @return int Id of the session the tab's token names, held by the person */
    private function openPersonSession(): int
    {
        $session = Hilos::$db->sessions->actions->createAnonymous($this->token);
        $session->actions->bindUser($this->userId);

        return $session->id;
    }

    /**
     * Has the library accept the tab's handshake and leaves its first frame on the queue.
     *
     * @param ?string $acceptLanguage Languages the tab's browser asks for, or null when it names none
     */
    private function acceptConnectingTab(?string $acceptLanguage = null): void
    {
        $this->drainSignals();
        $library = $this->sessionsLibrary();
        $handshake = $this->handshake(self::CONNECTING_TAB, $acceptLanguage);
        $this->underAgent($library, static fn () => $library->onSignalHandshake($handshake, '', ''));
        self::assertNull(Hilos::$rt->connections[self::CONNECTING_TAB], 'The tab has no row before its first frame is applied');
    }

    /**
     * Changes the session in the library and takes the state frames it sends off the queue, undelivered.
     *
     * @param SessionRebindSignalData $rebind Session and the state it must reach
     * @return list<SessionStateSignalData> State frames in the order the library sent them
     */
    private function framesOfRebind(SessionRebindSignalData $rebind): array
    {
        $this->drainSignals();
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => $library->onSignalAgent(
            new AgentSignalData($rebind),
            '',
            HilosSignalConstants::HILOS_SESSION_REBIND,
        ));

        return $this->takeStateFrames();
    }

    /** @return list<SessionStateSignalData> State frames of the library, taken off the drained queue in their order */
    private function takeStateFrames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $frames[] = $signal->data->data;
            }
        }

        return $frames;
    }

    /**
     * Has the chat agent apply frames while the rows it writes stay unannounced to the library.
     *
     * @param list<SessionStateSignalData> $frames State frames in the order the library sent them
     */
    private function applyUnannounced(array $frames): void
    {
        foreach ($frames as $frame) {
            $this->agent->onSignalAgent(new AgentSignalData($frame), '', HilosSignalConstants::HILOS_SESSION_STATE);
        }
    }

    /**
     * @param list<SessionStateSignalData> $frames State frames of the library
     * @return list<array{string, list<string>, ?string}> Token, named tabs and Accept-Language of each frame
     */
    private function addressesOf(array $frames): array
    {
        return array_map(
            static fn (SessionStateSignalData $frame): array => [$frame->sessionToken, $frame->acceptKeys, $frame->acceptLanguage],
            $frames,
        );
    }

    /**
     * @param ?int $userId Person the row must name, or null for a guest
     * @param string $sessionToken Token the row must name
     * @param ?int $sessionId Session row the row must name, or null when it must name none
     */
    private function assertConnectingTabRow(?int $userId, string $sessionToken, ?int $sessionId): void
    {
        $connection = Hilos::$rt->connections[self::CONNECTING_TAB];
        self::assertNotNull($connection, 'The connecting tab was left without a connection row');
        self::assertSame($userId, $connection->userId);
        self::assertSame($sessionToken, $connection->sessionToken);
        self::assertSame($sessionId, $connection->sessionId);
    }

    /**
     * Drains the queue and reads the identities the connecting tab was told, in the order it was told.
     *
     * A response that restates an identity is counted once: the owner of the rows adds every tab of a
     * session to a frame about it, so a tab may hear the same state again.
     *
     * @param list<string> $tickets Receives the rotation tickets handed to the tab
     * @return list<?int> Distinct persons its handshake responses named, null for a guest
     */
    private function identitiesToldToConnectingTab(array &$tickets = []): array
    {
        $identities = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $frame = $signal->data;
            if (!$frame instanceof WebSocketSignalData || $frame->targetAcceptKey !== self::CONNECTING_TAB) {
                continue;
            }
            if ($frame->data instanceof HandshakeResponseSignalData) {
                if (!in_array($frame->data->selfId, $identities, true)) {
                    $identities[] = $frame->data->selfId;
                }
            } elseif ($frame->data instanceof SessionRotateSignalData) {
                $tickets[] = $frame->data->ticket;
            }
        }

        return $identities;
    }

    /** @return ?HilosSessionRotation The single rotation the case announced, or null when it announced none */
    private function rotation(): ?HilosSessionRotation
    {
        foreach (Hilos::$rt->hilosSessionRotations as $rotation) {
            return $rotation;
        }

        return null;
    }

    private function clearRuntime(): void
    {
        Hilos::$rt->connections->actions->clear();
        foreach (Hilos::$rt->hilosSessionRotations as $rotation) {
            Hilos::$rt->hilosSessionRotations->actions->forget($rotation->ticket);
        }
    }

    /**
     * @param string $acceptKey Accept key of the tab
     * @param ?string $acceptLanguage Languages its browser asks for, or null when it names none
     * @param array<string, string> $cookies Cookies its browser presents
     * @return WebSocketHandshakeSignalDTO Handshake of a tab on the case's token
     */
    private function handshake(string $acceptKey, ?string $acceptLanguage = null, array $cookies = []): WebSocketHandshakeSignalDTO
    {
        return new WebSocketHandshakeSignalDTO(
            headers: $acceptLanguage === null ? [] : [HttpConstants::HEADER_ACCEPT_LANGUAGE => $acceptLanguage],
            acceptKey: $acceptKey,
            cookies: $cookies,
            clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(),
            sessionToken: $this->token,
        );
    }
}
