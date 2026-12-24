<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Generator;
use Hilos\Auth\AccountDeletion\AccountDeletionSettingsCatalog;
use Hilos\Auth\Code\DTO\CodeSendReplyDTO;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\DTO\ProfilePasswordUpdatedSignalData;
use Hilos\Auth\OAuth\OAuthService;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Auth\StepUp\StepUpSettingsCatalog;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Object\Collection\UserVerifications as ObjectUserVerifications;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\EmailMessage;
use Hilos\Mail\HilosMailer;
use Hilos\Moderation\DTO\ModerationVerdictSignalData;
use Hilos\Moderation\ModerationAgent;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosCodeSendAttempts as StateHilosCodeSendAttempts;
use Hilos\Runtime\State\Collection\HilosProfileFlows as StateHilosProfileFlows;
use Hilos\Runtime\State\Collection\HilosProfileNameChanges as StateHilosProfileNameChanges;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt as StateHilosCodeSendAttempt;
use Hilos\Runtime\State\Item\HilosModerationCheck;
use Hilos\Runtime\State\Item\HilosProfileFlow as StateHilosProfileFlow;
use Hilos\Runtime\State\Item\HilosProfileNameChange;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Actions\Collection\HilosCodeSendAttemptsActions;
use Hilos\Runtime\View\Actions\Collection\HilosProfileFlowsActions;
use Hilos\Runtime\View\Actions\Collection\HilosProfileNameChangesActions;
use Hilos\Runtime\View\Actions\Item\HilosProfileNameChangeActions;
use Hilos\Runtime\View\Collection\HilosCodeSendAttempts;
use Hilos\Runtime\View\Collection\HilosProfileFlows;
use Hilos\Runtime\View\Collection\HilosProfileNameChanges;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosCodeSendAttempt;
use Hilos\Sms\HilosSmsSender;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AdminAudience;
use Hilos\Utils\Helpers\TimeHelper;
use ReflectionProperty;

/**
 * Base of the profile's sign-in-method and email-change cases (HIL-1137).
 *
 * The flows came off the chat demo into the framework's users library, and so did their cases:
 * they run here against the framework's own tables, a library with nothing of a project in it,
 * and two tabs of one signed-in person - the second is what a signal "to every tab" is checked
 * against. A third tab is signed out, for the refusal a socket that lost its person meets.
 *
 * Codes are seeded with a known value, as the other code flows are tested; the letters are
 * caught by a mailer that records instead of queueing.
 *
 * The step a profile window reached is the session's record, kept by the session holder
 * (HIL-1182): a library step reports it by frame. A case that walks those steps hands the
 * frames to a holder of the fixture ({@see self::submitStep()}), so the next step reads the
 * record the last one wrote - the two processes of a stand, folded into one.
 *
 * An edit of a way in is written by the person's agent (HIL-1405), and so is a step-up
 * confirmation (HIL-1407). A deletion called off and a profile photo set or removed are the same
 * kind of hop (HIL-1409): the library asks by frame and resumes the action on the answer. The
 * same carrying hands each ask to the person's agent, raised under its own claims, and each answer
 * back to the library.
 */
abstract class ProfileIntegrationTestCase extends HilosSessionIntegrationTestCase
{
    use PersonAgentFrames;
    use SessionActionWireProof;

    /** Frames the library sends the person's agent, each answered under its own name. */
    private const array PERSON_ASKS = [
        HilosSignalConstants::HILOS_USER_PASSWORD_REHASH,
        HilosSignalConstants::HILOS_USER_ADDRESS_VERIFY,
        HilosSignalConstants::HILOS_USER_PASSKEY_USE,
        HilosSignalConstants::HILOS_USER_PASSWORD_RESET,
        HilosSignalConstants::HILOS_USER_IDENTITY_ADD,
        HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE,
        HilosSignalConstants::HILOS_USER_EMAIL_CHANGE,
        HilosSignalConstants::HILOS_USER_IDENTITY_UNLINK,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_PROVE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_REMOVE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_CANCEL,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_WAIT_WRITE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_START,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_CODES_ISSUE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REQUEST,
        HilosSignalConstants::HILOS_USER_STEP_UP_RECORD,
        HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL,
        HilosSignalConstants::HILOS_USER_PHOTO_PUT,
        HilosSignalConstants::HILOS_USER_PHOTO_REMOVE,
    ];

