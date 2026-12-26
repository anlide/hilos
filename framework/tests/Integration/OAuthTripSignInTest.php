<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\AuthSessionGrantSignalData;
use Hilos\Auth\OAuth\DTO\OAuthResultSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripEndedSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripOpenedSignalData;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\Session\DTO\OAuthResumeActionDTO;
use Hilos\Auth\Session\DTO\OAuthResumeReplyDTO;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosOAuthTrip as StateHilosOAuthTrip;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\OAuthPendingLogin;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosOAuthTrip as ViewHilosOAuthTrip;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration tests for a provider sign-in that ends in a session, against the session table
 * (HIL-1044).
 *
 * A sign-in rotates the session token and hands the ticket for the new cookie to the tab that
 * started it alone (HIL-582). The three cases are the three moments that ticket can be handed
 * over: at once to a tab that is on the wire, later to a tab that was away when the sign-in
 * arrived, and again to a tab whose first ticket died with its connection.
 */
final class OAuthTripSignInTest extends AccountMergeGuardIntegrationTestCase
{
    use SessionActionWireProof;

    public const string REPLACEMENT_SESSION_TOKEN = 'aa00000000000000000000000000aa45';

    public const string REPLACEMENT_ACCEPT_KEY = 'accept-replacement';

    private const int CREATED_AT = 1788254100000;

    /** Cookie the trip is started under. */
    private const string SESSION_TOKEN = 'aa00000000000000000000000000aa44';

    /** Connection the callback came from, which the second case treats as gone. */
    private const string DROPPED_ACCEPT_KEY = 'accept-dropped';

    /** Connection of the same browser on the wire from the start. */
    private const string LIVE_ACCEPT_KEY = 'accept-live';

    /** Connection the browser comes back on, still carrying its old cookie. */
    private const string RETURNING_ACCEPT_KEY = 'accept-returning';

    private const string TRIP_KEY = 'fedcba9876543210fedcba9876543210';

    private const string PREVIOUS_TRIP_KEY = '0123456789abcdef0123456789abcdef';

    private const int USER_ID = 42;

    private ?SignalRouter $previousSignalRouter = null;

    private ?RtContext $previousRt = null;

    /**
     * @throws DatabaseException When a stub statement or the schema reset fails
     * @throws HilosException When the runtime context cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();
        Database::sqlRun("INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Person')", [self::USER_ID]);

        $this->previousSignalRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        $rt = new OAuthTripSignInTestRtContext();
        $rt->mountFeatureRuntime([new AuthFeature()]);
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        RtTruthSourceRegistry::registerDaemon(StateHilosOAuthTrip::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateHilosOAuthTrip::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionRotation::RT_COLLECTION);
        SourceChangeBus::reset();
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousSignalRouter;

        parent::tearDown();
    }

    /**
     * @throws HilosException When the grant fails
     * @throws DatabaseException When seeding or reading the rows fails
     */
    public function testASignInOwedToALiveTabIsAppliedWithThatTabAsTheInitiator(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $sessionId = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->id;
        $agent = new OAuthTripSignInTestAgent();
        $this->openTrip($agent, self::LIVE_ACCEPT_KEY);

        $this->grant($agent);

        $frame = $this->lastStateFrame();
        $this->assertNotNull($frame);
        $this->assertSame([self::LIVE_ACCEPT_KEY], $frame->acceptKeys);
        $this->assertSame(self::USER_ID, $frame->userId);
        $this->assertNotNull($frame->rotationTicket, 'The tab that started the sign-in is handed the new cookie');
        $this->assertNull(self::sessionRow(self::SESSION_TOKEN), 'The planted token no longer names the session');
        $this->assertSame(StateHilosOAuthTrip::ENDING_SIGNED_IN, $this->trip()?->ending);
        $this->assertSame($sessionId, $this->trip()?->sessionId);
    }

