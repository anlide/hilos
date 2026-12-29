<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\Command\SecondFactorCommands;
use Hilos\Auth\Library\DTO\SecondFactorResetCancelLinkActionDTO;
use Hilos\Auth\SecondFactor\BackupCodeGenerator;
use Hilos\Auth\SecondFactor\Base32;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorCodesRenewActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorCodesShowActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorEnrollConfirmActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorEnrollStartActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorRemoveActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetCancelActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetRequestActionDTO;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetWaitSetActionDTO;
use Hilos\Auth\SecondFactor\DTO\SecondFactorProfileReplyDTO;
use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorMessages;
use Hilos\Auth\SecondFactor\SecondFactorNotificationType;
use Hilos\Auth\SecondFactor\SecondFactorResetNotifier;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Auth\SecondFactor\Totp;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ErrorConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\View\Item\SecondFactor;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Log\AgentLogStream;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\HilosNotifier;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\AbstractHilosProfileSecurityPage;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Collection\HilosSessionConnections as ViewHilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosSessionConnection as ViewHilosSessionConnection;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Users\DTO\SecondFactorEnrollmentData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorCodesIssueSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorEnrollStartSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindDoneSignalData;
use Hilos\Users\DTO\UserSecondFactorResetRemindSignalData;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use ReflectionProperty;
use Throwable;

/**
 * The profile half of the second factor and its delayed removal, against the real tables (HIL-494).
 *
 * The users library is driven the way a node drives it - a command in - and what it queues is
 * read back: the section fanned to the person's group, the announcements handed to the notifier,
 * the frame telling the holder a factor is gone. What is pinned is what only a database answers:
 * that an app is connected by its first code and the first one issues backup codes, that the last
 * app takes the factor with it, that a removal waits the person's own wait and is canceled by its
 * link once, that the sweep carries a due removal out and reminds of a waiting one, and that a
 * shorter wait waits for the one in force.
 *
 * Connecting an app is the operation 'add_authenticator_app' (HIL-1138). The person of most cases
 * holds no proof, so the gate passes them; the two cases that give the person a password pin what
 * the gate asks of the first app and lets a second one prove on its own. The device-key table is
 * raised beside the session tables because the gate's proof resolver reads it for every person.
 *
 * Every edit of the person's factor is written by the person's agent (HIL-1406): an action runs the
 * way the dispatcher runs a tracked one, the sweep's frames go the same way, and the frames to the
 * agent and its answers are carried across.
 */
final class SecondFactorResetIntegrationTest extends HilosSessionIntegrationTestCase
{
    use PersonAgentFrames;
    use SessionActionWireProof;

    /** Epoch milliseconds of 2026-09-24 09:00:00 UTC, shared by the session row and the reminder bound. */
    private const int SESSION_CREATED_AT = 1790240400000;

    private const string SESSION_TOKEN = 'cc00000000000000000000000000cc94';

    private const string ACCEPT_KEY = 'accept-profile';

    private const int USER_ID = 88;

    /** Address of the password the person holds where a case gives them a proof. */
    private const string EMAIL = 'second-factor@example.test';

    /** Seconds a seeded confirmation has left. */
    private const int CONFIRMED_FOR_SECONDS = 900;

    private ?SignalRouter $previousSignalRouter = null;

    private ?RtContext $previousRt = null;

    private ?SettingsAccessor $previousSetting = null;

    private ?HilosNotifier $previousNotify = null;

    private SecondFactorResetTestLibrary $library;

    /** @var list<SignalDTO> Signals read off the router and not yet dropped */
    private array $seen = [];