    /** The person's agent's answers, each resuming the action that asked. */
    private const array PERSON_ANSWERS = [
        HilosSignalConstants::HILOS_USER_PASSWORD_REHASH_DONE,
        HilosSignalConstants::HILOS_USER_ADDRESS_VERIFY_DONE,
        HilosSignalConstants::HILOS_USER_PASSKEY_USE_DONE,
        HilosSignalConstants::HILOS_USER_PASSWORD_RESET_DONE,
        HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE,
        HilosSignalConstants::HILOS_USER_PASSWORD_CHANGE_DONE,
        HilosSignalConstants::HILOS_USER_EMAIL_CHANGE_DONE,
        HilosSignalConstants::HILOS_USER_IDENTITY_UNLINK_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_PROVE_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_CONFIRM_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_REMOVE_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_CANCEL_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_WAIT_WRITE_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_ENROLL_START_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_CODES_ISSUE_DONE,
        HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REQUEST_DONE,
        HilosSignalConstants::HILOS_USER_STEP_UP_RECORD_DONE,
        HilosSignalConstants::HILOS_USER_ACCOUNT_DELETION_CANCEL_DONE,
        HilosSignalConstants::HILOS_USER_PHOTO_PUT_DONE,
        HilosSignalConstants::HILOS_USER_PHOTO_REMOVE_DONE,
    ];

    public const string SESSION_TOKEN = 'aa000000000000000000000000001137';
    public const string OTHER_SESSION_TOKEN = 'bb000000000000000000000000001137';
    public const string ANONYMOUS_SESSION_TOKEN = 'cc000000000000000000000000001137';
    public const string ACCEPT_KEY = 'accept-profile';
    public const string OTHER_ACCEPT_KEY = 'accept-profile-other';
    public const string ANONYMOUS_ACCEPT_KEY = 'accept-profile-anonymous';
    public const int USER_ID = 1137;
    public const int ADMIN_USER_ID = 1139;
    public const string ADMIN_ACCEPT_KEY = 'accept-profile-admin';

    /** The administrator's own browser: an administrator's action confirms against it (HIL-1275). */
    public const string ADMIN_SESSION_TOKEN = 'dd000000000000000000000000001137';

    /** Another account, holding what the person under test is refused. */
    protected const int OTHER_USER_ID = 1138;

    /** Attempt ceiling handed to the challenge lookups; above what any case spends. */
    protected const int MAX_ATTEMPTS = 5;

    /** Lifetime of a seeded challenge or confirmation; long enough that no case outlives it. */
    protected const int TTL_SECONDS = 3600;

    private const int CREATED_AT = 1790416800000;
    private const string WIRE_REQUEST_ID = '1';

    protected ProfileIntegrationLibrary $library;

    /** The session holder of the fixture, writing what the profile windows reached. */
    protected ProfileIntegrationHolder $holder;

    protected ProfileRecordingMailer $mailer;

    private ?RtContext $previousRt = null;

    private ?SettingsAccessor $previousSetting = null;

    private ?SignalRouter $previousSignalRouter = null;

    private ?HilosMailer $previousMail = null;

    private ?HilosSmsSender $previousSms = null;

    /** @var list<SignalDTO> Signals taken off the queue while handing profile steps to the holder, in order */
    private array $drained = [];