    /** Parking also reads the real merge gate before any grant is recorded. */
    public function testASignInOwedToADeadConnectionIsHeldNotApplied(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        $this->openTrip($agent, self::DROPPED_ACCEPT_KEY);
        self::drain();

        $this->grant($agent);

        $states = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $states[] = $signal->data->data;
            }
        }
        self::assertSame([], $states);
        self::assertSame(StateHilosOAuthTrip::ENDING_GRANTED, $this->trip()?->ending);
        self::assertSame(self::USER_ID, $this->trip()?->userId);
        self::assertNull(Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)->userId);
        self::assertCount(0, Hilos::$rt->hilosSessionRotations);
    }

    public function testOAuthResumeWireContract(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        $request = new WebSocketActionSignalDTO(
            self::RETURNING_ACCEPT_KEY,
            HilosSignalConstants::HILOS_OAUTH_RESUME,
            [OAuthResumeActionDTO::tripKey => self::TRIP_KEY],
            '3',
        );
        $missing = new WebSocketActionSignalDTO('accept-unbound', $request->action, $request->data, $request->requestId);
        $this->withSessionWireTopology(function () use ($agent, $request, $missing): void {
            WireContract::read('action/hilos_oauth_resume.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest($case, $agent, $request, OAuthResumeActionDTO::class),
                'unavailable-trip' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request)),
                'known-trip' => function (WireContractCase $case) use ($agent, $request): void {
                    $this->openTrip($agent, self::DROPPED_ACCEPT_KEY);
                    $case->assertSent($this->dispatchSessionWireAction($agent, $request));
                    self::assertSame(self::RETURNING_ACCEPT_KEY, $this->trip()?->acceptKey);
                },
                'no-session' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $missing)),
            ]);
        });
    }

    public function testOAuthResultWireContract(): void
    {
        $agent = new OAuthTripSignInTestAgent();
        $proveResult = function (
            string $reason,
            ?string $email = null,
            ?string $linkToken = null,
            ?string $accountToken = null,
        ) use ($agent): callable {
            return function (WireContractCase $case) use ($agent, $reason, $email, $linkToken, $accountToken): void {
                $tripKey = substr(hash('sha256', $case->name), 0, strlen(self::TRIP_KEY));
                $this->openTrip($agent, self::LIVE_ACCEPT_KEY, $tripKey);
                $this->endTrip($agent, self::LIVE_ACCEPT_KEY, $reason, $email, $linkToken, $accountToken, $tripKey);
                $this->assertOAuthResultFrame($case, self::LIVE_ACCEPT_KEY);
            };
        };
        WireContract::read('frame/hilos_oauth_result.json')->prove([
            'login-failed' => $proveResult(OAuthResultSignalData::REASON_LOGIN_FAILED),
            'reauth-required' => $proveResult(
                OAuthResultSignalData::REASON_REAUTH_REQUIRED,
                'ada@example.test',
                'fixture-link-token',
            ),
            'consent-with-email' => $proveResult(
                OAuthResultSignalData::REASON_CONSENT_REQUIRED,
                'ada@example.test',
                accountToken: 'fixture-account-token',
            ),
            'consent-without-email' => $proveResult(OAuthResultSignalData::REASON_CONSENT_REQUIRED, accountToken: 'fixture-account-token'),
            'linked' => $proveResult(OAuthResultSignalData::REASON_LINK_OK),
            'link-duplicate' => $proveResult(OAuthResultSignalData::REASON_LINK_DUPLICATE),
            'link-failed' => $proveResult(OAuthResultSignalData::REASON_LINK_FAILED),
            'second-factor' => $proveResult(OAuthResultSignalData::REASON_SECOND_FACTOR),
            'account-blocked' => $proveResult(OAuthResultSignalData::REASON_ACCOUNT_BLOCKED),
            'account-erasing' => $proveResult(OAuthResultSignalData::REASON_ACCOUNT_ERASING),
            'account-merging' => $proveResult(OAuthResultSignalData::REASON_ACCOUNT_MERGING),
            'missing-trip' => function (WireContractCase $case) use ($agent): void {
                $this->endTrip($agent, self::LIVE_ACCEPT_KEY, OAuthResultSignalData::REASON_LOGIN_FAILED);
                $this->assertOAuthResultFrame($case, self::LIVE_ACCEPT_KEY);
            },
            'unavailable-sign-in-on-resume' => function (WireContractCase $case) use ($agent): void {
                $this->openTrip($agent, self::DROPPED_ACCEPT_KEY);
                $trip = $this->trip();
                self::assertNotNull($trip);
                $trip->actions->end(StateHilosOAuthTrip::ENDING_SIGNED_IN);
                self::assertTrue($this->resume($agent, self::RETURNING_ACCEPT_KEY)->known);
                $this->assertOAuthResultFrame($case, self::RETURNING_ACCEPT_KEY);
            },
        ]);
    }

    /**
     * @throws HilosException When the grant or the presentation fails
     * @throws DatabaseException When seeding or reading the rows fails
     */
    public function testAHeldSignInIsAppliedOnTheTabThatPresentsItsKey(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        $this->openTrip($agent, self::DROPPED_ACCEPT_KEY);
        $this->grant($agent);
        $this->assertNull($this->lastStateFrame(), 'Nobody was there to hand the ticket to');
        $row = self::sessionRow(self::SESSION_TOKEN);
        $this->assertNotNull($row, 'The session is not rotated while its tab is away');
        $this->assertNull($row['user_id'], 'Nor signed in');

        $reply = $this->resume($agent, self::RETURNING_ACCEPT_KEY);

        $this->assertTrue($reply->known);
        $frame = $this->lastStateFrame();
        $this->assertNotNull($frame);
        $this->assertSame([self::RETURNING_ACCEPT_KEY], $frame->acceptKeys);
        $this->assertSame(self::USER_ID, $frame->userId);
        $this->assertNotNull($frame->rotationTicket);
        $this->assertNull(self::sessionRow(self::SESSION_TOKEN));
        $this->assertSame(StateHilosOAuthTrip::ENDING_SIGNED_IN, $this->trip()?->ending);
    }

    public function testAHeldSignInWaitsForItsSessionAndAttemptAfterTheSocketCloses(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        self::seedSession(self::REPLACEMENT_SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        $this->withSessionWireTopology(function () use ($agent): void {
            $this->openTrip($agent, self::LIVE_ACCEPT_KEY, self::PREVIOUS_TRIP_KEY);
            $this->endTrip($agent, self::LIVE_ACCEPT_KEY, OAuthResultSignalData::REASON_LOGIN_FAILED, tripKey: self::PREVIOUS_TRIP_KEY);
            $this->openTrip($agent, self::LIVE_ACCEPT_KEY);
            Hilos::$rt->sessionConnectionsSource()->remove(self::LIVE_ACCEPT_KEY);
            $this->grant($agent, self::LIVE_ACCEPT_KEY);
            self::assertNull($this->lastStateFrame());

            [$changedSession, $changedState] = $this->resumeOnWire($agent, self::REPLACEMENT_ACCEPT_KEY, self::TRIP_KEY);
            self::assertFalse($changedSession->known);
            self::assertSame(AuthMessages::OAUTH_LOGIN_FAILED, $changedSession->message);
            self::assertNull($changedState);
            $this->assertSignInStillHeld();

            [$previousAttempt, $previousState] = $this->resumeOnWire($agent, self::RETURNING_ACCEPT_KEY, self::PREVIOUS_TRIP_KEY);
            self::assertTrue($previousAttempt->known);
            self::assertNull($previousState);
            $this->assertSignInStillHeld();

            [$currentAttempt, $currentState] = $this->resumeOnWire($agent, self::RETURNING_ACCEPT_KEY, self::TRIP_KEY, '2');
            self::assertTrue($currentAttempt->known);
            self::assertNotNull($currentState);
            self::assertSame([self::RETURNING_ACCEPT_KEY], $currentState->acceptKeys);
            self::assertSame(self::USER_ID, $currentState->userId);
            self::assertNotNull($currentState->rotationTicket);
            self::assertNull(self::sessionRow(self::SESSION_TOKEN));
            self::assertSame(StateHilosOAuthTrip::ENDING_SIGNED_IN, $this->trip()?->ending);
        });
    }

    /**
     * @throws HilosException When the grant or the presentation fails
     * @throws DatabaseException When seeding or reading the rows fails
     */
    public function testASignInWhoseTicketWasLostIsHandedAFreshOneForTheSameSession(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        $this->openTrip($agent, self::LIVE_ACCEPT_KEY);
        $this->grant($agent);
        $first = $this->lastStateFrame();
        $this->assertNotNull($first);

        // The tab lost its connection before trading the ticket and came back with the old
        // cookie - the one the trip was started under.
        $reply = $this->resume($agent, self::RETURNING_ACCEPT_KEY);

        $this->assertTrue($reply->known);
        $frame = $this->lastStateFrame();
        $this->assertNotNull($frame);
        $this->assertSame([self::RETURNING_ACCEPT_KEY], $frame->acceptKeys);
        $this->assertSame($first->sessionToken, $frame->sessionToken, 'Nothing is rotated a second time');
        $this->assertSame(self::USER_ID, $frame->userId);
        $this->assertNotNull($frame->rotationTicket);
        $this->assertNotSame($first->rotationTicket, $frame->rotationTicket);
        $this->assertNotNull(Hilos::$rt?->hilosSessionRotations[(string)$frame->rotationTicket]);
    }

    /** @return array<string, array{bool, bool}> Whether the trip names a session and whether that row exists */
    public static function unavailableSignIns(): array
    {
        return [
            'no session id' => [false, false],
            'missing session' => [true, false],
            'session without a person' => [true, true],
        ];
    }

    /**
     * @param bool $hasSessionId Whether the completed trip recorded a session id
     * @param bool $hasSession Whether that id still names an anonymous session
     * @throws HilosException When the trip, session or presentation cannot be handled
     */
    #[DataProvider('unavailableSignIns')]
    public function testAnUnavailableSignInAnswersOnlyTheReturningTabWithFailure(bool $hasSessionId, bool $hasSession): void
    {
        $sessionId = 9999;
        if ($hasSession) {
            self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
            $session = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN);
            self::assertNotNull($session);
            $sessionId = $session->id;
        }
        $agent = new OAuthTripSignInTestAgent();
        $this->openTrip($agent, self::DROPPED_ACCEPT_KEY);
        $trip = $this->trip();
        self::assertNotNull($trip);
        $trip->actions->end(StateHilosOAuthTrip::ENDING_SIGNED_IN);
        if ($hasSessionId) {
            $trip->actions->markSignedIn($sessionId);
        }
        self::assertNull($this->lastStateFrame());

        $reply = $this->resume($agent, self::RETURNING_ACCEPT_KEY);

        self::assertTrue($reply->known);
        $failures = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $payload = $signal->data;
            self::assertFalse($payload instanceof AgentSignalData && $payload->data instanceof SessionStateSignalData);
            if ($payload instanceof WebSocketSignalData && $payload->data instanceof OAuthResultSignalData) {
                self::assertSame(HilosSignalConstants::HILOS_OAUTH_RESULT, $signal->signalName->getName());
                self::assertSame(self::RETURNING_ACCEPT_KEY, $payload->targetAcceptKey);
                $failures[] = $payload->data;
            }
        }
        self::assertCount(1, $failures);
        self::assertSame(self::RETURNING_ACCEPT_KEY, $failures[0]->acceptKey);
        self::assertSame('oauth:github', $failures[0]->provider);
        self::assertSame(OAuthResultSignalData::REASON_LOGIN_FAILED, $failures[0]->reason);
        self::assertSame(AuthMessages::OAUTH_LOGIN_FAILED, $failures[0]->message);
        self::assertCount(0, Hilos::$rt->hilosSessionRotations);
        self::assertSame(StateHilosOAuthTrip::ENDING_SIGNED_IN, $this->trip()?->ending);
        self::assertSame($hasSessionId ? $sessionId : null, $this->trip()?->sessionId);
    }

    #[DataProvider('mergeTripStates')]
    public function testMergeFactRefusesNoTripLiveAndParkedOAuthGrants(string $state): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        if ($state !== 'missing') {
            $this->openTrip($agent, $state === 'live' ? self::LIVE_ACCEPT_KEY : self::DROPPED_ACCEPT_KEY);
        }
        $this->saveMergeFactWithoutDbSync();
        self::drain();
        if ($state === 'parked missing session') {
            $this->asHolder(static fn () => Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)->actions->delete());
        }
        $this->grant($agent);
        self::assertNull(Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->userId);
        self::assertSame([], Hilos::$rt->hilosSessionRotations->toArray());
        self::assertSame([], Database::sql('SELECT * FROM `hilos_second_factor_trust`')->rows());
        self::assertSame([], Database::sql('SELECT * FROM `hilos_step_up`')->rows());
        if ($state === 'missing') {
            $frame = $this->lastStateFrame();
            self::assertSame(AuthFlowOutcome::CODE_ACCOUNT_MERGING, $frame?->outcome['code']);
        } else {
            self::assertSame(OAuthResultSignalData::REASON_ACCOUNT_MERGING, $this->trip()?->ending);
            $reply = $this->resume($agent, self::RETURNING_ACCEPT_KEY);
            self::assertTrue($reply->known);
            $this->assertMergeResult();
        }
    }

    /** @return iterable<string, array{string}> Provider doors before any session binding */
    public static function mergeTripStates(): iterable
    {
        foreach (['missing', 'live', 'parked', 'parked missing session'] as $state) {
            yield $state => [$state];
        }
    }

    public function testHeldOAuthGrantRepeatsMergeGateWhenTheTabResumes(): void
    {
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $agent = new OAuthTripSignInTestAgent();
        $this->openTrip($agent, self::DROPPED_ACCEPT_KEY);
        $this->grant($agent);
        self::assertSame(StateHilosOAuthTrip::ENDING_GRANTED, $this->trip()?->ending);
        $this->saveMergeFactWithoutDbSync();
        self::drain();
        $reply = $this->resume($agent, self::RETURNING_ACCEPT_KEY);
        self::assertTrue($reply->known);
        $this->assertMergeResult();
        self::assertNull(Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)->userId);
        self::assertSame([], Hilos::$rt->hilosSessionRotations->toArray());
        self::assertSame([], Database::sql('SELECT * FROM `hilos_second_factor_trust`')->rows());
    }

    private function assertMergeResult(): void
    {
        $results = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof OAuthResultSignalData) {
                $results[] = $signal->data->data;
            }
        }
        self::assertNotEmpty($results);
        foreach ($results as $result) {
            self::assertSame(OAuthResultSignalData::REASON_ACCOUNT_MERGING, $result->reason);
            self::assertSame(AccountMergeAccess::REFUSED_MESSAGE, $result->message);
        }
    }

    /** Checks that the current grant and both anonymous sessions survived a reconnect. */
    private function assertSignInStillHeld(): void
    {
        $trip = $this->trip();
        self::assertNotNull($trip);
        self::assertSame(StateHilosOAuthTrip::ENDING_GRANTED, $trip->ending);
        self::assertSame(self::LIVE_ACCEPT_KEY, $trip->acceptKey);
        self::assertSame(ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN), $trip->sessionTokenHash);
        foreach ([self::SESSION_TOKEN, self::REPLACEMENT_SESSION_TOKEN] as $token) {
            $session = Hilos::$db->sessions->findByToken($token);
            self::assertNotNull($session);
            self::assertNull($session->userId);
        }
        self::assertCount(0, Hilos::$rt->hilosSessionRotations);
    }

    /** A different ORM writes the immutable give after this reader has cached its absence. */
    private function saveMergeFactWithoutDbSync(): void
    {
        $loser = self::person();
        $operation = $this->open(self::USER_ID, $loser);
        $this->reserve($operation, self::USER_ID);
        $this->reserve($operation, $loser);
        $assignment = $this->go($operation);
        self::assertNull($operation->mergeFact());
        $reader = Hilos::$db;
        try {
            Hilos::$db = new HilosSessionTestDbContext();
            Hilos::$db->configure();
            $this->give($loser, $assignment);
        } finally {
            Hilos::$db = $reader;
        }
    }

    /**
     * @param OAuthTripSignInTestAgent $agent Holder under test
     * @param string $acceptKey Connection the callback came from
     * @param string $tripKey Key of the browser's exchange
     */
    private function openTrip(OAuthTripSignInTestAgent $agent, string $acceptKey, string $tripKey = self::TRIP_KEY): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(data: new OAuthTripOpenedSignalData(
                StateHilosOAuthTrip::hashKey($tripKey),
                ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
                $acceptKey,
                OAuthPendingLogin::MODE_LOGIN,
                OAuthProviderPreset::GITHUB->value,
            )),
            'test',
            HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED,
        );
    }

    /**
     * @param OAuthTripSignInTestAgent $agent Session holder that publishes the result
     * @param string $acceptKey Connection that started the trip
     * @param string $reason Result received from the exchange
     * @param ?string $email Address returned by the provider
     * @param ?string $linkToken Proof issued when the address needs re-authentication
     * @param ?string $accountToken Proof issued for first sign-in consent
     * @param string $tripKey Key of the browser's exchange
     */
    private function endTrip(
        OAuthTripSignInTestAgent $agent,
        string $acceptKey,
        string $reason,
        ?string $email = null,
        ?string $linkToken = null,
        ?string $accountToken = null,
        string $tripKey = self::TRIP_KEY,
    ): void {
        $agent->onSignalAgent(
            new AgentSignalData(data: new OAuthTripEndedSignalData(
                StateHilosOAuthTrip::hashKey($tripKey),
                $acceptKey,
                OAuthProviderPreset::GITHUB->value,
                $reason,
                $email,
                $linkToken,
                $accountToken,
            )),
            'test',
            HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED,
        );
    }

    /**
     * @param WireContractCase $case Result expected on the wire
     * @param string $acceptKey Tab owed the result by the holder
     */
    private function assertOAuthResultFrame(WireContractCase $case, string $acceptKey): void
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_OAUTH_RESULT) {
                $frames[] = $signal;
            }
        }
        self::assertCount(1, $frames);
        $case->assertSent(WireContractServer::addressed($frames[0], $acceptKey));
    }

    /**
     * @param OAuthTripSignInTestAgent $agent Holder under test
     * @param string $acceptKey Connection that started the exchange
     * @throws HilosException When the grant fails
     */
    private function grant(OAuthTripSignInTestAgent $agent, string $acceptKey = self::DROPPED_ACCEPT_KEY): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(data: new AuthSessionGrantSignalData(
                sessionToken: self::SESSION_TOKEN,
                userId: self::USER_ID,
                acceptKey: $acceptKey,
                tripKeyHash: StateHilosOAuthTrip::hashKey(self::TRIP_KEY),
            )),
            'test',
            HilosSignalConstants::HILOS_AUTH_SESSION_GRANT,
        );
    }

    /**
     * @param OAuthTripSignInTestAgent $agent Holder under test
     * @param string $acceptKey Connection presenting its key
     * @param string $tripKey The key carried by that browser
     * @param string $requestId Correlation ID chosen by the browser
     * @return array{OAuthResumeReplyDTO, ?SessionStateSignalData} Correlated reply and optional sign-in state
     */
    private function resumeOnWire(
        OAuthTripSignInTestAgent $agent,
        string $acceptKey,
        string $tripKey,
        string $requestId = '1',
    ): array {
        $action = HilosSignalConstants::HILOS_OAUTH_RESUME;
        $request = WireContractServer::receiveAction(json_encode([
            'type' => 'action',
            'action' => $action,
            'data' => [OAuthResumeActionDTO::tripKey => $tripKey],
            'requestId' => $requestId,
        ], JSON_THROW_ON_ERROR), $acceptKey, [$action]);
        $state = null;
        $reply = $this->sessionReplyFrame($agent, $request, null, function () use (&$state): array {
            $frames = $this->carrySessionWireQueue();
            foreach ($frames as $frame) {
                $restored = SignalDTO::fromArray($frame->toArray());
                if ($restored->data instanceof AgentSignalData && $restored->data->data instanceof SessionStateSignalData) {
                    self::assertNull($state);
                    $state = $restored->data->data;
                }
            }

            return $frames;
        });
        $frame = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SignalConstants::ACTION_SUCCESS, $frame['type']);
        self::assertSame($requestId, $frame['requestId']);
        self::assertSame($requestId, $frame['data']['requestId']);
        self::assertSame($action, $frame['data']['action']);

        return [OAuthResumeReplyDTO::fromArray($frame['data']['reply']), $state];
    }

    /**
     * @param OAuthTripSignInTestAgent $agent Holder under test
     * @param string $acceptKey Connection presenting the key
     * @return OAuthResumeReplyDTO What the holder answered
     * @throws HilosException When the presentation fails
     */
    private function resume(OAuthTripSignInTestAgent $agent, string $acceptKey): OAuthResumeReplyDTO
    {
        $reply = $agent->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_OAUTH_RESUME,
            new OAuthResumeActionDTO(self::TRIP_KEY),
        );
        $this->assertInstanceOf(OAuthResumeReplyDTO::class, $reply);

        return $reply;
    }

    /**
     * @return ?SessionStateSignalData The last session state frame queued since the last drain
     */
    private function lastStateFrame(): ?SessionStateSignalData
    {
        $frame = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $payload = $signal->data;
            if ($payload instanceof AgentSignalData && $payload->data instanceof SessionStateSignalData) {
                $frame = $payload->data;
            }
        }

        return $frame;
    }

    /**
     * @return ?ViewHilosOAuthTrip The trip under test, or null when it is gone
     */
    private function trip(): ?ViewHilosOAuthTrip
    {
        return Hilos::$rt?->hilosOAuthTrips[StateHilosOAuthTrip::hashKey(self::TRIP_KEY)];
    }
}