    /**
     * @throws DatabaseException When a stub statement or the schema reset fails
     * @throws HilosException When the runtime context cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();
        self::runPasskeyStub(down: true);
        self::runPasskeyStub(down: false);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://primary.example.test:8443,https://secondary.example.test');

        $this->previousSignalRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousSetting = Hilos::$setting;
        $this->previousNotify = Hilos::$notify;
        Hilos::$sr = new SignalRouter();
        Hilos::$setting = new SettingsAccessor(SecondFactorSettingsCatalog::class);
        Hilos::$notify = new HilosNotifier();
        $rt = new SecondFactorResetTestRtContext();
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());

        self::seedSession(self::SESSION_TOKEN, self::USER_ID, self::SESSION_CREATED_AT, null);
        $this->library = new SecondFactorResetTestLibrary();
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        SourceChangeBus::reset();
        Hilos::$notify = $this->previousNotify;
        Hilos::$setting = $this->previousSetting;
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousSignalRouter;
        self::runPasskeyStub(down: true);

        parent::tearDown();
    }

    public function testProfileEnrollStartWireContract(): void
    {
        $action = HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START;
        $first = $this->profileWireRequest($action, ['proofCode' => null, 'proofBackup' => false]);
        $further = $this->profileWireRequest($action, ['proofCode' => 'abcde-fghjk', 'proofBackup' => true]);

        WireContract::read('action/profile_second_factor_enroll_start.json')->prove([
            'first-request' => $this->readProfileRequest($first, ProfileSecondFactorEnrollStartActionDTO::class),
            'further-request' => $this->readProfileRequest($further, ProfileSecondFactorEnrollStartActionDTO::class),
            'started' => fn (WireContractCase $case) => $this->proveProfileReply($case, $first),
            'turned-off' => $this->turnedOffProfileReply($first),
        ]);
    }

    public function testProfileEnrollConfirmWireContract(): void
    {
        $request = $this->profileWireRequest(HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM, [
            'authenticatorId' => 7, 'code' => '123456', 'label' => 'Work phone',
        ]);
        WireContract::read('action/profile_second_factor_enroll_confirm.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorEnrollConfirmActionDTO::class),
            'first-app' => fn (WireContractCase $case) => $this->proveConfirmedApp($case, first: true),
            'further-app' => fn (WireContractCase $case) => $this->proveConfirmedApp($case, first: false),
            'turned-off' => $this->turnedOffProfileReply($request),
        ]);
    }

    public function testProfileRemoveWireContract(): void
    {
        $action = HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE;
        $proof = ['proofCode' => 'abcde-fghjk', 'proofBackup' => true];
        $request = $this->profileWireRequest($action, ['authenticatorId' => 7, ...$proof]);
        $app = $this->seedWireAppAndCodes();
        $remove = $this->profileWireRequest($action, ['authenticatorId' => (int)$app->id, ...$proof]);
        WireContract::read('action/profile_second_factor_remove.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorRemoveActionDTO::class),
            'removed' => fn (WireContractCase $case) => $this->proveProfileReply($case, $remove),
            'turned-off' => $this->turnedOffProfileReply($request),
        ]);
    }

    public function testProfileCodesShowWireContract(): void
    {
        $this->seedWireAppAndCodes();
        $request = $this->profileWireRequest(HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW, [
            'proofCode' => 'abcde-fghjk', 'proofBackup' => true,
        ]);
        WireContract::read('action/profile_second_factor_codes_show.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorCodesShowActionDTO::class),
            'listed' => fn (WireContractCase $case) => $this->proveProfileReply($case, $request),
            'turned-off' => $this->turnedOffProfileReply($request),
        ]);
    }

    public function testProfileCodesRenewWireContract(): void
    {
        $this->seedWireAppAndCodes();
        $request = $this->profileWireRequest(HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW, [
            'proofCode' => 'abcde-fghjk', 'proofBackup' => true,
        ]);
        WireContract::read('action/profile_second_factor_codes_renew.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorCodesRenewActionDTO::class),
            'renewed' => fn (WireContractCase $case) => $this->proveProfileReply($case, $request),
            'turned-off' => $this->turnedOffProfileReply($request),
        ]);
    }

    public function testProfileResetWaitWireContract(): void
    {
        $action = HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET;
        $request = $this->profileWireRequest($action, ['days' => 20]);
        $outside = $this->profileWireRequest($action, ['days' => 31]);
        WireContract::read('action/profile_second_factor_reset_wait_set.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorResetWaitSetActionDTO::class),
            'saved' => fn (WireContractCase $case) => $this->proveProfileReply($case, $request),
            'outside-bounds' => fn (WireContractCase $case) => $this->proveProfileReply($case, $outside),
        ]);
    }

    public function testProfileResetRequestWireContract(): void
    {
        $this->seedWireAppAndCodes();
        $request = $this->profileWireRequest(HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, []);
        WireContract::read('action/profile_second_factor_reset_request.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorResetRequestActionDTO::class),
            'requested' => fn (WireContractCase $case) => $this->proveProfileReply($case, $request),
        ]);
    }

    public function testProfileResetCancelWireContract(): void
    {
        $this->seedWireAppAndCodes();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $request = $this->profileWireRequest(HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_CANCEL, []);
        WireContract::read('action/profile_second_factor_reset_cancel.json')->prove([
            'request' => $this->readProfileRequest($request, ProfileSecondFactorResetCancelActionDTO::class),
            'canceled' => fn (WireContractCase $case) => $this->proveProfileReply($case, $request),
        ]);
    }

    public function testSecondFactorStateWireContract(): void
    {
        (new SecondFactorCommands($this->library))->publishState(self::USER_ID);
        $empty = $this->publishedStateFrame();

        $this->seedWireAppAndCodes();
        $this->setWait(3);
        $this->drain();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $scheduled = $this->publishedStateFrame();

        WireContract::read('frame/hilos_second_factor_state.json')->prove([
            'empty' => fn (WireContractCase $case) => $case->assertSent($empty),
            'scheduled' => fn (WireContractCase $case) => $case->assertSent($scheduled),
        ]);
    }

    /**
     * The first app is connected by its first code and issues backup codes; the section follows.
     *
     * @throws HilosException When a command fails
     */
    public function testTheFirstAppIsConnectedAndIssuesBackupCodes(): void
    {
        $codes = $this->connectFirstApp();

        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $codes);
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
        $state = $this->lastState();
        $this->assertCount(1, $state?->authenticators ?? []);
        $this->assertSame(SecondFactorSettings::DEFAULT_BACKUP_CODES, $state?->backupCodesLeft);
    }

    /**
     * A second app starts only with a code from the first.
     *
     * @throws HilosException When a command fails
     */
    public function testASecondAppNeedsAProof(): void
    {
        $this->connectFirstApp();

        $this->expectException(ValidationException::class);
        $this->act(
            self::ACCEPT_KEY,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO(null, false),
        );
    }

    /**
     * The first app needs a live confirmation on both of its steps, and neither writes without it (HIL-1138).
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testTheFirstAppNeedsAConfirmationOnBothSteps(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::PASSWORD, self::EMAIL);

        $this->assertRefusedAsExpired(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO(null, false),
        );
        $this->assertNull(Hilos::$db->secondFactors->unconfirmedOf(self::USER_ID), 'A refused start opens no enrolment');

        $this->confirmAddingAnApp(self::CONFIRMED_FOR_SECONDS);
        $start = $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO(null, false),
        );

        // The confirmation ran out while the person was scanning the code.
        $this->confirmAddingAnApp(-1);
        $this->assertRefusedAsExpired(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM,
            new ProfileSecondFactorEnrollConfirmActionDTO(
                (int)$start->authenticatorId,
                Totp::codeAt((string)Base32::decode((string)$start->secret), Totp::stepAt(time())),
                'Phone',
            ),
        );
        $this->assertSame([], Hilos::$db->secondFactors->confirmedOf(self::USER_ID));
        $this->assertSame([], Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
    }

    /**
     * A second app is let through by the gate on its own code: the connected app is the proof the
     * operation's own step asks for, so nothing is asked twice - and that code is still asked (HIL-1138).
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testASecondAppIsLetThroughOnItsOwnCode(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::PASSWORD, self::EMAIL);
        $this->confirmAddingAnApp(self::CONFIRMED_FOR_SECONDS);
        $secret = $this->connectFirstAppSecret();
        $this->confirmAddingAnApp(-1);

        try {
            $this->act(
                self::ACCEPT_KEY,
                HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
                new ProfileSecondFactorEnrollStartActionDTO(null, false),
            );
            self::fail('A second app without a code from the first must be refused');
        } catch (ValidationException $exception) {
            $this->assertSame(SecondFactorMessages::INVALID_CODE, $exception->getMessage(), 'The gate passed; the app code is asked');
        }

        $start = $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO($this->nextCodeOf($secret), false),
        );
        $this->assertNotNull($start->secret);
    }

    /**
     * Started again before its first code, the first app keeps only the latest enrolment: the
     * person's agent drops the earlier one before the next is started, so the form of the first QR
     * is refused as expired and the second is connected (HIL-1903).
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testStartingTheFirstAppAgainLeavesOnlyTheLatestEnrolment(): void
    {
        $first = $this->startApp(null);
        $second = $this->startApp(null);
        $this->assertNotSame($first->authenticatorId, $second->authenticatorId);
        $this->assertSame([(int)$second->authenticatorId], $this->unfinishedIds(), 'The second start dropped the first');

        try {
            $this->confirmApp($first);
            self::fail('The form of the dropped enrolment must be refused');
        } catch (ValidationException $exception) {
            $this->assertSame(SecondFactorMessages::SETUP_EXPIRED, $exception->getMessage());
        }

        $confirm = $this->confirmApp($second);
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $confirm->backupCodes ?? []);
        $connected = Hilos::$db->secondFactors->confirmedOf(self::USER_ID);
        $this->assertSame([(int)$second->authenticatorId], array_map(static fn (SecondFactor $factor): int => (int)$factor->id, $connected));
        $this->assertSame([], $this->unfinishedIds());
    }

    /**
     * A second app started on a code from the first drops only what an earlier start left
     * unfinished: the connected app stays as it was, and one new enrolment is started (HIL-1903).
     *
     * @throws HilosException When a command fails
     */
    public function testASecondAppDropsOnlyTheUnfinishedAndLeavesTheConnectedApp(): void
    {
        $secret = $this->connectFirstAppSecret();
        [$connected] = Hilos::$db->secondFactors->confirmedOf(self::USER_ID);
        // What an abandoned earlier start left, written past every agent's claim.
        $leftover = (int)Hilos::$db->secondFactors->actions->startEnrolment(self::USER_ID, 'Abandoned', Totp::newSecret())->id;

        $this->drain();
        $this->pressDeferred(
            'second-app',
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO($this->nextCodeOf($secret), false),
        );
        $this->carryPersonFrames($this->library);
        // Two hops, proof and then atomic enrollment: only the second answers the press.
        $ack = $this->acks()['second-app'] ?? null;
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $ack);
        $start = SecondFactorProfileReplyDTO::fromArray((array)$ack->reply);

        $this->assertNotSame($leftover, (int)$start->authenticatorId);
        $this->assertSame([(int)$start->authenticatorId], $this->unfinishedIds(), 'Only the new enrolment is unfinished');
        $after = Hilos::$db->secondFactors->confirmedOf(self::USER_ID);
        $this->assertSame([(int)$connected->id], array_map(static fn (SecondFactor $factor): int => (int)$factor->id, $after));
        $this->assertSame('Phone', $after[0]->label);
        $this->assertSame($secret, $after[0]->readSecret());
    }

    /**
     * Both starts commit their replacement at the owner before their answers return. Each answer
     * carries its own enrollment material, and only the final replacement remains unfinished.
     *
     * @throws HilosException When a command or a frame fails
     */
    public function testTwoStartsAtOnceEachCommitOneReplacementAndAnswerTheirOwnMaterial(): void
    {
        $this->drain();
        foreach (['start-a', 'start-b'] as $requestId) {
            $this->pressDeferred(
                $requestId,
                HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
                new ProfileSecondFactorEnrollStartActionDTO(null, false),
            );
        }
        [$log] = $this->logged(fn () => $this->carryPersonFrames($this->library));

        $this->assertStringNotContainsString('Action failed', $log, 'Both committed owner starts return without a library failure');
        $acks = $this->acks();
        $this->assertSame(['start-a', 'start-b'], array_keys($acks));
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $acks['start-a']);
        $started = SecondFactorProfileReplyDTO::fromArray((array)$acks['start-a']->reply);
        $this->assertNotNull($started->secret);
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $acks['start-b']);
        $replacement = SecondFactorProfileReplyDTO::fromArray((array)$acks['start-b']->reply);
        $this->assertNotSame($started->authenticatorId, $replacement->authenticatorId);
        $this->assertSame([(int)$replacement->authenticatorId], $this->unfinishedIds());
    }

    public function testAValidationRefusalDuringResumeRepliesAndLogsOnceAtInfo(): void
    {
        $action = HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START;
        $reason = 'Enrollment is no longer available';
        $this->drain();
        $this->pressDeferred('start-a', $action, new ProfileSecondFactorEnrollStartActionDTO(null, false));
        $this->library->commandsFailure = new ValidationException($reason);

        [$log, $errors] = $this->logged(fn () => $this->carryPersonFrames($this->library));

        $acks = $this->acks();
        $this->assertSame(['start-a'], array_keys($acks));
        $this->assertInstanceOf(PageActionErrorSignalData::class, $acks['start-a']);
        $this->assertSame($reason, $acks['start-a']->reason);

        $this->assertSame('', $errors);
        $host = $this->library->getId();
        $message = "[INFO] Action refused: host={$host}, action={$action}, exception=ValidationException, reason={$reason}";
        $this->assertMatchesRegularExpression('/\A\[[^\r\n\]]+\] ' . preg_quote($message, '/') . '\n\z/', $log);
    }

    /**
     * A read that fails while the person's agent's answer is judged fails the press that waits on it
     * - in the general words, with the detail left in the log, as a continuation that breaks does -
     * and no enrolment is started behind it (HIL-1903).
     *
     * @throws HilosException When a command or a frame fails
     */
    public function testAFailedLibraryContinuationLeavesTheCommittedOwnerEnrollmentIntact(): void
    {
        $this->drain();
        $this->pressDeferred(
            'start-a',
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO(null, false),
        );
        $failure = new DatabaseException('connection lost to the second-factor table');
        $this->library->commandsFailure = $failure;

        [$log, $errors] = $this->logged(fn () => $this->carryPersonFrames($this->library));

        $this->assertSame(1, substr_count($log, '[ERROR] Action failed'));
        $this->assertSame(1, substr_count($errors, 'Action failed'));
        $this->assertStringContainsString('connection lost to the second-factor table', $log);
        $this->assertStringContainsString(json_encode([
            ErrorConstants::CONTEXT_KEY_FILE => $failure->getFile(),
            ErrorConstants::CONTEXT_KEY_LINE => $failure->getLine(),
            ErrorConstants::CONTEXT_KEY_TRACE => $failure->getTraceAsString(),
        ], JSON_THROW_ON_ERROR), $errors);
        $acks = $this->acks();
        $this->assertSame(['start-a'], array_keys($acks));
        $this->assertInstanceOf(PageActionErrorSignalData::class, $acks['start-a']);
        $this->assertSame(SignalConstants::ACTION_FAILED_REASON, $acks['start-a']->reason);
        $this->assertCount(1, $this->unfinishedIds(), 'The owner committed before its answer was resumed');
    }

    /**
     * A drop the person's agent refuses refuses the start in the agent's words, and no enrolment is
     * started: what stood before stays, and no row is added (HIL-1903).
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testAStartWhoseDropTheAgentRefusesIsRefusedAndStartsNothing(): void
    {
        $leftover = (int)Hilos::$db->secondFactors->actions->startEnrolment(self::USER_ID, 'Abandoned', Totp::newSecret())->id;
        // The agent holds no claim any more, so the truth source refuses the drop it tries.
        TruthSourceRegistry::unregisterAgent($this->personAgent(self::USER_ID)->getId());

        try {
            $this->startApp(null);
            self::fail('A start the agent made no room for must be refused');
        } catch (ValidationException $exception) {
            $this->assertSame(SignalConstants::ACTION_FAILED_REASON, $exception->getMessage());
        }

        $this->assertSame([$leftover], $this->unfinishedIds());
        $this->assertSame([], Hilos::$db->secondFactors->confirmedOf(self::USER_ID));
    }

    /**
     * New backup codes replace the old set through the person's agent: the agent drops the old set,
     * and the new one is issued on its answer and is the answer of the press (HIL-1904).
     *
     * @throws HilosException When a command fails
     */
    public function testNewCodesReplaceTheOldSetThroughThePersonsAgent(): void
    {
        $secret = $this->connectFirstAppSecret($old);
        $this->drain();

        $renewed = $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
            new ProfileSecondFactorCodesRenewActionDTO($this->nextCodeOf($secret), false),
        );

        $codes = $renewed->backupCodes ?? [];
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $codes);
        $this->assertNull(Hilos::$db->secondFactorBackupCodes->findUnused(self::USER_ID, BackupCodeGenerator::normalize($old[0])));
        $this->assertNotNull(Hilos::$db->secondFactorBackupCodes->findUnused(self::USER_ID, BackupCodeGenerator::normalize($codes[0])));
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
        $this->assertSame(SecondFactorSettings::DEFAULT_BACKUP_CODES, $this->lastState()?->backupCodesLeft);
    }

    /**
     * Both renewals commit at the owner before their answers return. Each answer carries the
     * codes that operation committed, and only the final replacement remains stored.
     *
     * @throws HilosException When a command or a frame fails
     */
    public function testTwoRenewalsAtOnceEachAnswerTheirOwnCommittedSet(): void
    {
        $secret = $this->connectFirstAppSecret($first);
        $this->drain();
        $this->pressDeferred(
            'renew-a',
            HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
            new ProfileSecondFactorCodesRenewActionDTO($this->nextCodeOf($secret), false),
        );
        // Two app codes of one step do not pass the replay guard, so the other press proves with a backup code.
        $this->pressDeferred(
            'renew-b',
            HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
            new ProfileSecondFactorCodesRenewActionDTO($first[0], true),
        );
        [$log] = $this->logged(fn () => $this->carryPersonFrames($this->library));

        $this->assertStringNotContainsString('Action failed', $log, 'Both committed owner replacements return without a library failure');
        $acks = $this->acks();
        $this->assertSame(['renew-a', 'renew-b'], array_keys($acks));
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $acks['renew-a']);
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $acks['renew-b']);
        $codes = SecondFactorProfileReplyDTO::fromArray((array)$acks['renew-a']->reply)->backupCodes ?? [];
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $codes);
        $replacement = SecondFactorProfileReplyDTO::fromArray((array)$acks['renew-b']->reply)->backupCodes;
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $replacement);
        $this->assertNotSame($codes, $replacement);
        $this->assertNull(Hilos::$db->secondFactorBackupCodes->findUnused(self::USER_ID, BackupCodeGenerator::normalize($codes[0])));
        $this->assertNotNull(Hilos::$db->secondFactorBackupCodes->findUnused(self::USER_ID, BackupCodeGenerator::normalize($replacement[0])));
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
    }

    /**
     * A drop the person's agent refuses refuses the renewal in the agent's words, and the old codes
     * stay as they were (HIL-1904); that the drop itself was refused shows in the agent's line in its
     * error stream.
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testARenewalWhoseDropTheAgentRefusesKeepsTheOldCodes(): void
    {
        $secret = $this->connectFirstAppSecret($codes);
        $agentId = $this->personAgent(self::USER_ID)->getId();
        // The agent keeps its claim on the apps, so the app code passes, and loses the one on the
        // codes, so the truth source refuses the drop it tries.
        TruthSourceRegistry::unregister(HilosDbContext::secondFactorBackupCodes, $agentId);

        $this->takeAgentErrors($agentId);
        [$log, $errors] = $this->logged(function () use ($secret): void {
            try {
                $this->profileReply(
                    HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
                    new ProfileSecondFactorCodesRenewActionDTO($this->nextCodeOf($secret), false),
                );
                self::fail('A renewal the agent dropped nothing for must be refused');
            } catch (ValidationException $exception) {
                $this->assertSame(SignalConstants::ACTION_FAILED_REASON, $exception->getMessage());
            }
        });

        $this->assertSame(1, substr_count($this->takeAgentErrors($agentId), 'Second factor of #' . self::USER_ID . ' failed:'));
        $this->assertDoesNotMatchRegularExpression('/Action (?:failed|refused)/', $log);
        $this->assertStringNotContainsString('Action failed', $errors);
        $this->assertNotNull(Hilos::$db->secondFactorBackupCodes->findUnused(self::USER_ID, BackupCodeGenerator::normalize($codes[0])));
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
    }

    /**
     * The library receives committed codes without a creation claim of its own.
     *
     * @throws HilosException When a command or a frame fails
     */
    public function testCodeIssueSucceedsWithoutALibraryCreationClaim(): void
    {
        $secret = $this->connectFirstAppSecret();
        $this->drain();
        $this->pressDeferred(
            'renew-a',
            HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW,
            new ProfileSecondFactorCodesRenewActionDTO($this->nextCodeOf($secret), false),
        );

        // The library has no creation claim; the personal owner commits the set in its own frame.
        [$log] = $this->logged(fn () => ExecutionContext::run(
            new ExecutionFrame(agentId: $this->library->getId()),
            fn () => $this->carryPersonFrames($this->library),
        ));

        $this->assertStringNotContainsString('Action failed', $log);
        $acks = $this->acks();
        $this->assertSame(['renew-a'], array_keys($acks));
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $acks['renew-a']);
        $codes = SecondFactorProfileReplyDTO::fromArray((array)$acks['renew-a']->reply)->backupCodes;
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $codes);
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
        $this->assertSame(SecondFactorSettings::DEFAULT_BACKUP_CODES, $this->lastState()?->backupCodesLeft);
    }

    /**
     * The last app takes the whole factor with it - and the trust of every browser that skipped it,
     * in the person's agent's transaction (HIL-1407) - and the holder is told.
     *
     * @throws HilosException When a command fails
     */
    public function testTheLastAppTakesTheFactorWithIt(): void
    {
        $secret = $this->connectFirstAppSecret();
        $this->drain();
        $factor = Hilos::$db->secondFactors->confirmedOf(self::USER_ID)[0];
        $sessionId = $this->trustThisBrowser();

        $this->act(
            self::ACCEPT_KEY,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE,
            new ProfileSecondFactorRemoveActionDTO((int)$factor->id, $this->nextCodeOf($secret), false),
        );

        $this->assertSame([], Hilos::$db->secondFactors->confirmedOf(self::USER_ID));
        $this->assertSame([], Hilos::$db->secondFactorBackupCodes->listByUser(self::USER_ID));
        $this->assertFalse(Hilos::$db->secondFactorTrusts->isTrusted($sessionId, self::USER_ID, 30));
        $this->assertContains(HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_OFF, $this->queuedNames());
    }

    /**
     * A removal waits the default, announces itself with the link, and the link cancels it once.
     *
     * @throws HilosException When a command fails
     */
    public function testARemovalIsCanceledByItsLinkOnce(): void
    {
        $this->connectFirstApp();
        $factorId = Hilos::$db->secondFactors->confirmedOf(self::USER_ID)[0]->id;
        $backupCodes = Hilos::$db->secondFactorBackupCodes->entriesOf(self::USER_ID);
        $this->assertCount(SecondFactorSettings::DEFAULT_BACKUP_CODES, $backupCodes);
        $this->drain();

        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());

        $reset = Hilos::$db->secondFactorResets->liveOf(self::USER_ID);
        $this->assertNotNull($reset);
        $this->assertEqualsWithDelta(
            SecondFactorSettings::DEFAULT_RESET_WAIT_DAYS * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
            $reset->effectiveAt - $reset->requestedAt,
            2 * TimeConstants::MS_PER_SECOND,
        );
        $storedToken = $reset->readCancelToken();
        $this->assertNotNull($storedToken);
        $expectedUrl = 'https://primary.example.test:8443/auth/second-factor/cancel?token=' . $storedToken;
        $announcement = $this->announcement(SecondFactorNotificationType::RESET_REQUESTED);
        $this->assertNotNull($announcement);
        $this->assertSame($expectedUrl, $announcement->data['url'] ?? null);
        $this->assertStringEndsWith($expectedUrl, (string)$announcement->body);
        $token = $this->tokenOf($announcement);
        $this->assertSame($storedToken, $token);
        $this->assertNotContains($token, $reset->toArray());

        $resetId = (int)$reset->id;
        $deadline = $reset->effectiveAt;
        $dueIds = [];
        foreach (Hilos::$db->secondFactorResets->dueBy($deadline) as $due) {
            $dueIds[] = (int)$due->id;
        }
        $this->assertContains($resetId, $dueIds);

        $this->act('accept-anyone', HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK, new SecondFactorResetCancelLinkActionDTO($token));
        $this->assertNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID));
        $dueIds = [];
        foreach (Hilos::$db->secondFactorResets->dueBy($deadline) as $due) {
            $dueIds[] = (int)$due->id;
        }
        $this->assertNotContains($resetId, $dueIds);
        $this->assertNotNull($this->announcement(SecondFactorNotificationType::RESET_CANCELED));
        $this->assertNull($this->announcement(SecondFactorNotificationType::RESET_COMPLETED));
        $factors = Hilos::$db->secondFactors->confirmedOf(self::USER_ID);
        $this->assertCount(1, $factors);
        $this->assertSame($factorId, $factors[0]->id);
        $this->assertEquals($backupCodes, Hilos::$db->secondFactorBackupCodes->entriesOf(self::USER_ID));

        $this->expectException(ValidationException::class);
        $this->act('accept-anyone', HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK, new SecondFactorResetCancelLinkActionDTO($token));
    }

    /**
     * dueBy takes a live removal at its deadline and not one millisecond before, a repeated
     * request names that deadline's date, and the profile repeats the stored milliseconds.
     */
    public function testDueBoundaryAndProfileKeepTheStoredMilliseconds(): void
    {
        $this->connectFirstApp();
        $this->drain();
        $this->act(
            self::ACCEPT_KEY,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST,
            new ProfileSecondFactorResetRequestActionDTO(),
        );

        $stored = Database::sql(
            'SELECT `id`, `requested_at`, `effective_at` FROM `hilos_second_factor_reset` WHERE `user_id` = ?',
            [self::USER_ID],
        )->firstRow();
        $this->assertNotNull($stored);
        $resetId = (int)$stored['id'];
        $requestedAt = (int)$stored['requested_at'];
        $effectiveAt = (int)$stored['effective_at'];
        $profile = $this->lastState()?->reset;
        $this->assertNotNull($profile);
        $this->assertSame($requestedAt, $profile[SecondFactorStateSignalData::requestedAt]);
        $this->assertSame($effectiveAt, $profile[SecondFactorStateSignalData::effectiveAt]);

        $deadline = 1767312000123;
        Database::sqlRun(
            'UPDATE `hilos_second_factor_reset` SET `effective_at` = ? WHERE `id` = ?',
            [$deadline, $resetId],
        );
        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        try {
            $this->act(
                self::ACCEPT_KEY,
                HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST,
                new ProfileSecondFactorResetRequestActionDTO(),
            );
            $this->fail('A second removal request must be refused');
        } catch (ValidationException $exception) {
            $this->assertSame(
                sprintf(SecondFactorMessages::RESET_ALREADY_REQUESTED, '2026-01-02 00:00:00'),
                $exception->getMessage(),
            );
        }

        $due = [];
        foreach (Hilos::$db->secondFactorResets->dueBy($deadline) as $reset) {
            $due[] = (int)$reset->id;
        }
        $this->assertSame([$resetId], $due);
        $early = [];
        foreach (Hilos::$db->secondFactorResets->dueBy($deadline - 1) as $reset) {
            $early[] = (int)$reset->id;
        }
        $this->assertSame([], $early);
    }

    /**
     * The sweep carries a due removal out and reminds of one still waiting; the removal carried out
     * takes the browser trust with the factor (HIL-1407).
     *
     * @throws HilosException When a command or the sweep fails
     * @throws DatabaseException When the backdating write fails
     */
    public function testTheSweepCarriesOutAndReminds(): void
    {
        $this->connectFirstApp();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $firstToken = $this->tokenOf($this->announcement(SecondFactorNotificationType::RESET_REQUESTED));
        Database::sqlRun(
            'UPDATE `hilos_second_factor_reset` SET `notified_at` = ? WHERE `user_id` = ?',
            [TimeHelper::nowMs() - 2 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND, self::USER_ID],
        );
        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        $this->drain();

        $this->tick();
        $reminder = $this->announcement(SecondFactorNotificationType::RESET_REMINDER);
        $this->assertNotNull($reminder);
        $this->assertSame($firstToken, $this->tokenOf($reminder));
        $reminderUrl = $reminder->data['url'] ?? null;
        $this->assertIsString($reminderUrl);
        $this->assertStringContainsString($reminderUrl, (string)$reminder->body);
        $this->assertNotNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID), 'A reminder carries nothing out');

        Database::sqlRun(
            'UPDATE `hilos_second_factor_reset` SET `effective_at` = ? WHERE `user_id` = ?',
            [TimeHelper::nowMs() - 60 * TimeConstants::MS_PER_SECOND, self::USER_ID],
        );
        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        $sessionId = $this->trustThisBrowser();
        $this->tick();

        $this->assertSame([], Hilos::$db->secondFactors->confirmedOf(self::USER_ID));
        $this->assertFalse(Hilos::$db->secondFactorTrusts->isTrusted($sessionId, self::USER_ID, 30));
        $this->assertNotNull($this->announcement(SecondFactorNotificationType::RESET_COMPLETED));
    }

    /**
     * The link in a reminder cancels the removal, and does so only once.
     *
     * @throws HilosException When a command or the sweep fails
     * @throws DatabaseException When the backdating write fails
     */
    public function testAReminderLinkCancelsTheRemoval(): void
    {
        $this->connectFirstApp();
        $this->requestAndAgeTheNotice();
        $this->tick();
        $reset = Hilos::$db->secondFactorResets->liveOf(self::USER_ID);
        $this->assertNotNull($reset);
        $storedToken = $reset->readCancelToken();
        $this->assertNotNull($storedToken);
        $expectedUrl = 'https://primary.example.test:8443/auth/second-factor/cancel?token=' . $storedToken;
        $reminder = $this->announcement(SecondFactorNotificationType::RESET_REMINDER);
        $this->assertNotNull($reminder);
        $this->assertSame($expectedUrl, $reminder->data['url'] ?? null);
        $this->assertStringEndsWith($expectedUrl, (string)$reminder->body);
        $token = $this->tokenOf($reminder);
        $this->assertSame($storedToken, $token);

        $this->act('accept-anyone', HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK, new SecondFactorResetCancelLinkActionDTO($token));
        $this->assertNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID));

        $this->expectException(ValidationException::class);
        $this->act('accept-anyone', HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK, new SecondFactorResetCancelLinkActionDTO($token));
    }

    /**
     * The first notice's link still cancels after a reminder has repeated it.
     *
     * @throws HilosException When a command or the sweep fails
     * @throws DatabaseException When the backdating write fails
     */
    public function testTheFirstLinkStillWorksAfterAReminder(): void
    {
        $this->connectFirstApp();
        $firstToken = $this->requestAndAgeTheNotice();
        $this->tick();
        $this->assertSame($firstToken, $this->tokenOf($this->announcement(SecondFactorNotificationType::RESET_REMINDER)));

        $this->act(
            'accept-anyone',
            HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK,
            new SecondFactorResetCancelLinkActionDTO($firstToken),
        );
        $this->assertNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID));
    }

    /**
     * A standing removal with no token fails the tick and is not marked sent.
     *
     * @throws HilosException When a command fails
     * @throws DatabaseException When the backdating write fails
     */
    public function testAReminderWithoutATokenFailsTheTick(): void
    {
        $this->connectFirstApp();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $stale = TimeHelper::nowMs() - 2 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND;
        Database::sqlRun(
            'UPDATE `hilos_second_factor_reset` SET `cancel_token` = NULL, `notified_at` = ? WHERE `user_id` = ?',
            [$stale, self::USER_ID],
        );
        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        $this->drain();
        $this->library->onStart();

        try {
            $this->library->onTick();
            $this->fail('A standing removal with no cancel token must fail the tick');
        } catch (LogicException) {
        }

        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        $reset = Hilos::$db->secondFactorResets->liveOf(self::USER_ID);
        $this->assertNotNull($reset);
        $this->assertSame($stale, $reset->notifiedAt);
        $this->assertNull($reset->readCancelToken());
        $this->assertNull($this->announcement(SecondFactorNotificationType::RESET_REMINDER));
    }

    /**
     * A reminder answer can outlive its removal or its token; both keep the same invariant refusal.
     *
     * @throws HilosException When the fixture row or the answer cannot be handled
     */
    public function testAMarkedReminderWithoutItsRemovalOrTokenKeepsTheRefusal(): void
    {
        $reset = Hilos::$db->secondFactorResets->actions->request(self::USER_ID, 2082758400000, 'cancel-token');
        Database::sqlRun('UPDATE `hilos_second_factor_reset` SET `cancel_token` = NULL WHERE `id` = ?', [(int)$reset->id]);
        self::assertArrayNotHasKey(9999, Hilos::$db->secondFactorResets);
        $this->drain();

        foreach ([9999, (int)$reset->id] as $resetId) {
            $request = new UserSecondFactorResetRemindSignalData(
                self::USER_ID,
                $resetId,
                self::SESSION_CREATED_AT,
                HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REMIND_DONE,
            );
            try {
                $this->library->onSignalAgent(
                    new AgentSignalData(new UserSecondFactorResetRemindDoneSignalData($request, true, null, null, null)),
                    'test',
                    HilosSignalConstants::HILOS_USER_SECOND_FACTOR_RESET_REMIND_DONE,
                );
                self::fail('A marked removal without its cancel token must refuse the reminder');
            } catch (LogicException $failure) {
                self::assertSame('A standing second-factor removal ' . $resetId . ' has no cancel token', $failure->getMessage());
            }
            self::assertNull($this->announcement(SecondFactorNotificationType::RESET_REMINDER));
        }
    }

    /**
     * A longer wait applies at once; a shorter one waits for the wait in force.
     *
     * @throws HilosException When a command fails
     */
    public function testAShorterWaitWaitsForTheOneInForce(): void
    {
        $this->setWait(20);
        $this->assertSame(20, $this->lastState()?->resetWait[SecondFactorStateSignalData::days] ?? null);

        $this->setWait(3);
        $state = $this->lastState();
        $this->assertSame(20, $state?->resetWait[SecondFactorStateSignalData::days] ?? null);
        $this->assertSame(3, $state?->resetWait[SecondFactorStateSignalData::pendingDays] ?? null);

        $this->expectException(ValidationException::class);
        $this->setWait(SecondFactorSettings::DEFAULT_RESET_WAIT_MAX_DAYS + 1);
    }

    /**
     * A chosen wait is fanned once, to the person's two tabs and to no neighbor, and says what each page, served by the
     * person's agent, answers after it (HIL-2700). The tabs joined the group by their pages' answers alone.
     */
    public function testAChosenWaitReachesBothPagesServedByThePersonsAgent(): void
    {
        $previousApp = Hilos::appClass();
        $previousBrowser = Hilos::$browser;
        SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
        Hilos::$sr = new TestProjectSignalRouter(SecondFactorResetTestApp::class);
        $rt = new SecondFactorResetTabsTestRtContext();
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        SecondFactorResetTestApp::initBrowser(new SecondFactorResetTestBrowser());
        $neighborId = SecondFactorResetTabsTestRtContext::NEIGHBOR_ID;
        Database::sqlRun("INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Neighbor')", [$neighborId]);
        $this->seedWireAppAndCodes();
        $socket = new GroupSocketFixture();
        try {
            foreach ([self::ACCEPT_KEY, SecondFactorResetTabsTestRtContext::SIGN_IN_TAB, SecondFactorResetTabsTestRtContext::NEIGHBOR_TAB] as $tab) {
                $socket->open($tab);
            }
            $security = $this->answeredSection($socket, SecondFactorResetSecurityTestPage::class, self::ACCEPT_KEY, self::USER_ID);
            $signIn = $this->answeredSection(
                $socket, SecondFactorResetSignInTestPage::class, SecondFactorResetTabsTestRtContext::SIGN_IN_TAB, self::USER_ID,
            );
            $this->answeredSection($socket, SecondFactorResetSecurityTestPage::class, SecondFactorResetTabsTestRtContext::NEIGHBOR_TAB, $neighborId);
            self::assertSame($security, $signIn);
            self::assertCount(1, $security[SecondFactorStateSignalData::authenticators]);
            self::assertSame(8, $security[SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);

            $this->setWait(20);

            $published = array_values(array_filter(
                $socket->drain(),
                static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_SECOND_FACTOR_STATE,
            ));
            self::assertCount(1, $published);
            self::assertInstanceOf(WebSocketSignalData::class, $published[0]->data);
            self::assertSame(SecondFactorGroup::forUser(self::USER_ID), $published[0]->data->targetGroup);
            self::assertEqualsCanonicalizing(
                [self::ACCEPT_KEY, SecondFactorResetTabsTestRtContext::SIGN_IN_TAB],
                array_map(static function (Destination $destination): string {
                    self::assertInstanceOf(WebSocketDestination::class, $destination);

                    return $destination->acceptKey;
                }, $socket->router->localClientDestinations($published[0])),
            );

            $changed = $security;
            $changed[SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days] = 20;
            self::assertSame($changed, $published[0]->data->data->toArray());
            self::assertSame(
                $changed,
                $this->answeredSection($socket, SecondFactorResetSecurityTestPage::class, self::ACCEPT_KEY, self::USER_ID),
            );
            self::assertSame($changed, $this->answeredSection(
                $socket, SecondFactorResetSignInTestPage::class, SecondFactorResetTabsTestRtContext::SIGN_IN_TAB, self::USER_ID,
            ));
        } finally {
            $socket->close();
            $previousApp::initBrowser($previousBrowser);
            if ($previousBrowser === null) {
                Hilos::resetBrowser();
            }
        }
    }

    /**
     * While the administrator has the second factor turned off, the section refuses every action of
     * its own with one sentence, and only calling off the removal under way still works (HIL-1303).
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testWhileTurnedOffTheSectionRefusesAllButCallingOffARemoval(): void
    {
        $secret = $this->connectFirstAppSecret();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $factorId = (int)Hilos::$db->secondFactors->confirmedOf(self::USER_ID)[0]->id;
        $this->drain();
        Hilos::$setting = new SettingsAccessor(SecondFactorResetTurnedOffTestCatalog::class);

        $refused = [
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START => new ProfileSecondFactorEnrollStartActionDTO(
                $this->nextCodeOf($secret),
                false,
            ),
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM => new ProfileSecondFactorEnrollConfirmActionDTO(
                $factorId,
                $this->nextCodeOf($secret),
                'Tablet',
            ),
            HilosSignalConstants::PROFILE_SECOND_FACTOR_REMOVE => new ProfileSecondFactorRemoveActionDTO(
                $factorId,
                $this->nextCodeOf($secret),
                false,
            ),
            HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_SHOW => new ProfileSecondFactorCodesShowActionDTO($this->nextCodeOf($secret), false),
            HilosSignalConstants::PROFILE_SECOND_FACTOR_CODES_RENEW => new ProfileSecondFactorCodesRenewActionDTO($this->nextCodeOf($secret), false),
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET => new ProfileSecondFactorResetWaitSetActionDTO(20),
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST => new ProfileSecondFactorResetRequestActionDTO(),
        ];
        foreach ($refused as $action => $dto) {
            try {
                $this->act(self::ACCEPT_KEY, $action, $dto);
                self::fail("{$action} must be refused while the second factor is turned off");
            } catch (ValidationException $exception) {
                $this->assertSame(SecondFactorMessages::TURNED_OFF_BY_ADMIN, $exception->getMessage(), $action);
            }
        }
        $this->assertCount(1, Hilos::$db->secondFactors->confirmedOf(self::USER_ID), 'The app stays as it was');
        $this->assertNotNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID), 'The removal stays as it was');

        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_CANCEL, new ProfileSecondFactorResetCancelActionDTO());

        $this->assertNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID), 'Calling off the removal still works');
    }

    /**
     * The letter's link still calls a removal off while the second factor is turned off (HIL-1303).
     *
     * @throws HilosException When a command fails
     */
    public function testTheLinkStillCallsOffARemovalWhileTurnedOff(): void
    {
        $this->connectFirstApp();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $token = $this->tokenOf($this->announcement(SecondFactorNotificationType::RESET_REQUESTED));
        Hilos::$setting = new SettingsAccessor(SecondFactorResetTurnedOffTestCatalog::class);

        $this->act('accept-anyone', HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK, new SecondFactorResetCancelLinkActionDTO($token));

        $this->assertNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID));
    }

    /**
     * A removal asked for before the second factor was turned off is carried out on time (HIL-1303).
     *
     * @throws HilosException When a command or the sweep fails
     * @throws DatabaseException When the backdating write fails
     */
    public function testARemovalAskedBeforeItWasTurnedOffIsCarriedOutOnTime(): void
    {
        $this->connectFirstApp();
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        Hilos::$setting = new SettingsAccessor(SecondFactorResetTurnedOffTestCatalog::class);
        Database::sqlRun(
            'UPDATE `hilos_second_factor_reset` SET `effective_at` = ? WHERE `user_id` = ?',
            [TimeHelper::nowMs() - 60 * TimeConstants::MS_PER_SECOND, self::USER_ID],
        );
        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        $this->drain();

        $this->tick();

        $this->assertSame([], Hilos::$db->secondFactors->confirmedOf(self::USER_ID));
        $this->assertNull(Hilos::$db->secondFactorResets->liveOf(self::USER_ID));
        $this->assertNotNull($this->announcement(SecondFactorNotificationType::RESET_COMPLETED));
    }

    private function publishedStateFrame(): string
    {
        $frames = array_values(array_filter(
            $this->queued(),
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_SECOND_FACTOR_STATE,
        ));
        self::assertCount(1, $frames);
        $publication = $frames[0];
        self::assertSame(SignalTypeConstants::WS_GROUP, $publication->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $publication->data);
        self::assertSame(SecondFactorGroup::forUser(self::USER_ID), $publication->data->targetGroup);

        return WireContractServer::frame($publication);
    }

    /** @param array<string, mixed> $data Independent input submitted from the signed-in profile */
    private function profileWireRequest(string $action, array $data): WebSocketActionSignalDTO
    {
        return new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $data, '1');
    }

    /** @param class-string<ActionPayloadDTO> $payloadClass Reader registered by the users library */
    private function readProfileRequest(WebSocketActionSignalDTO $request, string $payloadClass): Closure
    {
        return fn (WireContractCase $case) => $this->withSessionWireTopology(
            fn () => $this->assertSessionWireRequest($case, $this->library, $request, $payloadClass),
        );
    }

    private function proveProfileReply(WireContractCase $case, WebSocketActionSignalDTO $request): void
    {
        $this->withSessionWireTopology(fn () => $case->assertSent($this->sessionReplyFrame(
            $this->library,
            $request,
            null,
            $this->carryProfileReplies(...),
        )));
    }

    private function turnedOffProfileReply(WebSocketActionSignalDTO $request): Closure
    {
        return function (WireContractCase $case) use ($request): void {
            $previous = Hilos::$setting;
            Hilos::$setting = new SettingsAccessor(SecondFactorResetTurnedOffTestCatalog::class);
            try {
                $this->proveProfileReply($case, $request);
            } finally {
                Hilos::$setting = $previous;
            }
        };
    }

    /** The submitted backup code will be spent by the personal agent during the action. */
    private function seedWireAppAndCodes(): SecondFactor
    {
        $app = Hilos::$db->secondFactors->actions->startEnrolment(self::USER_ID, 'Phone', 'JBSWY3DPEHPK3PXP');
        $app->actions->confirm('Phone');
        Hilos::$db->secondFactorBackupCodes->actions->issueSet(self::USER_ID, ['abcdefghjk', 'mnpqrstuvw']);

        return $app;
    }

    private function proveConfirmedApp(WireContractCase $case, bool $first): void
    {
        $secret = 'JBSWY3DPEHPK3PXP';
        $app = $this->asPerson(self::USER_ID, static function () use ($secret, $first): SecondFactor {
            $factors = Hilos::$db->secondFactors->actions;
            $factors->deleteForUser(self::USER_ID);
            if (!$first) {
                $factors->startEnrolment(self::USER_ID, 'Phone', 'MFRGGZDFMZTWQ2LK')->actions->confirm('Phone');
            }

            return $factors->startEnrolment(self::USER_ID, 'Work phone', $secret);
        });
        $this->proveProfileReply($case, $this->profileWireRequest(HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM, [
            'authenticatorId' => (int)$app->id,
            'code' => Totp::codeAt((string)Base32::decode($secret), Totp::stepAt(time())),
            'label' => 'Work phone',
        ]));
    }

    /** @return list<SignalDTO> Actual outgoing frames after the personal agent and library have answered */
    private function carryProfileReplies(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            $ask = $data instanceof AgentSignalData ? $data->data : null;
            if ($ask instanceof UserSecondFactorEnrollStartSignalData) {
                self::assertSame(self::USER_ID, $ask->userId);
                $material = new SecondFactorEnrollmentData(
                    7,
                    'JBSWY3DPEHPK3PXP',
                    'otpauth://totp/Example:Phone?secret=JBSWY3DPEHPK3PXP&issuer=Example',
                );
                $done = new UserSecondFactorEnrollStartDoneSignalData($ask, $material, null, null, null);
                $this->library->onSignalAgent(new AgentSignalData(data: $done), 'test', $ask->replySignal);
            } elseif ($ask instanceof UserSecondFactorCodesIssueSignalData) {
                self::assertSame(self::USER_ID, $ask->userId);
                $done = new UserSecondFactorCodesIssueDoneSignalData($ask, ['xyz23-45678', 'pqrst-vwxyz'], null, null, null);
                $this->library->onSignalAgent(new AgentSignalData(data: $done), 'test', $ask->replySignal);
            } elseif (isset(AbstractUserAgent::AGENT_SIGNALS[$name])) {
                $this->deliverToPerson($signal);
            } elseif ($data instanceof AgentSignalData && self::isPersonAnswer($name)) {
                $this->library->onSignalAgent($data, 'test', $name);
            } else {
                $frames[] = $signal;
            }
        }

        return $frames;
    }

    /**
     * Asks a removal and makes its first notice old enough to remind.
     *
     * @return string Token the first notice carried
     * @throws HilosException When the request fails
     * @throws DatabaseException When the backdating write fails
     */
    private function requestAndAgeTheNotice(): string
    {
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_REQUEST, new ProfileSecondFactorResetRequestActionDTO());
        $token = $this->tokenOf($this->announcement(SecondFactorNotificationType::RESET_REQUESTED));
        Database::sqlRun(
            'UPDATE `hilos_second_factor_reset` SET `notified_at` = ? WHERE `user_id` = ?',
            [TimeHelper::nowMs() - 2 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND, self::USER_ID],
        );
        Hilos::$db->secondFactorResets->getObjectCollection()?->clearInMemory();
        Hilos::$db->secondFactorResets->clearCache();
        $this->drain();

        return $token;
    }

    /**
     * @param ?NotificationEmitSignalData $announcement Announcement that should carry the cancel link
     * @return string Token the link carried
     */
    private function tokenOf(?NotificationEmitSignalData $announcement): string
    {
        $url = $announcement?->data['url'] ?? null;
        $this->assertIsString($url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $token = $query[SecondFactorResetNotifier::TOKEN_PARAM] ?? null;
        $this->assertIsString($token);

        return $token;
    }

    /**
     * Connects the first app and answers its backup codes.
     *
     * @return list<string> Backup codes the enrolment issued
     * @throws HilosException When a command fails
     */
    private function connectFirstApp(): array
    {
        $this->connectFirstAppSecret($codes);

        return $codes;
    }

    /**
     * Connects the first app and answers its secret.
     *
     * @param ?list<string> $codes Receives the backup codes the enrolment issued
     * @return string Base32 secret of the app
     * @throws HilosException When a command fails
     */
    private function connectFirstAppSecret(?array &$codes = null): string
    {
        $start = $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO(null, false),
        );
        $secret = (string)$start->secret;
        $confirm = $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM,
            new ProfileSecondFactorEnrollConfirmActionDTO(
                (int)$start->authenticatorId,
                Totp::codeAt((string)Base32::decode($secret), Totp::stepAt(time())),
                'Phone',
            ),
        );
        $codes = $confirm->backupCodes ?? [];

        return $secret;
    }

    /**
     * Submits one profile action and asserts the gate refused it as unconfirmed.
     *
     * @param string $action Action wire name
     * @param ProfileSecondFactorEnrollStartActionDTO|ProfileSecondFactorEnrollConfirmActionDTO $dto Action payload
     * @throws HilosException When the command fails for another reason
     */
    private function assertRefusedAsExpired(
        string $action,
        ProfileSecondFactorEnrollStartActionDTO|ProfileSecondFactorEnrollConfirmActionDTO $dto,
    ): void {
        try {
            $this->act(self::ACCEPT_KEY, $action, $dto);
        } catch (ValidationException $exception) {
            $this->assertSame(StepUpMessages::EXPIRED, $exception->getMessage());

            return;
        }

        self::fail("{$action} must be refused without a confirmation");
    }

    /**
     * Seeds this browser's confirmation of connecting an app, live for or expired since the given seconds.
     *
     * @param int $secondsLeft Seconds the confirmation has left; negative for one that ran out
     * @throws HilosException When the confirmation row cannot be written
     */
    private function confirmAddingAnApp(int $secondsLeft): void
    {
        Hilos::$db->stepUps->actions->confirm(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            self::USER_ID,
            StepUpOperationKey::ADD_AUTHENTICATOR_APP,
            TimeHelper::nowMs() + $secondsLeft * TimeConstants::MS_PER_SECOND,
        );
    }

    /**
     * @param string $secret Base32 secret
     * @return string The code of the step after the current one, which the replay guard has not seen
     */
    private function nextCodeOf(string $secret): string
    {
        return Totp::codeAt((string)Base32::decode($secret), Totp::stepAt(time()) + 1);
    }

    /**
     * Raises or drops the device-key table the session integration base does not otherwise need.
     *
     * @param bool $down Drop the table when true, create it when false
     * @throws DatabaseException When the stub statement fails
     */
    private static function runPasskeyStub(bool $down): void
    {
        // external-boundary: the up stub has no suffix in its file name
        $suffix = $down ? '_down' : '';
        $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_hilos_passkey_credential{$suffix}.sql";
        Database::sqlRun((string)file_get_contents($stub));
    }

    /**
     * @param int $days Wait to choose
     * @throws HilosException When the command fails
     */
    private function setWait(int $days): void
    {
        $this->act(self::ACCEPT_KEY, HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET, new ProfileSecondFactorResetWaitSetActionDTO($days));
    }

    /**
     * Subscribes a tab to a profile page at its person's own agent and applies what the answer queued, its join included.
     *
     * @param GroupSocketFixture $socket Socket master the tab is open at
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Page to subscribe to
     * @param string $acceptKey Tab that subscribes
     * @param int $userId Person behind it, whose agent serves the page
     * @return array<string, mixed> Second-factor section of the one page answer
     */
    private function answeredSection(GroupSocketFixture $socket, string $pageClass, string $acceptKey, int $userId): array
    {
        $this->asPerson(
            $userId,
            static fn (AbstractUserAgent $agent) => new $pageClass($agent)->onSubscribe($acceptKey, new PageRouteParams([])),
        );
        $answers = array_values(array_filter(
            $socket->drain(),
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE,
        ));
        self::assertCount(1, $answers);
        self::assertInstanceOf(WebSocketSignalData::class, $answers[0]->data);
        self::assertSame($acceptKey, $answers[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $answers[0]->data->data);
        self::assertSame($pageClass::PAGE, $answers[0]->data->data->pageKey);

        return $answers[0]->data->data->payload->toArray()[PagePayload::data][AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION];
    }

    /**
     * Runs one action of the profile or the link the way the dispatcher runs a tracked one, the
     * person's agent writing what it asks.
     *
     * @param string $acceptKey Tab that submits
     * @param string $action Action wire name
     * @param ActionPayloadDTO $dto Action payload
     * @return ?array<string, mixed> Reply the browser was answered with, or null when it was answered with nothing
     * @throws ValidationException When the library or the person's agent refuses
     * @throws HilosException When a command or a frame fails for another reason
     */
    private function act(string $acceptKey, string $action, ActionPayloadDTO $dto): ?array
    {
        return $this->runTracked($this->library, $acceptKey, $action, $dto);
    }

    /**
     * Runs one action of the profile and reads its reply.
     *
     * @param string $action Action wire name
     * @param ActionPayloadDTO $dto Action payload
     * @return SecondFactorProfileReplyDTO What the profile was answered with
     * @throws ValidationException When the library or the person's agent refuses
     * @throws HilosException When a command or a frame fails for another reason
     */
    private function profileReply(string $action, ActionPayloadDTO $dto): SecondFactorProfileReplyDTO
    {
        $reply = $this->act(self::ACCEPT_KEY, $action, $dto);
        $this->assertNotNull($reply, "{$action} answers the profile with a reply");

        return SecondFactorProfileReplyDTO::fromArray($reply);
    }

    /**
     * Starts connecting an app from the profile.
     *
     * @param ?string $proofCode Code of a connected app, or null for the first app
     * @return SecondFactorProfileReplyDTO The enrolment, its secret and otpauth address
     * @throws ValidationException When the library or the person's agent refuses
     * @throws HilosException When a command or a frame fails for another reason
     */
    private function startApp(?string $proofCode): SecondFactorProfileReplyDTO
    {
        return $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_START,
            new ProfileSecondFactorEnrollStartActionDTO($proofCode, false),
        );
    }

    /**
     * Confirms the enrolment a start was answered with, by the current code of its secret.
     *
     * @param SecondFactorProfileReplyDTO $start What the start was answered with
     * @return SecondFactorProfileReplyDTO What the confirmation was answered with
     * @throws ValidationException When the library or the person's agent refuses
     * @throws HilosException When a command or a frame fails for another reason
     */
    private function confirmApp(SecondFactorProfileReplyDTO $start): SecondFactorProfileReplyDTO
    {
        return $this->profileReply(
            HilosSignalConstants::PROFILE_SECOND_FACTOR_ENROLL_CONFIRM,
            new ProfileSecondFactorEnrollConfirmActionDTO(
                (int)$start->authenticatorId,
                Totp::codeAt((string)Base32::decode((string)$start->secret), Totp::stepAt(time())),
                'Phone',
            ),
        );
    }

    /**
     * @return list<int> Ids of the person's enrolments started and not confirmed, read afresh
     * @throws HilosException When the lookup fails
     */
    private function unfinishedIds(): array
    {
        $ids = [];
        foreach (Hilos::$db->secondFactors->listByUser(self::USER_ID) as $factor) {
            if ($factor->confirmedAt === null) {
                $ids[] = (int)$factor->id;
            }
        }

        return $ids;
    }

    /**
     * Presses one profile action the way the dispatcher runs a tracked one, and leaves the frame it
     * asks of the person's agent on the queue, undelivered.
     *
     * @param string $requestId Request the press is tracked under
     * @param string $action Action wire name
     * @param ActionPayloadDTO $dto Action payload
     * @throws HilosException When the command fails
     */
    private function pressDeferred(string $requestId, string $action, ActionPayloadDTO $dto): void
    {
        $this->library->beginActionDispatch($requestId);
        try {
            $this->library->onAgentAction(self::ACCEPT_KEY, $action, $dto);
            $this->assertTrue($this->library->actionReplyDeferred(), "{$action} waits on the person's agent");
        } finally {
            $this->library->endActionDispatch();
        }
    }

    /**
     * Captures both process log streams with level prefixes in the main stream.
     *
     * @param Closure(): void $step What to run
     * @return array{string, string} Main log and error log
     * @throws HilosException When the step fails
     */
    private function logged(Closure $step): array
    {
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-second-factor-reset-log');
        $errorLogFile = (string)tempnam(sys_get_temp_dir(), 'hilos-second-factor-reset-error');
        $settings = [];
        foreach (['logFile', 'errorLogFile', 'showLogLevel', 'writeLevel'] as $name) {
            $property = new ReflectionProperty(Logger::class, $name);
            $settings[$name] = [$property, $property->getValue()];
        }
        try {
            Logger::setLogFile($logFile);
            Logger::setErrorLogFile($errorLogFile);
            Logger::setShowLogLevel(true);
            Logger::setWriteLevel(LogLevel::Info);
            $step();

            return [(string)file_get_contents($logFile), (string)file_get_contents($errorLogFile)];
        } finally {
            foreach ($settings as [$property, $value]) {
                $property->setValue(null, $value);
            }
            unlink($logFile);
            unlink($errorLogFile);
        }
    }

    /**
     * Reads and clears what an agent wrote to its error stream, which {@see logged()} leaves out: an agent's
     * line goes to a stream file of its own beside the log file, not into the log file.
     *
     * @param string $agentId Agent whose error stream to take
     * @return string What the agent wrote to its error stream since the last take
     */
    private function takeAgentErrors(string $agentId): string
    {
        $path = AgentLogStream::pathFor(sys_get_temp_dir(), $agentId, true);
        if (!is_file($path)) {
            return '';
        }
        $lines = (string)file_get_contents($path);
        unlink($path);

        return $lines;
    }

    /**
     * @return array<string, PageActionSuccessSignalData|PageActionErrorSignalData> Action acks queued since the last drain, by request;
     *     a request answered twice fails the case, so an early empty success in a later hop is not taken for the last word
     */
    private function acks(): array
    {
        $acks = [];
        foreach ($this->queued() as $signal) {
            $payload = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($payload instanceof PageActionSuccessSignalData || $payload instanceof PageActionErrorSignalData) {
                $this->assertNotNull($payload->requestId);
                $this->assertArrayNotHasKey($payload->requestId, $acks, "Request {$payload->requestId} is answered once");
                $acks[$payload->requestId] = $payload;
            }
        }

        return $acks;
    }

    /**
     * Runs the users library's tick from a fresh start and carries the sweep's frames to the person's agent and back.
     *
     * @throws HilosException When the sweep or a frame fails
     */
    private function tick(): void
    {
        $this->library->onStart();
        $this->library->onTick();
        $this->carryPersonFrames($this->library);
    }

    /**
     * @return ?SecondFactorStateSignalData The last section fanned since the last drain
     */
    private function lastState(): ?SecondFactorStateSignalData
    {
        $state = null;
        foreach ($this->queued() as $signal) {
            if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof SecondFactorStateSignalData) {
                $state = $signal->data->data;
            }
        }

        return $state;
    }

    /**
     * @param string $type Notification type
     * @return ?NotificationEmitSignalData The last announcement of that type since the last drain
     */
    private function announcement(string $type): ?NotificationEmitSignalData
    {
        $found = null;
        foreach ($this->queued() as $signal) {
            $payload = $signal->data;
            if ($payload instanceof AgentSignalData && $payload->data instanceof NotificationEmitSignalData
                && $payload->data->type === $type) {
                $found = $payload->data;
            }
        }

        return $found;
    }

    /**
     * @return list<string> Names of the signals queued since the last drain
     */
    private function queuedNames(): array
    {
        return array_map(static fn ($signal): string => $signal->signalName->getName(), $this->queued());
    }

    /**
     * @return list<SignalDTO> Every signal queued since the last drain
     */
    private function queued(): array
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->seen[] = $signal;
        }

        return $this->seen;
    }

    /**
     * Drops every signal queued so far.
     */
    private function drain(): void
    {
        $this->queued();
        $this->seen = [];
    }

    /**
     * Trusts the person's browser to skip the factor for a month, the way a sign-in let through does.
     *
     * @return int Session row of the trusted browser
     * @throws HilosException When the session cannot be read or the trust cannot be written
     */
    private function trustThisBrowser(): int
    {
        $sessionId = (int)Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->id;
        Hilos::$db->secondFactorTrusts->actions->trust(
            $sessionId,
            self::USER_ID,
            TimeHelper::nowMs() + 30 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
            TimeHelper::nowMs(),
        );
        $this->assertTrue(Hilos::$db->secondFactorTrusts->isTrusted($sessionId, self::USER_ID, 30));

        return $sessionId;
    }
}