    /**
     * @throws DatabaseException When a stub statement or seed fails
     * @throws HilosException When the runtime context cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();
        self::runExtraStubs(down: true);
        self::runExtraStubs(down: false);

        $this->previousRt = Hilos::$rt;
        $this->previousSetting = Hilos::$setting;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousMail = Hilos::$mail;
        $this->previousSms = Hilos::$sms;
        Hilos::$sr = new SignalRouter();
        Hilos::$setting = new SettingsAccessor(ProfileIntegrationSettingsCatalog::class);
        $this->mailer = new ProfileRecordingMailer();
        Hilos::$mail = $this->mailer;
        Hilos::$sms = null;
        // The confirmation gate counts a mailed code as a proof only where mail can go out.
        putenv(EnvConstants::MAIL_SMTP_HOST->name . '=smtp.example.test');

        $rt = $this->createRuntime();
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        RtTruthSourceRegistry::registerDaemon(StateHilosProfileFlow::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateHilosCodeSendAttempt::RT_COLLECTION);

        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`, `admin`) "
            . "VALUES (?, 'Person', 0), (?, 'Other', 0), (?, 'Admin', 1)",
            [self::USER_ID, self::OTHER_USER_ID, self::ADMIN_USER_ID],
        );
        self::seedSession(self::SESSION_TOKEN, self::USER_ID, self::CREATED_AT, null);
        self::seedSession(self::OTHER_SESSION_TOKEN, self::USER_ID, self::CREATED_AT, null);
        self::seedSession(self::ANONYMOUS_SESSION_TOKEN, null, self::CREATED_AT, null);
        self::seedSession(self::ADMIN_SESSION_TOKEN, self::ADMIN_USER_ID, self::CREATED_AT, null);
        $this->library = new ProfileIntegrationLibrary();
        $this->holder = new ProfileIntegrationHolder();
        $this->drained = [];
    }

    /** @return RtContext Runtime used by the profile test */
    protected function createRuntime(): RtContext
    {
        return new ProfileIntegrationRtContext();
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        RtTruthSourceRegistry::unregisterDaemon(StateHilosProfileFlow::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosCodeSendAttempt::RT_COLLECTION);
        SourceChangeBus::reset();
        putenv(EnvConstants::MAIL_SMTP_HOST->name);
        Hilos::$sms = $this->previousSms;
        Hilos::$mail = $this->previousMail;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$setting = $this->previousSetting;
        Hilos::$rt = $this->previousRt;
        self::runExtraStubs(down: true);

        parent::tearDown();
    }

    /** Mounts the profile fixture's library as the owner of the actual action registrations. */
    protected function useProfileWireRouter(): void
    {
        Hilos::$sr = new class extends SignalRouter {
            /** @return class-string<Hilos> Topology with the inherited profile action declarations */
            protected function hilosClass(): string
            {
                return ProfileWireProject::class;
            }
        };
    }

