<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\Auth\AccountOperation\Exception\AccountErasingException;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\WebAuthn\PasskeyAlgorithm;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserDataConfigKey;
use Hilos\Core\Browser\Config\BrowserDataFieldKey;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserParamType;
use Hilos\Core\Browser\Config\BrowserRuntimeParam;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\BrowserSourceOwner;
use Hilos\Core\Browser\Context\BrowserSourceOwnerLocator;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Item\Identity;
use Hilos\Database\Object\Item\PasskeyCredential;
use Hilos\Database\Object\Item\User;
use Hilos\Hilos;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections as StateHilosConnections;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A page served by a person's own agent is built from that agent's memory on every delivery path (HIL-2699).
 *
 * The page binds the framework's list of sign-in methods and the name joined to the connection, and
 * nothing else, so each SELECT counted here belongs to those three sources. A tab is answered in the
 * frame of the agent serving it. A live change is delivered as the worker does it at the end of its
 * tick: the write has already reached the memories and the browser buffer, and the flush runs in no
 * agent's frame.
 */
final class ProfileOwnerSourcesIntegrationTest extends AccountMergeGuardIntegrationTestCase
{
    private const string RT_OWNER = 'profile-sources-rt-owner';
    private const string TAB = 'profile-sources-tab';
    private const string SECOND_TAB = 'profile-sources-second-tab';
    private const string NEIGHBOR_TAB = 'profile-sources-neighbor-tab';

    private const int PERSON = 41;
    private const int NEIGHBOR = 42;

    /** The admission of an agent's first profile read looks up the person, their merge and their started erasure. */
    private const int FIRST_ADMISSION_SELECTS = 3;

    /** The sign-in methods and the passkeys, one SELECT each. */
    private const int SETS_SELECTS = 2;

    private ?RtContext $previousRt = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> Project facade bound before the case */
    private string $previousApp = Hilos::class;
    private ProfileSourcesLocator $locator;
    private int $passwordId;
    private int $passkeyIdentityId;
    private int $passkeyId;
    private int $neighborPasswordId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousRt = Hilos::$rt;
        $this->previousBrowser = Hilos::$browser;

        // The order a worker subscribes in: the memories mirror a write before the browser hears of it.
        SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
        SourceChangeBus::subscribe(new ProfileSourcesChangeForwarder());
        Hilos::$sr = new TestProjectSignalRouter(ProfileSourcesApp::class);
        Hilos::$rt = new ProfileSourcesRtContext();
        Hilos::$rt->configure();
        RtTruthSourceRegistry::register(ProfileSourcesRtContext::connections, TruthSourceKeys::all(), self::RT_OWNER);

        ProfileSourcesApp::initBrowser(new ProfileSourcesBrowser());
        $this->locator = new ProfileSourcesLocator();
        Hilos::$browser?->bindSourceOwnerLocator($this->locator);

        $this->passwordId = self::seedMethod(self::PERSON, IdentityType::PASSWORD, 'person@example.test');
        $this->passkeyIdentityId = self::seedMethod(self::PERSON, IdentityType::PASSKEY, 'person-key');
        $this->neighborPasswordId = self::seedMethod(self::NEIGHBOR, IdentityType::PASSWORD, 'neighbor@example.test');
        Database::sql(
            'INSERT INTO `hilos_passkey_credential` '
            . '(`identity_id`, `user_id`, `credential_id`, `public_key`, `algorithm`, `user_handle`, `label`, `created_at`) '
            . "VALUES (?, ?, 'person-key', 'PUBLIC_KEY', ?, 'person-handle', 'Desk key', 1735689600000)",
            [$this->passkeyIdentityId, self::PERSON, PasskeyAlgorithm::Es256->value],
        );
        $this->passkeyId = Database::lastInsertId();
        Database::sqlRun("UPDATE `hilos_user` SET `name` = 'Alex' WHERE `id` = ?", [self::PERSON]);
        Database::sqlRun("UPDATE `hilos_user` SET `name` = 'Robin' WHERE `id` = ?", [self::NEIGHBOR]);