/**
 * The second-factor catalog with the second factor turned off for the installation (HIL-1303).
 */
final class SecondFactorResetTurnedOffTestCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Catalog with the second factor turned off
     */
    public static function getCatalog(): array
    {
        $catalog = SecondFactorSettingsCatalog::getCatalog();
        $catalog[SecondFactorSettings::ENABLED_KEY][SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE] = false;

        return $catalog;
    }
}

/**
 * Runtime with the one signed-in tab of the person under test.
 */
final class SecondFactorResetTestRtContext extends RtContext
{
    public function configure(): void
    {
        $connections = SecondFactorResetTestConnections::init();
        $connections->add(SecondFactorResetTestConnection::create('accept-profile', 88, 'cc00000000000000000000000000cc94'));
        $this->_stateCollections[SecondFactorResetTestConnections::RT_COLLECTION] = $connections;
    }
}

/**
 * Runtime with two tabs of the person under test and one of a neighbor, and the view a group join reads them by.
 */
final class SecondFactorResetTabsTestRtContext extends RtContext
{
    public const string SIGN_IN_TAB = 'accept-profile-sign-in';
    public const string NEIGHBOR_TAB = 'accept-profile-neighbor';
    public const int NEIGHBOR_ID = 89;

    public function configure(): void
    {
        $connections = SecondFactorResetTestConnections::init();
        $connections->add(SecondFactorResetTestConnection::create('accept-profile', 88, 'cc00000000000000000000000000cc94'));
        $connections->add(SecondFactorResetTestConnection::create(self::SIGN_IN_TAB, 88, 'cc00000000000000000000000000cc94'));
        $connections->add(SecondFactorResetTestConnection::create(self::NEIGHBOR_TAB, self::NEIGHBOR_ID));
        $this->_stateCollections[SecondFactorResetTestConnections::RT_COLLECTION] = $connections;
        $this->setRepresent(SecondFactorResetTestConnections::RT_COLLECTION, SecondFactorResetTestConnectionsView::class);
    }
}