    /**
     * @param string $action Action declared by the profile's users library
     * @param ActionPayloadDTO $dto Independently prepared request payload
     * @return string Correlated reply from the dispatcher or the person-agent round trip
     */
    protected function profileWireReply(string $action, ActionPayloadDTO $dto): string
    {
        return $this->sessionReplyFrame(
            $this->library,
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $dto->toArray(), self::WIRE_REQUEST_ID),
            null,
            $this->carryProfileWireFrames(...),
        );
    }

    /**
     * @param WireContract $contract Shared profile action sample
     * @param string $action Action declared by the profile's users library
     * @param ActionPayloadDTO $dto Expected request payload, independent of the sample
     * @param array<string, string> $replies Independently dispatched server replies by case name
     */
    protected function proveProfileWireAction(WireContract $contract, string $action, ActionPayloadDTO $dto, array $replies): void
    {
        $request = new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $dto->toArray(), self::WIRE_REQUEST_ID);
        $proofs = [
            'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest($case, $this->library, $request, $dto::class),
        ];
        foreach ($replies as $name => $reply) {
            $proofs[$name] = static fn (WireContractCase $case) => $case->assertSent($reply);
        }
        $contract->prove($proofs);
    }

    /**
     * Submits one profile action on behalf of a tab.
     *
     * @param string $action Action wire name
     * @param ActionPayloadDTO $dto Action payload
     * @param string $acceptKey Tab that submits
     * @return ?ActionReplyDTO Send outcome on a code request, null for other submits
     * @throws HilosException When the command refuses or fails
     */
    protected function submit(string $action, ActionPayloadDTO $dto, string $acceptKey = self::ACCEPT_KEY): ?ActionReplyDTO
    {
        $reply = $this->library->onAgentAction($acceptKey, $action, $dto);
        if (in_array($action, [
            HilosSignalConstants::PROFILE_CHANGE_EMAIL_CURRENT_REQUEST,
            HilosSignalConstants::PROFILE_CHANGE_EMAIL_NEW_REQUEST,
            HilosSignalConstants::PROFILE_CHANGE_PASSWORD_CODE_REQUEST,
            HilosSignalConstants::HILOS_ACCOUNT_DELETION_CODE,
            HilosSignalConstants::PROFILE_ADD_SMS_REQUEST,
            HilosSignalConstants::PROFILE_ADD_PASSWORD_REQUEST,
        ], true)) {
            self::assertInstanceOf(CodeSendReplyDTO::class, $reply);
        } else {
            self::assertNull($reply, 'A profile submit without a code order answers with no reply');
        }

        return $reply;
    }

    /** @param callable(): void $scenario Worker scenario that controls when the moderation snapshot lands */
    protected function withColdModeration(callable $scenario): void
    {
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousStates = $states->getValue();
        $states->setValue(null, []);
        $consumer = SourceConsumer::feature('profile-integration');
        SourceInterestRegistry::readsWhatIsDelivered();
        try {
            foreach (Hilos::$rt->collectionKeys() as $key) {
                SourceInterestRegistry::register(SourceChange::KIND_RT, $key, $consumer);
                if ($key !== HilosModerationCheck::RT_COLLECTION) {
                    SourceInterestRegistry::markReady(SourceChange::KIND_RT, $key);
                }
            }
            foreach (Hilos::$db->getObjectCollectionClasses() as $collection) {
                SourceInterestRegistry::register(SourceChange::KIND_DB, $collection::COLLECTION_KEY, $consumer);
                SourceInterestRegistry::markReady(SourceChange::KIND_DB, $collection::COLLECTION_KEY);
            }
            $scenario();
        } finally {
            SourceInterestRegistry::readsWhatItMounts();
            SourceInterestRegistry::releaseConsumer($consumer);
            $states->setValue(null, $previousStates);
        }
    }

    /**
     * Submits one step of a profile window and lets the session holder write what it reached.
     *
     * @param string $action Action wire name
     * @param ActionPayloadDTO $dto Action payload
     * @param string $acceptKey Tab that submits
     * @return ?ActionReplyDTO Send outcome on a code request, null for other submits
     * @throws HilosException When the command refuses or fails
     */
    protected function submitStep(string $action, ActionPayloadDTO $dto, string $acceptKey = self::ACCEPT_KEY): ?ActionReplyDTO
    {
        $reply = $this->submit($action, $dto, $acceptKey);
        $this->settleProfileFlows();

        return $reply;
    }

    /**
     * Hands every queued profile step to the holder, every ask to the person's agent and every
     * answer of that agent back to the library, keeping every signal taken off the queue.
     *
     * @throws HilosException When the holder, the agent or the library fails on a frame
     */
    protected function settleProfileFlows(): void
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->drained[] = $signal;
            $name = $signal->signalName->getName();
            if (in_array($name, self::PERSON_ASKS, true)) {
                $this->deliverToPerson($signal);
            } elseif (in_array($name, self::PERSON_ANSWERS, true)) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $this->library->onSignalAgent($signal->data, 'test', $name);
            } elseif (in_array($name, [HilosSignalConstants::HILOS_PROFILE_FLOW_STEP, HilosSignalConstants::HILOS_CODE_SEND_STEP], true)) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $this->holder->onSignalAgent($signal->data, 'test', $name);
            }
        }
    }

    /**
     * Takes every signal off the queue, profile steps handed to the holder and the person's agent's
     * frames carried both ways on the way.
     *
     * @return list<SignalDTO> Every signal queued since the last drain, in order
     * @throws HilosException When the holder, the agent or the library fails on a frame
     */
    protected function drainSignals(): array
    {
        $this->settleProfileFlows();
        $signals = $this->drained;
        $this->drained = [];

        return $signals;
    }

    /**
     * Writes what an earlier step of a window proved in the acting session, as the holder would.
     *
     * The record stands on the code that is live for the address now, so a case seeds the code
     * first and the proof second - which is the order the steps write them in.
     *
     * @param string $operation Operation key of the window
     * @param string $step Step reached
     * @param string $codeType Verification type of the code the proof stands on
     * @param string $address The account's address the proof stands on
     * @param ?string $target New address of an email change, on its last step alone
     * @param int $userId The person the flow is for
     * @throws HilosException When the code cannot be read or the record cannot be written
     */
    protected function seedFlow(
        string $operation,
        string $step,
        string $codeType,
        string $address,
        ?string $target = null,
        int $userId = self::USER_ID,
    ): void {
        $expiresAt = new VerificationService()->activeExpiresAt($codeType, $address);
        self::assertNotNull($expiresAt, 'A proof stands on a live code');
        $this->profileFlows()->actions->put(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            $operation,
            $userId,
            $step,
            $address,
            $target,
            $expiresAt,
        );
    }

    /**
     * @param string $operation Operation key of the window
     * @return ?string Step the acting session's window is on, or null when it has no flow
     * @throws HilosException When the collection cannot be read
     */
    protected function flowStep(string $operation): ?string
    {
        return $this->profileFlows()[StateHilosProfileFlow::idFor(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            $operation,
        )]?->step;
    }

    /**
     * @return HilosProfileFlows The holder's record of the profile windows
     * @throws HilosException When the collection cannot be read
     */
    protected function profileFlows(): HilosProfileFlows
    {
        $flows = Hilos::$rt?->hilosProfileFlows;
        self::assertInstanceOf(HilosProfileFlows::class, $flows);

        return $flows;
    }

    /**
     * @return ?HilosCodeSendAttempt Send line of the acting browser, or null before any send
     * @throws HilosException When the runtime collection cannot be read
     */
    protected function codeSendLine(): ?HilosCodeSendAttempt
    {
        return Hilos::$rt->hilosCodeSendAttempts[ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN)];
    }

    /**
     * Submits an action and asserts it is refused with exactly the given sentence.
     *
     * @param string $message Expected refusal
     * @param string $action Action wire name
     * @param ActionPayloadDTO $dto Action payload
     * @param string $acceptKey Tab that submits
     * @throws HilosException When the command fails for another reason
     */
    protected function assertRefused(
        string $message,
        string $action,
        ActionPayloadDTO $dto,
        string $acceptKey = self::ACCEPT_KEY,
    ): void {
        try {
            $this->submit($action, $dto, $acceptKey);
        } catch (ValidationException $exception) {
            self::assertSame($message, $exception->getMessage());

            return;
        }

        self::fail("{$action} must be refused with: {$message}");
    }

    /**
     * Seeds an active challenge with a known code.
     *
     * @param string $type Verification type
     * @param string $identifier Target address or number
     * @param int $userId Owning user id carried on the challenge
     * @param string $code Plaintext code
     * @throws HilosException When the challenge insert fails
     */
    protected function seedCode(string $type, string $identifier, int $userId, string $code): void
    {
        $this->verifications()->createChallenge($type, $identifier, $userId, $code, self::TTL_SECONDS);
    }

    /**
     * Seeds a live confirmation of one operation for the person, in one browser (HIL-1138).
     *
     * What the confirmation step would have written, without the step: the case is about what
     * the operation does once it is open, not about the proof.
     *
     * @param string $operation Declared operation key
     * @param string $token Session token of the browser the confirmation belongs to
     * @param int $userId Person who confirmed - the administrator for an action on someone else's account
     * @throws HilosException When the confirmation row cannot be written
     */
    protected function confirmStepUp(string $operation, string $token = self::SESSION_TOKEN, int $userId = self::USER_ID): void
    {
        Hilos::$db->stepUps->actions->confirm(
            ProtectedModeRuntime::hashSessionToken($token),
            $userId,
            $operation,
            TimeHelper::nowMs() + self::TTL_SECONDS * TimeConstants::MS_PER_SECOND,
        );
    }

    /**
     * @return ObjectUserVerifications Verification persistence primitives
     * @throws HilosException When the collection is unavailable
     */
    protected function verifications(): ObjectUserVerifications
    {
        $collection = Hilos::$db?->getObjectCollection(HilosDbContext::verifications);
        self::assertInstanceOf(ObjectUserVerifications::class, $collection);

        return $collection;
    }

    /**
     * Reads an account's identity rows straight from the table.
     *
     * @param int $userId Owning user id
     * @return list<array{0: string, 1: string, 2: bool}> Type, identifier and proven flag of each row, by id
     * @throws DatabaseException When the query fails
     */
    protected static function rowsOf(int $userId): array
    {
        Database::sql(
            'SELECT `' . EntityIdentity::type . '`, `' . EntityIdentity::identifier . '`, `' . EntityIdentity::verified . '`'
            . ' FROM `' . EntityIdentity::_table . '` WHERE `' . EntityIdentity::user_id . '` = ? ORDER BY `' . EntityIdentity::id . '`',
            [$userId],
        );

        return array_map(
            static fn (array $row): array => [
                (string)$row[EntityIdentity::type],
                (string)$row[EntityIdentity::identifier],
                (bool)$row[EntityIdentity::verified],
            ],
            Database::rows(),
        );
    }

    /**
     * Drains the queue and returns every password-updated frame in it, as tab and mode.
     *
     * @return list<array{0: string, 1: string}> Target accept key and mode of each frame, in order
     * @throws HilosException When the holder fails to write a step on the way
     */
    protected function passwordUpdates(): array
    {
        $updates = [];
        foreach ($this->drainSignals() as $signal) {
            if ($signal->signalName->getName() !== HilosSignalConstants::PROFILE_PASSWORD_UPDATED) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(ProfilePasswordUpdatedSignalData::class, $signal->data->data);
            $updates[] = [(string)$signal->data->targetAcceptKey, $signal->data->data->mode];
        }

        return $updates;
    }

    /**
     * The profile holder publishes session state once it has written the flow. Deliver that frame
     * on the fixture's receiving worker so its real handler can emit the waiting action's reply.
     *
     * @return list<SignalDTO> Queue in delivery order, including the browser reply
     */
    private function carryProfileWireFrames(): array
    {
        $frames = $this->drainSignals();
        $states = array_filter(
            $frames,
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_SESSION_STATE,
        );
        if ($states === []) {
            return $frames;
        }

        $this->withSessionWireTopology(function (OnlineTestingAgent $recipient) use ($states, &$frames): void {
            foreach ($states as $state) {
                Hilos::$sr->queueSignalEnvelope($state);
            }
            array_push($frames, ...$this->carrySessionWireQueue($recipient));
        }, [self::ACCEPT_KEY => self::SESSION_TOKEN]);

        return $frames;
    }

    /**
     * Raises or drops the auth tables the session integration base does not otherwise need.
     *
     * @param bool $down Drop tables when true, create them when false
     * @throws DatabaseException When a stub statement fails
     */
    private static function runExtraStubs(bool $down): void
    {
        $tables = $down
            ? ['hilos_webauthn_rp', 'hilos_passkey_credential', 'hilos_user_verification']
            : ['hilos_user_verification', 'hilos_passkey_credential', 'hilos_webauthn_rp'];
        // external-boundary: the up stub has no suffix in its file name
        $suffix = $down ? '_down' : '';
        foreach ($tables as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }
}

