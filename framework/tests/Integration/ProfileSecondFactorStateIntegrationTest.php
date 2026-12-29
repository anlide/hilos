<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Auth\AccountOperation\Exception\AccountErasingException;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Auth\SecondFactor\SecondFactorStateProjector;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Hilos;
use Hilos\Pages\AbstractHilosProfileSecurityPage;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections as StateHilosConnections;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Collection\HilosConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemory;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use Hilos\Utils\Helpers\TimeHelper;
use JsonException;

/**
 * The second-factor section of a profile page served by the person's own agent is computed from that agent's memory (HIL-2700).
 *
 * The page has a part of its own beside the common snapshot and binds no browser list, so a read of
 * the profile memory counted here is the page's read of the section.
 */
final class ProfileSecondFactorStateIntegrationTest extends AccountMergeGuardIntegrationTestCase
{
    public const string TAB = 'profile-second-factor-tab';
    public const string NEIGHBOR_TAB = 'profile-second-factor-neighbor-tab';

    public const int PERSON = 41;
    public const int NEIGHBOR = 42;

    /** Moments of the seeded rows (epoch milliseconds); the last one is far enough ahead for a parked wait to stay parked. */
    private const int CREATED_AT = 1735689600000;
    private const int CONFIRMED_AT = 1735689601000;
    private const int USED_AT = 1735689602000;
    private const int FAR_AHEAD = 4102444800000;

    private ?RtContext $previousRt = null;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSetting = null;
    /** @var class-string<Hilos> Project facade bound before the case */
    private string $previousApp = Hilos::class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousRt = Hilos::$rt;
        $this->previousBrowser = Hilos::$browser;
        $this->previousSetting = Hilos::$setting;

        SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
        Hilos::$sr = new TestProjectSignalRouter(ProfileSecondFactorApp::class);
        Hilos::$setting = new SettingsAccessor(SecondFactorSettingsCatalog::class);
        Hilos::$rt = new ProfileSecondFactorRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        ProfileSecondFactorApp::initBrowser(new ProfileSecondFactorBrowser());

