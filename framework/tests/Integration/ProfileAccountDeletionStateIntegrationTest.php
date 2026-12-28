<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\AccountDeletion\AccountDeletionStateProjector;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionCancelActionDTO;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStateSignalData;
use Hilos\Auth\AccountOperation\Exception\AccountErasingException;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\Command\AccountDeletionCommands;
use Hilos\Auth\Library\Command\PasskeyCommands;
use Hilos\Auth\Library\Command\StepUpCommands;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Pages\AbstractHilosProfileSecurityPage;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Pages\Profile\HilosProfileTimeZones;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Collection\HilosSessionConnections as ViewHilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosSessionConnection as ViewHilosSessionConnection;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemory;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use Hilos\Utils\Helpers\TimeHelper;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The account deletion state of a profile root served by the person's own agent (HIL-2701).
 *
 * The page answers the state from the memory of that agent, says what a page at a shared agent says, and agrees
 * with the state the users library fans to the person's group. The person under test has two tabs; the
 * administrator's tab is the neighbor.
 */
final class ProfileAccountDeletionStateIntegrationTest extends ProfileIntegrationTestCase
{
    use ProfilePageWireAnswer;

    /** Moment the seeded deletion runs, the one the wire sample names (epoch milliseconds). */
    private const int EFFECTIVE_AT = 2040681600000;

