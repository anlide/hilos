<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\SecurityNotice\SecurityNotificationType;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Weekday;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\HilosNotifier;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Users\AdminCommandConstants;
use Hilos\Users\DTO\AccountAdminSetSignalData;
use Hilos\Users\DTO\AccountBlockSetSignalData;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminWriteDoneSignalData;
use Hilos\Users\DTO\UserAdminWriteSignalData;
use Hilos\Users\DTO\UserBlockWriteDoneSignalData;
use Hilos\Users\DTO\UserBlockWriteSignalData;
use Hilos\Users\DTO\UserRenameDoneSignalData;
use Hilos\Users\DTO\UserRenameSignalData;
use Hilos\Users\DTO\UserSessionsRestateSignalData;
use Hilos\Users\DTO\UserThemePickWriteDoneSignalData;
use Hilos\Users\DTO\UserThemePickWriteSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteDoneSignalData;
use Hilos\Users\DTO\UserTimeZoneWriteSignalData;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use Hilos\Utils\Helpers\TimeHelper;
use ReflectionProperty;

/**
 * The ordinary edits of one person are written by that person's agent and by nobody else (HIL-1404).
 *
 * The libraries keep judging and what follows, but their claims over the person's row no longer
 * reach an edit: the users library that renames somebody itself is refused by the truth source,
 * and the same rename handed to the person's agent goes through. The agent writes the name with
 * its journal row, the admin flag and the block, and answers every frame - the sessions library
 * finishes only on that answer. Two removals of the last two administrators crossing each other
 * are told apart by the mark the sessions library keeps while a revoke or a block is on its way:
 * the second request is refused while both database rows still say active administrator.
 *
 * Every writer runs in its own frame and under the claims its own class declares, and the frames
 * between them are carried by the case.
 */
final class UserAgentPersonEditsIntegrationTest extends HilosSessionIntegrationTestCase
{
    use PersonAgentFrames;

    /** Accept key standing in for the admin's browser. */
    private const string ACCEPT_KEY = 'accept-1';
    private const array I18N_TABLES = ['hilos_language', 'hilos_country', 'hilos_locale'];
    private const string REFERENCE_OWNER = 'test-agent:person-edits-reference';

    private PersonEditsTestUsersLibrary $users;

    private PersonEditsTestSessionsLibrary $sessions;

    private ?SignalRouter $previousRouter = null;

    /** @var ?HilosNotifier Notifier the suite had, put back so this file does not decide the next one */
    private ?HilosNotifier $previousNotify = null;

    /** Runtime restored after a case mounts its administrator browsers. */
    private ?RtContext $previousRt = null;

    private string $previousAppClass;