        $this->connect(self::TAB, self::PERSON);
        $this->connect(self::SECOND_TAB, self::PERSON);
        $this->connect(self::NEIGHBOR_TAB, self::NEIGHBOR);
        Hilos::$browser?->flushToSignalRouter();
        self::drain();
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterAgent(self::RT_OWNER);
        Hilos::$rt = $this->previousRt;
        $this->previousApp::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    /** Whoever serves the page, the tab is sent the same frame; only the shared agent reads the sets for every answer. */
    public function testThePersonsAgentAnswersWhatASharedAgentAnswers(): void
    {
        $own = $this->withSelects(self::FIRST_ADMISSION_SELECTS + self::SETS_SELECTS, fn (): array => $this->openAtOwnAgent(self::TAB, self::PERSON));
        $shared = $this->withSelects(self::SETS_SELECTS, fn (): array => $this->openAtSharedAgent(self::TAB));
        $this->withSelects(self::SETS_SELECTS, fn (): array => $this->openAtSharedAgent(self::TAB));

        self::assertSame($shared, $own);
        self::assertSame([
            PagePayload::data => [ProfileSourcesSelfConnectionData::DATA => [
                StateHilosConnection::acceptKey => self::TAB,
                StateHilosConnection::userId => self::PERSON,
                User::id => self::PERSON,
                User::name => 'Alex',
            ]],
            PagePayload::lists => [HilosProfileIdentitiesBrowserList::LIST => [PagePayload::items => [[
                PagePayload::itemKey => self::PERSON,
                PagePayload::slots => [
                    ProfileSourcesRtContext::connections => [StateHilosConnection::userId => self::PERSON],
                    HilosDbContext::identities => [
                        self::methodRow($this->passwordId, self::PERSON, IdentityType::PASSWORD, 'person@example.test'),
                        self::methodRow($this->passkeyIdentityId, self::PERSON, IdentityType::PASSKEY, 'person-key'),
                    ],
                    HilosDbContext::passkeyCredentials => [[
                        PasskeyCredential::id => $this->passkeyId,
                        PasskeyCredential::userId => self::PERSON,
                        PasskeyCredential::identityId => $this->passkeyIdentityId,
                        PasskeyCredential::label => 'Desk key',
                        PasskeyCredential::createdAt => 1735689600000,
                    ]],
                ],
            ]]]],
        ], $own);
    }

    /** A second tab and a repeated full answer read nothing, and each tab keeps the connection row of its own. */
    public function testTheSecondTabAndARepeatedAnswerReadNothing(): void
    {
        $first = $this->openAtOwnAgent(self::TAB, self::PERSON);

        $second = $this->withSelects(0, fn (): array => $this->openAtOwnAgent(self::SECOND_TAB, self::PERSON));
        $repeated = $this->withSelects(0, fn (): array => $this->answerTab(self::TAB, $this->personAgent(self::PERSON)));

        self::assertSame($first, $repeated);
        self::assertSame($first[PagePayload::lists], $second[PagePayload::lists]);
        self::assertSame([self::TAB, 'Alex'], self::selfConnection($first));
        self::assertSame([self::SECOND_TAB, 'Alex'], self::selfConnection($second));
    }

    /** A renamed key and a renamed person reach both tabs out of the memory, with not one SELECT. */
    public function testAChangedKeyLabelAndNameReachBothTabsWithoutAnyRead(): void
    {
        $this->openAtOwnAgent(self::TAB, self::PERSON);
        $this->openAtOwnAgent(self::SECOND_TAB, self::PERSON);

        $labeled = $this->deliver(0, self::PERSON, function (): void {
            $credential = Hilos::$db->passkeyCredentials[$this->passkeyId]->getObject();
            $credential->label = 'Travel key';
            $credential->sync();
        });

        self::assertSame([self::TAB, self::SECOND_TAB], array_keys($labeled));
        self::assertSame($labeled[self::TAB], $labeled[self::SECOND_TAB]);
        self::assertSame([$this->passkeyId => 'Travel key'], self::keyLabels($labeled[self::TAB]));
        self::assertSame([$this->passwordId, $this->passkeyIdentityId], self::methodIds($labeled[self::TAB]));

        $renamed = $this->deliver(0, self::PERSON, static fn () => Hilos::$db->users[self::PERSON]->actions->rename('Sasha'));

        self::assertSame([self::TAB, self::SECOND_TAB], array_keys($renamed));
        self::assertSame([self::TAB, 'Sasha'], self::selfConnection($renamed[self::TAB]));
        self::assertSame([self::SECOND_TAB, 'Sasha'], self::selfConnection($renamed[self::SECOND_TAB]));
    }

