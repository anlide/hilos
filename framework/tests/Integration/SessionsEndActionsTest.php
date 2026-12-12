<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\DTO\AuthOtherSessionsEndSignalData;
use Hilos\Auth\Library\DTO\AuthPasswordChangedSignalData;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\SessionEndActionDTO;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\DTO\SessionsEndOthersActionDTO;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\Database;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\View\Item\Session;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack as StateHilosSessionToastStack;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\DTO\UserBrowserTrustRevokeDoneSignalData;
use Hilos\Users\DTO\UserPasswordChangeDoneSignalData;
use Hilos\Users\DTO\UserPasswordChangeSignalData;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration coverage for ending one or every other browser session.
 *
 * The holder ends the sessions and answers the browser; the trust of the browsers to skip the second
 * factor is the person's, and the person's agent takes it away on the frame the holder sends after
 * (HIL-1407). A new password takes it away in the agent's own write.
 */
final class SessionsEndActionsTest extends HilosSessionIntegrationTestCase
{
    use SessionActionWireProof;

    use PersonAgentFrames;

    private const int USER_ID = 41;
    private const int ADMIN_ID = 7;

    /** A person who never chose a language for the account. */
    private const int NO_LANGUAGE_USER_ID = 43;

    private const string CURRENT_TOKEN = '11111111111111111111111111111111';
    private const string OTHER_TOKEN = '22222222222222222222222222222222';
    private const string ADMIN_TOKEN = '33333333333333333333333333333333';
    private const string OUTGOING_TOKEN = '55555555555555555555555555555555';

    private const string CURRENT_ACCEPT_KEY = 'accept-current';
    private const string OTHER_ACCEPT_KEY = 'accept-other';
    private const string ADMIN_ACCEPT_KEY = 'accept-admin';
    private const string OUTGOING_ACCEPT_KEY = 'accept-outgoing';

    /** Language and region the person chose for the account; soft references, no reference table is read. */
    private const int ACCOUNT_LANGUAGE_ID = 2;
    private const int ACCOUNT_LOCALE_ID = 3;

    /** Language and region a guest of a browser chose before signing in. */
    private const int GUEST_LANGUAGE_ID = 5;
    private const int GUEST_LOCALE_ID = 8;