    /**
     * @throws HilosException When the schema reset or the context build fails
     */
    protected function setUp(): void
    {
        parent::setUp();

        self::runI18nStubs(down: true);
        self::runI18nStubs(down: false);
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PersonEditsTestHilos::class);
        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::REFERENCE_OWNER);
        }
        $this->seedI18nReference();

        $this->previousRouter = Hilos::$sr;
        $this->previousNotify = Hilos::$notify;
        $this->previousRt = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        Hilos::$notify = new HilosNotifier();
        $this->users = new PersonEditsTestUsersLibrary();
        $this->sessions = new PersonEditsTestSessionsLibrary();
        OwnershipDeclaration::claimDb($this->users::class, $this->users->getId());
        OwnershipDeclaration::claimDb($this->sessions::class, $this->sessions->getId());
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        foreach ([$this->users->getId(), $this->sessions->getId()] as $agentId) {
            TruthSourceRegistry::unregisterAgent($agentId);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agentId));
        }
        TruthSourceRegistry::unregisterAgent(self::REFERENCE_OWNER);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        self::runI18nStubs(down: true);
        Hilos::$notify = $this->previousNotify;
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;

        parent::tearDown();
    }

    /**
     * @throws HilosException When a fixture row cannot be written or read
     */
    public function testTheUsersLibraryRenamingAPersonItselfIsRefused(): void
    {
        $userId = self::seedPerson('Ada', admin: false);

        try {
            ExecutionContext::run(
                new ExecutionFrame(agentId: $this->users->getId()),
                static fn () => Hilos::$db->users[$userId]->actions->rename('Grace'),
            );
            self::fail('The users library must not edit a person past their agent');
        } catch (WriteNotAllowedException $refusal) {
            self::assertStringContainsString($this->users->getId(), $refusal->getMessage());
        }

        self::assertSame('Ada', self::personRow($userId)['name']);
    }

    /** @throws HilosException When a fixture row cannot be written or read */
    public function testTheUsersLibraryCannotWriteAPersonsThemePick(): void
    {
        $userId = self::seedPerson('Ada', admin: false);

        $this->expectException(WriteNotAllowedException::class);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->users->getId()),
            static fn () => Hilos::$db->users[$userId]->actions->setThemePick('dark'),
        );
    }

    /** @throws HilosException When a fixture row cannot be written or a frame fails */
    public function testTheAgentWritesTheThemePickAndAnswersTheCoordinator(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $ask = new UserThemePickWriteSignalData($userId, 'dark', 'theme_pick_done', self::ACCEPT_KEY, 'req-1', 'theme_pick', 'Saved');

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, $ask));
        $this->assertThemeRestate($userId);

        $answer = $this->answer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $answer);
        self::assertNull($answer->error);
        self::assertSame($ask->toArray(), $answer->ask->toArray());
        self::assertSame('dark', self::personRow($userId)['theme_pick']);
        self::assertNull(self::personRow($userId)['last_activity']);

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, $ask));
        $repeatRestate = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($repeatRestate);
        self::assertSame(HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, $repeatRestate->signalName->getName());
        $repeatSignal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($repeatSignal);
        self::assertSame('theme_pick_done', $repeatSignal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $repeatSignal->data);
        $repeatAnswer = $repeatSignal->data->data;
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $repeatAnswer);
        self::assertNull($repeatAnswer->error);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The unchanged choice emits only restate and its answer');
        self::assertSame('dark', self::personRow($userId)['theme_pick']);
    }

    /** @throws HilosException When a fixture row or theme frame fails */
    public function testTheFirstAdoptionWinsOverAQueuedLaterChoiceAndExplicitWritingCanChangeIt(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $first = $this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, new UserThemePickWriteSignalData(
            $userId, 'dark', 'theme_pick_done', self::ACCEPT_KEY, 'first', HilosSignalConstants::HILOS_THEME_ADOPT, null, true,
        ));
        $late = $this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, new UserThemePickWriteSignalData(
            $userId, 'light', 'theme_pick_done', self::ACCEPT_KEY, 'late', HilosSignalConstants::HILOS_THEME_ADOPT, null, true,
        ));

        $this->deliverToPerson($first);
        $this->assertThemeRestate($userId);
        $firstAnswer = $this->answer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $firstAnswer);
        self::assertNull($firstAnswer->error);
        self::assertSame('dark', self::personRow($userId)['theme_pick']);

        $this->deliverToPerson($late);
        $lateRestate = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($lateRestate);
        self::assertSame(HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, $lateRestate->signalName->getName());
        $lateAnswer = $this->answer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $lateAnswer);
        self::assertNull($lateAnswer->error);
        self::assertTrue($lateAnswer->ask->adoptOnly);
        self::assertSame('dark', self::personRow($userId)['theme_pick']);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A conditional skip must not write the row');

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, new UserThemePickWriteSignalData(
            $userId, 'system', 'theme_pick_done', self::ACCEPT_KEY, 'explicit', 'theme_pick', null,
        )));
        $this->assertThemeRestate($userId);
        $explicitAnswer = $this->answer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $explicitAnswer);
        self::assertNull($explicitAnswer->error);
        self::assertSame('system', self::personRow($userId)['theme_pick']);
        self::assertNull(self::personRow($userId)['last_activity']);
    }

    /** @throws HilosException When a fixture row or theme frame fails */
    public function testAdoptionPreservesEachAlreadyChosenPosition(): void
    {
        foreach (['light', 'dark', 'system'] as $pick) {
            $userId = self::seedPerson('Ada', admin: false);
            Database::sqlRun('UPDATE `hilos_user` SET `theme_pick` = ? WHERE `id` = ?', [$pick, $userId]);

            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, new UserThemePickWriteSignalData(
                $userId, $pick === 'dark' ? 'light' : 'dark', 'theme_pick_done', self::ACCEPT_KEY, null,
                HilosSignalConstants::HILOS_THEME_ADOPT, null, true,
            )));

            $restate = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($restate);
            self::assertSame(HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, $restate->signalName->getName());
            $answer = $this->answer('theme_pick_done');
            self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $answer);
            self::assertNull($answer->error);
            self::assertSame($pick, self::personRow($userId)['theme_pick']);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        }
    }

    /** @throws HilosException When a fixture row cannot be written or a frame fails */
    public function testTheThemePickOfAFoldedAccountIsRefused(): void
    {
        $userId = self::seedFoldedPerson('Folded');
        $ask = new UserThemePickWriteSignalData($userId, 'dark', 'theme_pick_done', self::ACCEPT_KEY, null, 'theme_pick', null, true);

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, $ask));

        $answer = $this->onlyAnswer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $answer);
        self::assertSame($ask->toArray(), $answer->ask->toArray());
        self::assertSame(AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE, $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
        self::assertNull(self::personRow($userId)['theme_pick']);
    }

    /**
     * An adoption that would only skip a choice already made is still refused for a folded account:
     * the late frame meets the entry check, not the skip, so nothing is restated or chosen.
     *
     * @throws HilosException When a fixture row cannot be written or a frame fails
     */
    public function testAnAdoptionOnAFoldedAccountThatAlreadyChoseIsRefusedRatherThanSkipped(): void
    {
        $userId = self::seedFoldedPerson('Folded');
        Database::sqlRun('UPDATE `hilos_user` SET `theme_pick` = ?, `theme_pick_initialized` = 1 WHERE `id` = ?', ['light', $userId]);
        $ask = new UserThemePickWriteSignalData(
            $userId, 'dark', 'theme_pick_done', self::ACCEPT_KEY, null, HilosSignalConstants::HILOS_THEME_ADOPT, null, true,
        );

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, $ask));

        $answer = $this->onlyAnswer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $answer);
        self::assertSame($ask->toArray(), $answer->ask->toArray());
        self::assertSame(AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE, $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
        self::assertSame('light', self::personRow($userId)['theme_pick']);
        self::assertSame(1, (int)self::personRow($userId)['theme_pick_initialized']);
    }

    /** @throws HilosException When a frame or fixture query fails */
    public function testTheThemePickOfAMissingPersonIsRefused(): void
    {
        $userId = self::seedPerson('Gone', admin: false);
        Database::sqlRun('DELETE FROM `hilos_user` WHERE `id` = ?', [$userId]);
        $ask = new UserThemePickWriteSignalData($userId, 'dark', 'theme_pick_done', self::ACCEPT_KEY, null, 'theme_pick', null);

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE, $ask));

        $answer = $this->onlyAnswer('theme_pick_done');
        self::assertInstanceOf(UserThemePickWriteDoneSignalData::class, $answer);
        self::assertSame($ask->toArray(), $answer->ask->toArray());
        self::assertSame("No such user: {$userId}", $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
    }

    /** @throws HilosException When fixture rows cannot be written or a frame fails */
    public function testAThemePickFrameForAnotherPersonIsRefused(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $otherId = self::seedPerson('Grace', admin: false);

        $this->expectException(AgentException::class);
        $this->asPerson($userId, static fn ($agent) => $agent->onSignalAgent(
            new AgentSignalData(data: new UserThemePickWriteSignalData(
                $otherId, 'dark', 'theme_pick_done', self::ACCEPT_KEY, null, 'theme_pick', null,
            )),
            '',
            HilosSignalConstants::HILOS_USER_THEME_PICK_WRITE,
        ));
    }

    /** Exact IANA names, aliases and explicit reset persist without touching activity time. */
    public function testTheOwnerWritesExactTimeZonesAndResetAndRestatesIdempotentRepeats(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $activity = 1790858096000;
        Database::sqlRun('UPDATE `hilos_user` SET `last_activity` = ? WHERE `id` = ?', [$activity, $userId]);

        foreach (['UTC', 'Europe/Warsaw', 'US/Eastern', null] as $timeZone) {
            $ask = new UserTimeZoneWriteSignalData(
                $userId, $timeZone, HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE,
                self::ACCEPT_KEY, 'request-time-zone', 'time_zone', 'Saved',
            );
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE, $ask));
            $this->assertThemeRestate($userId);
            $answer = $this->answer(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE);
            self::assertInstanceOf(UserTimeZoneWriteDoneSignalData::class, $answer);
            self::assertNull($answer->error);
            self::assertSame($ask, $answer->ask);
            self::assertSame($timeZone, self::personRow($userId)['time_zone']);
            self::assertSame($activity, self::personRow($userId)['last_activity']);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE, $ask));
            $repeatRestate = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($repeatRestate);
            self::assertSame(HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, $repeatRestate->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $repeatRestate->data);
            self::assertInstanceOf(UserSessionsRestateSignalData::class, $repeatRestate->data->data);
            self::assertSame($userId, $repeatRestate->data->data->userId);
            $repeatDone = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($repeatDone);
            self::assertSame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE, $repeatDone->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $repeatDone->data);
            self::assertInstanceOf(UserTimeZoneWriteDoneSignalData::class, $repeatDone->data->data);
            self::assertNull($repeatDone->data->data->error);
            self::assertSame($ask, $repeatDone->data->data->ask);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The unchanged value must not sync the row');
            self::assertSame($timeZone, self::personRow($userId)['time_zone']);
            self::assertSame($activity, self::personRow($userId)['last_activity']);
        }
    }

    /** Validation is exact and happens before mutating the saved row or the cached object. */
    public function testInvalidTimeZonesReturnPublicRefusalsWithoutRestatingOrChangingThePerson(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $activity = 1790858096000;
        Database::sqlRun(
            'UPDATE `hilos_user` SET `time_zone` = ?, `last_activity` = ? WHERE `id` = ?',
            ['Europe/Warsaw', $activity, $userId],
        );

        foreach (['Unknown/Zone', '', '+02:00', ' UTC', 'UTC ', "\tUTC\n", 'europe/warsaw'] as $invalid) {
            $ask = new UserTimeZoneWriteSignalData(
                $userId, $invalid, HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE,
                self::ACCEPT_KEY, null, 'time_zone', null,
            );
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE, $ask));
            $next = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($next);
            self::assertSame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE, $next->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $next->data);
            self::assertInstanceOf(UserTimeZoneWriteDoneSignalData::class, $next->data->data);
            self::assertSame('Choose a valid IANA time zone or Automatic.', $next->data->data->error);
            self::assertNull($next->data->data->errorType);
            self::assertNull($next->data->data->errorDetail);
            self::assertSame($ask, $next->data->data->ask);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A refused write must not restate or sync');
            self::assertSame('Europe/Warsaw', self::personRow($userId)['time_zone']);
            self::assertSame($activity, self::personRow($userId)['last_activity']);
            self::assertSame('Europe/Warsaw', Hilos::$db->users[$userId]->timeZone);
        }
    }

    /** Both a library and another person's owner are refused before validation or mutation. */
    public function testForeignExecutionFramesCannotWriteAPersonsTimeZoneDirectly(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $otherId = self::seedPerson('Grace', admin: false);
        $otherAgent = $this->personAgent($otherId);

        foreach ([$this->users->getId(), $otherAgent->getId()] as $foreignId) {
            foreach (['UTC', ''] as $timeZone) {
                try {
                    ExecutionContext::run(
                        new ExecutionFrame(agentId: $foreignId),
                        static fn () => Hilos::$db->users[$userId]->actions->setTimeZone($timeZone),
                    );
                    self::fail('A foreign frame must not edit the time zone');
                } catch (WriteNotAllowedException $refusal) {
                    self::assertStringContainsString($foreignId, $refusal->getMessage());
                }
                self::assertNull(self::personRow($userId)['time_zone']);
                self::assertNull(self::personRow($userId)['last_activity']);
                self::assertNull(Hilos::$db->users[$userId]->timeZone);
            }
        }
    }

    /** An ask delivered to the wrong owner cannot retarget either person's row. */
    public function testATimeZoneFrameForAnotherPersonIsRefused(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $otherId = self::seedPerson('Grace', admin: false);
        try {
            $this->asPerson($userId, static fn ($agent) => $agent->onSignalAgent(
                new AgentSignalData(data: new UserTimeZoneWriteSignalData(
                    $otherId, 'UTC', HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE,
                    self::ACCEPT_KEY, null, 'time_zone', null,
                )),
                '',
                HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE,
            ));
            self::fail('A time-zone ask must stay addressed to the same person');
        } catch (AgentException $refusal) {
            self::assertStringContainsString("user #{$otherId} reached the agent of user #{$userId}", $refusal->getMessage());
        }
        self::assertNull(self::personRow($userId)['time_zone']);
        self::assertNull(self::personRow($otherId)['time_zone']);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @throws HilosException When a frame or fixture query fails */
    public function testATimeZoneOfAMissingPersonIsRefusedBeforeTheWriteAndTheRestate(): void
    {
        $userId = self::seedPerson('Gone', admin: false);
        Database::sqlRun('DELETE FROM `hilos_user` WHERE `id` = ?', [$userId]);
        $ask = new UserTimeZoneWriteSignalData(
            $userId, 'UTC', HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE, self::ACCEPT_KEY, null, 'time_zone', null,
        );

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE, $ask));

        $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE);
        self::assertInstanceOf(UserTimeZoneWriteDoneSignalData::class, $answer);
        self::assertSame($ask, $answer->ask);
        self::assertSame("No such user: {$userId}", $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
    }

    /** @throws HilosException When a fixture row cannot be written or a frame fails */
    public function testATimeZoneOfAFoldedAccountIsRefusedBeforeTheWriteAndTheRestate(): void
    {
        $userId = self::seedFoldedPerson('Folded');
        $activity = 1790858096000;
        Database::sqlRun(
            'UPDATE `hilos_user` SET `time_zone` = ?, `last_activity` = ? WHERE `id` = ?',
            ['Europe/Warsaw', $activity, $userId],
        );
        $ask = new UserTimeZoneWriteSignalData(
            $userId, 'UTC', HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE, self::ACCEPT_KEY, null, 'time_zone', null,
        );

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE, $ask));

        $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_TIME_ZONE_WRITE_DONE);
        self::assertInstanceOf(UserTimeZoneWriteDoneSignalData::class, $answer);
        self::assertSame($ask, $answer->ask);
        self::assertSame(AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE, $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
        self::assertSame('Europe/Warsaw', self::personRow($userId)['time_zone']);
        self::assertSame($activity, self::personRow($userId)['last_activity']);
        self::assertSame('Europe/Warsaw', Hilos::$db->users[$userId]->timeZone);
    }

    /** Exact language and locale persist without touching activity time. */
    public function testTheOwnerWritesExactLanguageAndLocaleAndRestatesIdempotentRepeats(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $activity = 1790858096000;
        Database::sqlRun('UPDATE `hilos_user` SET `last_activity` = ? WHERE `id` = ?', [$activity, $userId]);

        foreach ([
            [1, 1],
            [1, null],
        ] as [$languageId, $localeId]) {
            $ask = new UserLanguageWriteSignalData(
                $userId, $languageId, $localeId, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
                self::ACCEPT_KEY, 'request-language', 'language', 'Saved',
            );
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, $ask));
            $this->assertThemeRestate($userId);
            $answer = $this->answer(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $answer);
            self::assertNull($answer->error);
            self::assertSame($ask, $answer->ask);
            self::assertSame($languageId, self::personRow($userId)['language_id']);
            self::assertSame($localeId, self::personRow($userId)['locale_id']);
            self::assertSame($activity, self::personRow($userId)['last_activity']);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            // Repeated write with unchanged values restates without modifying the row.
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, $ask));
            $repeatRestate = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($repeatRestate);
            self::assertSame(HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, $repeatRestate->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $repeatRestate->data);
            self::assertInstanceOf(UserSessionsRestateSignalData::class, $repeatRestate->data->data);
            self::assertSame($userId, $repeatRestate->data->data->userId);
            $repeatDone = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($repeatDone);
            self::assertSame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE, $repeatDone->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $repeatDone->data);
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $repeatDone->data->data);
            self::assertNull($repeatDone->data->data->error);
            self::assertSame($ask, $repeatDone->data->data->ask);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The unchanged value must not sync the row');
            self::assertSame($languageId, self::personRow($userId)['language_id']);
            self::assertSame($localeId, self::personRow($userId)['locale_id']);
            self::assertSame($activity, self::personRow($userId)['last_activity']);
        }
    }

    /** A foreign frame cannot mutate language or locale. */
    public function testAForeignFrameCannotSetLanguage(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $otherId = self::seedPerson('Grace', admin: false);
        $otherAgent = $this->personAgent($otherId);

        foreach ([$this->users->getId(), $otherAgent->getId()] as $foreignId) {
            try {
                ExecutionContext::run(
                    new ExecutionFrame(agentId: $foreignId),
                    static fn () => Hilos::$db->users[$userId]->actions->setLanguage(1, 1),
                );
                self::fail('A foreign frame must not edit the language');
            } catch (WriteNotAllowedException $refusal) {
                self::assertStringContainsString($foreignId, $refusal->getMessage());
            }
            self::assertNull(self::personRow($userId)['language_id']);
            self::assertNull(self::personRow($userId)['locale_id']);
            self::assertNull(self::personRow($userId)['last_activity']);
            self::assertNull(Hilos::$db->users[$userId]->languageId);
            self::assertNull(Hilos::$db->users[$userId]->localeId);
        }
    }

    /** An ask delivered to the wrong owner cannot retarget either person's row. */
    public function testALanguageFrameForAnotherPersonIsRefused(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $otherId = self::seedPerson('Grace', admin: false);
        try {
            $this->asPerson($userId, static fn ($agent) => $agent->onSignalAgent(
                new AgentSignalData(data: new UserLanguageWriteSignalData(
                    $otherId, 1, 1, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
                    self::ACCEPT_KEY, null, 'language', null,
                )),
                '',
                HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE,
            ));
            self::fail('The agent must reject a language write naming another person');
        } catch (AgentException $refusal) {
            self::assertStringContainsString("user #{$otherId} reached the agent of user #{$userId}", $refusal->getMessage());
        }

        self::assertNull(self::personRow($otherId)['language_id']);
        self::assertNull(self::personRow($otherId)['locale_id']);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @throws HilosException When a frame or fixture query fails */
    public function testALanguageOfAMissingPersonIsRefusedBeforeTheWriteAndTheRestate(): void
    {
        $userId = self::seedPerson('Gone', admin: false);
        Database::sqlRun('DELETE FROM `hilos_user` WHERE `id` = ?', [$userId]);
        $ask = new UserLanguageWriteSignalData(
            $userId, 1, 1, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE, self::ACCEPT_KEY, null, 'language', null,
        );

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, $ask));

        $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
        self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $answer);
        self::assertSame($ask, $answer->ask);
        self::assertSame("No such user: {$userId}", $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
    }

    /** When the I18N feature is not declared, language write is refused. */
    public function testLanguageChoiceWithoutI18nFeatureIsRefused(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PersonEditsWithoutI18nTestHilos::class);
        try {
            $userId = self::seedPerson('Ada', admin: false);
            $ask = new UserLanguageWriteSignalData(
                $userId, 1, 1, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
                self::ACCEPT_KEY, 'req-no-i18n', 'language', 'Saved',
            );
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, $ask));
            $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $answer);
            self::assertSame('Language choice is not available here.', $answer->error);
            self::assertNull(self::personRow($userId)['language_id']);
            self::assertNull(self::personRow($userId)['locale_id']);
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PersonEditsTestHilos::class);
        }
    }

    /** A disabled language or an unknown language is refused. */
    public function testDisabledOrUnknownLanguageIsRefused(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        foreach ([2, 999] as $disabledOrUnknownLanguageId) {
            $ask = new UserLanguageWriteSignalData(
                $userId, $disabledOrUnknownLanguageId, null, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
                self::ACCEPT_KEY, 'req-lang-off', 'language', 'Saved',
            );
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, $ask));
            $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $answer);
            self::assertSame('Choose a language that is switched on.', $answer->error);
            self::assertNull(self::personRow($userId)['language_id']);
        }
    }

    /** A disabled locale, an unknown locale or a locale belonging to another language is refused. */
    public function testDisabledOrMismatchedLocaleIsRefused(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        // 3 is disabled locale ($disabledLocale), 2 is locale of language 2 ($deLocale), 999 is unknown
        foreach ([3, 2, 999] as $invalidLocaleId) {
            $ask = new UserLanguageWriteSignalData(
                $userId, 1, $invalidLocaleId, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
                self::ACCEPT_KEY, 'req-loc-off', 'language', 'Saved',
            );
            $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE, $ask));
            $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $answer);
            self::assertSame('Choose a region of this language that is switched on.', $answer->error);
            self::assertNull(self::personRow($userId)['locale_id']);
        }
    }

    /**
     * @throws HilosException When a fixture row cannot be written or a frame fails
     */
    public function testTheAgentWritesTheNameAndItsJournalRowAndAnswersWithTheRow(): void
    {
        $adminId = self::seedPerson('Root', admin: true);
        $userId = self::seedPerson('Ada', admin: false);

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_RENAME, new UserRenameSignalData(
            userId: $userId,
            name: 'Grace',
            renamedByUserId: $adminId,
            replySignal: HilosSignalConstants::HILOS_USER_RENAME_DONE,
            acceptKey: self::ACCEPT_KEY,
            requestId: null,
            action: HilosSignalConstants::HILOS_USER_UPDATE,
            successMessage: null,
            answerSignal: HilosSignalConstants::HILOS_USER_ADMIN_RENAME_DONE,
        )));

        $answer = $this->answer(HilosSignalConstants::HILOS_USER_RENAME_DONE);
        self::assertInstanceOf(UserRenameDoneSignalData::class, $answer);
        self::assertNull($answer->error);
        self::assertSame('Grace', self::personRow($userId)['name']);
        Database::sql('SELECT `id`, `renamed_by_user_id` FROM `hilos_user_rename` WHERE `user_id` = ?', [$userId]);
        $row = Database::row();
        self::assertNotNull($row);
        self::assertSame((int)$row['id'], $answer->renameId);
        self::assertSame($adminId, (int)$row['renamed_by_user_id']);
        self::assertSame(HilosSignalConstants::HILOS_USER_ADMIN_RENAME_DONE, $answer->ask->answerSignal);
    }

    /**
     * A rename reaching the agent of a person who is gone is refused in the words the
     * administrator always read, and no journal row is written.
     *
     * @throws HilosException When a frame or fixture query fails
     */
    public function testARenameOfAMissingPersonIsRefusedInTheOldWords(): void
    {
        $adminId = self::seedPerson('Root', admin: true);
        $userId = self::seedPerson('Gone', admin: false);
        Database::sqlRun('DELETE FROM `hilos_user` WHERE `id` = ?', [$userId]);
        $ask = new UserRenameSignalData(
            $userId, 'Grace', $adminId, HilosSignalConstants::HILOS_USER_RENAME_DONE, self::ACCEPT_KEY, null,
            HilosSignalConstants::HILOS_USER_UPDATE, null, HilosSignalConstants::HILOS_USER_ADMIN_RENAME_DONE,
        );

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_RENAME, $ask));

        $answer = $this->onlyAnswer(HilosSignalConstants::HILOS_USER_RENAME_DONE);
        self::assertInstanceOf(UserRenameDoneSignalData::class, $answer);
        self::assertSame($ask->toArray(), $answer->ask->toArray());
        self::assertNull($answer->renameId);
        self::assertSame("User #{$userId} not found", $answer->error);
        self::assertNull($answer->errorType);
        self::assertNull($answer->errorDetail);
        self::assertSame([], Database::sql('SELECT `id` FROM `hilos_user_rename`')->rows());
    }

    /**
     * A merged account renamed by its own owner is refused, and the refusal reaches their window.
     *
     * @throws HilosException When a fixture row cannot be written or a frame fails
     */
    public function testARefusedOwnRenameIsAnsweredToTheConnectionAsAnActionError(): void
    {
        $userId = self::seedFoldedPerson('Folded');
        $refusedWords = 'Failed to update user: ' . AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE;

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_RENAME, new UserRenameSignalData(
            $userId,
            'Grace',
            $userId,
            HilosSignalConstants::HILOS_USER_RENAME_DONE,
            self::ACCEPT_KEY,
            null,
            'rename',
            null,
            null,
        )));
        $answer = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($answer);
        self::assertSame(HilosSignalConstants::HILOS_USER_RENAME_DONE, $answer->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $answer->data);
        self::assertInstanceOf(UserRenameDoneSignalData::class, $answer->data->data);
        self::assertNull($answer->data->data->renameId);
        self::assertSame($refusedWords, $answer->data->data->error);
        self::assertNull($answer->data->data->errorType);
        self::assertNull($answer->data->data->errorDetail);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->users->getId()),
            fn () => $this->users->onSignalAgent($answer->data, '', HilosSignalConstants::HILOS_USER_RENAME_DONE),
        );

        $refusal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($refusal);
        self::assertSame(SignalConstants::ACTION_ERROR, $refusal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $refusal->data);
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal->data->data);
        self::assertSame($refusedWords, $refusal->data->data->reason);
        self::assertSame('Folded', self::personRow($userId)['name']);
        self::assertSame([], Database::sql('SELECT `id` FROM `hilos_user_rename`')->rows());
    }

    /**
     * @throws HilosException When a fixture row cannot be written or a frame fails
     */
    public function testTheAgentWritesBothFlagsAndTheSessionsLibraryAnswersTheCardAfterwards(): void
    {
        $userId = self::seedPerson('Ada', admin: false);

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_ADMIN_WRITE, new UserAdminWriteSignalData(
            userId: $userId,
            admin: true,
            replySignal: HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE,
            acceptKey: self::ACCEPT_KEY,
            requestId: 'req-1',
            action: HilosSignalConstants::HILOS_USER_ADMIN_SET,
            successMessage: null,
            answerSignal: HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE,
        )));
        $adminDone = $this->answer(HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE);
        self::assertInstanceOf(UserAdminWriteDoneSignalData::class, $adminDone);
        self::assertNull($adminDone->error);
        self::assertSame(1, (int)self::personRow($userId)['admin']);

        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_BLOCK_WRITE, new UserBlockWriteSignalData(
            userId: $userId,
            block: true,
            by: 1,
            replySignal: HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE,
            acceptKey: self::ACCEPT_KEY,
            requestId: 'req-2',
            action: HilosSignalConstants::HILOS_USER_BLOCK_SET,
            successMessage: null,
            answerSignal: HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE,
        )));
        $blockDone = $this->answer(HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE);
        self::assertInstanceOf(UserBlockWriteDoneSignalData::class, $blockDone);
        self::assertNull($blockDone->error);
        self::assertSame(1, (int)self::personRow($userId)['block']);

        $this->inSessions(fn () => $this->sessions->onSignalAgent(
            new AgentSignalData(data: $adminDone),
            '',
            HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE,
        ));
        $card = $this->answer(HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $card);
        self::assertNull($card->error);
        self::assertSame('req-1', $card->requestId);
        self::assertSame('Admin rights granted. No open tabs: they apply at the next sign-in', $card->successMessage);

        $this->inSessions(fn () => $this->sessions->onSignalAgent(
            new AgentSignalData(data: $blockDone),
            '',
            HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE,
        ));
        $card = $this->answer(HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $card);
        self::assertNull($card->error);
        self::assertSame('req-2', $card->requestId);
        self::assertStringStartsWith('Account blocked. Sessions ended: ', (string)$card->successMessage);
    }

    /**
     * A block and its lift are announced to the person once each, when the flag really changes;
     * blocking a blocked account and lifting a lifted block say nothing (HIL-294).
     *
     * @throws HilosException When a fixture row cannot be written or a frame fails
     */
    public function testABlockFlagThatChangesIsAnnouncedAndARepeatIsNot(): void
    {
        $userId = self::seedPerson('Ada', admin: false);

        self::assertSame([SecurityNotificationType::ACCOUNT_BLOCKED], $this->blockAnnouncements($userId, true));
        self::assertSame([], $this->blockAnnouncements($userId, true));
        self::assertSame(1, (int)self::personRow($userId)['block']);
        self::assertSame([SecurityNotificationType::ACCOUNT_UNBLOCKED], $this->blockAnnouncements($userId, false));
        self::assertSame([], $this->blockAnnouncements($userId, false));
        self::assertSame(0, (int)self::personRow($userId)['block']);
    }

    /**
     * Two administrators, two revokes crossing each other: the second sees the first as done.
     *
     * @throws HilosException When a fixture row cannot be written or a frame fails
     */
    public function testARevokeOnItsWayLeavesTheOtherAdministratorTheLastOne(): void
    {
        $firstId = self::seedPerson('Root', admin: true);
        $secondId = self::seedPerson('Grace', admin: true);

        $this->command(CliCommands::ADMIN_REVOKE, $firstId);
        $onItsWay = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($onItsWay);
        self::assertSame(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND, $onItsWay->signalName->getName());

        $this->command(CliCommands::ADMIN_REVOKE, $secondId);
        $refused = $this->reply();
        self::assertFalse($refused->isOk());
        self::assertSame('The last active administrator cannot lose the rights', $refused->payload[CommandConstants::FIELD_MESSAGE]);

        $this->deliverToPerson($onItsWay);
        $answer = $this->answer(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE);
        self::assertInstanceOf(UserAdminCommandDoneSignalData::class, $answer);
        $this->inSessions(fn () => $this->sessions->onSignalAgent(
            new AgentSignalData(data: $answer),
            '',
            HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE,
        ));
        $done = $this->reply();
        self::assertTrue($done->isOk());
        self::assertFalse($done->payload[AdminCommandConstants::FIELD_ADMIN]);
        self::assertSame(0, (int)self::personRow($firstId)['admin']);
        self::assertSame(1, (int)self::personRow($secondId)['admin']);

        // The mark is gone with the answer, and the database now says the same thing it said.
        $this->command(CliCommands::ADMIN_REVOKE, $secondId);
        self::assertFalse($this->reply()->isOk());
    }

    /** A pending block leaves the other administrator as the last one, before either row changes. */
    public function testABlockOnItsWayRefusesTheOtherAdministratorsBlock(): void
    {
        $this->assertCrossingAdministratorRemovals(firstBlocks: true, secondBlocks: true);
    }

    /** A pending revoke also closes a crossing block at the sessions library's entrance. */
    public function testARevokeOnItsWayRefusesTheOtherAdministratorsBlock(): void
    {
        $this->assertCrossingAdministratorRemovals(firstBlocks: false, secondBlocks: true);
    }

    /** A pending block also closes a crossing revoke with the existing rights-refusal words. */
    public function testABlockOnItsWayRefusesTheOtherAdministratorsRevoke(): void
    {
        $this->assertCrossingAdministratorRemovals(firstBlocks: true, secondBlocks: false);
    }

    /**
     * @throws HilosException When a fixture row cannot be written
     */
    public function testAFrameForAnotherPersonIsRefusedRatherThanWritten(): void
    {
        $userId = self::seedPerson('Ada', admin: false);
        $otherId = self::seedPerson('Grace', admin: false);

        $this->expectException(AgentException::class);

        $this->asPerson($userId, static fn ($agent) => $agent->onSignalAgent(
            new AgentSignalData(data: new UserBlockWriteSignalData(
                $otherId,
                true,
                1,
                HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE,
                self::ACCEPT_KEY,
                null,
                HilosSignalConstants::HILOS_USER_BLOCK_SET,
                null,
                HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE,
            )),
            '',
            HilosSignalConstants::HILOS_USER_BLOCK_WRITE,
        ));
    }

    /**
     * Holds the first owner write outside the queue while the same library judges a crossing request.
     * The in-flight mark is private to that process; an integration frame holds its window deterministically.
     *
     * @param bool $firstBlocks Whether the first administrator blocks rather than revokes
     * @param bool $secondBlocks Whether the second administrator blocks rather than revokes
     */
    private function assertCrossingAdministratorRemovals(bool $firstBlocks, bool $secondBlocks): void
    {
        $firstId = self::seedPerson('Root', admin: true);
        $secondId = self::seedPerson('Grace', admin: true);
        Hilos::$rt = new PersonEditsTestRtContext();
        Hilos::$rt->configure();
        $this->seedAdministratorBrowser($firstId, 'first-admin-tab', str_repeat('a', 32));
        $this->seedAdministratorBrowser($secondId, 'second-admin-tab', str_repeat('b', 32));
        self::assertEqualsCanonicalizing([$firstId, $secondId], Hilos::adminAudienceClass()::all());
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
            // Fixture confirmations queued their ordinary DB synchronization frames.
        }

        $first = $firstBlocks
            ? new AccountBlockSetSignalData(
                $secondId, true, HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE,
                'first-admin-tab', 'first-removal', HilosSignalConstants::HILOS_USER_BLOCK_SET, null,
            )
            : new AccountAdminSetSignalData(
                $secondId, false, HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE,
                'first-admin-tab', 'first-removal', HilosSignalConstants::HILOS_USER_ADMIN_SET, null,
            );
        $this->inSessions(fn () => $this->sessions->onSignalAgent(
            new AgentSignalData(data: $first),
            '',
            $firstBlocks ? HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET : HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET,
        ));
        $onItsWay = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($onItsWay);
        self::assertSame(
            $firstBlocks ? HilosSignalConstants::HILOS_USER_BLOCK_WRITE : HilosSignalConstants::HILOS_USER_ADMIN_WRITE,
            $onItsWay->signalName->getName(),
        );
        self::assertInstanceOf(AgentSignalData::class, $onItsWay->data);
        self::assertSame($secondId, $onItsWay->data->data->userId);
        self::assertSame($first->requestId, $onItsWay->data->data->requestId);
        self::assertSame($first->acceptKey, $onItsWay->data->data->acceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->assertPersonFlags($firstId, admin: true, block: false);
        $this->assertPersonFlags($secondId, admin: true, block: false);

        $second = $secondBlocks
            ? new AccountBlockSetSignalData(
                $firstId, true, HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE,
                'second-admin-tab', 'second-removal', HilosSignalConstants::HILOS_USER_BLOCK_SET, null,
            )
            : new AccountAdminSetSignalData(
                $firstId, false, HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET_DONE,
                'second-admin-tab', 'second-removal', HilosSignalConstants::HILOS_USER_ADMIN_SET, null,
            );
        $this->inSessions(fn () => $this->sessions->onSignalAgent(
            new AgentSignalData(data: $second),
            '',
            $secondBlocks ? HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET : HilosSignalConstants::HILOS_ACCOUNT_ADMIN_SET,
        ));
        $refused = $this->onlyAnswer($second->replySignal);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $refused);
        self::assertSame(
            $secondBlocks ? 'The last active administrator cannot be blocked' : 'The last active administrator cannot lose the rights',
            $refused->error,
        );
        self::assertSame($second->requestId, $refused->requestId);
        self::assertSame($second->acceptKey, $refused->acceptKey);
        self::assertSame($second->action, $refused->action);
        self::assertNull($refused->errorType);
        self::assertNull($refused->errorDetail);
        $this->assertPersonFlags($firstId, admin: true, block: false);
        $this->assertPersonFlags($secondId, admin: true, block: false);

        $this->deliverToPerson($onItsWay);
        $doneSignal = $firstBlocks ? HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE : HilosSignalConstants::HILOS_USER_ADMIN_WRITE_DONE;
        $done = $this->answer($doneSignal);
        self::assertInstanceOf($firstBlocks ? UserBlockWriteDoneSignalData::class : UserAdminWriteDoneSignalData::class, $done);
        self::assertNull($done->error);
        self::assertSame($first->requestId, $done->ask->requestId);
        self::assertSame($first->acceptKey, $done->ask->acceptKey);
        $this->inSessions(fn () => $this->sessions->onSignalAgent(new AgentSignalData(data: $done), '', $doneSignal));
        $accepted = $this->answer($first->replySignal);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $accepted);
        self::assertNull($accepted->error);
        self::assertNull($accepted->errorType);
        self::assertNull($accepted->errorDetail);
        self::assertSame($first->requestId, $accepted->requestId);
        self::assertSame($first->acceptKey, $accepted->acceptKey);
        self::assertSame($first->action, $accepted->action);
        self::assertNotNull($accepted->successMessage);

        $this->assertPersonFlags($firstId, admin: true, block: false);
        $this->assertPersonFlags($secondId, admin: $firstBlocks, block: $firstBlocks);
        $active = array_filter(
            [self::personRow($firstId), self::personRow($secondId)],
            static fn (array $row): bool => (int)$row['admin'] === 1 && (int)$row['block'] === 0,
        );
        self::assertCount(1, $active);
        self::assertSame([$firstId], Hilos::adminAudienceClass()::all());
    }

    /**
     * @param int $userId Administrator behind this browser
     * @param string $acceptKey Live browser tab
     * @param string $token Browser session cookie
     */
    private function seedAdministratorBrowser(int $userId, string $acceptKey, string $token): void
    {
        self::seedSession($token, $userId, 1767225600000, null);
        $sessionId = Hilos::$db->sessions->findByToken($token)?->id;
        self::assertNotNull($sessionId);
        Hilos::$rt->addConnection(PersonEditsTestConnection::create($acceptKey, $userId, $token, $sessionId));
        foreach ([StepUpOperationKey::BLOCK_ACCOUNT, StepUpOperationKey::REVOKE_ADMIN] as $operation) {
            Hilos::$db->stepUps->actions->confirm(
                ProtectedModeRuntime::hashSessionToken($token),
                $userId,
                $operation,
                TimeHelper::nowMs() + TimeConstants::SECONDS_PER_HOUR * TimeConstants::MS_PER_SECOND,
            );
        }
    }

    /**
     * @param int $userId Person whose stored flags are checked
     * @param bool $admin Expected rights flag
     * @param bool $block Expected block flag
     */
    private function assertPersonFlags(int $userId, bool $admin, bool $block): void
    {
        $row = self::personRow($userId);
        self::assertSame((int)$admin, (int)$row['admin']);
        self::assertSame((int)$block, (int)$row['block']);
    }

    /**
     * @param string $name Agent-signal name the frame travels under
     * @param UserRenameSignalData|UserAdminWriteSignalData|UserBlockWriteSignalData
     *     |UserThemePickWriteSignalData|UserTimeZoneWriteSignalData|UserLanguageWriteSignalData $ask Ask
     * @return SignalDTO The frame as the coordinator would have queued it
     * @throws HilosException When the frame cannot be queued or taken back
     */
    private function frame(
        string $name,
        UserRenameSignalData|UserAdminWriteSignalData|UserBlockWriteSignalData
            |UserThemePickWriteSignalData|UserTimeZoneWriteSignalData|UserLanguageWriteSignalData $ask,
    ): SignalDTO
    {
        $this->sessions->sendToAgent($name, $ask);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);

        return $signal;
    }

    /**
     * @param int $userId Person whose sessions must be restated
     */
    private function assertThemeRestate(int $userId): void
    {
        $restate = $this->answer(HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE);
        self::assertInstanceOf(UserSessionsRestateSignalData::class, $restate);
        self::assertSame($userId, $restate->userId);
    }

    /**
     * Writes the person's block flag through the agent and reads what the person was told on the way.
     *
     * @param int $userId Person whose flag is written
     * @param bool $block New block flag
     * @return list<string> Types of the notifications announced to the person before the answer, in order
     * @throws HilosException When the frame cannot be queued or the agent fails
     */
    private function blockAnnouncements(int $userId, bool $block): array
    {
        $this->deliverToPerson($this->frame(HilosSignalConstants::HILOS_USER_BLOCK_WRITE, new UserBlockWriteSignalData(
            userId: $userId,
            block: $block,
            by: 1,
            replySignal: HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE,
            acceptKey: self::ACCEPT_KEY,
            requestId: 'req-block',
            action: HilosSignalConstants::HILOS_USER_BLOCK_SET,
            successMessage: null,
            answerSignal: HilosSignalConstants::HILOS_ACCOUNT_BLOCK_SET_DONE,
        )));

        $types = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $payload = $signal->data;
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE) {
                self::assertInstanceOf(AgentSignalData::class, $payload);
                self::assertInstanceOf(UserBlockWriteDoneSignalData::class, $payload->data);
                self::assertNull($payload->data->error);

                return $types;
            }
            if ($payload instanceof AgentSignalData && $payload->data instanceof NotificationEmitSignalData
                && $payload->data->userId === $userId) {
                $types[] = $payload->data->type;
            }
        }

        self::fail('Nothing was sent under ' . HilosSignalConstants::HILOS_USER_BLOCK_WRITE_DONE);
    }

    /**
     * Takes the next queued frame, which must travel under the given name.
     *
     * @param string $name Agent-signal name expected next
     * @return mixed The frame's payload
     */
    private function answer(string $name): mixed
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === $name) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);

                return $signal->data->data;
            }
        }

        self::fail("Nothing was sent under {$name}");
    }

    /**
     * Takes the one frame the agent sent, which must travel under the given name: a refusal
     * restates no sessions and syncs nothing.
     *
     * @param string $name Agent-signal name of the answer
     * @return mixed The answer's payload
     */
    private function onlyAnswer(string $name): mixed
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName(), 'A refusal must be the only frame the agent sends');
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A refusal must not restate or sync');

        return $signal->data->data;
    }

    /**
     * @param string $command Command wire name
     * @param int $userId Person the command names
     */
    private function command(string $command, int $userId): void
    {
        $this->inSessions(fn () => $this->sessions->onSignalCommand(
            new CommandRequestDTO(
                correlationId: 'corr-' . $userId,
                command: $command,
                payload: [AdminCommandConstants::FIELD_USER_ID => $userId, AdminCommandConstants::FIELD_ADMIN => false],
            ),
            '',
            '',
        ));
    }

    /** @return CommandReplyDTO The next command reply queued */
    private function reply(): CommandReplyDTO
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof CommandReplyDTO) {
                return $signal->data;
            }
        }

        self::fail('The command was not answered');
    }

    /**
     * @template T
     * @param callable(): T $step Step to run as the sessions library
     * @return T Whatever the step returns
     */
    private function inSessions(callable $step): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: $this->sessions->getId()), $step);
    }

    /**
     * @param string $name Name the row carries
     * @param bool $admin Whether the row is an administrator
     * @return int Id of the inserted row
     * @throws DatabaseException When the insert fails
     */
    private static function seedPerson(string $name, bool $admin): int
    {
        Database::sql('INSERT INTO `hilos_user` (`name`, `admin`) VALUES (?, ?)', [$name, (int)$admin]);

        return Database::lastInsertId();
    }

    /**
     * @param string $name Name the folded row carries
     * @return int Id of a person folded into a survivor seeded beside them
     * @throws DatabaseException When an insert fails
     */
    private static function seedFoldedPerson(string $name): int
    {
        $survivorId = self::seedPerson('Survivor', admin: false);
        $userId = self::seedPerson($name, admin: false);
        Database::sqlRun(
            'INSERT INTO `hilos_user_merge` (`user_id`, `survivor_user_id`, `merged_at`) VALUES (?, ?, ?)',
            [$userId, $survivorId, TimeHelper::nowMs()],
        );

        return $userId;
    }

    /** Runs up or down stubs for i18n reference tables. */
    private static function runI18nStubs(bool $down): void
    {
        foreach ($down ? array_reverse(self::I18N_TABLES) : self::I18N_TABLES as $table) {
            $filename = $down ? "create_{$table}_down.sql" : "create_{$table}.sql";
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$filename}";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /** Seeds languages and locales for i18n tests. */
    private function seedI18nReference(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), static function (): void {
            $en = Hilos::$db->languages->actions->create('en', 'English', false);
            $en->actions->switchOn();

            $us = Hilos::$db->countries->actions->create('us', '$', 'USD');
            $us->actions->switchOn();

            $enUs = Hilos::$db->locales->actions->create(
                $en,
                $us,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $enUs->actions->switchOn();

            $de = Hilos::$db->languages->actions->create('de', 'Deutsch', false);

            $deCountry = Hilos::$db->countries->actions->create('de', '€', 'EUR');
            $deCountry->actions->switchOn();

            $deLocale = Hilos::$db->locales->actions->create(
                $de,
                $deCountry,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $deLocale->actions->switchOn();

            $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
            $gb->actions->switchOn();

            Hilos::$db->locales->actions->create(
                $en,
                $gb,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
        });
    }

    /**
     * @param int $userId Person to read
     * @return array<string, mixed> Name and both flags, past every in-memory collection
     * @throws DatabaseException When the query fails
     */
    private static function personRow(int $userId): array
    {
        Database::sql(
            'SELECT `name`, `admin`, `block`, `last_activity`, `theme_pick`, `theme_pick_initialized`,'
                . ' `time_zone`, `language_id`, `locale_id` FROM `hilos_user` WHERE `id` = ?',
            [$userId],
        );
        $row = Database::row();
        self::assertNotNull($row);
        $row['last_activity'] = $row['last_activity'] === null ? null : (int)$row['last_activity'];
        $row['language_id'] = $row['language_id'] === null ? null : (int)$row['language_id'];
        $row['locale_id'] = $row['locale_id'] === null ? null : (int)$row['locale_id'];

        return $row;
    }
}

/** Fixture project with the I18N feature for person edits test. */
abstract class PersonEditsTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::I18N];
}