    /** A sign-in method added and then removed is read once for the agent, however many tabs it is sent to. */
    public function testACreatedAndADeletedMethodRereadTheirSetOnceForBothTabs(): void
    {
        $this->openAtOwnAgent(self::TAB, self::PERSON);
        $this->openAtOwnAgent(self::SECOND_TAB, self::PERSON);
        $linkId = 0;

        $created = $this->deliver(1, self::PERSON, static function () use (&$linkId): void {
            $linkId = (int)Hilos::$db->identities->createMagicLinkIdentity(self::PERSON, 'link@example.test')->id;
        });

        self::assertSame([self::TAB, self::SECOND_TAB], array_keys($created));
        self::assertSame($created[self::TAB], $created[self::SECOND_TAB]);
        self::assertSame([$this->passwordId, $this->passkeyIdentityId, $linkId], self::methodIds($created[self::TAB]));
        self::assertSame([$this->passkeyId => 'Desk key'], self::keyLabels($created[self::TAB]));

        $deleted = $this->deliver(1, self::PERSON, static fn () => Hilos::$db->identities->deleteIdentity(self::PERSON, $linkId));

        self::assertSame([self::TAB, self::SECOND_TAB], array_keys($deleted));
        self::assertSame($deleted[self::TAB], $deleted[self::SECOND_TAB]);
        self::assertSame([$this->passwordId, $this->passkeyIdentityId], self::methodIds($deleted[self::TAB]));
    }

    /** Beside a tab at the person's agent, a tab at a shared one is built from both sets again, and a neighbor's tab hears nothing. */
    public function testATabAtASharedAgentReadsItsSetsOnALiveChange(): void
    {
        $this->openAtOwnAgent(self::TAB, self::PERSON);
        $this->openAtSharedAgent(self::SECOND_TAB);
        $this->openAtOwnAgent(self::NEIGHBOR_TAB, self::NEIGHBOR);

        $created = $this->deliver(
            1 + self::SETS_SELECTS,
            self::PERSON,
            static fn () => Hilos::$db->identities->createMagicLinkIdentity(self::PERSON, 'link@example.test'),
        );

        self::assertSame([self::TAB, self::SECOND_TAB], array_keys($created));
        self::assertSame($created[self::TAB], $created[self::SECOND_TAB]);
        self::assertCount(3, self::methodIds($created[self::TAB]));

        $neighborCreated = $this->deliver(
            1,
            self::NEIGHBOR,
            static fn () => Hilos::$db->identities->createMagicLinkIdentity(self::NEIGHBOR, 'neighbor-link@example.test'),
        );

        self::assertSame([self::NEIGHBOR_TAB], array_keys($neighborCreated));
        self::assertContains($this->neighborPasswordId, self::methodIds($neighborCreated[self::NEIGHBOR_TAB]));
        self::assertCount(2, self::methodIds($neighborCreated[self::NEIGHBOR_TAB]));
    }

    /** An agent serving somebody else's tab leaves that person's rows to the collections and builds no memory for them. */
    public function testAnotherPersonsTabIsReadPastTheMemory(): void
    {
        $agent = $this->personAgent(self::PERSON);
        $this->subscribe(self::NEIGHBOR_TAB);

        $answer = $this->withSelects(1 + self::SETS_SELECTS, fn (): array => $this->answerTab(self::NEIGHBOR_TAB, $agent));

        self::assertSame([self::NEIGHBOR_TAB, 'Robin'], self::selfConnection($answer));
        self::assertSame([$this->neighborPasswordId], self::methodIds($answer));
        self::assertSame([], self::keyLabels($answer));
        $this->withSelects(
            self::FIRST_ADMISSION_SELECTS + self::SETS_SELECTS,
            fn (): array => $this->openAtOwnAgent(self::TAB, self::PERSON),
        );
    }