        self::seedFacts();
    }

    protected function tearDown(): void
    {
        Hilos::$setting = $this->previousSetting;
        Hilos::$rt = $this->previousRt;
        $this->previousApp::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    /**
     * The page asks the person's agent once and answers whole; the section says what the collections say, and
     * asked again of the agent it is computed with not one SELECT.
     */
    public function testThePersonsAgentAnswersTheSectionFromItsMemory(): void
    {
        $data = $this->openAt(self::PERSON, self::TAB, self::PERSON);

        self::assertSame(1, $this->profileReads(self::PERSON));
        self::assertTrue($data[ProfileSecondFactorPage::PROFILE_PHOTO_SECTION]);
        self::assertSame(self::TAB, $data[ProfileSecondFactorPage::OWN_SECTION]);
        self::assertSame(self::seededSection(), $data[ProfileSecondFactorPage::SECOND_FACTOR_SECTION]);
        self::assertSame(SecondFactorStateProjector::stateFor(self::PERSON)->toArray(), $data[ProfileSecondFactorPage::SECOND_FACTOR_SECTION]);

        $repeated = $this->withSelects(0, fn (): ?SecondFactorStateSignalData => $this->sectionOf(self::PERSON, self::PERSON));
        self::assertSame(self::seededSection(), $repeated?->toArray());
    }

    /** Facts and settings written past this process are in the next full answer once the process rereads its copy. */
    public function testARepeatedAnswerSeesMissedFactsAndChangedSettings(): void
    {
        $this->openAt(self::PERSON, self::TAB, self::PERSON);

        Database::sqlRun('UPDATE `hilos_second_factor` SET `label` = ?, `last_used_at` = ? WHERE `id` = 11', ['Travel phone', self::USED_AT]);
        Database::sqlRun('UPDATE `hilos_second_factor` SET `label` = ?, `confirmed_at` = ? WHERE `id` = 12', ['Tablet', self::CONFIRMED_AT]);
        Database::sqlRun('DELETE FROM `hilos_second_factor` WHERE `id` = 13');
        Database::sqlRun('UPDATE `hilos_second_factor_backup_code` SET `used_at` = ? WHERE `id` = 22', [self::USED_AT]);
        Database::sqlRun('DELETE FROM `hilos_second_factor_setting` WHERE `user_id` = ?', [self::PERSON]);
        Database::sqlRun('UPDATE `hilos_second_factor_reset` SET `canceled_at` = ? WHERE `id` = 33', [self::USED_AT]);
        Database::sqlRun(
            'INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?), (?, ?, ?)',
            [
                SecondFactorSettings::REQUIRED_KEY, SettingsCatalogConstants::TYPE_STRING, SecondFactorSettings::REQUIRED_EVERYONE,
                SecondFactorSettings::RESET_WAIT_DEFAULT_DAYS_KEY, SettingsCatalogConstants::TYPE_INTEGER, '14',
                SecondFactorSettings::RESET_WAIT_MIN_DAYS_KEY, SettingsCatalogConstants::TYPE_INTEGER, '3',
                SecondFactorSettings::RESET_WAIT_MAX_DAYS_KEY, SettingsCatalogConstants::TYPE_INTEGER, '60',
            ],
        );
        $untold = $this->openAt(self::PERSON, self::TAB, self::PERSON);
        self::assertSame(self::seededSection(), $untold[ProfileSecondFactorPage::SECOND_FACTOR_SECTION], 'Nothing told the process');

        foreach ([...ProfileSecondFactorPage::READS_DB, HilosDbContext::settings] as $collection) {
            Hilos::$db->reHydrateCollection($collection);
        }
        $reread = $this->openAt(self::PERSON, self::TAB, self::PERSON);

        self::assertSame(3, $this->profileReads(self::PERSON));
        self::assertSame([
            SecondFactorStateSignalData::enabled => true,
            SecondFactorStateSignalData::authenticators => [
                self::authenticator(11, 'Travel phone', self::USED_AT),
                self::authenticator(12, 'Tablet', null),
            ],
            SecondFactorStateSignalData::backupCodesLeft => 1,
            SecondFactorStateSignalData::backupCodesTotal => 3,
            SecondFactorStateSignalData::required => true,
            SecondFactorStateSignalData::resetWait => [
                SecondFactorStateSignalData::days => 14,
                SecondFactorStateSignalData::pendingDays => null,
                SecondFactorStateSignalData::pendingFrom => null,
                SecondFactorStateSignalData::defaultDays => 14,
                SecondFactorStateSignalData::minDays => 3,
                SecondFactorStateSignalData::maxDays => 60,
            ],
            SecondFactorStateSignalData::reset => [
                SecondFactorStateSignalData::requestedAt => 1735516800002,
                SecondFactorStateSignalData::effectiveAt => 4102444800002,
            ],
        ], $reread[ProfileSecondFactorPage::SECOND_FACTOR_SECTION]);
    }

    /** An agent asked about somebody else gives no section and reads nothing; the page shows the person behind the connection. */
    public function testAnotherPersonsTabIsAnsweredPastTheMemory(): void
    {
        $refused = $this->withSelects(0, fn (): ?SecondFactorStateSignalData => $this->sectionOf(self::PERSON, self::NEIGHBOR));
        self::assertNull($refused);

        $data = $this->openAt(self::PERSON, self::NEIGHBOR_TAB, self::NEIGHBOR);

        self::assertSame(0, $this->profileReads(self::PERSON));
        self::assertSame([
            SecondFactorStateSignalData::enabled => true,
            SecondFactorStateSignalData::authenticators => [self::authenticator(14, 'Desk phone', null)],
            SecondFactorStateSignalData::backupCodesLeft => 1,
            SecondFactorStateSignalData::backupCodesTotal => 1,
            SecondFactorStateSignalData::required => false,
            SecondFactorStateSignalData::resetWait => [
                SecondFactorStateSignalData::days => 8,
                SecondFactorStateSignalData::pendingDays => null,
                SecondFactorStateSignalData::pendingFrom => null,
                SecondFactorStateSignalData::defaultDays => 8,
                SecondFactorStateSignalData::minDays => 1,
                SecondFactorStateSignalData::maxDays => 30,
            ],
            SecondFactorStateSignalData::reset => null,
        ], $data[ProfileSecondFactorPage::SECOND_FACTOR_SECTION]);
    }

    /** Once the person's erasure has begun, a page already answered is refused whole: no read around the agent, no answer, no join. */
    public function testABegunErasureRefusesAPageAlreadyAnswered(): void
    {
        $this->openAt(self::PERSON, self::TAB, self::PERSON);
        $request = Hilos::$db->accountDeletions->actions->request(
            self::PERSON,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        self::assertTrue($request->actions->start());
        self::drain();

        // The absent merge and the started erasure are looked up, and nothing after them.
        $raised = $this->withSelects(2, fn (): ?AccountErasingException => $this->asPerson(
            self::PERSON,
            static function (AbstractUserAgent $agent): ?AccountErasingException {
                try {
                    new ProfileSecondFactorPage($agent)->onSubscribe(self::TAB, new PageRouteParams([]));
                } catch (AccountErasingException $failure) {
                    return $failure;
                }

                return null;
            },
        ));

        self::assertSame(AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE, $raised?->getMessage());
        self::assertSame(2, $this->profileReads(self::PERSON), 'The page asked the agent again');
        self::assertNull(Hilos::$sr?->takeNextQueuedSignal());
    }

    /** Proofs of an unresolved merge that do not decode reach the page as a framework refusal carrying the decoder's own. */
    public function testUnreadableMergeProofsReachThePageAsAFrameworkRefusal(): void
    {
        $agent = $this->personAgent(self::PERSON);
        self::assertInstanceOf(ProfileSecondFactorUserAgent::class, $agent);
        $agent->unreadableProofs = new JsonException('Syntax error');

        try {
            $this->sectionOf(self::PERSON, self::PERSON);
            self::fail('The proofs do not decode');
        } catch (InvalidJsonException $failure) {
            self::assertSame($agent->unreadableProofs, $failure->getPrevious());
        }
    }

    /**
     * @param string $userId Person id as the agent address carries it
     * @return AbstractUserAgent Agent counting the reads of its profile memory
     */
    protected function newPersonAgent(string $userId): AbstractUserAgent
    {
        return new ProfileSecondFactorUserAgent($userId);
    }

    /**
     * Subscribes a tab to the page at a person's agent: one whole answer, and the join of the tab's person after it.
     *
     * @param int $servingUserId Person whose agent serves the page
     * @param string $tab Subscribing connection
     * @param int $userId Person behind the connection
     * @return array<string, mixed> Page data of the answer
     */
    private function openAt(int $servingUserId, string $tab, int $userId): array
    {
        $this->asPerson(
            $servingUserId,
            static fn (AbstractUserAgent $agent) => new ProfileSecondFactorPage($agent)->onSubscribe($tab, new PageRouteParams([])),
        );

        $answer = Hilos::$sr?->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $answer->data);
        self::assertSame($tab, $answer->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $answer->data->data);

        $join = Hilos::$sr?->getNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $join);
        self::assertSame([$tab, SecondFactorGroup::forUser($userId)], [$join->acceptKey, $join->operation->group]);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());

        return $answer->data->data->payload->toArray()[PagePayload::data];
    }

    /**
     * @param int $askedUserId Person whose agent is asked
     * @param int $userId Person whose section is wanted
     * @return ?SecondFactorStateSignalData What the agent answers
     */
    private function sectionOf(int $askedUserId, int $userId): ?SecondFactorStateSignalData
    {
        return $this->asPerson(
            $askedUserId,
            static fn (AbstractUserAgent $agent): ?SecondFactorStateSignalData => $agent->profileSecondFactorState($userId),
        );
    }

    /**
     * @param int $userId Person whose agent is asked
     * @return int Times the agent opened its profile memory
     */
    private function profileReads(int $userId): int
    {
        $agent = $this->personAgent($userId);
        self::assertInstanceOf(ProfileSecondFactorUserAgent::class, $agent);

        return $agent->profileReads;
    }

    /**
     * @template T
     * @param int $expected Number of SELECT statements the work may make
     * @param callable(): T $work Work to measure
     * @return T Its result
     */
    private function withSelects(int $expected, callable $work): mixed
    {
        $before = self::selectCount();
        $result = $work();
        self::assertSame($expected, self::selectCount() - $before, 'SELECT statements');

        return $result;
    }

    /** @return int SELECT statements on the test connection */
    private static function selectCount(): int
    {
        return (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
    }

    /**
     * Two people. The one under test has two connected apps around an unfinished one, a used code among three, a
     * parked wait, and removals of every kind: a canceled one, two that stand and a completed one asked for last.
     */
    private static function seedFacts(): void
    {
        Database::sqlRun("INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Alex'), (?, 'Robin')", [self::PERSON, self::NEIGHBOR]);
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor` (`id`, `user_id`, `label`, `secret`, `created_at`, `confirmed_at`, `last_used_at`) VALUES '
            . '(11, ?, ?, ?, ?, ?, NULL), (12, ?, ?, ?, ?, NULL, NULL), (13, ?, ?, ?, ?, ?, ?), (14, ?, ?, ?, ?, ?, NULL)',
            [
                self::PERSON, 'Phone', 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', self::CREATED_AT, self::CONFIRMED_AT,
                self::PERSON, 'Unfinished tablet', 'MFRGGZDFMZTWQ2LK', self::CREATED_AT,
                self::PERSON, 'Laptop', 'ONSWG4TFOQ', self::CREATED_AT, self::CONFIRMED_AT, self::USED_AT,
                self::NEIGHBOR, 'Desk phone', 'JBSWY3DPEHPK3PXP', self::CREATED_AT, self::CONFIRMED_AT,
            ],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor_backup_code` (`id`, `user_id`, `code`, `created_at`, `used_at`) '
            . 'VALUES (21, ?, ?, ?, ?), (22, ?, ?, ?, NULL), (23, ?, ?, ?, NULL), (24, ?, ?, ?, NULL)',
            [
                self::PERSON, 'abcdefghjk', self::CREATED_AT, self::USED_AT,
                self::PERSON, 'bcdefghjkm', self::CREATED_AT,
                self::PERSON, 'cdefghjkmn', self::CREATED_AT,
                self::NEIGHBOR, 'defghjkmnp', self::CREATED_AT,
            ],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor_setting` '
            . '(`user_id`, `reset_wait_days`, `pending_reset_wait_days`, `pending_reset_wait_from`, `updated_at`) VALUES (?, 20, 5, ?, ?)',
            [self::PERSON, self::FAR_AHEAD, self::CREATED_AT],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor_reset` '
            . '(`id`, `user_id`, `requested_at`, `effective_at`, `notified_at`, `canceled_at`, `completed_at`) VALUES '
            . '(31, ?, 1735516800001, 4102444800001, ?, ?, NULL), (32, ?, 1735516800002, 4102444800002, ?, NULL, NULL), '
            . '(33, ?, 1735516800003, 4102444800003, ?, NULL, NULL), (34, ?, 1735516800004, 1735603200004, ?, NULL, ?)',
            [
                self::PERSON, self::CREATED_AT, self::USED_AT,
                self::PERSON, self::CREATED_AT,
                self::PERSON, self::CREATED_AT,
                self::PERSON, self::CREATED_AT, self::USED_AT,
            ],
        );
    }

    /** @return array<string, mixed> Section of the person under test as seeded, under the default settings */
    private static function seededSection(): array
    {
        return [
            SecondFactorStateSignalData::enabled => true,
            SecondFactorStateSignalData::authenticators => [
                self::authenticator(11, 'Phone', null),
                self::authenticator(13, 'Laptop', self::USED_AT),
            ],
            SecondFactorStateSignalData::backupCodesLeft => 2,
            SecondFactorStateSignalData::backupCodesTotal => 3,
            SecondFactorStateSignalData::required => false,
            SecondFactorStateSignalData::resetWait => [
                SecondFactorStateSignalData::days => 20,
                SecondFactorStateSignalData::pendingDays => 5,
                SecondFactorStateSignalData::pendingFrom => self::FAR_AHEAD,
                SecondFactorStateSignalData::defaultDays => 8,
                SecondFactorStateSignalData::minDays => 1,
                SecondFactorStateSignalData::maxDays => 30,
            ],
            SecondFactorStateSignalData::reset => [
                SecondFactorStateSignalData::requestedAt => 1735516800003,
                SecondFactorStateSignalData::effectiveAt => 4102444800003,
            ],
        ];
    }

    /**
     * @param int $id App
     * @param string $label Its name
     * @param ?int $lastUsedAt Its last use, or null when it was not used yet
     * @return array<string, mixed> The app as the section lists it
     */
    private static function authenticator(int $id, string $label, ?int $lastUsedAt): array
    {
        return [
            SecondFactorStateSignalData::id => $id,
            SecondFactorStateSignalData::label => $label,
            SecondFactorStateSignalData::createdAt => self::CREATED_AT,
            SecondFactorStateSignalData::lastUsedAt => $lastUsedAt,
        ];
    }
}