/** Fixture project without the I18N feature. */
abstract class PersonEditsWithoutI18nTestHilos extends Hilos
{
    protected const array FEATURES = [];
}

/** The framework's users library under a test name, with nothing overridden. */
final class PersonEditsTestUsersLibrary extends AbstractUsersLibraryAgent
{
    public const string AGENT_TYPE = 'integration_person_edits_users_library';
}

/** The framework's sessions library under a test name, with nothing overridden. */
final class PersonEditsTestSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public const string AGENT_TYPE = 'integration_person_edits_sessions_library';
}

/** Runtime exposing the two administrator browsers to the sessions library. */
final class PersonEditsTestRtContext extends RtContext
{
    private PersonEditsTestConnections $connections;

    /** Mounts the session-stage sockets used by the crossing requests. */
    public function configure(): void
    {
        $this->connections = PersonEditsTestConnections::init();
        $this->_stateCollections[PersonEditsTestConnections::RT_COLLECTION] = $this->connections;
    }

    /** @param PersonEditsTestConnection $connection Administrator's live browser tab */
    public function addConnection(PersonEditsTestConnection $connection): void
    {
        $this->connections->add($connection);
    }
}

/** Framework session sockets without project-specific fields. */
final class PersonEditsTestConnections extends HilosSessionConnections
{
    public const string RT_COLLECTION = 'personEditsTestConnections';
    public const string STATE_CLASS = PersonEditsTestConnection::class;
}

/** Session-stage connection with no fields added to the framework row. */
final class PersonEditsTestConnection extends HilosSessionConnection
{
    /** This fixture adds no fields to the session stage. */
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