    /**
     * A person who may no longer be read fails the page, whole: the answer raises the refusal, a live change tells
     * each tab its page failed, and neither reads the tables around the agent nor sends a list with rows missing.
     *
     * @param Closure(): void $close Closes the person's profile, already read by two tabs
     * @param int $admissionSelects SELECTs the refused admission makes, the person's row being in the process
     * @param class-string<ValidationException> $refusal Exact class of the refusal
     * @param string $message Its words
     */
    #[DataProvider('closedProfiles')]
    public function testAClosedProfileFailsTheAnswerAndTheLiveChange(
        Closure $close,
        int $admissionSelects,
        string $refusal,
        string $message,
    ): void {
        $this->openAtOwnAgent(self::TAB, self::PERSON);
        $this->openAtOwnAgent(self::SECOND_TAB, self::PERSON);
        $close();
        Hilos::$browser?->flushToSignalRouter();
        self::drain();

        $raised = $this->withSelects($admissionSelects, fn (): ?ValidationException => $this->asPerson(
            self::PERSON,
            static function (AbstractUserAgent $agent): ?ValidationException {
                try {
                    Hilos::$browser?->buildSubscribeSnapshot(ProfileSourcesPage::PAGE, self::TAB, new PageRouteParams([]), $agent);
                } catch (ValidationException $failure) {
                    return $failure;
                }

                return null;
            },
        ));
        self::assertNotNull($raised, 'The refusal leaves the snapshot');
        self::assertSame([$refusal, $message], [$raised::class, $raised->getMessage()]);

        $this->asPerson(self::PERSON, static fn () => Hilos::$db->identities->createMagicLinkIdentity(self::PERSON, 'link@example.test'));
        self::drain();
        $contained = $this->withSelects(2 * $admissionSelects, static fn (): array => Hilos::$browser?->flushToSignalRouter() ?? []);

        self::assertSame(
            [[$refusal, $message], [$refusal, $message]],
            array_map(static fn (ContainedFailure $card): array => [$card->failure::class, $card->failure->getMessage()], $contained),
        );
        $frames = self::framesByTab();
        self::assertSame([self::TAB, self::SECOND_TAB], array_keys($frames));
        foreach ($frames as $tab => [$name, $error]) {
            self::assertTrue(Hilos::$sr?->hasPageDeliveryFailure($tab));
            self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $name);
            self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
            self::assertSame(
                [ProfileSourcesPage::PAGE, HttpConstants::HTTP_INTERNAL_ERROR, 'internal_error'],
                [$error->page, $error->httpCode, $error->errorCode],
            );
        }
    }

    /** @return array<string, array{Closure(): void, int, class-string<ValidationException>, string}> Ways a profile closes */
    public static function closedProfiles(): array
    {
        return [
            'a merged account' => [
                static fn () => Hilos::$db->userMerges->actions->add(self::PERSON, self::NEIGHBOR),
                // The merge just written is found in the process.
                0,
                ValidationException::class,
                AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE,
            ],
            'a begun erasure' => [
                static function (): void {
                    $request = Hilos::$db->accountDeletions->actions->request(
                        self::PERSON,
                        TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
                    );
                    self::assertTrue($request->actions->start());
                },
                // The absent merge and the started erasure are both looked up.
                2,
                AccountErasingException::class,
                AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE,
            ],
        ];
    }

    /**
     * Opens the page of one tab at the person's own agent, which the subscription names from the first answer on.
     *
     * @param string $tab Connection
     * @param int $userId Person whose agent serves the page
     * @return array<string, mixed> The answer's payload
     */
    private function openAtOwnAgent(string $tab, int $userId): array
    {
        $agent = $this->personAgent($userId);
        $this->subscribe($tab);
        $answer = $this->answerTab($tab, $agent);
        $this->locator->owners[(string)$userId] = $agent;
        Hilos::$sr?->bindPageAgent($tab, ProfileSourcesPage::PAGE, AbstractUserAgent::AGENT_TYPE, (string)$userId);

        return $answer;
    }

    /**
     * @param string $tab Connection whose page the project's shared agent serves
     * @return array<string, mixed> The answer's payload
     */
    private function openAtSharedAgent(string $tab): array
    {
        $this->subscribe($tab);
        $answer = $this->answerTab($tab, new ProfileSourcesSharedAgent());
        Hilos::$sr?->bindPageAgent($tab, ProfileSourcesPage::PAGE, ProfileSourcesSharedAgent::AGENT_TYPE, null);

        return $answer;
    }

    /** @param string $tab Connection whose page subscription the mirror registers */
    private function subscribe(string $tab): void
    {
        Hilos::$sr?->subscribeToPage(ProfileSourcesPage::PAGE, new WebSocketPageSubscribeSignalDTO($tab, ProfileSourcesPage::PAGE));
    }

    /**
     * Answers one tab whole, in the frame of the agent serving it.
     *
     * @param string $tab Connection
     * @param AbstractAgent $agent Agent serving the page
     * @return array<string, mixed> Payload of the one page_response queued
     */
    private function answerTab(string $tab, AbstractAgent $agent): array
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: $agent->getId()),
            static fn () => new ProfileSourcesPage($agent)->onSubscribe($tab, new PageRouteParams([])),
        );
        $payloads = self::payloadsByTab();
        self::assertSame([$tab], array_keys($payloads));

        return $payloads[$tab];
    }

    /**
     * Makes one write as the person's agent and delivers it the way the end of a worker's tick does, in nobody's frame.
     *
     * @param int $selects SELECTs the delivery may make to all the tabs together
     * @param int $userId Person whose agent writes
     * @param Closure(): mixed $write Write to deliver
     * @return array<string, array<string, mixed>> Payload each tab was sent, in the order of the subscriptions
     */
    private function deliver(int $selects, int $userId, Closure $write): array
    {
        $this->asPerson($userId, static fn (): mixed => $write());
        self::drain();
        self::assertNull(ExecutionContext::currentAgentId());

        $contained = $this->withSelects($selects, static fn (): array => Hilos::$browser?->flushToSignalRouter() ?? []);
        self::assertSame([], $contained);

        return self::payloadsByTab();
    }

    /**
     * @param string $tab Connection to register
     * @param int $userId Person signed in on it
     */
    private function connect(string $tab, int $userId): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::RT_OWNER),
            static fn () => Hilos::$rt?->connections->actions->register($tab, $userId),
        );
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

    /** @return array<string, array<string, mixed>> Payload of the page_response each tab was sent, and of no other frame */
    private static function payloadsByTab(): array
    {
        $payloads = [];
        foreach (self::framesByTab() as $tab => [$name, $response]) {
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $name);
            self::assertInstanceOf(PageResponseSignalData::class, $response);
            self::assertSame(ProfileSourcesPage::PAGE, $response->pageKey);
            $payloads[$tab] = $response->payload->toArray();
        }

        return $payloads;
    }

    /** @return array<string, array{string, SignalDataInterface}> Name and payload of the one frame each tab was sent */
    private static function framesByTab(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $tab = $signal->data->targetAcceptKey;
            self::assertNotNull($tab);
            self::assertArrayNotHasKey($tab, $frames, 'One frame for a tab');
            $frames[$tab] = [$signal->signalName->getName(), $signal->data->data];
        }

        return $frames;
    }

    /**
     * @param array<string, mixed> $payload Payload a tab was sent
     * @return array{string, string} Connection the tab was shown as its own, and the name joined to it
     */
    private static function selfConnection(array $payload): array
    {
        $data = $payload[PagePayload::data][ProfileSourcesSelfConnectionData::DATA];

        return [$data[StateHilosConnection::acceptKey], $data[User::name]];
    }

    /**
     * @param array<string, mixed> $payload Payload a tab was sent
     * @return list<int> Ids of the sign-in methods on its list, in ascending order
     */
    private static function methodIds(array $payload): array
    {
        $ids = array_column(self::listSlots($payload)[HilosDbContext::identities], Identity::id);
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $payload Payload a tab was sent
     * @return array<int, string> Label of each passkey on its list, by passkey id
     */
    private static function keyLabels(array $payload): array
    {
        return array_column(self::listSlots($payload)[HilosDbContext::passkeyCredentials], PasskeyCredential::label, PasskeyCredential::id);
    }

    /**
     * @param array<string, mixed> $payload Payload a tab was sent
     * @return array<string, mixed> Fragments of the one item of its list
     */
    private static function listSlots(array $payload): array
    {
        $items = $payload[PagePayload::lists][HilosProfileIdentitiesBrowserList::LIST][PagePayload::items];
        self::assertCount(1, $items);

        return $items[0][PagePayload::slots];
    }

    /**
     * @param int $id Sign-in method
     * @param int $userId Its owner
     * @param string $type Method type
     * @param string $identifier Method identifier
     * @return array<string, mixed> The method as the list shows it
     */
    private static function methodRow(int $id, int $userId, string $type, string $identifier): array
    {
        return [
            Identity::id => $id,
            Identity::userId => $userId,
            Identity::type => $type,
            Identity::identifier => $identifier,
            Identity::provider => null,
            Identity::verified => true,
            Identity::passwordChangedAt => null,
            Identity::providerName => null,
        ];
    }

    /**
     * @param int $userId Fixture person
     * @param string $type Sign-in method type
     * @param string $identifier Sign-in method identifier
     * @return int Id of the method, read without warming the ORM
     */
    private static function seedMethod(int $userId, string $type, string $identifier): int
    {
        self::seedIdentity($userId, $type, $identifier);

        return (int)Database::sql(
            'SELECT `id` FROM `hilos_identity` WHERE `type` = ? AND `identifier` = ?',
            [$type, $identifier],
        )->field('id');
    }
}