/**
 * Read-only view of the connections of the fixture project.
 */
final class SecondFactorResetTestConnectionsView extends ViewHilosSessionConnections
{
    /**
     * @param RtState $state Backing state row
     * @return SecondFactorResetTestConnectionItem View item over the row
     */
    protected function createRtItem(RtState $state): SecondFactorResetTestConnectionItem
    {
        /** @var SecondFactorResetTestConnection $state */
        return new SecondFactorResetTestConnectionItem($state);
    }
}

/** @extends ViewHilosSessionConnection<SecondFactorResetTestConnection> */
final class SecondFactorResetTestConnectionItem extends ViewHilosSessionConnection
{
}

/**
 * Resolves the person behind a tab from its connection row.
 */
final class SecondFactorResetTestBrowser extends BrowserContext
{
    /**
     * @param string $acceptKey Connection
     * @return ConnectionIdentity Person its row names
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(Hilos::$rt?->connectionsRegistry()[$acceptKey]?->userId);
    }
}

/**
 * Serves the two profile sections the person's tabs are open on.
 */
abstract class SecondFactorResetTestApp extends Hilos
{
    public const array PAGES = [
        SecondFactorResetSecurityTestPage::PAGE => SecondFactorResetSecurityTestPage::class,
        SecondFactorResetSignInTestPage::PAGE => SecondFactorResetSignInTestPage::class,
    ];
}

final class SecondFactorResetSecurityTestPage extends AbstractHilosProfileSecurityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

final class SecondFactorResetSignInTestPage extends AbstractHilosProfileSignInPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];
}

