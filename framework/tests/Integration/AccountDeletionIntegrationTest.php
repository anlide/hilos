<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Demo\SolarSystemModel\Agents\SolarSystemModelAgent;
use Demo\SolarSystemModel\Runtime\View\Context\SolarSystemModelRtContext;
use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\AccountDeletion\AccountDeletionMessages;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCancelActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCodeActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionOpenActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionOpeningReplyDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStartActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStateSignalData;
use Hilos\Auth\Code\DTO\CodeSendReplyDTO;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Session\DTO\ProfileFlowsSignalData;
use Hilos\Auth\StepUp\DTO\StepUpConfirmActionDTO;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpMethod;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpSettings;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Verification\VerificationType;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Mail\Template\MailTemplateCatalogConstants;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Runtime\State\Item\HilosProfileFlow;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\DTO\AccountDeletionSetSignalData;
use Hilos\Users\DTO\HilosUserAdminSetActionDTO;
use Hilos\Users\DTO\HilosUserBlockSetActionDTO;
use Hilos\Users\DTO\HilosUserDeletionSetActionDTO;
use Hilos\Users\DTO\HilosUserUpdateActionDTO;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A person's own account deletion, run by the framework's users library (HIL-302).
 *
 * Four submits: opening the window, the code, the start and the cancel. The three that lead
 * to a deletion open with the operation's confirmation and read the account again; the cancel
 * asks for nothing but a session that is the person's own. A start fans the person's state to
 * their group, and a cancel that landed does the same once their agent has written it (HIL-1409).
 */
final class AccountDeletionIntegrationTest extends ProfileIntegrationTestCase
{
    use LoadsSolarSystemModel;

    private const string EMAIL = 'leaving@example.test';
    private const string PASSWORD = 'a-long-enough-secret';
    private const string CODE = '302302';
    private const string WRONG_CODE = '000000';

    /** The grace period the fixture catalog defaults to, in days. */
    private const int GRACE_DAYS = 30;

    /** Slack between the moment a case computes and the moment the command stamped, in seconds. */
    private const int CLOCK_SLACK_SEC = 5;

    private string $previousAppClass;