/** Serves one page bound to the framework's list of sign-in methods and to the project's connection data. */
abstract class ProfileSourcesApp extends Hilos
{
    public const array AGENTS = [
        ProfileSourcesSharedAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => ProfileSourcesSharedAgent::class],
        IntegrationUserAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => IntegrationUserAgent::class],
    ];

    public const array PAGES = [ProfileSourcesPage::PAGE => ProfileSourcesPage::class];

    public const array BROWSER_LISTS = [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::class];

    public const array BROWSER_DATA = [ProfileSourcesSelfConnectionData::DATA => ProfileSourcesSelfConnectionData::class];

    public const array PAGE_LISTS = [
        ProfileSourcesPage::PAGE => [HilosProfileIdentitiesBrowserList::LIST => HilosProfileIdentitiesBrowserList::BINDING],
    ];

    public const array PAGE_DATA = [
        ProfileSourcesPage::PAGE => [ProfileSourcesSelfConnectionData::DATA => HilosProfileIdentitiesBrowserList::BINDING],
    ];
}

/**
 * A page with no part of its own, so its whole answer is what the bound sources give.
 *
 * Open to a frozen person, so the gate judging every live delivery asks for no account standing: that
 * verdict has reads of its own, remembered for the process, and they are not the page's sources.
 */