/**
 * Settings fragments the confirmation gate, its proof resolver and the account deletion read.
 */
final class ProfileIntegrationSettingsCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Fixture settings catalog
     */
    public static function getCatalog(): array
    {
        return array_replace(
            StepUpSettingsCatalog::getCatalog(),
            SecondFactorSettingsCatalog::getCatalog(),
            AccountDeletionSettingsCatalog::getCatalog(),
        );
    }
}

/**
 * Runtime holding two signed-in tabs of one person and one signed-out tab, and the record of the
 * profile windows the sign-in feature mounts beside them.
 */
class ProfileIntegrationRtContext extends RtContext
{
    /**
     * Mounts the tabs, and the one collection of the sign-in feature the profile windows write.
     */
    public function configure(): void
    {
        $this->mountFeatureCollection(HilosProfileNameChange::RT_COLLECTION, StateHilosProfileNameChanges::init());
        $this->setRepresent(
            HilosProfileNameChange::RT_COLLECTION, HilosProfileNameChanges::class,
            HilosProfileNameChangesActions::class, HilosProfileNameChangeActions::class,
        );
        $this->mountFeatureCollection(StateHilosProfileFlow::RT_COLLECTION, StateHilosProfileFlows::init());
        $this->setRepresent(StateHilosProfileFlow::RT_COLLECTION, HilosProfileFlows::class, HilosProfileFlowsActions::class);
        $this->mountFeatureCollection(StateHilosCodeSendAttempt::RT_COLLECTION, StateHilosCodeSendAttempts::init());
        $this->setRepresent(
            StateHilosCodeSendAttempt::RT_COLLECTION,
            HilosCodeSendAttempts::class,
            HilosCodeSendAttemptsActions::class,
        );

        $connections = ProfileIntegrationConnections::init();
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::ACCEPT_KEY,
            ProfileIntegrationTestCase::USER_ID,
            ProfileIntegrationTestCase::SESSION_TOKEN,
        ));
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::OTHER_ACCEPT_KEY,
            ProfileIntegrationTestCase::USER_ID,
            ProfileIntegrationTestCase::OTHER_SESSION_TOKEN,
        ));
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::ADMIN_ACCEPT_KEY,
            ProfileIntegrationTestCase::ADMIN_USER_ID,
            ProfileIntegrationTestCase::ADMIN_SESSION_TOKEN,
        ));
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::ANONYMOUS_ACCEPT_KEY,
            null,
            ProfileIntegrationTestCase::ANONYMOUS_SESSION_TOKEN,
        ));
        $this->_stateCollections[ProfileIntegrationConnections::RT_COLLECTION] = $connections;
    }
}