    /** When set, the person's agent refuses the cancel write. */
    private bool $cancelWriteFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousAppClass = Hilos::appClass();
        ProfileIntegrationAdminHilos::initBrowser();
        ProfileIntegrationAdminAudience::$ids = [self::ADMIN_USER_ID];
    }

    protected function tearDown(): void
    {
        $this->previousAppClass::initBrowser();
        parent::tearDown();
    }

    /** Opens the window on the sole mailbox, then refuses after another tab schedules deletion. */
    public function testOpenActionWireContract(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);

        $this->proveDeletionAction(
            WireContract::read('action/hilos_account_deletion_open.json'),
            fn () => $this->seedScheduledDeletion(),
        );
    }

    /** Sends the code to the mailbox, then refuses another send once deletion is scheduled. */
    public function testCodeActionWireContract(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);

        $this->proveDeletionAction(
            WireContract::read('action/hilos_account_deletion_code.json'),
            fn () => $this->seedScheduledDeletion(),
            expectsSessionState: true,
        );

        self::assertSame(
            [[self::EMAIL, MailTemplateCatalogConstants::AUTH_ACCOUNT_DELETION]],
            $this->mailer->sentTo(MailTemplateCatalogConstants::AUTH_ACCOUNT_DELETION),
        );
    }

    /** Starts deletion with the delivered code, then refuses a second start. */
    public function testStartActionWireContract(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->seedCode(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::USER_ID, self::CODE);

        $this->proveDeletionAction(
            WireContract::read('action/hilos_account_deletion_start.json'),
            static function (): void {
                self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
            },
            expectsSessionState: true,
        );
    }

    /** Acknowledges the person's cancel, then refuses once erasure has begun. */
    public function testCancelActionWireContract(): void
    {
        $this->seedScheduledDeletion();

        $this->proveDeletionAction(
            WireContract::read('action/hilos_account_deletion_cancel.json'),
            function (): void {
                self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
                self::assertTrue($this->seedScheduledDeletion()->actions->start());
            },
        );
    }

    /** Serializes the two state frames queued for the person's group by starting and canceling deletion. */
    public function testDeletionStateWireContract(): void
    {
        $this->mountDeletionWireTopology();
        WireContract::read('frame/hilos_account_deletion_state.json')->prove([
            'scheduled' => function (WireContractCase $case): void {
                self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
                $this->seedCode(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::USER_ID, self::CODE);
                $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_START, new AccountDeletionStartActionDTO(self::CODE));

                $this->assertDeletionStateFrame($case);
            },
            'canceled' => function (WireContractCase $case): void {
                $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());

                $this->assertDeletionStateFrame($case);
            },
        ]);
    }

    public function testTheCardRenamesThePersonThroughItsUntrackedWireRequest(): void
    {
        $action = HilosSignalConstants::HILOS_USER_UPDATE;
        $payload = ['id' => self::OTHER_USER_ID, 'name' => 'Grace'];
        $factory = $this->cardPageFactory();
        $router = $this->cardRouter($factory);

        WireContract::read('action/hilos_user_update.json')->prove([
            'request' => function (WireContractCase $case) use ($action, $payload, $factory, $router): void {
                $request = self::receiveCardRequest($case, $factory, $action, HilosUserUpdateActionDTO::class, $payload, null);
                $this->dispatchCardAction($router, $request);

                self::assertSame('Grace', Hilos::$db->users[self::OTHER_USER_ID]->name);
            },
        ]);
    }

    public function testTheCardSendsTheRenameRefusalForAMissingPerson(): void
    {
        $router = $this->cardRouter($this->cardPageFactory());

        WireContract::read('frame/hilos_user_update_fail.json')->prove([
            'refused' => function (WireContractCase $case) use ($router): void {
                $this->dispatchCardAction($router, new WebSocketActionSignalDTO(
                    self::ADMIN_ACCEPT_KEY,
                    HilosSignalConstants::HILOS_USER_UPDATE,
                    ['id' => 9999, 'name' => 'Grace'],
                    null,
                ), $case);
            },
        ]);
    }

    public function testTheCardTracksSettingAdminRightsThroughItsWireContract(): void
    {
        $this->proveCardFlag(
            WireContract::read('action/hilos_user_admin_set.json'),
            HilosSignalConstants::HILOS_USER_ADMIN_SET,
            HilosUserAdminSetActionDTO::class,
            ['userId' => self::OTHER_USER_ID, 'admin' => true],
            StepUpOperationKey::GRANT_ADMIN,
        );
    }

    public function testTheCardTracksSettingTheBlockThroughItsWireContract(): void
    {
        Hilos::$setting = new SettingsAccessor(UsersCardWireSettingsCatalog::class);

        $this->proveCardFlag(
            WireContract::read('action/hilos_user_block_set.json'),
            HilosSignalConstants::HILOS_USER_BLOCK_SET,
            HilosUserBlockSetActionDTO::class,
            ['userId' => self::OTHER_USER_ID, 'block' => true],
            StepUpOperationKey::BLOCK_ACCOUNT,
        );
    }

    public function testTheCardTracksSchedulingDeletionThroughItsWireContract(): void
    {
        $this->proveCardFlag(
            WireContract::read('action/hilos_user_deletion_set.json'),
            HilosSignalConstants::HILOS_USER_DELETION_SET,
            HilosUserDeletionSetActionDTO::class,
            ['userId' => self::OTHER_USER_ID, 'scheduled' => true],
            StepUpOperationKey::DELETE_OTHER_ACCOUNT,
        );
    }

    public function testAdministratorSchedulesTheSameGraceAndPublishesThePersonsState(): void
    {
        $this->confirmAdministrator();
        $reply = $this->adminDeletion(self::USER_ID, true);
        self::assertNull($reply->error);
        self::assertSame('Deletion scheduled: the account is erased in 30 days', $reply->successMessage);
        $deletion = Hilos::$db->accountDeletions->liveOf(self::USER_ID);
        self::assertNotNull($deletion);
        self::assertSame(30, $deletion->deletionGraceDays);
        self::assertEqualsWithDelta(
            self::GRACE_DAYS * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
            $deletion->effectiveAt - $deletion->requestedAt,
            self::CLOCK_SLACK_SEC * TimeConstants::MS_PER_SECOND,
        );
        $frames = $this->stateFrames();
        self::assertCount(1, $frames);
        self::assertSame($deletion->effectiveAt, $frames[0]->deletion['effectiveAt']);
        self::assertSame(
            'account_deletion_scheduled ' . json_encode(['event' => 'account_deletion_scheduled',
                'user' => self::USER_ID, 'by' => self::ADMIN_USER_ID]),
            $this->library->messages[0],
        );
    }

    /**
     * @param int $effectiveAt Stored deadline in milliseconds
     * @param int $expected Whole-day duration implied by the request
     */
    #[DataProvider('storedRequestDurations')]
    public function testDurationComesFromTheStoredMoments(int $effectiveAt, int $expected): void
    {
        Database::sqlRun(
            'INSERT INTO hilos_account_deletion (user_id, requested_at, effective_at) VALUES (?, ?, ?)',
            [self::USER_ID, 1767268800000, $effectiveAt],
        );
        $deletion = Hilos::$db->accountDeletions->liveOf(self::USER_ID);

        self::assertNotNull($deletion);
        self::assertSame($expected, $deletion->deletionGraceDays);
    }

    /** A due request includes the exact millisecond and excludes the next one. */
    public function testDueByIncludesTheBoundaryAndExcludesOneMillisecondLater(): void
    {
        $now = 1790762400123;
        Database::sqlRun(
            'INSERT INTO hilos_account_deletion (user_id, requested_at, effective_at) VALUES (?, ?, ?), (?, ?, ?)',
            [self::USER_ID, $now - 1000, $now, self::ADMIN_USER_ID, $now - 1000, $now + 1],
        );

        $due = Hilos::$db->accountDeletions->dueBy($now);

        self::assertCount(1, $due);
        self::assertSame(self::USER_ID, $due[0]->userId);
        self::assertSame($now, $due[0]->effectiveAt);
    }

    /** @return array<string, array{int, int}> Whole days, rounded-up partial days and the one-day floor */
    public static function storedRequestDurations(): array
    {
        return [
            'thirty days' => [1769860800000, 30],
            'thirty days minus one millisecond' => [1769860799999, 30],
            'partial day' => [1767355201000, 2],
            'short request' => [1767268801000, 1],
            'same moment' => [1767268800000, 1],
            'deadline moved earlier' => [1767182400000, 1],
        ];
    }

    public function testAdministratorCanCancelAndThePersonCanCancelAnAdministratorsRequest(): void
    {
        $this->confirmAdministrator();
        $this->adminDeletion(self::USER_ID, true);
        $this->stateFrames();
        self::assertNull($this->adminDeletion(self::USER_ID, false)->error);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertNull($this->stateFrames()[0]->deletion);
        self::assertStringStartsWith('account_deletion_canceled ', $this->library->messages[1]);

        $this->adminDeletion(self::USER_ID, true);
        $this->stateFrames();
        $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());
        $this->settleProfileFlows();
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertNull($this->stateFrames()[0]->deletion);
    }

    public function testAdministratorCannotScheduleSelfAnotherAdministratorOrAnExistingRequest(): void
    {
        $this->confirmAdministrator();
        self::assertSame('Delete your own account from your profile', $this->adminDeletion(self::ADMIN_USER_ID, true)->error);
        ProfileIntegrationAdminAudience::$ids[] = self::USER_ID;
        self::assertSame('Remove the admin rights first', $this->adminDeletion(self::USER_ID, true)->error);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        ProfileIntegrationAdminAudience::$ids = [self::ADMIN_USER_ID];
        $this->adminDeletion(self::USER_ID, true);
        $this->stateFrames();
        self::assertSame(AccountDeletionMessages::ALREADY_SCHEDULED, $this->adminDeletion(self::USER_ID, true)->error);
        self::assertSame([], $this->stateFrames());
    }

    public function testAdministratorCancellationWithoutARequestIsRefusedButCancelingSelfIsAllowed(): void
    {
        self::assertSame(AccountDeletionMessages::NOTHING_SCHEDULED, $this->adminDeletion(self::USER_ID, false)->error);
        Hilos::$db->accountDeletions->actions->request(
            self::ADMIN_USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        self::assertNull($this->adminDeletion(self::ADMIN_USER_ID, false)->error);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::ADMIN_USER_ID));
    }

    public function testOrdinaryAndAnonymousConnectionsCannotScheduleOrCancel(): void
    {
        $this->confirmAdministrator();
        self::assertSame(
            'Only an active administrator can do this',
            $this->adminDeletion(self::OTHER_USER_ID, true, self::ACCEPT_KEY)->error,
        );
        self::assertSame('User session not found', $this->adminDeletion(self::USER_ID, true, self::ANONYMOUS_ACCEPT_KEY)->error);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::OTHER_USER_ID));
        $this->adminDeletion(self::USER_ID, true);
        self::assertSame(
            'Only an active administrator can do this',
            $this->adminDeletion(self::USER_ID, false, self::ACCEPT_KEY)->error,
        );
        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
    }

    /**
     * Scheduling someone else's deletion asks the administrator's fresh confirmation of exactly
     * that operation, and without one nothing is scheduled (HIL-1275).
     */
    public function testAdministratorSchedulesOnlyWithAFreshConfirmationAndCancelsWithout(): void
    {
        self::assertSame(StepUpMessages::EXPIRED, $this->adminDeletion(self::USER_ID, true)->error);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertSame([], $this->stateFrames());

        $this->confirmStepUp(StepUpOperationKey::DELETE_ACCOUNT, self::ADMIN_SESSION_TOKEN, self::ADMIN_USER_ID);
        self::assertSame(
            StepUpMessages::EXPIRED,
            $this->adminDeletion(self::USER_ID, true)->error,
            "The person's own deletion is another operation",
        );

        $this->confirmAdministrator();
        self::assertNull($this->adminDeletion(self::USER_ID, true)->error);
        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
    }

    /**
     * Calling a deletion off gives back rather than takes away: no confirmation is asked (HIL-1275).
     */
    public function testAdministratorCancelsWithoutAConfirmation(): void
    {
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );

        self::assertNull($this->adminDeletion(self::USER_ID, false)->error);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
    }

    /**
     * The two outcome cases follow the caller's retry after a fresh confirmation.
     *
     * @param WireContract $contract Sample of one tracked card action
     * @param string $action Action declared by the card
     * @param class-string<ActionPayloadDTO> $dtoClass DTO the factory creates for the action
     * @param array<string, int|bool> $payload Target person and requested flag
     * @param string $operation Operation the administrator confirms before retrying
     */
    private function proveCardFlag(
        WireContract $contract,
        string $action,
        string $dtoClass,
        array $payload,
        string $operation,
    ): void {
        $factory = $this->cardPageFactory();
        $router = $this->cardRouter($factory);
        $request = new WebSocketActionSignalDTO(self::ADMIN_ACCEPT_KEY, $action, $payload, '1');

        $contract->prove([
            'request' => static function (WireContractCase $case) use ($factory, $action, $dtoClass, $payload): void {
                self::receiveCardRequest($case, $factory, $action, $dtoClass, $payload, '1');
            },
            'refused' => function (WireContractCase $case) use ($router, $request): void {
                $this->dispatchCardAction($router, $request, $case);
            },
            'reply' => function (WireContractCase $case) use ($router, $request, $operation): void {
                $this->confirmStepUp($operation, self::ADMIN_SESSION_TOKEN, self::ADMIN_USER_ID);
                $this->dispatchCardAction($router, $request, $case);
            },
        ]);
    }

    /**
     * @param WireContractCase $case Browser action frame read from the sample
     * @param HilosPageFactory $factory Factory of the card's declared action DTOs
     * @param string $action Supported card action
     * @param class-string<ActionPayloadDTO> $dtoClass Expected type of the parsed payload
     * @param array<string, int|string|bool> $payload Values sent by the card
     * @param ?string $requestId Correlation id of a tracked action, null for a rename
     * @return WebSocketActionSignalDTO Request emitted by the socket reader
     */
    private static function receiveCardRequest(
        WireContractCase $case,
        HilosPageFactory $factory,
        string $action,
        string $dtoClass,
        array $payload,
        ?string $requestId,
    ): WebSocketActionSignalDTO {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ADMIN_ACCEPT_KEY;
        $client->acceptedActions = [$action];
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame($case->frame[SignalPayloadConstants::FIELD_TYPE], $signal->signalType->getType());
        $request = $signal->data;
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
        self::assertSame(self::ADMIN_ACCEPT_KEY, $request->acceptKey);
        self::assertSame($action, $request->action);
        self::assertSame($payload, $request->data);
        self::assertSame($requestId, $request->requestId);
        if ($requestId === null) {
            self::assertArrayNotHasKey(SignalPayloadConstants::FIELD_REQUEST_ID, $case->frame);
        }
        $dto = $factory->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf($dtoClass, $dto);
        self::assertSame($payload, $dto->toArray());

        return $request;
    }

    /** @return HilosPageFactory Project factory mounting the real Users overview for the index agent */
    private function cardPageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('users-card-index');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, UsersCardWireHilos::class);
    }

    /**
     * @param HilosPageFactory $factory Project factory mounting the Users card
     * @return PageSignalRouter Router with the card's action and agent-signal routes
     */
    private function cardRouter(HilosPageFactory $factory): PageSignalRouter
    {
        $page = UsersCardWirePage::PAGE;

        return new PageSignalRouter(
            $factory,
            new ActionRouteConfig(array_fill_keys(array_keys(UsersCardWirePage::ACTIONS), $page)),
            new SignalRouteConfig([
                SignalTypeConstants::AGENT_SIGNAL => array_fill_keys(
                    array_keys(UsersCardWirePage::SIGNALS[SignalTypeConstants::AGENT_SIGNAL]),
                    $page,
                ),
            ]),
        );
    }

    /**
     * Carries the real handover through the libraries and the person's writer before delivering the page's reply.
     *
     * @param PageSignalRouter $router Router receiving the action and the holder's answer
     * @param WebSocketActionSignalDTO $request Request on the administrator's socket
     * @param ?WireContractCase $replyCase Expected frame when the browser consumes an answer
     */
    private function dispatchCardAction(
        PageSignalRouter $router,
        WebSocketActionSignalDTO $request,
        ?WireContractCase $replyCase = null,
    ): void {
        ProfileIntegrationAdminHilos::initBrowser(new IdentityTestBrowser(self::ADMIN_USER_ID, true));
        try {
            $router->dispatchAction($request, 'websocket');
            $answer = $this->carryCardReply($router);
            if ($replyCase !== null) {
                self::assertNotNull($answer, 'The card did not answer the action');
                $replyCase->assertSent(WireContractServer::frame($answer));
            }
        } finally {
            ProfileIntegrationAdminHilos::initBrowser();
        }
    }

    /**
     * @param PageSignalRouter $router Router receiving the answer that was deferred
     * @return ?SignalDTO Browser reply, if it is one the card consumes
     */
    private function carryCardReply(PageSignalRouter $router): ?SignalDTO
    {
        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            if ($data instanceof AgentSignalData) {
                match ($name) {
                    HilosSignalConstants::HILOS_USER_ADMIN_RENAME,
                    HilosSignalConstants::HILOS_USER_RENAME_DONE,
                    HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET => $this->library->onSignalAgent($data, 'page', $name),
                    HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET,
                    HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET,
                    HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE,
                    HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE => $this->holder->onSignalAgent($data, 'page', $name),
                    HilosSignalConstants::HILOS_USER_RENAME,
                    HilosSignalConstants::HILOS_USER_ADMIN_WRITE,
                    HilosSignalConstants::HILOS_USER_BLOCK_WRITE => $this->deliverToPerson($signal),
                    HilosSignalConstants::HILOS_USER_ADMIN_RENAME_DONE,
                    HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE,
                    HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE,
                    HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET_DONE => $router->dispatchAgentSignal($data, 'library', $name),
                    default => null,
                };
            } elseif ($data instanceof WebSocketSignalData && $data->targetAcceptKey === self::ADMIN_ACCEPT_KEY && in_array($name, [
                SignalConstants::ACTION_SUCCESS,
                SignalConstants::ACTION_ERROR,
                HilosSignalConstants::HILOS_USER_UPDATE_FAIL,
            ], true)) {
                self::assertNull($answer, 'The card should answer only once');
                $answer = $signal;
            }
        }

        return $answer;
    }

    /**
     * Seeds the administrator's live confirmation of deleting someone else's account, in their own browser.
     *
     * @throws HilosException When the confirmation row cannot be written
     */
    private function confirmAdministrator(): void
    {
        $this->confirmStepUp(StepUpOperationKey::DELETE_OTHER_ACCOUNT, self::ADMIN_SESSION_TOKEN, self::ADMIN_USER_ID);
    }

    private function adminDeletion(int $userId, bool $scheduled, string $acceptKey = self::ADMIN_ACCEPT_KEY): HandoverAnswerSignalData
    {
        $this->askAdminDeletion($userId, $scheduled, $acceptKey);

        return $this->adminDeletionAnswer();
    }

    /**
     * Hands the card's ask to the library and stops there: whatever the library queued stays queued.
     *
     * @param int $userId Person whose deletion the card sets
     * @param bool $scheduled True to schedule, false to call the deletion off
     * @param string $acceptKey Connection the ask arrives on
     */
    private function askAdminDeletion(int $userId, bool $scheduled, string $acceptKey = self::ADMIN_ACCEPT_KEY): void
    {
        $this->library->onSignalAgent(new AgentSignalData(new AccountDeletionSetSignalData(
            $userId, $scheduled, HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET_DONE,
            $acceptKey, 'admin-deletion', HilosSignalConstants::HILOS_USER_DELETION_SET, null,
        )), 'page', HilosSignalConstants::HILOS_ACCOUNT_DELETION_SET);
    }

    /**
     * Carries a queued cancel to the person's agent and its answer back to the library, and takes
     * the card's answer off the queue; every other signal goes back onto it.
     *
     * @return HandoverAnswerSignalData The one answer the card received
     */
    private function adminDeletionAnswer(): HandoverAnswerSignalData
    {
        $other = [];
        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($name === HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL) {
                $this->deliverToPerson($signal);

                continue;
            }
            if ($name === HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE && $signal->data instanceof AgentSignalData) {
                $this->library->onSignalAgent($signal->data, 'test', $name);

                continue;
            }
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof HandoverAnswerSignalData) {
                self::assertNull($answer);
                $answer = $signal->data->data;
                self::assertSame('admin-deletion', $answer->requestId);
            } else {
                $other[] = $signal;
            }
        }
        foreach ($other as $signal) {
            Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
        }
        self::assertNotNull($answer);

        return $answer;
    }

    /**
     * @param string $userId Person id as the agent address carries it
     * @return AbstractUserAgent The person's agent, refusing the cancel when this case asks it to
     */
    protected function newPersonAgent(string $userId): AbstractUserAgent
    {
        if ($this->cancelWriteFails) {
            return new AccountDeletionCancelFailsAgent($userId);
        }

        return new IntegrationUserAgent($userId);
    }

    /** Asserts the queue holds no cancel ask for the person's agent. */
    private function assertNoDeletionCancelFrame(): void
    {
        foreach ($this->drainSignals() as $signal) {
            self::assertNotSame(
                HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL,
                $signal->signalName->getName(),
            );
        }
    }

    /**
     * A password account must freshly confirm the operation before the window opens.
     *
     * @throws HilosException When the seed fails
     */
    public function testOpeningRefusesAPasswordAccountWithoutAConfirmation(): void
    {
        $this->seedPasswordAccount();

        $this->assertOpeningRefused(StepUpMessages::EXPIRED);
    }

    /**
     * An account whose only proof is its address opens straight away, with the code's address.
     *
     * No double code (HIL-495): the operation confirms itself with a code to the same mailbox.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAnAddressOnlyAccountOpensWithTheGracePeriodAndTheAddress(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);

        $opening = $this->open();

        self::assertSame(self::GRACE_DAYS, $opening->graceDays);
        self::assertSame(AccountDeletionOpeningReplyDTO::CHANNEL_EMAIL, $opening->channel);
        self::assertSame(self::EMAIL, $opening->destination);
    }

    /**
     * The code goes to the account's address as a deletion code, with its own letter.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testTheCodeIsMailedAsADeletionCode(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);

        $reply = $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE, new AccountDeletionCodeActionDTO());
        $this->settleProfileFlows();
        self::assertInstanceOf(CodeSendReplyDTO::class, $reply);
        self::assertTrue($reply->sent);
        self::assertSame(StepUpOperationKey::DELETE_ACCOUNT, $this->codeSendLine()?->purpose);
        self::assertSame($reply->resendAt, $this->codeSendLine()?->resendAt);

        self::assertSame(
            self::USER_ID,
            $this->verifications()->findActive(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::MAX_ATTEMPTS)?->userId,
        );
        self::assertSame(
            [[self::EMAIL, MailTemplateCatalogConstants::AUTH_ACCOUNT_DELETION]],
            $this->mailer->sentTo(MailTemplateCatalogConstants::AUTH_ACCOUNT_DELETION),
        );
        self::assertSame(HilosProfileFlow::STEP_CODE_SENT, $this->flowStep(StepUpOperationKey::DELETE_ACCOUNT));
        $flow = $this->profileFlows()[HilosProfileFlow::idFor(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            StepUpOperationKey::DELETE_ACCOUNT,
        )];
        self::assertNotNull($flow);
        self::assertSame(self::EMAIL, $flow->address);
        self::assertSame($reply->expiresAt, $flow->expiresAt);
        self::assertSame(null, $flow->target);
        self::assertSame([[
            HilosProfileFlow::operation => StepUpOperationKey::DELETE_ACCOUNT,
            HilosProfileFlow::step => HilosProfileFlow::STEP_CODE_SENT,
            HilosProfileFlow::address => self::EMAIL,
            HilosProfileFlow::target => null,
        ]], $this->profileFlowFrames()[0]->flows);
    }

    /** @throws HilosException When the code or session flow cannot be written */
    public function testCooldownKeepsTheLiveCodeMomentInTheSessionFlow(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $sent = $this->submitStep(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE, new AccountDeletionCodeActionDTO());
        $held = $this->submitStep(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE, new AccountDeletionCodeActionDTO());

        self::assertInstanceOf(CodeSendReplyDTO::class, $sent);
        self::assertInstanceOf(CodeSendReplyDTO::class, $held);
        self::assertTrue($sent->sent);
        self::assertFalse($held->sent);
        self::assertSame($sent->expiresAt, $held->expiresAt);
        $flow = $this->profileFlows()[HilosProfileFlow::idFor(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            StepUpOperationKey::DELETE_ACCOUNT,
        )];
        self::assertSame($sent->expiresAt, $flow?->expiresAt);
        self::assertSame(2, count($this->profileFlowFrames()));
    }

    /** @throws HilosException When the verification history or action cannot be written */
    public function testSendCapDoesNotCreateADeletionFlow(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $key = EnvConstants::HILOS_VERIFICATION_SEND_CAP->name;
        $previous = getenv($key);
        putenv($key . '=1');
        try {
            new VerificationService()->issue(
                VerificationType::ACCOUNT_DELETION,
                self::EMAIL,
                self::USER_ID,
            );
            $cooldown = Hilos::$env[EnvConstants::HILOS_VERIFICATION_RESEND_COOLDOWN_SEC]->int();
            $this->verifications()->backdateIdentifier(self::EMAIL, TimeHelper::nowMs() - ($cooldown + 1) * TimeConstants::MS_PER_SECOND);

            $this->assertRefused(
                AuthMessages::SEND_CAP,
                HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE,
                new AccountDeletionCodeActionDTO(),
            );
            $this->settleProfileFlows();

            self::assertNull($this->flowStep(StepUpOperationKey::DELETE_ACCOUNT));
            self::assertSame([], $this->profileFlowFrames());
        } finally {
            putenv($previous === false ? $key : $key . '=' . $previous);
        }
    }

    /**
     * A wrong code starts nothing.
     *
     * @throws HilosException When the seed fails
     */
    public function testAWrongCodeStartsNothing(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->seedCode(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(StepUpOperationKey::DELETE_ACCOUNT, HilosProfileFlow::STEP_CODE_SENT,
            VerificationType::ACCOUNT_DELETION, self::EMAIL);

        $this->assertRefused(
            AuthMessages::INVALID_CODE,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_START,
            new AccountDeletionStartActionDTO(self::WRONG_CODE),
        );

        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertSame([], $this->stateFrames());
        self::assertSame(HilosProfileFlow::STEP_CODE_SENT, $this->flowStep(StepUpOperationKey::DELETE_ACCOUNT));
    }

    /**
     * The right code schedules the erasure a grace period away and tells every tab.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testTheRightCodeSchedulesTheDeletionAndTellsTheGroup(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->seedCode(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(StepUpOperationKey::DELETE_ACCOUNT, HilosProfileFlow::STEP_CODE_SENT,
            VerificationType::ACCOUNT_DELETION, self::EMAIL);
        $before = time();

        $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_START, new AccountDeletionStartActionDTO(self::CODE));

        $deletion = Hilos::$db->accountDeletions->liveOf(self::USER_ID);
        self::assertNotNull($deletion);
        $requestedAt = $deletion->requestedAt;
        $effectiveAt = $deletion->effectiveAt;
        self::assertEqualsWithDelta(
            self::GRACE_DAYS * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
            $effectiveAt - $requestedAt,
            self::CLOCK_SLACK_SEC * TimeConstants::MS_PER_SECOND,
        );
        self::assertGreaterThanOrEqual(($before - self::CLOCK_SLACK_SEC) * TimeConstants::MS_PER_SECOND, $requestedAt);
        self::assertNull($this->verifications()->findActive(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::MAX_ATTEMPTS));

        $frames = $this->stateFrames();
        self::assertNull($this->flowStep(StepUpOperationKey::DELETE_ACCOUNT));
        self::assertCount(1, $frames);
        self::assertSame(
            [
                AccountDeletionStateSignalData::requestedAt => $requestedAt,
                AccountDeletionStateSignalData::effectiveAt => $effectiveAt,
            ],
            $frames[0]->deletion,
        );
    }

    /** @throws HilosException When the code or session flow cannot be written */
    public function testStartRemovesTheSessionFlowAndPublishesTheEmptyList(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->seedCode(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(StepUpOperationKey::DELETE_ACCOUNT, HilosProfileFlow::STEP_CODE_SENT,
            VerificationType::ACCOUNT_DELETION, self::EMAIL);

        $this->submitStep(HilosSignalConstants::HILOS_ACCOUNT_DELETION_START, new AccountDeletionStartActionDTO(self::CODE));

        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertNull($this->flowStep(StepUpOperationKey::DELETE_ACCOUNT));
        self::assertSame([], $this->profileFlowFrames()[0]->flows);
    }

    /**
     * A scheduled deletion refuses opening, the code and a second start - another tab started it.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testAScheduledDeletionRefusesEveryStepThatLeadsToOne(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $this->seedCode(VerificationType::ACCOUNT_DELETION, self::EMAIL, self::USER_ID, self::CODE);
        $this->seedFlow(StepUpOperationKey::DELETE_ACCOUNT, HilosProfileFlow::STEP_CODE_SENT,
            VerificationType::ACCOUNT_DELETION, self::EMAIL);
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );

        $this->assertOpeningRefused(AccountDeletionMessages::ALREADY_SCHEDULED);
        $this->assertRefused(
            AccountDeletionMessages::ALREADY_SCHEDULED,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE,
            new AccountDeletionCodeActionDTO(),
            self::OTHER_ACCEPT_KEY,
        );
        $this->assertRefused(
            AccountDeletionMessages::ALREADY_SCHEDULED,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_START,
            new AccountDeletionStartActionDTO(self::CODE),
        );
        self::assertSame([], $this->mailer->sent);
        self::assertSame(HilosProfileFlow::STEP_CODE_SENT, $this->flowStep(StepUpOperationKey::DELETE_ACCOUNT));
    }

    /**
     * Calling it off keeps the account, and every tab learns of it.
     *
     * @throws HilosException When the seed or the command fails
     */
    public function testCallingItOffEndsTheRequestAndTellsTheGroup(): void
    {
        $this->seedPasswordAccount();
        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );

        $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());
        $this->settleProfileFlows();

        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertNotNull($request->canceledAt);
        self::assertNull($request->completedAt);
        $frames = $this->stateFrames();
        self::assertCount(1, $frames);
        self::assertNull($frames[0]->deletion);
    }

    /**
     * Calling off what another tab already called off is a silent success.
     *
     * @throws HilosException When the command fails
     */
    public function testCallingOffNothingIsASilentSuccess(): void
    {
        $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());

        self::assertSame([], $this->stateFrames());
    }

    /**
     * Nobody calls off a deletion in an account they only work in on somebody else's behalf.
     *
     * @throws HilosException When the seed or the session update fails
     */
    public function testCallingItOffIsRefusedUnderImpersonation(): void
    {
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        Database::sqlRun(
            'UPDATE `hilos_session` SET `impersonator_user_id` = ? WHERE `token` = ?',
            [self::OTHER_USER_ID, self::SESSION_TOKEN],
        );

        $this->assertRefused(
            StepUpMessages::IMPERSONATED,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL,
            new AccountDeletionCancelActionDTO(),
        );

        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        $this->assertNoDeletionCancelFrame();
    }

    /**
     * An administrator canceling a person who is already gone is refused before the hop.
     */
    public function testAdministratorCancelOfAMissingPersonIsRefusedWithoutAFrame(): void
    {
        $answer = $this->adminDeletion(999999, false);

        self::assertSame('No such user: 999999', $answer->error);
        $this->assertNoDeletionCancelFrame();
    }

    /**
     * A cancel the person's agent cannot write fails the action, fans nothing and leaves the request.
     *
     * @throws HilosException When the request cannot be written or a frame fails
     */
    public function testAFailingAgentWriteFailsTheCancelAndLeavesTheRequest(): void
    {
        $this->cancelWriteFails = true;
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );

        $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());
        $this->settleProfileFlows();

        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        $failed = false;
        foreach ($this->drainSignals() as $signal) {
            self::assertNotSame(HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE, $signal->signalName->getName());
            $payload = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($payload instanceof PageActionErrorSignalData && $payload->action === HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL) {
                $failed = true;
                self::assertSame('The deletion could not be canceled', $payload->reason);
            }
        }
        self::assertTrue($failed, 'The cancel action must fail');
    }

    /**
     * Once the erasure has begun, "Keep my account" is refused in the library: no ask leaves for
     * the person's agent, no state is fanned and the request stays begun.
     *
     * @throws HilosException When the request cannot be written or a frame fails
     */
    public function testKeepMyAccountAfterTheStartIsRefusedBeforeTheHop(): void
    {
        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        Database::sqlRun('UPDATE `hilos_account_deletion` SET `started_at` = ? WHERE `id` = ?', [TimeHelper::nowMs(), $request->id]);

        $this->assertRefused(
            AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL,
            new AccountDeletionCancelActionDTO(),
        );

        foreach ($this->drainSignals() as $signal) {
            self::assertNotSame(HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL, $signal->signalName->getName());
            self::assertNotSame(HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE, $signal->signalName->getName());
        }
        self::assertSame($request->id, Hilos::$db->accountDeletions->startedOf(self::USER_ID)?->id);
    }

    /**
     * A "Keep my account" that left before the start and reaches the person's agent after it is
     * refused there in the same words: the action fails, no state is fanned and the request stays
     * begun.
     *
     * @throws HilosException When the request cannot be written or a frame fails
     */
    public function testKeepMyAccountThatTheStartOvertakesOnTheHopIsRefusedInTheSameWords(): void
    {
        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );

        $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());
        Database::sqlRun('UPDATE `hilos_account_deletion` SET `started_at` = ? WHERE `id` = ?', [TimeHelper::nowMs(), $request->id]);

        $refused = false;
        foreach ($this->drainSignals() as $signal) {
            self::assertNotSame(HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE, $signal->signalName->getName());
            $payload = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($payload instanceof PageActionErrorSignalData && $payload->action === HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL) {
                $refused = true;
                self::assertSame(AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE, $payload->reason);
            }
        }
        self::assertTrue($refused, 'The cancel action must be refused');
        self::assertSame($request->id, Hilos::$db->accountDeletions->startedOf(self::USER_ID)?->id);
    }

    /**
     * Once the erasure has begun, the card's "Cancel deletion" is refused in the library in the
     * words of "Keep my account": no ask leaves for the person's agent, no state is fanned and the
     * request stays begun (HIL-1959).
     */
    public function testAdministratorCancelAfterTheStartIsRefusedBeforeTheHop(): void
    {
        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        Database::sqlRun('UPDATE `hilos_account_deletion` SET `started_at` = ? WHERE `id` = ?', [TimeHelper::nowMs(), $request->id]);

        $this->askAdminDeletion(self::USER_ID, false);

        $answers = [];
        foreach ($this->drainSignals() as $signal) {
            self::assertNotSame(HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL, $signal->signalName->getName());
            self::assertNotSame(HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE, $signal->signalName->getName());
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof HandoverAnswerSignalData) {
                $answers[] = $signal->data->data;
            }
        }
        self::assertCount(1, $answers);
        self::assertSame('admin-deletion', $answers[0]->requestId);
        self::assertSame(AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE, $answers[0]->error);
        self::assertSame($request->id, Hilos::$db->accountDeletions->startedOf(self::USER_ID)?->id);
    }

    /**
     * A card's "Cancel deletion" that left before the start and reaches the person's agent after
     * it is refused there in the same words: the card is told so, no state is fanned and the
     * request stays begun (HIL-1959).
     */
    public function testAdministratorCancelThatTheStartOvertakesOnTheHopIsRefusedInTheSameWords(): void
    {
        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );

        $this->askAdminDeletion(self::USER_ID, false);
        Database::sqlRun('UPDATE `hilos_account_deletion` SET `started_at` = ? WHERE `id` = ?', [TimeHelper::nowMs(), $request->id]);
        $answer = $this->adminDeletionAnswer();

        self::assertSame(AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE, $answer->error);
        self::assertSame([], $this->stateFrames());
        self::assertSame($request->id, Hilos::$db->accountDeletions->startedOf(self::USER_ID)?->id);
    }

    /**
     * An account no code can reach starts from the first step, without a code.
     *
     * The password is the proof here: the installation cannot send letters, so the address
     * behind the password is no address for a code.
     *
     * @throws HilosException When the seed, the confirmation or the command fails
     */
    public function testAnAccountNoCodeCanReachStartsWithoutACode(): void
    {
        putenv(EnvConstants::MAIL_SMTP_HOST->name);
        $this->seedPasswordAccount();
        $this->submitStep(
            HilosSignalConstants::HILOS_STEP_UP_CONFIRM,
            new StepUpConfirmActionDTO(StepUpOperationKey::DELETE_ACCOUNT, StepUpMethod::PASSWORD, '', false, self::PASSWORD, null),
        );

        $opening = $this->open();
        self::assertNull($opening->channel);
        self::assertNull($opening->destination);

        $this->submitStep(HilosSignalConstants::HILOS_ACCOUNT_DELETION_START, new AccountDeletionStartActionDTO(''));

        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
        self::assertSame([], $this->mailer->sent);
        self::assertSame([], $this->profileFlowFrames()[0]->flows);
    }

    /** Mounts the action and direct signal registrations used by the deletion wire cases. */
    private function mountDeletionWireTopology(): void
    {
        Hilos::$sr = new class extends SignalRouter {
            /** @return class-string<Hilos> Fixture project that mounts the agents in the deletion flow */
            protected function hilosClass(): string
            {
                return AccountDeletionWireHilos::class;
            }
        };
        AccountDeletionWireHilos::initBrowser(new IdentityTestBrowser(self::USER_ID, false));
    }

    /**
     * @param WireContract $contract Action request and its two answers
     * @param callable(): mixed $prepareRefusal Fixture step between the successful submit and the refused repeat
     * @param bool $expectsSessionState Whether success comes from the session-state recipient
     */
    private function proveDeletionAction(WireContract $contract, callable $prepareRefusal, bool $expectsSessionState = false): void
    {
        $this->mountDeletionWireTopology();
        $router = new PageSignalRouter(new HilosPageFactory($this->library, AccountDeletionWireHilos::class), new ActionRouteConfig());
        $request = null;
        $contract->prove([
            'request' => function (WireContractCase $case) use ($router, &$request): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = self::ACCEPT_KEY;
                $client->acceptedActions = array_keys($this->library::AGENT_ACTIONS);
                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                $request = $signal->data;
                self::assertSame(self::ACCEPT_KEY, $request->acceptKey);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $request->action);
                self::assertSame('1', $request->requestId);

                $destinations = Hilos::$sr->getDestinations($signal);
                self::assertCount(1, $destinations);
                self::assertInstanceOf(AgentDestination::class, $destinations[0]);
                self::assertSame($this->library->getType(), $destinations[0]->agentType);
                $dto = Hilos::$sr->createAgentActionPayloadDTO($request->action, $request->data, $destinations[0]->agentType);
                self::assertNotNull($dto);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $dto->toArray());

                $router->dispatchAction($request, SignalSource::describe($signal->signalSource));
            },
            'success' => fn (WireContractCase $case) => $this->assertDeletionActionReply($case, $expectsSessionState),
            'refused' => function (WireContractCase $case) use ($prepareRefusal, $router, &$request): void {
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
                $prepareRefusal();
                $router->dispatchAction($request, SignalSource::WEBSOCKET);

                $this->assertDeletionActionReply($case);
            },
        ]);
    }

    /**
     * @param WireContractCase $case Success or refusal to compare with the one frame sent to the acting tab
     * @param bool $expectsSessionState Whether the reply must follow delivery to the project agent
     */
    private function assertDeletionActionReply(WireContractCase $case, bool $expectsSessionState = false): void
    {
        $signals = $this->drainDeletionWireSignals();
        $states = array_filter(
            $signals,
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_SESSION_STATE,
        );
        if ($expectsSessionState) {
            self::assertCount(1, $states, 'Deferred deletion success requires one session-state publication');
        }
        $recipient = null;
        foreach ($states as $state) {
            $recipient = $this->deliverDeletionSessionState($state);
        }

        $afterDelivery = $this->drainDeletionWireSignals();
        $replies = [];
        foreach ([...$signals, ...$afterDelivery] as $signal) {
            if (in_array($signal->signalName->getName(), [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR], true)) {
                $replies[] = $signal;
            }
        }
        self::assertCount(1, $replies);
        self::assertInstanceOf(WebSocketSignalData::class, $replies[0]->data);
        self::assertSame(self::ACCEPT_KEY, $replies[0]->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($replies[0]));
        if ($expectsSessionState) {
            self::assertContains($replies[0], $afterDelivery, 'Deferred deletion success must be queued after session-state delivery');
            self::assertSame($recipient, SignalSource::describe($replies[0]->signalSource));
        }
    }

    /**
     * Settles the deletion flow while recording the original publications in queue order.
     *
     * @return list<SignalDTO> All signals taken off the queue, including the delivered messages
     */
    private function drainDeletionWireSignals(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
            match ($signal->signalName->getName()) {
                HilosSignalConstants::HILOS_PROFILE_FLOW_STEP,
                HilosSignalConstants::HILOS_CODE_SEND_STEP => $this->deliverDeletionWireSignal($signal, $this->holder),
                HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL => $this->asPerson(
                    self::USER_ID,
                    fn (AbstractUserAgent $agent) => $this->deliverDeletionWireSignal($signal, $agent),
                ),
                HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE => $this->deliverDeletionWireSignal($signal, $this->library),
                default => null,
            };
        }

        return $signals;
    }

    /**
     * Lets the registered signal name select the inner DTO for the addressed fixture agent.
     *
     * @param SignalDTO $signal Original publication from the queue
     * @param AbstractAgent $agent Fixture instance expected to receive the signal
     */
    private function deliverDeletionWireSignal(SignalDTO $signal, AbstractAgent $agent): void
    {
        $name = $signal->signalName->getName();
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal->signalType->getType(), $name);
        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertCount(1, $destinations, $name);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame($agent->getType(), $destinations[0]->agentType, "Recipient type for {$name}");
        self::assertSame($agent->getIndex(), $destinations[0]->agentIndex, "Recipient index for {$name}");
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $envelope = $signal->data->toArray();
        unset($envelope[SignalPayloadConstants::FIELD_DATA_TYPE]);
        $payload = Hilos::$sr->createAgentSignalPayloadDTO($name, AgentSignalData::fromArray($envelope));
        $agent->onSignalAgent($payload, SignalSource::describe($signal->signalSource), $name);
    }

    /**
     * Delivers the holder's queued state on the project worker's connection runtime.
     *
     * @param SignalDTO $queued Session state published by the holder
     * @return string Signal source of the agent that received the state
     */
    private function deliverDeletionSessionState(SignalDTO $queued): string
    {
        $host = new SolarSystemModelAgent();
        $runtime = new SolarSystemModelRtContext();
        $runtime->configure();
        $runtime->bindStateCollectionNames();
        $previousRuntime = Hilos::$rt;
        Hilos::$rt = $runtime;
        try {
            OwnershipDeclaration::claimAll($host);
            ExecutionContext::run(
                new ExecutionFrame(agentId: $host->getId()),
                function () use ($host, $runtime, $queued): void {
                    $session = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN);
                    self::assertNotNull($session);
                    $runtime->connections->actions->register(self::ACCEPT_KEY, self::USER_ID, self::SESSION_TOKEN, (int) $session->id);
                    $this->deliverDeletionWireSignal($queued, $host);
                },
            );
        } finally {
            RtTruthSourceRegistry::unregisterAgent($host->getId());
            Hilos::$rt = $previousRuntime;
        }

        return SignalSource::describe($host->getAgentSignalSource());
    }

    /** @param WireContractCase $case The state published to every tab after the operation */
    private function assertDeletionStateFrame(WireContractCase $case): void
    {
        $frames = array_values(array_filter(
            $this->drainDeletionWireSignals(),
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE,
        ));
        self::assertCount(1, $frames);
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame(AccountDeletionGroup::forUser(self::USER_ID), $frames[0]->data->targetGroup);
        $case->assertSent(WireContractServer::frame($frames[0]));
    }

    /** @return AccountDeletion A standing deletion still in its grace period */
    private function seedScheduledDeletion(): AccountDeletion
    {
        return Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
    }

    /**
     * Opens the window on behalf of the first tab.
     *
     * @return AccountDeletionOpeningReplyDTO The opening answer
     * @throws HilosException When the command refuses or fails
     */
    private function open(): AccountDeletionOpeningReplyDTO
    {
        $reply = $this->library->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_OPEN,
            new AccountDeletionOpenActionDTO(),
        );
        self::assertInstanceOf(AccountDeletionOpeningReplyDTO::class, $reply);

        return $reply;
    }

    /**
     * Asserts that opening the window is refused with exactly the given sentence.
     *
     * @param string $message Expected refusal
     * @throws HilosException When the command fails for another reason
     */
    private function assertOpeningRefused(string $message): void
    {
        try {
            $this->open();
        } catch (ValidationException $exception) {
            self::assertSame($message, $exception->getMessage());

            return;
        }

        self::fail("Opening must be refused with: {$message}");
    }

    /**
     * Drains the queue and returns every deletion-state frame sent to the person's group.
     *
     * @return list<AccountDeletionStateSignalData> The states, in order
     * @throws HilosException When a queued flow step cannot be settled
     */
    private function stateFrames(): array
    {
        $states = [];
        foreach ($this->drainSignals() as $signal) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(AccountDeletionGroup::forUser(self::USER_ID), $signal->data->targetGroup);
            self::assertInstanceOf(AccountDeletionStateSignalData::class, $signal->data->data);
            $states[] = $signal->data->data;
        }

        return $states;
    }

    /**
     * @return list<ProfileFlowsSignalData> Session lists published after deletion flow steps
     * @throws HilosException When a queued flow step cannot be settled
     */
    private function profileFlowFrames(): array
    {
        $frames = [];
        foreach ($this->drainSignals() as $signal) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_PROFILE_FLOWS) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN), $signal->data->targetSessionTokenHash);
            self::assertInstanceOf(ProfileFlowsSignalData::class, $signal->data->data);
            $frames[] = $signal->data->data;
        }

        return $frames;
    }

    /**
     * Seeds an account signed in by password on its confirmed address.
     *
     * @throws HilosException When an identity cannot be written
     */
    private function seedPasswordAccount(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        Hilos::$db->identities->createPasswordIdentity(self::USER_ID, self::EMAIL, self::PASSWORD)->markVerified();
    }
}