/** Serves the one page, with profile photos turned on. */
abstract class ProfileSecondFactorApp extends Hilos
{
    public const array PAGES = [ProfileSecondFactorPage::PAGE => ProfileSecondFactorPage::class];

    protected const array FEATURES = [HilosFeature::PROFILE_PHOTO];
}

/** The framework's security page with a part of the project's own. */
final class ProfileSecondFactorPage extends AbstractHilosProfileSecurityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
    public const array SUBSCRIPTION_AGENT_INDEX = [];

    public const string OWN_SECTION = 'fixtureTab';

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Section route parameters
     * @return PagePayload The project's part: the connection it was built for
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: [self::OWN_SECTION => $acceptKey]);
    }
}

/** A person's agent that counts how often its profile memory is opened. */
final class ProfileSecondFactorUserAgent extends AbstractUserAgent
{
    public int $profileReads = 0;

    /** Failure the admission meets while decoding merge proofs, or null while it decodes them */
    public ?JsonException $unreadableProofs = null;

    /** @return UserProfileMemory The agent's memory, the opening counted whether or not the admission lets it through */
    protected function profileMemory(): UserProfileMemory
    {
        $this->profileReads++;
        if ($this->unreadableProofs !== null) {
            throw $this->unreadableProofs;
        }

        return parent::profileMemory();
    }
}