/**
 * Users library of the fixture project: every profile command is the framework's own.
 */
final class ProfileIntegrationLibrary extends AbstractUsersLibraryAgent
{
    public array $messages = [];

    /** OAuth wiring a case hands the library, or null for a project that links no provider. */
    public ?OAuthService $oauthService = null;

    /**
     * @param string $displayName Unused display name
     * @param ?string $themePick Guest theme choice, or null when not chosen
     * @param ?int $languageId Stored language ID; null when not chosen
     * @param ?int $localeId Stored regional dialect ID; null when not chosen
     * @return int Never returns
     * @throws LogicException Always: these cases create nobody
     */
    public function createUser(
        string $displayName,
        ?string $themePick,
        ?int $languageId = null,
        ?int $localeId = null,
    ): int {
        throw new LogicException('the profile cases create nobody');
    }

    /**
     * @param int $userId Account to name
     * @return ?string Always null
     */
    public function displayNameOf(int $userId): ?string
    {
        return null;
    }

    protected function assertAdministratorMayDelete(int $userId): void
    {
        if (in_array($userId, ProfileIntegrationAdminAudience::$ids, true)) {
            throw new ValidationException('Remove the admin rights first');
        }
    }

    protected function logAgentInfo(string $message): void
    {
        $this->messages[] = $message;
    }