/** Mounts the production actions and direct signal declarations for the deletion wire cases. */
abstract class AccountDeletionWireHilos extends ProfileIntegrationAdminHilos
{
    public const array AGENTS = [
        ProfileIntegrationLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => ProfileIntegrationLibrary::class],
        ProfileIntegrationHolder::AGENT_TYPE => [AgentRegistryKey::WORKER => ProfileIntegrationHolder::class],
        IntegrationUserAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => IntegrationUserAgent::class,
            AgentRegistryKey::INDEXED => true,
        ],
        SolarSystemModelAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => SolarSystemModelAgent::class],
    ];
}

/** Project with the Users card mounted for wire-contract proofs. */
abstract class UsersCardWireHilos extends Hilos
{
    public const array PAGES = [UsersCardWirePage::PAGE => UsersCardWirePage::class];
}

/** Uses the framework overview handlers and DTO declarations. */
final class UsersCardWirePage extends AbstractHilosUserPage
{
}

/** Chooses fresh confirmation for blocking an account in the test project. */
final class UsersCardWireSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Fixture settings catalog */
    public static function getCatalog(): array
    {
        $catalog = ProfileIntegrationSettingsCatalog::getCatalog();
        $catalog[StepUpSettings::ENABLED_KEY][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]
            = StepUpSettings::format([StepUpOperationKey::BLOCK_ACCOUNT]);

        return $catalog;
    }
}

/** Person's agent whose cancel write fails, so the request is left standing. */
final class AccountDeletionCancelFailsAgent extends AbstractUserAgent
{
    /**
     * Refuses the cancel, so the case can see a failed write leave the request standing.
     *
     * @return bool Never returns
     * @throws ValidationException Always: the write is the failure under test
     */
    protected function cancelAccountDeletion(): bool
    {
        throw new ValidationException('The deletion could not be canceled');
    }
}