final class ProfileSourcesPage extends AbstractPage
{
    public const string PAGE = 'profile_sources_fixture';
    public const string SUBSCRIPTION_AGENT_TYPE = ProfileSourcesSharedAgent::AGENT_TYPE;
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;
    public const bool OPEN_WHILE_FROZEN = true;
    public const array BROWSER = [BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PROFILE];
}

/** The tab's own connection and the name of the person on it, declared the way a project declares them. */
final class ProfileSourcesSelfConnectionData
{
    public const string DATA = 'selfConnection';

    public const array DB_USERS = [
        BrowserSourceKey::TYPE => BrowserSourceType::DB,
        BrowserSourceKey::KEY => HilosDbContext::users,
    ];

    public const array BROWSER = [
        BrowserDataConfigKey::PARAMS => [
            BrowserRuntimeParam::ACCEPT_KEY => [
                BrowserParamKey::TYPE => BrowserParamType::STRING,
                BrowserParamKey::REQUIRED => true,
            ],
        ],
        BrowserDataConfigKey::SOURCES => [
            self::DB_USERS,
            HilosProfileIdentitiesBrowserList::RT_CONNECTIONS,
        ],
        BrowserDataConfigKey::ROWS => [
            [
                BrowserDataFieldKey::SOURCE => HilosProfileIdentitiesBrowserList::RT_CONNECTIONS,
                BrowserDataFieldKey::ROW_KEY => StateHilosConnection::userId,
                BrowserDataFieldKey::WHERE => [
                    StateHilosConnection::acceptKey => HilosProfileIdentitiesBrowserList::TABLE_ACCEPT_KEY,
                ],
                BrowserDataFieldKey::FIELDS => [
                    StateHilosConnection::acceptKey,
                    StateHilosConnection::userId,
                ],
            ],
            [
                BrowserDataFieldKey::SOURCE => self::DB_USERS,
                BrowserDataFieldKey::ROW_KEY => User::id,
                BrowserDataFieldKey::VIA => [User::id => StateHilosConnection::userId],
                BrowserDataFieldKey::FIELDS => [User::id, User::name],
                BrowserDataFieldKey::TRIGGERS => [User::name],
            ],
        ],
    ];
}