    /**
     * @return ?OAuthService The service a case handed over, or null when it handed none
     */
    protected function buildOAuthService(): ?OAuthService
    {
        return $this->oauthService;
    }
}

/** Delivers the moderator's result through the worker hosting the profile library. */
final class ProfileModerationWorker extends WorkerManager
{
    public function __construct(private readonly AbstractUsersLibraryAgent $library)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($library->getId(), $library);
    }

    public function deliverVerdict(ModerationVerdictSignalData $verdict): void
    {
        ExecutionContext::run(new ExecutionFrame(), fn () => $this->handleDaemonMessage(
            new DaemonAgentMessageDTO($this->library->getId(), new SignalDTO(
                new SignalSource(SignalSource::AGENT, ModerationAgent::AGENT_TYPE),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HilosSignalConstants::HILOS_MODERATION_VERDICT),
                new AgentSignalData($verdict),
            )),
        ));
    }

    protected function createSignalRouter(): SignalRouter
    {
        return Hilos::$sr ?? new SignalRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        return new class extends AgentManager {
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                throw new LogicException('The profile library is already registered');
            }
        };
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(new HilosPageFactory($this->library, Hilos::appClass()), new ActionRouteConfig());
    }
}

/**
 * Session holder of the fixture project: every profile window's record is the framework's own.
 */
