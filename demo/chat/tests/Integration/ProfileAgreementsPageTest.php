<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Browser\ChatBrowserList;
use Demo\Chat\Constants\AgentType;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsPage;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Legal\LegalAgreementsGroup;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalSettings;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Pages\Legal\DTO\LegalRevisionChangesActionDTO;
use Hilos\Pages\Legal\DTO\LegalRevisionChangesReplyDTO;
use Hilos\Pages\Legal\DTO\LegalRevisionTextActionDTO;
use Hilos\Pages\Legal\DTO\LegalRevisionTextReplyDTO;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Runtime\RtStaleness;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\Attributes\DataProvider;

/** The initial page answer owns its legal sections; history actions read only on request. */
final class ProfileAgreementsPageTest extends IntegrationTestCase
{
    private const string ACCEPT_KEY = 'legal-profile-accept';
    private const string TEST_AGENT = 'legal-profile-test';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::TEST_AGENT);
        Hilos::$rt->connections->actions->clear();
        $this->userId = (int)Hilos::$db->users->actions->createWithName('Legal profile owner')->id;
        $session = Hilos::$db->sessions->actions->createAnonymous(substr(hash('sha256', $this->nameWithDataSet()), 0, 32));
        $session->actions->bindUser($this->userId);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, $session->token, (int)$session->id);
        Hilos::$sr = new ChatSignalRouter();
    }

    protected function tearDown(): void
    {
        RtStaleness::reset();
        Hilos::$rt->connections->actions->clear();
        RtTruthSourceRegistry::unregisterAgent(self::TEST_AGENT);
        TruthSourceRegistry::unregisterAgent(self::TEST_AGENT);
        Hilos::$sr = null;
        Hilos::initBrowser();
        parent::tearDown();
    }

    /** @return iterable<string, array{class-string<AbstractPage>, ?string}> Legal sections owned by each page */
    public static function pages(): iterable
    {
        yield 'agreements' => [ProfileAgreementsPage::class, LegalAgreementsProjector::TEXTS_SECTION];
        yield 'history' => [ProfileAgreementsHistoryPage::class, LegalAgreementsProjector::REVISIONS_SECTION];
        yield 'profile root' => [ProfilePage::class, null];
    }

    /**
     * @param class-string<AbstractPage> $pageClass Subscribed page
     * @param ?string $extraSection Legal section beside lightweight state
     */
    #[DataProvider('pages')]
    public function testOneResponseCarriesTheWholePage(string $pageClass, ?string $extraSection): void
    {
        Hilos::$sr->subscribeToPage($pageClass::PAGE, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $pageClass::PAGE));
        $agent = in_array($pageClass, [ProfilePage::class, ProfileAgreementsPage::class], true)
            ? new UserAgent((string)$this->userId)
            : new ChatAgent();
        ExecutionContext::run(new ExecutionFrame(acceptKey: self::ACCEPT_KEY), static function () use ($pageClass, $agent): void {
            new $pageClass($agent)->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        });
        $socket = new GroupSocketFixture();
        $socket->open(self::ACCEPT_KEY);
        $answers = [];
        try {
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal instanceof GroupOperationDispatch) {
                    $socket->apply($signal);
                }
                if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                    self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                    self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
                    $answers[] = $signal->data->data->toArray();
                }
            }
            $legalMembership = $socket->router->groupSubscriptionName(self::ACCEPT_KEY, LegalAgreementsGroup::NAME);
            $secondFactorMembership = $socket->router->groupSubscriptionName(self::ACCEPT_KEY, SecondFactorGroup::NAME);
        } finally {
            $socket->close();
        }
        self::assertCount(1, $answers);
        self::assertSame($pageClass::PAGE, $answers[0][PageResponseSignalData::page]);
        self::assertSame(SecondFactorGroup::forUser($this->userId), $secondFactorMembership);
        $sections = $answers[0][PageResponseSignalData::payload][PagePayload::data];
        if ($pageClass === ProfilePage::class) {
            // Overview keeps the common identity list and no longer projects legal summaries.
            $lists = $answers[0][PageResponseSignalData::payload][PagePayload::lists] ?? [];
            self::assertArrayHasKey(HilosProfileIdentitiesBrowserList::LIST, $lists);
            self::assertArrayNotHasKey(ChatBrowserList::PROFILE_SESSIONS, $lists);
            self::assertArrayHasKey(PageCatalogConstants::WIRE_PAGE_HEAD_OWNER, $sections);
            self::assertArrayNotHasKey(LegalAgreementsProjector::SECTION, $sections);
            self::assertNull($legalMembership);
            return;
        }
        self::assertSame(['none', 'none'], array_column($sections[LegalAgreementsProjector::SECTION]['documents'], 'standing'));
        self::assertSame('2026-10-01', $sections[LegalAgreementsProjector::SECTION]['documents'][0]['current']['revisionId']);
        if ($extraSection !== null) {
            self::assertCount(2, $sections[$extraSection]['documents']);
        }
        if ($extraSection === LegalAgreementsProjector::TEXTS_SECTION) {
            self::assertCount(6, $sections[$extraSection]['documents'][0]['current']);
            self::assertNull($sections[$extraSection]['documents'][0]['held']);
            self::assertNull($legalMembership);
            return;
        }
        if ($extraSection === LegalAgreementsProjector::REVISIONS_SECTION) {
            self::assertSame(
                ['2026-09-17', '2026-09-27', '2026-10-01'],
                array_column($sections[$extraSection]['documents'][0]['revisions'], 'revisionId'),
            );
            self::assertArrayNotHasKey(LegalAgreementsProjector::TEXTS_SECTION, $sections);
        }
        self::assertSame(
            LegalAgreementsGroup::forUser($this->userId),
            $legalMembership,
        );
    }

    public function testAgreementsPageUsesOwnerMemoryOnRepeatAndKeepsStatusAndTextsPaired(): void
    {
        TruthSourceRegistry::register(HilosDbContext::legalAcceptances, TruthSourceKeys::all(), self::TEST_AGENT);
        Hilos::$db->legalAcceptances->actions->accept($this->userId, LegalDocument::TERMS, '2026-09-27');
        Hilos::$db->forgetLoadedDataForTest();

        $agent = new UserAgent((string)$this->userId);
        $first = $this->subscribeAgreements($agent);
        $today = LegalStandingResolver::today();
        $expectedState = LegalAgreementsProjector::stateFor($this->userId, $today)->toArray();
        $expectedTexts = LegalAgreementsProjector::textsFor($this->userId, $today);

        self::assertSame($expectedState, $first[LegalAgreementsProjector::SECTION]);
        self::assertSame($expectedTexts, $first[LegalAgreementsProjector::TEXTS_SECTION]);
        self::assertSame('2026-09-27', $first[LegalAgreementsProjector::SECTION]['documents'][0]['held']['revisionId']);
        self::assertSame('2026-10-01', $first[LegalAgreementsProjector::SECTION]['documents'][0]['current']['revisionId']);
        self::assertNotNull($first[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);
        self::assertCount(6, $first[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);
        self::assertCount(6, $first[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['current']);
        self::assertNull($first[LegalAgreementsProjector::SECTION]['documents'][1]['held']);
        self::assertNull($first[LegalAgreementsProjector::TEXTS_SECTION]['documents'][1]['held']);

        $selectsBefore = (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
        $second = $this->subscribeAgreements($agent);
        $selectsAfter = (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];

        self::assertSame($selectsBefore, $selectsAfter);
        self::assertSame($first[LegalAgreementsProjector::SECTION], $second[LegalAgreementsProjector::SECTION]);
        self::assertSame($first[LegalAgreementsProjector::TEXTS_SECTION], $second[LegalAgreementsProjector::TEXTS_SECTION]);
    }

    public function testBrowserContextObservesLegalAcceptanceFactsForActiveAgreementsOwner(): void
    {
        $foreignUserId = (int)Hilos::$db->users->actions->createWithName('Foreign agreements owner')->id;
        $this->bindAgreementsSubscription(self::ACCEPT_KEY, $this->userId);

        $resends = 0;
        $resender = $this->createMock(PageResender::class);
        $resender->method('resendPage')->willReturnCallback(
            static function (string $page, string $acceptKey) use (&$resends): PageResendOutcome {
                self::assertSame(ProfileAgreementsPage::PAGE, $page);
                self::assertSame(self::ACCEPT_KEY, $acceptKey);
                $resends++;

                return PageResendOutcome::Answered;
            },
        );
        Hilos::$browser->bindPageResender($resender);

        // Two facts for the same owner in one flush produce one complete resend.
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '1', ['user_id' => $this->userId]));
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '2', ['userId' => $this->userId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(1, $resends);

        // A foreign user's fact does not wake this connection.
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '3', ['user_id' => $foreignUserId]));
        Hilos::$browser->record(SourceChange::dbUpdated(HilosDbContext::legalAcceptances, '4', ['userId' => $foreignUserId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(1, $resends);

        // Ownership transfer naming this owner in previous wakes this connection.
        Hilos::$browser->record(SourceChange::dbUpdated(
            HilosDbContext::legalAcceptances,
            '5',
            ['user_id' => $foreignUserId],
            previous: ['user_id' => $this->userId],
        ));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(2, $resends);

        // An empty fact and a collection clear fall back to verifying this owner's set.
        Hilos::$browser->record(SourceChange::dbDeleted(HilosDbContext::legalAcceptances, '6', []));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(3, $resends);

        Hilos::$browser->record(SourceChange::dbCleared(HilosDbContext::legalAcceptances));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(4, $resends);

        // Non-legal DB facts and RT facts do not trigger an agreements resend.
        Hilos::$browser->record(SourceChange::dbUpdated(HilosDbContext::users, (string)$this->userId, ['name' => 'Renamed']));
        Hilos::$browser->record(SourceChange::rtUpdated(ChatRtContext::connections, self::ACCEPT_KEY, ['userId' => $this->userId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(4, $resends);

        // A frozen account can still receive live agreements resends (OPEN_WHILE_FROZEN).
        TruthSourceRegistry::register(HilosDbContext::legalAcceptances, TruthSourceKeys::all(), self::TEST_AGENT);
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::TEST_AGENT);
        $refusalSetting = Hilos::$db->settings[LegalSettings::REFUSAL_KEY] ?? null;
        if ($refusalSetting !== null) {
            $refusalSetting->actions->updateValue(LegalSettings::REFUSAL_FREEZE);
        } else {
            Hilos::$db->settings->actions->add(
                LegalSettings::REFUSAL_KEY,
                LegalSettings::REFUSAL_FREEZE,
                Hilos::$setting->catalog(),
            );
        }
        Hilos::$db->legalAcceptances->actions->accept($this->userId, LegalDocument::TERMS, '2026-09-17');
        self::assertTrue(AccountStandingResolver::isFrozen($this->userId));
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '7', ['user_id' => $this->userId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(5, $resends);

        // Another profile page does not observe legalAcceptances through this hook.
        Hilos::$sr->subscribeToPage(
            ProfileAgreementsHistoryPage::PAGE,
            new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, ProfileAgreementsHistoryPage::PAGE),
        );
        Hilos::$sr->bindPageAgent(self::ACCEPT_KEY, ProfileAgreementsHistoryPage::PAGE, AgentType::CHAT, null);
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '8', ['user_id' => $this->userId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(5, $resends);

        // A subscription served by another owner or a connection switched to another user is ignored.
        $this->bindAgreementsSubscription(self::ACCEPT_KEY, $foreignUserId);
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '9', ['user_id' => $this->userId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(5, $resends);

        $this->bindAgreementsSubscription(self::ACCEPT_KEY, $this->userId);
        RtStaleness::mark(ChatRtContext::connections, [self::ACCEPT_KEY], 1.0);
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '10', ['user_id' => $this->userId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(5, $resends);
        RtStaleness::clear(ChatRtContext::connections, [self::ACCEPT_KEY]);

        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $foreignUserId);
        Hilos::$browser->record(SourceChange::dbCreated(HilosDbContext::legalAcceptances, '11', ['user_id' => $foreignUserId]));
        self::assertSame([], Hilos::$browser->flushToSignalRouter());
        self::assertSame(5, $resends);
    }

    public function testTextAndComparisonRepliesUseTheDeclaredCatalog(): void
    {
        $page = new ProfileAgreementsHistoryPage(new ChatAgent());
        $text = $page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT,
            LegalRevisionTextActionDTO::fromArray(['document' => 'terms', 'revisionId' => '2026-09-27']));
        self::assertInstanceOf(LegalRevisionTextReplyDTO::class, $text);
        self::assertCount(6, $text->clauses);
        self::assertCount(3, array_filter($text->clauses, static fn (array $clause): bool => $clause['source'] === 'deviation'));
        self::assertSame($text->toArray(), LegalRevisionTextReplyDTO::fromArray($text->toArray())->toArray());
        $changes = $page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES,
            LegalRevisionChangesActionDTO::fromArray(['document' => 'terms', 'revisionId' => '2026-09-27']));
        self::assertInstanceOf(LegalRevisionChangesReplyDTO::class, $changes);
        self::assertSame('2026-09-17', $changes->fromRevisionId);
        self::assertCount(1, $changes->changes);
        self::assertSame('standard.retention', $changes->changes[0]['clauseKey']);
        self::assertSame('changed', $changes->changes[0]['kind']);
        self::assertSame('deviation', $changes->changes[0]['before']['source']);
        self::assertSame('deviation', $changes->changes[0]['after']['source']);
        self::assertSame($changes->toArray(), LegalRevisionChangesReplyDTO::fromArray($changes->toArray())->toArray());
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A read answers directly without sending a companion signal');
    }

    public function testTheFirstRevisionCannotBeCompared(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The first revision has nothing to compare with');
        new ProfileAgreementsHistoryPage(new ChatAgent())->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES,
            new LegalRevisionChangesActionDTO('terms', '2026-09-17'));
    }

    public function testAnUnknownDocumentIsUserInputNotACatalogFault(): void
    {
        $this->expectException(ValidationException::class);
        new ProfileAgreementsHistoryPage(new ChatAgent())->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT,
            new LegalRevisionTextActionDTO('unknown', '2026-09-17'));
    }

    public function testAnUnknownRevisionIsUserInputNotACatalogFault(): void
    {
        $this->expectException(ValidationException::class);
        new ProfileAgreementsHistoryPage(new ChatAgent())->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT,
            new LegalRevisionTextActionDTO('terms', 'unknown'));
    }

    public function testAnIncompleteActionPayloadIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);
        LegalRevisionTextActionDTO::fromArray(['document' => 'terms']);
    }

    /**
     * @param UserAgent $agent Serving person agent
     * @return array<string, mixed> Data sections of the single complete page answer
     */
    private function subscribeAgreements(UserAgent $agent): array
    {
        $this->bindAgreementsSubscription(self::ACCEPT_KEY, $this->userId);
        ExecutionContext::run(new ExecutionFrame(acceptKey: self::ACCEPT_KEY), static function () use ($agent): void {
            new ProfileAgreementsPage($agent)->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        });
        $socket = new GroupSocketFixture();
        $socket->open(self::ACCEPT_KEY);
        $answers = [];
        try {
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal instanceof GroupOperationDispatch) {
                    $socket->apply($signal);
                }
                if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                    self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                    self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
                    $answers[] = $signal->data->data->toArray();
                }
            }
            self::assertNull($socket->router->groupSubscriptionName(self::ACCEPT_KEY, LegalAgreementsGroup::NAME));
            self::assertSame(
                SecondFactorGroup::forUser($this->userId),
                $socket->router->groupSubscriptionName(self::ACCEPT_KEY, SecondFactorGroup::NAME),
            );
        } finally {
            $socket->close();
        }
        self::assertCount(1, $answers);

        return $answers[0][PageResponseSignalData::payload][PagePayload::data];
    }

    /**
     * @param string $acceptKey Connection key
     * @param int $ownerUserId User id bound as serving owner of the agreements subscription
     */
    private function bindAgreementsSubscription(string $acceptKey, int $ownerUserId): void
    {
        Hilos::$sr->subscribeToPage(
            ProfileAgreementsPage::PAGE,
            new WebSocketPageSubscribeSignalDTO($acceptKey, ProfileAgreementsPage::PAGE),
        );
        Hilos::$sr->bindPageAgent($acceptKey, ProfileAgreementsPage::PAGE, HilosAgentType::HILOS_USER, (string)$ownerUserId);
    }
}