/** Serves the page for everybody and owns no source rows. */
final class ProfileSourcesSharedAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

/** Finds the person's agent by the instance the subscription mirror names, as the worker does. */
final class ProfileSourcesLocator implements BrowserSourceOwnerLocator
{
    /** @var array<string, BrowserSourceOwner> Agents running here, by index */
    public array $owners = [];

    /**
     * @param PageSubscription $subscription Subscription whose rows are being built
     * @return ?BrowserSourceOwner Person's agent serving it, or null for a page of the shared agent
     */
    public function sourceOwnerServing(PageSubscription $subscription): ?BrowserSourceOwner
    {
        return $subscription->agentIndex === null ? null : $this->owners[$subscription->agentIndex] ?? null;
    }
}

/** Hands every committed source fact to the browser context, as the worker does when it drains its writes. */
final class ProfileSourcesChangeForwarder implements SourceChangeSubscriberInterface
{
    /**
     * @param SourceChange $change Committed source fact
     * @param SourceChangeProvenance $provenance Origin of the fact
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        Hilos::$browser?->record($change);
    }
}

/** Resolves the person behind a tab from its connection row. */
final class ProfileSourcesBrowser extends BrowserContext
{
    /**
     * @param string $acceptKey Connection
     * @return ConnectionIdentity Person its row names
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(Hilos::$rt?->connections[$acceptKey]?->userId);
    }
}

/** Presence-stage connection with no fields of its own. */
final class ProfileSourcesConnection extends StateHilosConnection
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

/** @extends StateHilosConnections<ProfileSourcesConnection> */
final class ProfileSourcesConnectionStates extends StateHilosConnections
{
    public const string STATE_CLASS = ProfileSourcesConnection::class;
}

/** @extends HilosConnection<ProfileSourcesConnection> */
final class ProfileSourcesConnectionItem extends HilosConnection
{
}

/** @extends HilosConnectionActions<ProfileSourcesConnectionItem> */
final class ProfileSourcesConnectionItemActions extends HilosConnectionActions
{
}

/** @extends HilosConnectionsActions<ProfileSourcesConnectionItem, ProfileSourcesConnections> */
final class ProfileSourcesConnectionsActions extends HilosConnectionsActions
{
}

/** @extends HilosConnections<ProfileSourcesConnectionItem, ProfileSourcesConnectionsActions> */
final class ProfileSourcesConnections extends HilosConnections
{
    /**
     * @param RtState $state Backing state row
     * @return ProfileSourcesConnectionItem View item over the row
     */
    protected function createRtItem(RtState $state): ProfileSourcesConnectionItem
    {
        /** @var ProfileSourcesConnection $state */
        return new ProfileSourcesConnectionItem($state);
    }
}

/**
 * Runtime context mounting the connections under the key the framework's list reads them by.
 *
 * @property-read ProfileSourcesConnections $connections
 */
final class ProfileSourcesRtContext extends RtContext
{
    public const string connections = HilosProfileIdentitiesBrowserList::CONNECTIONS;

    /** Mounts the connections with the write API the cases register tabs through. */
    public function configure(): void
    {
        $this->_stateCollections[self::connections] = ProfileSourcesConnectionStates::init();
        $this->setRepresent(
            self::connections,
            ProfileSourcesConnections::class,
            ProfileSourcesConnectionsActions::class,
            ProfileSourcesConnectionItemActions::class,
        );
    }
}