final class ProfileIntegrationHolder extends AbstractSessionsLibraryAgent
{
    public const array OWNS_RT = [
        HilosProfileNameChange::RT_COLLECTION => TruthSourceOperation::ALL,
        StateHilosProfileFlow::RT_COLLECTION => TruthSourceOperation::ALL,
        StateHilosCodeSendAttempt::RT_COLLECTION => TruthSourceOperation::ALL,
    ];

    public function onStop(): void
    {
    }
}

/**
 * Session-stage connection collection of the fixture.
 */
final class ProfileIntegrationConnections extends HilosSessionConnections
{
    public const string RT_COLLECTION = 'profileIntegrationConnections';
    public const string STATE_CLASS = ProfileIntegrationConnection::class;
}

/**
 * Session-stage connection row adding no project fields.
 */
final class ProfileIntegrationConnection extends HilosSessionConnection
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

/**
 * A mailer that records what would have been queued instead of queueing it.
 *
 * Subclassed rather than faked behind an interface: the change-email notice rides the same
 * raw-send intake the code letters do.
 */
final class ProfileRecordingMailer extends HilosMailer
{
    /** @var list<array{to: string, templateKey: ?string, params: array<string, mixed>}> Captured sends */
    public array $sent = [];

    /**
     * @param EmailMessage|MailSendSignalData $message Message the caller handed over
     */
    public function send(EmailMessage|MailSendSignalData $message): void
    {
        if (!$message instanceof MailSendSignalData) {
            return;
        }

        $this->sent[] = [
            'to' => $message->to,
            'templateKey' => $message->templateKey,
            'params' => $message->params,
        ];
    }

    /**
     * @param string $templateKey Template key to keep
     * @return list<array{0: string, 1: ?string}> Recipient and template key of each matching send
     */
    public function sentTo(string $templateKey): array
    {
        return array_values(array_map(
            static fn (array $sent): array => [$sent['to'], $sent['templateKey']],
            array_filter($this->sent, static fn (array $sent): bool => $sent['templateKey'] === $templateKey),
        ));
    }
}

/** Admin fixture has no user table: its audience is declared by each case. */
final class ProfileIntegrationAdminAudience extends AdminAudience
{
    public static array $ids = [];

    protected static function userIds(): array
    {
        return self::$ids;
    }
}

abstract class ProfileIntegrationAdminHilos extends Hilos
{
    protected const string ADMIN_AUDIENCE = ProfileIntegrationAdminAudience::class;
}

/** Topology used to resolve the profile action DTOs from their library's registrations. */
abstract class ProfileWireProject extends Hilos
{
    public const array AGENTS = [
        ProfileIntegrationLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => ProfileIntegrationLibrary::class],
    ];
}