/**
 * Runtime with the sign-in feature and two connections of the trip's browser, both on the old
 * cookie: the one that stayed, and the one it comes back on.
 */
final class OAuthTripSignInTestRtContext extends RtContext
{
    public function configure(): void
    {
        $connections = OAuthTripSignInTestConnections::init();
        $connections->add(OAuthTripSignInTestConnection::create('accept-live', null, 'aa00000000000000000000000000aa44'));
        $connections->add(OAuthTripSignInTestConnection::create('accept-returning', null, 'aa00000000000000000000000000aa44'));
        $connections->add(OAuthTripSignInTestConnection::create(
            OAuthTripSignInTest::REPLACEMENT_ACCEPT_KEY,
            null,
            OAuthTripSignInTest::REPLACEMENT_SESSION_TOKEN,
        ));
        $this->_stateCollections[OAuthTripSignInTestConnections::RT_COLLECTION] = $connections;
    }
}

/**
 * Sessions library of a fixture project, which needs nothing beyond being instantiable.
 */
final class OAuthTripSignInTestAgent extends AbstractSessionsLibraryAgent
{
    public function onStop(): void
    {
    }
}

/**
 * Session-stage connection collection of the fixture project.
 */
final class OAuthTripSignInTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'oauthTripSignInTestConnections';

    public const string STATE_CLASS = OAuthTripSignInTestConnection::class;
}

/**
 * Session-stage connection row of the fixture project, adding nothing of its own.
 */
final class OAuthTripSignInTestConnection extends HilosSessionConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Incoming field changes
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}