    /** The admission asked again looks up the absent merge and the begun erasure; the person's row is in the process. */
    private const int ADMISSION_SELECTS = 2;

    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> Project facade bound before the case */
    private string $previousApp = Hilos::class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        Hilos::$sr = new TestProjectSignalRouter(ProfileDeletionApp::class);
        ProfileDeletionApp::initBrowser(new ProfileDeletionBrowser());
    }

    protected function tearDown(): void
    {
        $this->previousApp::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    /**
     * Whoever serves the root, the tab is sent the frame of the sample. At the person's agent a repeated answer and a second
     * tab read nothing at all, and a tab of somebody else is answered past the memory.
     */
    public function testThePersonsAgentAnswersTheStateFromItsMemory(): void
    {
        Hilos::$db->accountDeletions->actions->request(self::USER_ID, self::EFFECTIVE_AT);
        WireContract::read('page/hilos_profile.json')->prove([
            'scheduled-deletion' => function (WireContractCase $case): void {
                $this->assertProfilePageAnswer(
                    $case, ProfileDeletionApp::class, self::USER_ID, self::ACCEPT_KEY,
                    static fn (PageAgentInterface $agent) => new ProfileDeletionPage($agent), $this->personAgent(self::USER_ID),
                );
                $this->assertProfilePageAnswer(
                    $case, ProfileDeletionApp::class, self::USER_ID, self::ACCEPT_KEY,
                    static fn (PageAgentInterface $agent) => new ProfileDeletionSharedPage($agent),
                );
            },
        ]);
        ProfileDeletionApp::initBrowser(new ProfileDeletionBrowser());
        self::drain();

        $own = $this->openAt(ProfileDeletionPage::class, $this->personAgent(self::USER_ID), self::ACCEPT_KEY, self::USER_ID);
        self::assertSame(
            self::EFFECTIVE_AT,
            self::stateIn($own)[AccountDeletionStateSignalData::deletion][AccountDeletionStateSignalData::effectiveAt],
        );
        self::assertArrayHasKey(HilosProfileTimeZones::LIST, $own[PagePayload::lists]);
        self::assertSame($own, $this->openAt(ProfileDeletionSharedPage::class, $this->sharedPageAgent(), self::ACCEPT_KEY, self::USER_ID));

        foreach ([self::ACCEPT_KEY, self::OTHER_ACCEPT_KEY] as $tab) {
            self::assertSame($own, $this->withSelects(
                0,
                fn (): array => $this->openAt(ProfileDeletionPage::class, $this->personAgent(self::USER_ID), $tab, self::USER_ID),
            ));
        }

        $reads = $this->profileReads();
        self::assertNull($this->withSelects(0, fn (): ?AccountDeletionStateSignalData => $this->stateOf(self::ADMIN_USER_ID)));
        $neighbor = $this->openAt(
            ProfileDeletionSharedPage::class, $this->personAgent(self::USER_ID), self::ADMIN_ACCEPT_KEY, self::ADMIN_USER_ID,
        );
        self::assertSame([AccountDeletionStateSignalData::deletion => null], self::stateIn($neighbor));
        self::assertSame($reads, $this->profileReads(), 'Nobody else opens the memory');
    }

    /**
     * A deletion scheduled and then canceled is fanned each time to both tabs of the person and to no neighbor, and the next
     * full answer says the same. The library schedules in a process of its own, so the memory learns of the request from DB_SYNC
     * alone and reads the set again; the cancel is the agent's own write and changes the retained request in place.
     */
    public function testAScheduledAndACanceledDeletionReachTheTabsAndTheNextFullAnswer(): void
    {
        $nothing = [AccountDeletionStateSignalData::deletion => null];
        $socket = new GroupSocketFixture();
        try {
            foreach ([
                self::ACCEPT_KEY => self::USER_ID,
                self::OTHER_ACCEPT_KEY => self::USER_ID,
                self::ADMIN_ACCEPT_KEY => self::ADMIN_USER_ID,
            ] as $tab => $userId) {
                $socket->open($tab);
                self::assertSame($nothing, $this->answeredState($socket, $tab, $userId));
            }

            new AccountDeletionCommands($this->library, new StepUpCommands($this->library, new PasskeyCommands($this->library)))
                ->scheduleFor(self::USER_ID);
            $signals = $socket->drain();

            $request = Hilos::$db->accountDeletions->liveOf(self::USER_ID);
            $scheduled = [AccountDeletionStateSignalData::deletion => [
                AccountDeletionStateSignalData::requestedAt => $request?->requestedAt,
                AccountDeletionStateSignalData::effectiveAt => $request?->effectiveAt,
            ]];
            self::assertSame($scheduled, $this->publishedState($socket, $signals));
            self::assertSame($nothing, $this->stateOf(self::USER_ID)?->toArray(), 'Nothing told the agent yet');

            $this->deliverCreatedRequest($signals);
            self::assertSame(
                $scheduled,
                $this->withSelects(self::ADMISSION_SELECTS + 1, fn (): ?AccountDeletionStateSignalData => $this->stateOf(self::USER_ID))?->toArray(),
            );
            self::assertSame($scheduled, $this->answeredState($socket, self::ACCEPT_KEY, self::USER_ID));
            self::assertSame($scheduled, $this->answeredState($socket, self::OTHER_ACCEPT_KEY, self::USER_ID));

            SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
            $this->submit(HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, new AccountDeletionCancelActionDTO());

            self::assertSame($nothing, $this->publishedState($socket, $this->drainSignals()));
            self::assertNotNull($request?->canceledAt);
            self::assertSame(
                $nothing,
                $this->withSelects(self::ADMISSION_SELECTS, fn (): ?AccountDeletionStateSignalData => $this->stateOf(self::USER_ID))?->toArray(),
            );
            self::assertSame($nothing, $this->answeredState($socket, self::ACCEPT_KEY, self::USER_ID));
            self::assertSame($nothing, $this->answeredState($socket, self::OTHER_ACCEPT_KEY, self::USER_ID));
        } finally {
            $socket->close();
        }
    }

    /**
     * A person who may no longer be read is refused by the agent, by the root's own part and by the whole subscription alike:
     * no read around the agent, no answer, no group.
     *
     * @param Closure(ProfileDeletionUserAgent): void $close Closes the profile of a person whose page was already answered
     * @param int $selects SELECTs one refused asking makes
     * @param class-string<HilosException> $refusal Exact class of the refusal
     * @param string $message Its words
     */
    #[DataProvider('closedProfiles')]
    public function testAClosedProfileRefusesThePageAlreadyAnswered(Closure $close, int $selects, string $refusal, string $message): void
    {
        SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
        $agent = $this->personAgent(self::USER_ID);
        self::assertInstanceOf(ProfileDeletionUserAgent::class, $agent);
        $page = new ProfileDeletionPage($agent);
        $this->openAt(ProfileDeletionPage::class, $agent, self::ACCEPT_KEY, self::USER_ID);
        $close($agent);
        self::drain();

        foreach ([
            'the agent' => fn (): ?AccountDeletionStateSignalData => $this->stateOf(self::USER_ID),
            'the root\'s own part' => fn (): ?PagePayload => $this->asPerson(
                self::USER_ID,
                static fn (): ?PagePayload => $page->ownPart(self::ACCEPT_KEY),
            ),
            'the subscription' => fn () => $this->asPerson(
                self::USER_ID,
                static fn () => $page->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([])),
            ),
        ] as $door => $ask) {
            $raised = $this->withSelects($selects, static function () use ($ask): ?HilosException {
                try {
                    $ask();
                } catch (HilosException $failure) {
                    return $failure;
                }

                return null;
            });
            self::assertNotNull($raised, "Refused by {$door}");
            self::assertSame([$refusal, $message], [$raised::class, $raised->getMessage()], $door);
            self::assertNull(Hilos::$sr?->takeNextQueuedSignal(), $door);
        }
    }

    /** @return array<string, array{Closure(ProfileDeletionUserAgent): void, int, class-string<HilosException>, string}> Ways a profile closes */
    public static function closedProfiles(): array
    {
        return [
            'a begun erasure' => [
                static function (): void {
                    $request = Hilos::$db->accountDeletions->actions->request(
                        self::USER_ID,
                        TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
                    );
                    self::assertTrue($request->actions->start());
                },
                self::ADMISSION_SELECTS,
                AccountErasingException::class,
                AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE,
            ],
            'a merged account' => [
                static fn () => Hilos::$db->userMerges->actions->add(self::USER_ID, self::ADMIN_USER_ID),
                // The merge just written is found in the process.
                0,
                ValidationException::class,
                AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE,
            ],
            'merge proofs that do not decode' => [
                static function (ProfileDeletionUserAgent $agent): void {
                    $agent->unreadableProofs = new JsonException('Syntax error');
                },
                0,
                InvalidJsonException::class,
                'Saved merge proofs of the person must contain valid JSON.',
            ],
        ];
    }

    /** @return RtContext Runtime of the profile cases with the view the page and the group joins read the tabs by */
    protected function createRuntime(): RtContext
    {
        return new ProfileDeletionRtContext();
    }

    /**
     * @param string $userId Person id as the agent address carries it
     * @return AbstractUserAgent Agent counting the openings of its profile memory
     */
    protected function newPersonAgent(string $userId): AbstractUserAgent
    {
        return new ProfileDeletionUserAgent($userId);
    }

    /**
     * Subscribes a tab: one whole answer, then the joins of the tab's person to the groups of the root.
     *
     * A shared agent joins both groups; the person's own agent leaves the second-factor one to the socket
     * master, which binds it to the page opening.
     *
     * @param class-string<AbstractHilosProfilePage> $pageClass Page to subscribe to
     * @param PageAgentInterface $agent Agent serving it
     * @param string $tab Subscribing connection
     * @param int $userId Person behind the connection
     * @return array<string, mixed> The answer's payload
     */
    private function openAt(string $pageClass, PageAgentInterface $agent, string $tab, int $userId): array
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: $agent->getId()),
            static fn () => new $pageClass($agent)->onSubscribe($tab, new PageRouteParams([])),
        );

        $payload = self::answerPayload(Hilos::$sr?->getNextQueuedSignal(), $tab);
        $joinedGroups = match ($pageClass) {
            ProfileDeletionPage::class => [AccountDeletionGroup::forUser($userId)],
            ProfileDeletionSharedPage::class => [SecondFactorGroup::forUser($userId), AccountDeletionGroup::forUser($userId)],
        };
        foreach ($joinedGroups as $group) {
            $join = Hilos::$sr?->getNextQueuedSignal();
            self::assertInstanceOf(GroupOperationDispatch::class, $join);
            self::assertSame([$tab, $group], [$join->acceptKey, $join->operation->group]);
        }
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());

        return $payload;
    }

    /**
     * Subscribes a tab at its person's own agent and applies what the answer queued, the joins included.
     *
     * @param GroupSocketFixture $socket Socket master the tab is open at
     * @param string $tab Subscribing connection
     * @param int $userId Person behind it, whose agent serves the page
     * @return array<string, mixed> Deletion state of the one page answer
     */
    private function answeredState(GroupSocketFixture $socket, string $tab, int $userId): array
    {
        $this->asPerson($userId, static fn (AbstractUserAgent $agent) => new ProfileDeletionPage($agent)->onSubscribe($tab, new PageRouteParams([])));
        $answers = self::named($socket->drain(), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $answers);

        return self::stateIn(self::answerPayload($answers[0], $tab));
    }

    /**
     * @param GroupSocketFixture $socket Socket master the tabs are open at
     * @param list<SignalDTO> $signals What the write queued
     * @return array<string, mixed> The one state fanned to the person's group, both tabs and no neighbor receiving it
     */
    private function publishedState(GroupSocketFixture $socket, array $signals): array
    {
        $published = self::named($signals, HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE);
        self::assertCount(1, $published);
        self::assertInstanceOf(WebSocketSignalData::class, $published[0]->data);
        self::assertSame('hilos_account_deletion:' . self::USER_ID, $published[0]->data->targetGroup);
        self::assertEqualsCanonicalizing(
            [self::ACCEPT_KEY, self::OTHER_ACCEPT_KEY],
            array_map(static function (Destination $destination): string {
                self::assertInstanceOf(WebSocketDestination::class, $destination);

                return $destination->acceptKey;
            }, $socket->router->localClientDestinations($published[0])),
        );

        return $published[0]->data->data->toArray();
    }

    /**
     * Hands the person's agent the DB_SYNC fact of the created request, the way its worker does.
     *
     * @param list<SignalDTO> $signals What the write queued
     */
    private function deliverCreatedRequest(array $signals): void
    {
        $facts = array_values(array_filter(
            array_map(static fn (SignalDTO $signal): mixed => $signal->data, self::named($signals, SignalConstants::DB_SYNC_CREATED)),
            static fn (mixed $data): bool => $data instanceof DbSyncCreatedSignalData && $data->collectionKey === HilosDbContext::accountDeletions,
        ));
        self::assertCount(1, $facts);
        $this->asPerson(
            self::USER_ID,
            static fn (AbstractUserAgent $agent) => $agent->onSignalDbSyncCreated($facts[0], '', SignalConstants::DB_SYNC_CREATED),
        );
    }

    /**
     * @param int $userId Person whose state is wanted
     * @return ?AccountDeletionStateSignalData What the agent of the person under test answers
     */
    private function stateOf(int $userId): ?AccountDeletionStateSignalData
    {
        return $this->asPerson(
            self::USER_ID,
            static fn (AbstractUserAgent $agent): ?AccountDeletionStateSignalData => $agent->profileAccountDeletionState($userId),
        );
    }

    /** @return int Times the agent of the person under test opened its profile memory */
    private function profileReads(): int
    {
        $agent = $this->personAgent(self::USER_ID);
        self::assertInstanceOf(ProfileDeletionUserAgent::class, $agent);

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
     * @param ?SignalDTO $signal Queued signal
     * @param string $tab Connection it must answer
     * @return array<string, mixed> Payload of the page answer it carries
     */
    private static function answerPayload(?SignalDTO $signal, string $tab): array
    {
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal?->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame($tab, $signal->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);

        return $signal->data->data->payload->toArray();
    }

    /**
     * @param array<string, mixed> $payload Payload of a page answer
     * @return array<string, mixed> Its deletion state
     */
    private static function stateIn(array $payload): array
    {
        return $payload[PagePayload::data][AccountDeletionStateProjector::SECTION];
    }

    /**
     * @param list<SignalDTO> $signals Queued signals
     * @param string $name Signal name
     * @return list<SignalDTO> Those of that name, in order
     */
    private static function named(array $signals, string $name): array
    {
        return array_values(array_filter($signals, static fn (SignalDTO $signal): bool => $signal->signalName->getName() === $name));
    }

    /** Drops what the fixture queued. */
    private static function drain(): void
    {
        while (Hilos::$sr?->getNextQueuedSignal() !== null) {
        }
    }
}