    /**
     * @throws HilosException When the person or runtime fixture cannot be prepared
     */
    protected function setUp(): void
    {
        parent::setUp();
        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`, `language_id`, `locale_id`) VALUES (?, 'Person', ?, ?), (?, 'Administrator', NULL, NULL), "
            . "(?, 'Person without a language', NULL, NULL)",
            [self::USER_ID, self::ACCOUNT_LANGUAGE_ID, self::ACCOUNT_LOCALE_ID, self::ADMIN_ID, self::NO_LANGUAGE_USER_ID],
        );

        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new SessionsEndActionsRtContext();
        Hilos::$rt->mountFeatureRuntime([new AuthFeature()]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
    }

    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionRotation::RT_COLLECTION);
        Hilos::$sr = null;
        Hilos::$rt = null;

        parent::tearDown();
    }

    public function testSessionEndPayloadRequiresAPositiveId(): void
    {
        $this->expectException(InvalidFormatException::class);

        SessionEndActionDTO::fromArray([SessionEndActionDTO::sessionId => 0]);
    }

    public function testEndingAnUnknownSessionUsesOneIndistinguishableRefusal(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This session has already ended');

        $this->dispatch(new SessionEndActionDTO((int)$current->id + 100));
    }

    public function testTheCurrentSessionCannotEndItselfThroughTheOtherSessionAction(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This is the session you are using — sign out instead');

        $this->dispatch(new SessionEndActionDTO((int)$current->id));
    }

    public function testAnAdministratorsImpersonatingSessionCannotBeEnded(): void
    {
        $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $adminSession = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("An administrator's session cannot be ended from here");

        $this->dispatch(new SessionEndActionDTO((int)$adminSession->id));
    }

    /** @return array<string, array{bool, bool}> One/all targets with rotation and with its fallback */
    public static function remoteEndModes(): array
    {
        return [
            'one rotated' => [false, false],
            'others rotated' => [true, false],
            'one in place' => [false, true],
            'others in place' => [true, true],
        ];
    }

    /**
     * @param bool $allOthers Whether the action ends every other session
     * @param bool $exhausted Whether the token mint is exhausted
     */
    #[DataProvider('remoteEndModes')]
    public function testEveryTargetTabGetsTheReasonWhileTheInitiatorAndImpersonationKeepAccess(bool $allOthers, bool $exhausted): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $admin = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);
        Hilos::$rt->addConnection(SessionsEndActionsConnection::create('other-sibling', self::USER_ID, self::OTHER_TOKEN, $other->id));
        $agent = $exhausted ? new SessionsEndActionsExhaustedMintAgent() : new SessionsEndActionsAgent();
        $dto = $allOthers ? new SessionsEndOthersActionDTO() : new SessionEndActionDTO((int)$other->id);

        $agent->onAgentAction(self::CURRENT_ACCEPT_KEY, $dto->getAction(), $dto);

        $states = [];
        while (($state = $this->nextSessionState()) !== null) {
            $states[] = $state;
        }
        self::assertCount($exhausted ? 1 : 2, $states);
        $targets = [];
        foreach ($states as $state) {
            self::assertSame('ended_from_another_browser', $state->accessLossReason);
            self::assertSame($other->id, $state->sessionId);
            self::assertNull($state->userId);
            self::assertNull($state->requestId, 'The target did not press the action');
            self::assertNull($state->action);
            self::assertNull($state->outcome);
            self::assertSame($other->token, $state->sessionToken);
            $targets = array_merge($targets, $state->acceptKeys);
        }
        sort($targets);
        self::assertSame([self::OTHER_ACCEPT_KEY, 'other-sibling'], $targets);
        if ($exhausted) {
            self::assertSame(self::OTHER_TOKEN, $other->token);
            self::assertNull($states[0]->rotationTicket);
        } else {
            self::assertSame(['other-sibling'], $states[0]->acceptKeys);
            self::assertNull($states[0]->rotationTicket);
            self::assertSame([self::OTHER_ACCEPT_KEY], $states[1]->acceptKeys);
            self::assertNotNull($states[1]->rotationTicket);
            self::assertNotSame(self::OTHER_TOKEN, $other->token);
        }
        self::assertSame(self::USER_ID, $current->userId);
        self::assertSame(self::USER_ID, $admin->userId);
        self::assertSame(self::ADMIN_ID, $admin->impersonatorUserId);
    }

    /** @return array<string, array{bool}> Rotation and fallback */
    public static function logoutModes(): array
    {
        return ['rotated' => [false], 'in place' => [true]];
    }

    /** @param bool $exhausted Whether the token mint is exhausted */
    #[DataProvider('logoutModes')]
    public function testVoluntaryLogoutCarriesNoAccessLossReasonInEitherDeliveryPath(bool $exhausted): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        Hilos::$rt->addConnection(SessionsEndActionsConnection::create('current-sibling', self::USER_ID, self::CURRENT_TOKEN, $current->id));
        $agent = $exhausted ? new SessionsEndActionsExhaustedMintAgent() : new SessionsEndActionsAgent();
        $agent->beginActionDispatch('logout-request');
        try {
            $agent->onAgentAction(self::CURRENT_ACCEPT_KEY, HilosSignalConstants::HILOS_LOGOUT, new LogoutActionDTO());
        } finally {
            $agent->endActionDispatch();
        }

        $sibling = $this->nextSessionState();
        $holder = $this->nextSessionState();
        self::assertNotNull($sibling);
        self::assertNotNull($holder);
        self::assertSame(['current-sibling'], $sibling->acceptKeys);
        self::assertSame([self::CURRENT_ACCEPT_KEY], $holder->acceptKeys);
        self::assertNull($sibling->accessLossReason);
        self::assertNull($holder->accessLossReason);
        self::assertNull($sibling->requestId);
        self::assertSame('logout-request', $holder->requestId);
        self::assertNull($current->userId);
        self::assertNull($this->nextSessionState());
        self::assertSame(
            [self::ACCOUNT_LANGUAGE_ID, self::ACCOUNT_LOCALE_ID],
            $this->storedSessionLanguage((int)$current->id),
            'The browser keeps the account language in the write that signs the person out (HIL-2305)',
        );
        self::assertSame(self::ACCOUNT_LANGUAGE_ID, $current->languageId);
        self::assertSame(self::ACCOUNT_LOCALE_ID, $current->localeId);
    }

    /**
     * The account's empty choice is copied too: a guest choice made before the sign-in does not come back (HIL-2305).
     *
     * @param bool $exhausted Whether the token mint is exhausted
     */
    #[DataProvider('logoutModes')]
    public function testSigningOutOfAnAccountWithoutALanguageEmptiesTheGuestChoiceTheRowHadBefore(bool $exhausted): void
    {
        $current = $this->guestSession(self::CURRENT_TOKEN);
        $current->actions->bindUser(self::NO_LANGUAGE_USER_ID);
        Hilos::$rt?->addConnection(
            SessionsEndActionsConnection::create(self::CURRENT_ACCEPT_KEY, self::NO_LANGUAGE_USER_ID, self::CURRENT_TOKEN, $current->id),
        );
        $agent = $exhausted ? new SessionsEndActionsExhaustedMintAgent() : new SessionsEndActionsAgent();
        $agent->beginActionDispatch('logout-request');
        try {
            $agent->onAgentAction(self::CURRENT_ACCEPT_KEY, HilosSignalConstants::HILOS_LOGOUT, new LogoutActionDTO());
        } finally {
            $agent->endActionDispatch();
        }

        self::assertNull($current->userId);
        self::assertSame([null, null], $this->storedSessionLanguage((int)$current->id));
        self::assertNull($current->languageId);
        self::assertNull($current->localeId);
    }

    /** A row nobody is signed in on keeps its own guest choice when it is made anonymous again (HIL-2305). */
    public function testUnbindingARowWithoutAPersonKeepsItsGuestChoice(): void
    {
        $guest = $this->guestSession(self::CURRENT_TOKEN);

        $guest->actions->unbindUser();

        self::assertSame([self::GUEST_LANGUAGE_ID, self::GUEST_LOCALE_ID], $this->storedSessionLanguage((int)$guest->id));
        self::assertSame(self::GUEST_LANGUAGE_ID, $guest->languageId);
        self::assertSame(self::GUEST_LOCALE_ID, $guest->localeId);
    }

    public function testEndingAnotherSessionMakesItAnonymousAndPublishesItsSessionId(): void
    {
        $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        Hilos::$db->secondFactorTrusts->actions->trust(
            $other->id,
            self::USER_ID,
            TimeHelper::nowMs() + 30 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
            TimeHelper::nowMs(),
        );

        $this->dispatch(new SessionEndActionDTO((int)$other->id));

        self::assertNull($other->userId);
        self::assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($other->id, self::USER_ID, 30), 'The holder takes no trust itself');
        $revoked = $this->carryTrustRevoke();
        self::assertNull($revoked->error);
        self::assertSame((int)$other->id, $revoked->request->sessionId);
        self::assertFalse($revoked->request->others);
        self::assertFalse(Hilos::$db->secondFactorTrusts->isTrusted($other->id, self::USER_ID, 30));
        $frame = $this->nextSessionState();
        self::assertNotNull($frame);
        self::assertSame($other->id, $frame->sessionId);
        self::assertNull($frame->userId);
        self::assertSame('ended_from_another_browser', $frame->accessLossReason);
        self::assertSame([self::OTHER_ACCEPT_KEY], $frame->acceptKeys);
        self::assertSame("Session #{$other->id} ended", $this->nextSuccessMessage());
        self::assertSame(
            [self::ACCOUNT_LANGUAGE_ID, self::ACCOUNT_LOCALE_ID],
            $this->storedSessionLanguage((int)$other->id),
            'The ended browser keeps the account language it was showing (HIL-2305)',
        );
    }

    public function testSessionEndWireContract(): void
    {
        $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $agent = new SessionsEndActionsAgent();
        $request = new WebSocketActionSignalDTO(
            self::CURRENT_ACCEPT_KEY,
            HilosSignalConstants::HILOS_SESSION_END,
            [SessionEndActionDTO::sessionId => (int)$other->id],
            '1',
        );
        $this->withSessionWireTopology(function () use ($agent, $request): void {
            WireContract::read('action/hilos_session_end.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest($case, $agent, $request, SessionEndActionDTO::class),
                'ended' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request)),
                'already-ended' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request)),
            ]);
        });
    }

    public function testSessionsEndOthersWireContract(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $agent = new SessionsEndActionsAgent();
        $request = new WebSocketActionSignalDTO(self::CURRENT_ACCEPT_KEY, HilosSignalConstants::HILOS_SESSIONS_END_OTHERS, [], '1');
        $this->withSessionWireTopology(function () use ($agent, $request, $current): void {
            WireContract::read('action/hilos_sessions_end_others.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $agent,
                    $request,
                    SessionsEndOthersActionDTO::class,
                ),
                'none-ended' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request)),
                'one-ended' => function (WireContractCase $case) use ($agent, $request): void {
                    $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);

                    $case->assertSent($this->dispatchSessionWireAction($agent, $request));
                },
                'several-ended' => function (WireContractCase $case) use ($agent, $request): void {
                    $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY);
                    $this->session(self::OUTGOING_TOKEN, self::OUTGOING_ACCEPT_KEY);

                    $case->assertSent($this->dispatchSessionWireAction($agent, $request));
                },
                'current-session-ended' => function (WireContractCase $case) use ($agent, $request, $current): void {
                    $current->actions->unbindUser();

                    $case->assertSent($this->dispatchSessionWireAction($agent, $request));
                },
            ]);
        });
    }

    public function testEndingAllOthersKeepsCurrentAndAdministratorSessions(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $admin = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);
        $signedOut = Hilos::$db->sessions->actions->createAnonymous('44444444444444444444444444444444');
        $until = TimeHelper::nowMs() + 30 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND;
        foreach ([$current, $other, $signedOut] as $session) {
            Hilos::$db->secondFactorTrusts->actions->trust($session->id, self::USER_ID, $until, TimeHelper::nowMs());
        }

        $this->dispatch(new SessionsEndOthersActionDTO());

        self::assertSame(self::USER_ID, $current->userId);
        self::assertNull($other->userId);
        self::assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($other->id, self::USER_ID, 30), 'The holder takes no trust itself');
        $revoked = $this->carryTrustRevoke();
        self::assertNull($revoked->error);
        self::assertSame((int)$current->id, $revoked->request->sessionId);
        self::assertTrue($revoked->request->others);
        self::assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($current->id, self::USER_ID, 30));
        self::assertFalse(Hilos::$db->secondFactorTrusts->isTrusted($other->id, self::USER_ID, 30));
        self::assertFalse(Hilos::$db->secondFactorTrusts->isTrusted($signedOut->id, self::USER_ID, 30));
        self::assertSame(self::USER_ID, $admin->userId);
        self::assertSame(self::ADMIN_ID, $admin->impersonatorUserId);
        self::assertSame('Signed out of 1 session', $this->nextSuccessMessage());
    }

    /**
     * The password-change frame uses the same session-ending path as the profile control, and takes
     * no trust: the person's agent took it away before it wrote the password (HIL-1407).
     *
     * @throws HilosException When a seed or session update fails
     */
    public function testPasswordChangeFrameKeepsTheCurrentAndImpersonatedSessions(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $admin = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);
        $until = TimeHelper::nowMs() + 30 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND;
        Hilos::$db->secondFactorTrusts->actions->trust($current->id, self::USER_ID, $until, TimeHelper::nowMs());
        Hilos::$db->secondFactorTrusts->actions->trust($other->id, self::USER_ID, $until, TimeHelper::nowMs());

        new SessionsEndActionsAgent()->onSignalAgent(
            new AgentSignalData(new AuthOtherSessionsEndSignalData(self::USER_ID, self::CURRENT_TOKEN)),
            'users-library',
            HilosSignalConstants::HILOS_AUTH_OTHER_SESSIONS_END,
        );

        self::assertSame(self::USER_ID, $current->userId);
        self::assertNull($other->userId);
        self::assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($current->id, self::USER_ID, 30));
        self::assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($other->id, self::USER_ID, 30));
        self::assertSame(self::USER_ID, $admin->userId);
        self::assertSame(self::ADMIN_ID, $admin->impersonatorUserId);
        $state = $this->nextSessionState();
        self::assertNotNull($state);
        self::assertNull($state->userId);
        self::assertSame('password_changed', $state->accessLossReason);
        self::assertSame([self::OTHER_ACCEPT_KEY], $state->acceptKeys);
        self::assertNull($this->nextSuccessMessage(), 'The holder owes no second acknowledgement');
    }

    /** The profile's other-session count includes outgoing takeovers and preserves incoming ones. */
    public function testEndingOtherSessionsIncludesOutgoingTakeovers(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $incoming = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);
        $outgoing = $this->session(self::OUTGOING_TOKEN, self::OUTGOING_ACCEPT_KEY, self::USER_ID, self::ADMIN_ID);

        $this->dispatch(new SessionsEndOthersActionDTO());

        self::assertSame(self::USER_ID, $current->userId);
        $this->assertOtherSessionsEnded($other, $outgoing, $incoming, 'ended_from_another_browser');
        self::assertSame('Signed out of 2 sessions', $this->nextSuccessMessage());
    }

    /** A profile password change ends ordinary and outgoing sessions with its own reason. */
    public function testPasswordChangeIncludesOutgoingTakeovers(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $incoming = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);
        $outgoing = $this->session(self::OUTGOING_TOKEN, self::OUTGOING_ACCEPT_KEY, self::USER_ID, self::ADMIN_ID);

        new SessionsEndActionsAgent()->onSignalAgent(
            new AgentSignalData(new AuthOtherSessionsEndSignalData(self::USER_ID, self::CURRENT_TOKEN)),
            'users-library',
            HilosSignalConstants::HILOS_AUTH_OTHER_SESSIONS_END,
        );

        self::assertSame(self::USER_ID, $current->userId);
        $this->assertOtherSessionsEnded($other, $outgoing, $incoming, 'password_changed');
        self::assertNull($this->nextSuccessMessage(), 'The holder owes no second acknowledgement');
    }

    /** A recovered password keeps the saving browser and ends outgoing takeovers without returning them. */
    public function testPasswordRecoveryIncludesOutgoingTakeovers(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $incoming = $this->session(self::ADMIN_TOKEN, self::ADMIN_ACCEPT_KEY, self::ADMIN_ID);
        $outgoing = $this->session(self::OUTGOING_TOKEN, self::OUTGOING_ACCEPT_KEY, self::USER_ID, self::ADMIN_ID);

        new SessionsEndActionsAgent()->onSignalAgent(
            new AgentSignalData(new AuthPasswordChangedSignalData(
                self::USER_ID,
                self::CURRENT_TOKEN,
                self::CURRENT_ACCEPT_KEY,
                'person@example.test',
            )),
            'users-library',
            HilosSignalConstants::HILOS_AUTH_PASSWORD_CHANGED,
        );

        self::assertSame(self::USER_ID, $current->userId);
        $signedIn = $this->nextSessionState();
        self::assertNotNull($signedIn);
        self::assertSame($current->id, $signedIn->sessionId);
        self::assertSame(self::USER_ID, $signedIn->userId);
        self::assertNull($signedIn->accessLossReason);
        $this->assertOtherSessionsEnded($other, $outgoing, $incoming, 'password_recovered');
    }

    /**
     * A profile password change may keep other sessions while their browsers lose trust: the
     * person's agent takes it away in the write of the new password, before the hash (HIL-1407).
     *
     * @throws HilosException When a seed or the agent's write fails
     */
    public function testTrustOnlyPasswordChangeLeavesOtherSessionsSignedIn(): void
    {
        $current = $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);
        $other = $this->session(self::OTHER_TOKEN, self::OTHER_ACCEPT_KEY);
        $until = TimeHelper::nowMs() + 30 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND;
        Hilos::$db->secondFactorTrusts->actions->trust($current->id, self::USER_ID, $until, TimeHelper::nowMs());
        Hilos::$db->secondFactorTrusts->actions->trust($other->id, self::USER_ID, $until, TimeHelper::nowMs());
        $password = Hilos::$db->identities->createPasswordIdentity(self::USER_ID, 'person@example.test', 'old-password-1407');

        $this->asPerson(self::USER_ID, static fn ($agent) => $agent->onSignalAgent(
            new AgentSignalData(new UserPasswordChangeSignalData(
                userId: self::USER_ID,
                identityId: (int)$password->id,
                passwordHash: ObjectIdentity::hashPassword('new-password-1407'),
                signOutOthers: false,
                flowOpen: false,
                keepSessionId: (int)$current->id,
                replySignal: HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE_DONE,
                acceptKey: self::CURRENT_ACCEPT_KEY,
                requestId: 'request-1',
                action: HilosSignalConstants::PROFILE_CHANGE_PASSWORD,
                successMessage: null,
            )),
            'users-library',
            HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE,
        ));

        $answer = $this->nextAgentAnswer(HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE_DONE);
        self::assertInstanceOf(UserPasswordChangeDoneSignalData::class, $answer);
        self::assertNull($answer->error);
        self::assertTrue(Hilos::$db->identities->findPasswordByUser(self::USER_ID)?->verifyPassword('new-password-1407'));
        self::assertSame(self::USER_ID, $other->userId);
        self::assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($current->id, self::USER_ID, 30));
        self::assertFalse(Hilos::$db->secondFactorTrusts->isTrusted($other->id, self::USER_ID, 30));
    }

    public function testEndingAllOthersReportsWhenThereWereNone(): void
    {
        $this->session(self::CURRENT_TOKEN, self::CURRENT_ACCEPT_KEY);

        $this->dispatch(new SessionsEndOthersActionDTO());

        self::assertSame('No other sessions were signed in', $this->nextSuccessMessage());
    }

    /**
     * @param string $token Session token
     * @param string $acceptKey Live connection key
     * @param ?int $impersonatorUserId Administrator behind a takeover, or null for an ordinary session
     * @param int $userId Person the browser acts as
     * @return Session Persisted signed-in session
     */
    private function session(string $token, string $acceptKey, ?int $impersonatorUserId = null, int $userId = self::USER_ID): Session
    {
        $session = Hilos::$db->sessions->actions->createAnonymous($token);
        $session->actions->bindUser($userId);
        if ($impersonatorUserId !== null) {
            $session->actions->setImpersonator($impersonatorUserId);
        }
        Hilos::$rt?->addConnection(SessionsEndActionsConnection::create(
            $acceptKey,
            $userId,
            $token,
            $session->id,
        ));

        return $session;
    }

    /**
     * Checks persisted identities independently of the ORM and reads both ending frames.
     *
     * @param Session $other Ordinary session that ends
     * @param Session $outgoing Outgoing takeover that ends completely
     * @param Session $incoming Incoming takeover that stays signed in
     * @param string $reason Expected reason on both anonymous frames
     */
    private function assertOtherSessionsEnded(Session $other, Session $outgoing, Session $incoming, string $reason): void
    {
        $endedIds = [];
        foreach ([$other, $outgoing] as $session) {
            self::assertSame([['user_id' => null, 'impersonator_user_id' => null]], Database::sql(
                'SELECT `user_id`, `impersonator_user_id` FROM `hilos_session` WHERE `id` = ?',
                [$session->id],
            )->rows());
            $state = $this->nextSessionState();
            self::assertNotNull($state);
            self::assertNull($state->userId);
            self::assertSame($reason, $state->accessLossReason);
            $endedIds[] = $state->sessionId;
        }
        self::assertEqualsCanonicalizing([$other->id, $outgoing->id], $endedIds);
        Database::sql(
            'SELECT `user_id`, `impersonator_user_id` FROM `hilos_session` WHERE `id` = ?',
            [$incoming->id],
        );
        $row = Database::row();
        self::assertNotNull($row);
        self::assertSame(self::USER_ID, (int)$row['user_id']);
        self::assertSame(self::ADMIN_ID, (int)$row['impersonator_user_id']);
    }

    /**
     * Seeds an anonymous row that carries a guest's language choice, then loads it.
     *
     * Written by SQL before the ORM reads it, because a guest choice is otherwise written only
     * through a check of the reference tables these cases do not raise.
     *
     * @param string $token Session token of the row
     * @return Session The loaded row
     * @throws HilosException When the insert or the load fails
     */
    private function guestSession(string $token): Session
    {
        $now = TimeHelper::nowMs();
        Database::sqlRun(
            'INSERT INTO `hilos_session` (`token`, `created_at`, `last_seen_at`, `language_id`, `locale_id`) VALUES (?, ?, ?, ?, ?)',
            [$token, $now, $now, self::GUEST_LANGUAGE_ID, self::GUEST_LOCALE_ID],
        );
        $session = Hilos::$db->sessions->findByToken($token);
        self::assertNotNull($session);
        self::assertSame(self::GUEST_LANGUAGE_ID, $session->languageId);

        return $session;
    }

    /**
     * @param int $sessionId Session row to read
     * @return array{?int, ?int} Language and locale ids the row stores
     * @throws HilosException When the read fails
     */
    private function storedSessionLanguage(int $sessionId): array
    {
        Database::sql('SELECT `language_id`, `locale_id` FROM `hilos_session` WHERE `id` = ?', [$sessionId]);
        $row = Database::row();
        self::assertNotNull($row);

        return [
            $row['language_id'] === null ? null : (int)$row['language_id'],
            $row['locale_id'] === null ? null : (int)$row['locale_id'],
        ];
    }

    /**
     * @param SessionEndActionDTO|SessionsEndOthersActionDTO $dto Action payload
     */
    private function dispatch(SessionEndActionDTO|SessionsEndOthersActionDTO $dto): void
    {
        $agent = new SessionsEndActionsAgent();
        $agent->beginActionDispatch('request-1');
        try {
            $agent->onAgentAction(self::CURRENT_ACCEPT_KEY, $dto->getAction(), $dto);
            $agent->sendActionSuccess(self::CURRENT_ACCEPT_KEY, $dto->getAction(), 'request-1');
        } finally {
            $agent->endActionDispatch();
        }
    }

    /**
     * Hands the holder's request to take trust away to the person's agent, and returns the agent's
     * answer (HIL-1407).
     *
     * Every other signal taken off the queue goes back on it in the order it came, so the case reads
     * the queue as if the hop had never been there.
     *
     * @return UserBrowserTrustRevokeDoneSignalData The agent's answer to the holder
     * @throws HilosException When the agent fails on the frame
     */
    private function carryTrustRevoke(): UserBrowserTrustRevokeDoneSignalData
    {
        $request = null;
        $kept = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($request === null && $signal->signalName->getName() === HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE) {
                $request = $signal;
            } else {
                $kept[] = $signal;
            }
        }
        self::assertNotNull($request, "The holder asks the person's agent to take the trust away");
        $this->deliverToPerson($request);
        $answer = $this->nextAgentAnswer(HilosSignalConstants::HILOS_USER_BROWSER_TRUST_REVOKE_DONE);
        foreach ($kept as $signal) {
            Hilos::$sr?->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
        }
        self::assertInstanceOf(UserBrowserTrustRevokeDoneSignalData::class, $answer);

        return $answer;
    }

    /**
     * @param string $name Answer name the person's agent sends under
     * @return mixed Payload of the first answer under that name, or null when none was queued
     */
    private function nextAgentAnswer(string $name): mixed
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === $name && $signal->data instanceof AgentSignalData) {
                return $signal->data->data;
            }
        }

        return null;
    }

    /**
     * @return ?SessionStateSignalData Next session-state frame in the router queue
     */
    private function nextSessionState(): ?SessionStateSignalData
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_SESSION_STATE) {
                continue;
            }
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                return $signal->data->data;
            }
        }

        return null;
    }

    /**
     * @return ?string Success sentence from the next tracked action acknowledgement
     */
    private function nextSuccessMessage(): ?string
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== SignalConstants::ACTION_SUCCESS) {
                continue;
            }
            if (
                $signal->data instanceof WebSocketSignalData
                && $signal->data->data instanceof PageActionSuccessSignalData
            ) {
                return $signal->data->data->message;
            }
        }

        return null;
    }
}

final class SessionsEndActionsAgent extends AbstractSessionsLibraryAgent
{
    public function onStop(): void
    {
    }
}

/** Token rotation exhaustion exercises the existing in-place ending. */
final class SessionsEndActionsExhaustedMintAgent extends AbstractSessionsLibraryAgent
{
    protected const int TOKEN_MINT_ATTEMPTS = 0;

    public function onStop(): void
    {
    }
}

final class SessionsEndActionsRtContext extends RtContext
{
    /** @var SessionsEndActionsConnections Fixture connection rows */
    private SessionsEndActionsConnections $connections;

    public function configure(): void
    {
        $this->connections = SessionsEndActionsConnections::init();
        $this->_stateCollections[SessionsEndActionsConnections::RT_COLLECTION] = $this->connections;
    }

    /**
     * @param SessionsEndActionsConnection $connection Connection row to mount
     */
    public function addConnection(SessionsEndActionsConnection $connection): void
    {
        $this->connections->add($connection);
    }
}

final class SessionsEndActionsConnections extends HilosSessionConnections
{
    public const string RT_COLLECTION = 'sessionsEndActionsConnections';
    public const string STATE_CLASS = SessionsEndActionsConnection::class;
}

final class SessionsEndActionsConnection extends HilosSessionConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $row Serialized runtime row */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /** @return array<string, mixed> No project-owned fields */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $diff Incoming field changes */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}