/** Resolves the person behind a tab from its connection row. */
final class ProfileSecondFactorBrowser extends BrowserContext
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

/** Presence-stage connection with no fields of its own. */
final class ProfileSecondFactorConnection extends StateHilosConnection
{
    /** @return Generator<int, RtWork, int, void> No project fields */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized row, with nothing of its own to read
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination, given nothing of its own
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update, with nothing of its own to apply
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/** @extends StateHilosConnections<ProfileSecondFactorConnection> */
final class ProfileSecondFactorConnectionStates extends StateHilosConnections
{
    public const string STATE_CLASS = ProfileSecondFactorConnection::class;
}

/** @extends HilosConnection<ProfileSecondFactorConnection> */
final class ProfileSecondFactorConnectionItem extends HilosConnection
{
}

/** Read-only view of the connections; nothing here writes a row. */
final class ProfileSecondFactorConnections extends HilosConnections
{
    /**
     * @param RtState $state Backing state row
     * @return ProfileSecondFactorConnectionItem View item over the row
     */
    protected function createRtItem(RtState $state): ProfileSecondFactorConnectionItem
    {
        /** @var ProfileSecondFactorConnection $state */
        return new ProfileSecondFactorConnectionItem($state);
    }
}

/** Runtime with one tab of the person under test and one of a neighbor. */
final class ProfileSecondFactorRtContext extends RtContext
{
    private const string CONNECTIONS = 'profileSecondFactorConnections';

    /** Mounts the two connections and their view. */
    public function configure(): void
    {
        $connections = ProfileSecondFactorConnectionStates::init();
        $connections->add(ProfileSecondFactorConnection::create(
            ProfileSecondFactorStateIntegrationTest::TAB,
            ProfileSecondFactorStateIntegrationTest::PERSON,
        ));
        $connections->add(ProfileSecondFactorConnection::create(
            ProfileSecondFactorStateIntegrationTest::NEIGHBOR_TAB,
            ProfileSecondFactorStateIntegrationTest::NEIGHBOR,
        ));
        $this->_stateCollections[self::CONNECTIONS] = $connections;
        $this->setRepresent(self::CONNECTIONS, ProfileSecondFactorConnections::class);
    }
}