/**
 * Users library of the fixture project, which creates and names nobody.
 */
final class SecondFactorResetTestLibrary extends AbstractUsersLibraryAgent
{
    /** @var ?Throwable Failure every use of the second-factor commands raises, or null while they are served */
    public ?Throwable $commandsFailure = null;

    /**
     * @return SecondFactorCommands The commands, unless a case made them fail
     * @throws Throwable The failure a case armed
     */
    protected function secondFactorCommands(): SecondFactorCommands
    {
        if ($this->commandsFailure !== null) {
            throw $this->commandsFailure;
        }

        return parent::secondFactorCommands();
    }

    /**
     * @param string $displayName Name the new account would be created with
     * @param ?string $themePick Guest theme choice, or null when not chosen
     * @param ?int $languageId Stored language ID; null when not chosen
     * @param ?int $localeId Stored regional dialect ID; null when not chosen
     * @return int Never returns
     * @throws LogicException Always: these cases register nobody
     */
    public function createUser(
        string $displayName,
        ?string $themePick,
        ?int $languageId = null,
        ?int $localeId = null,
    ): int {
        throw new LogicException('the second-factor cases register nobody');
    }

    /**
     * @param int $userId Account to name
     * @return ?string Always null
     */
    public function displayNameOf(int $userId): ?string
    {
        return null;
    }
}

/**
 * Session-stage connection collection of the fixture project.
 */
final class SecondFactorResetTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'secondFactorResetTestConnections';

    public const string STATE_CLASS = SecondFactorResetTestConnection::class;
}

/**
 * Session-stage connection row of the fixture project, adding nothing of its own.
 */
final class SecondFactorResetTestConnection extends HilosSessionConnection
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