/** Serves the profile root beside the two sections the sample's tabs name, with profile photos turned on. */
abstract class ProfileDeletionApp extends Hilos
{
    public const array PAGES = [
        ProfileDeletionPage::PAGE => ProfileDeletionPage::class,
        ProfileDeletionSignInPage::PAGE => ProfileDeletionSignInPage::class,
        ProfileDeletionSecurityPage::PAGE => ProfileDeletionSecurityPage::class,
    ];

    protected const array FEATURES = [HilosFeature::PROFILE_PHOTO];
}

/** The profile root moved to the agent of the person behind the connection. */
final class ProfileDeletionPage extends AbstractHilosProfilePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;
    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;

    /**
     * @param string $acceptKey Subscribing connection
     * @return ?PagePayload The root's part of the answer without the common snapshot
     */
    public function ownPart(string $acceptKey): ?PagePayload
    {
        return $this->buildProfilePagePayload($acceptKey, new PageRouteParams([]));
    }
}

/** The profile root left at a shared agent of its project. */
final class ProfileDeletionSharedPage extends AbstractHilosProfilePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ProfileDeletionSignInPage extends AbstractHilosProfileSignInPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ProfileDeletionSecurityPage extends AbstractHilosProfileSecurityPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

/** A person's agent that counts how often its profile memory is opened. */
final class ProfileDeletionUserAgent extends AbstractUserAgent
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
final class ProfileDeletionBrowser extends BrowserContext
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

/** The tabs of the profile cases, readable through a view. */
final class ProfileDeletionRtContext extends ProfileIntegrationRtContext
{
    /** Mounts the tabs and their view. */
    public function configure(): void
    {
        parent::configure();
        $this->setRepresent(ProfileIntegrationConnections::RT_COLLECTION, ProfileDeletionConnections::class);
    }
}

/** Read-only view of the connections; nothing here writes a row. */
final class ProfileDeletionConnections extends ViewHilosSessionConnections
{
    /**
     * @param RtState $state Backing state row
     * @return ProfileDeletionConnection View item over the row
     */
    protected function createRtItem(RtState $state): ProfileDeletionConnection
    {
        /** @var ProfileIntegrationConnection $state */
        return new ProfileDeletionConnection($state);
    }
}

/** @extends ViewHilosSessionConnection<ProfileIntegrationConnection> */
final class ProfileDeletionConnection extends ViewHilosSessionConnection
{
}
