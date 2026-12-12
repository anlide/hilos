<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Auth\AccountDeletion\AccountDeletionSettingsCatalog;
use Hilos\Auth\AccountDeletion\AccountDeletionSettings;
use Hilos\Auth\Impersonation\ImpersonationMessages;
use Hilos\Auth\Impersonation\ImpersonationSettings;
use Hilos\Auth\Impersonation\ImpersonationSettingsCatalog;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\DTO\LoginActionDTO;
use Hilos\Auth\Library\DTO\SecondFactorResetCancelLinkActionDTO;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Auth\Session\DTO\DismissSessionToastActionDTO;
use Hilos\Auth\Session\DTO\ImpersonateStopActionDTO;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\StepUp\DTO\StepUpConfirmActionDTO;
use Hilos\Auth\StepUp\DTO\StepUpStartActionDTO;
use Hilos\Auth\StepUp\StepUpMethod;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpSettingsCatalog;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\DTO\UserLegalHoldForgetDoneSignalData;
use Hilos\Users\DTO\UserLegalHoldForgetSignalData;
use Hilos\Users\DTO\UserRenameSignalData;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\ActionAccountFrozenException;
use Hilos\Core\Page\Exception\PageAccountFrozenException;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAccessVerdict;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\User as EntityUser;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Legal\Exception\UnknownRevisionException;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalHoldCommandConstants;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSettings;
use Hilos\Legal\LegalSettingsCatalog;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Legal\LegalTally;
use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;
use Hilos\Pages\AbstractHilosProfileAgreementsPage;
use Hilos\Pages\AbstractHilosProfileDataPage;
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Pages\AbstractHilosTermsPage;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Pages\Users\AccountStandingAudience;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack as StateHilosSessionToastStack;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStanding;
use Hilos\Users\AccountStandingChangeSubscriber;
use Hilos\Users\AccountStandingKind;
use Hilos\Users\AccountStandingResolver;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * An account's standing against the real tables, and the freeze it closes the product with (HIL-945).
 *
 * The catalog carries two substantial revisions of the terms, the second in force since March: a
 * person who accepted only the first is past the deadline, and under the freeze setting frozen.
 * The standing is composed from the person's row, their deletion request and their acceptance
 * records; the guard asks it on every page and every action a signed-in person asks for, and lets
 * through only the exits - the pages open while frozen and the actions their owners list.
 */
final class AccountStandingIntegrationTest extends ProfileIntegrationTestCase
{
    /** A signed-in tab of the person who is not frozen. */
    public const string STANDING_ACCEPT_KEY = 'accept-standing-other';

    /** The person behind that tab. */
    public const int STANDING_USER_ID = self::OTHER_USER_ID;

    /** Truth-source id the case writes the person table under. */
    private const string TEST_OWNER = 'account-standing-test';

    /** The deadline the second revision of the terms set. */
    private const string DEADLINE = '2026-03-01';

    private string $previousAppClass;

    private ?SignalRouter $previousRouter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousAppClass = Hilos::appClass();
        $this->previousRouter = Hilos::$sr;
        StandingIntegrationHilos::initBrowser(new StandingIntegrationBrowser());
        Hilos::$sr = new StandingIntegrationSignalRouter();
        $rt = new StandingIntegrationRtContext();
        $rt->mountFeatureRuntime([]);
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
        StandingIntegrationSettings::$refusal = LegalSettings::REFUSAL_FREEZE;
        StandingIntegrationSettings::$impersonateFrozen = true;
        Hilos::$setting = new StandingIntegrationSettings(StandingIntegrationSettingsCatalog::class);
        TruthSourceRegistry::register(HilosDbContext::users, TruthSourceKeys::all(), self::TEST_OWNER);
        SourceChangeBus::subscribe(new AccountStandingChangeSubscriber());
        AccountStandingResolver::forgetAll();
    }

    protected function tearDown(): void
    {
        AccountStandingResolver::forgetAll();
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionRotation::RT_COLLECTION);
        TruthSourceRegistry::unregisterAgent(self::TEST_OWNER);
        Hilos::$sr = $this->previousRouter;
        $this->previousAppClass::initBrowser();
        parent::tearDown();
    }

    public function testAPersonHoldingOnlyTheEarlierRevisionIsFrozen(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::accept(self::USER_ID, 'privacy', 'privacy');

        $standing = AccountStandingResolver::of(self::USER_ID);

        self::assertSame(AccountStandingKind::FROZEN, $standing->shown);
        self::assertTrue($standing->frozen);
        self::assertFalse($standing->blocked);
        self::assertNull($standing->deletionEffectiveAt);
        self::assertSame(
            [[LegalDocument::TERMS, self::DEADLINE]],
            array_map(static fn ($lapsed): array => [$lapsed->document, $lapsed->deadline], $standing->lapsed),
        );
    }

    public function testAPersonWithoutAnyAcceptanceIsNotFrozen(): void
    {
        self::assertSame(AccountStandingKind::NONE, AccountStandingResolver::of(self::USER_ID)->shown);
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
    }

    public function testRemindNamesTheLapseWithoutFreezing(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        StandingIntegrationSettings::$refusal = LegalSettings::REFUSAL_REMIND;

        $standing = AccountStandingResolver::of(self::USER_ID);

        self::assertFalse($standing->frozen);
        self::assertSame(AccountStandingKind::NONE, $standing->shown);
        self::assertCount(1, $standing->lapsed);
    }

    public function testChangingTheSettingStartsANewEpochWithoutAnyAnnouncement(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));

        StandingIntegrationSettings::$refusal = LegalSettings::REFUSAL_REMIND;
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));

        StandingIntegrationSettings::$refusal = LegalSettings::REFUSAL_FREEZE;
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
    }

    public function testARevisionPublishedFreezesOnTheFirstReadWithoutASweep(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        StandingNotYetInForceHilos::initBrowser(new StandingIntegrationBrowser());
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));

        // Publishing is a start with the new catalog: nothing is remembered, nothing is swept.
        AccountStandingResolver::forgetAll();
        StandingIntegrationHilos::initBrowser(new StandingIntegrationBrowser());
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
    }

    public function testAFaultyCatalogFreezesNobody(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        StandingBrokenCatalogHilos::initBrowser(new StandingIntegrationBrowser());

        $standing = AccountStandingResolver::of(self::USER_ID);

        self::assertSame([], $standing->lapsed);
        self::assertFalse($standing->frozen);
        self::assertSame([], AccountStandingResolver::lapsedUserIds(LegalDocument::TERMS));
    }

    public function testBlockingAndUnblockingSomeoneWhoHasNotAcceptedLeavesThemFrozen(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::assertSame(AccountStandingKind::FROZEN, AccountStandingResolver::of(self::USER_ID)->shown);

        Hilos::$db->users[self::USER_ID]->actions->setBlock(true);
        $blocked = AccountStandingResolver::of(self::USER_ID);
        self::assertSame(AccountStandingKind::BLOCKED, $blocked->shown);
        self::assertTrue($blocked->frozen);

        Hilos::$db->users[self::USER_ID]->actions->setBlock(false);
        self::assertSame(AccountStandingKind::FROZEN, AccountStandingResolver::of(self::USER_ID)->shown);
    }

    public function testAWriteOfAnyFactDropsTheRememberedVerdict(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));

        $this->library->legalAcceptanceCommands()->accept(self::USER_ID, ['terms' => 'second']);
        self::assertSame(AccountStandingKind::NONE, AccountStandingResolver::of(self::USER_ID)->shown);

        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        $scheduled = AccountStandingResolver::of(self::USER_ID);
        self::assertSame(AccountStandingKind::DELETION_SCHEDULED, $scheduled->shown);
        self::assertSame($request->effectiveAt, $scheduled->deletionEffectiveAt);
        self::assertSame(1, $scheduled->deletionGraceDays);

        // The cancel updates columns that do not name the person, so every verdict is dropped.
        $request->actions->cancel();
        self::assertSame(AccountStandingKind::NONE, AccountStandingResolver::of(self::USER_ID)->shown);
        self::assertNull(AccountStandingResolver::of(self::USER_ID)->deletionGraceDays);
    }

    public function testChangingTheCurrentGraceDoesNotChangeAnExistingRequestsDuration(): void
    {
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::TEST_OWNER);
        $request = Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + 30 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        self::assertSame(30, AccountStandingResolver::of(self::USER_ID)->deletionGraceDays);
        Hilos::$db->settings->actions->add(AccountDeletionSettings::GRACE_DAYS_KEY, 7, StandingIntegrationSettingsCatalog::getCatalog());
        self::assertSame(7, AccountDeletionSettings::graceDays());
        AccountStandingResolver::forgetAll();
        self::assertSame(30, AccountStandingResolver::of(self::USER_ID)->deletionGraceDays);
        self::assertSame($request->effectiveAt, AccountStandingResolver::of(self::USER_ID)->deletionEffectiveAt);
        $request->actions->cancel();
        self::assertNull(AccountStandingResolver::of(self::USER_ID)->deletionGraceDays);
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + 7 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        self::assertSame(7, AccountStandingResolver::of(self::USER_ID)->deletionGraceDays);
    }

    public function testOnlyAChangeCarryingTheBlockDropsAPersonsVerdict(): void
    {
        $remembered = AccountStandingResolver::of(self::USER_ID);

        SourceChangeBus::publish(SourceChange::dbUpdated(
            HilosDbContext::users,
            (string)self::USER_ID,
            ['last_activity' => 1790676000000],
        ));
        self::assertSame($remembered, AccountStandingResolver::of(self::USER_ID));

        SourceChangeBus::publish(SourceChange::dbUpdated(HilosDbContext::users, (string)self::USER_ID, [EntityUser::block => true]));
        self::assertNotSame($remembered, AccountStandingResolver::of(self::USER_ID));
    }

    public function testTheLapsedListAgreesWithTheCountOfTheLegalRoot(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::accept(self::OTHER_USER_ID, 'terms', 'first');
        self::accept(self::OTHER_USER_ID, 'terms', 'second');
        self::accept(self::ADMIN_USER_ID, 'privacy', 'privacy');

        $lapsed = AccountStandingResolver::lapsedUserIds(LegalDocument::TERMS);

        self::assertSame([self::USER_ID], $lapsed);
        self::assertSame(count($lapsed), LegalTally::all(LegalStandingResolver::today())['terms']->lapsed);
        self::assertSame([], AccountStandingResolver::lapsedUserIds(LegalDocument::PRIVACY));
    }

    public function testTheGateRefusesAFrozenPersonEveryPageButTheExits(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');

        foreach ([AbstractHilosProfilePage::class, AbstractHilosUserPage::class] as $closed) {
            try {
                PageAccessGate::verdict($closed, self::ACCEPT_KEY);
                self::fail("{$closed} must refuse a frozen person");
            } catch (PageAccountFrozenException $e) {
                self::assertSame(403, $e->httpCode);
                self::assertSame('account_frozen', $e->errorCode);
            }
        }
        foreach ([
            AbstractHilosProfileDataPage::class,
            AbstractHilosProfileAgreementsPage::class,
            AbstractHilosProfileAgreementsHistoryPage::class,
            AbstractHilosTermsPage::class,
        ] as $open) {
            self::assertSame(PageAccessVerdict::ALLOW, PageAccessGate::verdict($open, self::ACCEPT_KEY), $open);
        }
        self::assertSame(PageAccessVerdict::ALLOW, PageAccessGate::verdict(AbstractHilosProfilePage::class, self::STANDING_ACCEPT_KEY));
    }

    public function testAFrozenAdministratorHearsTheFreezeRatherThanAMissingRight(): void
    {
        self::accept(self::ADMIN_USER_ID, 'terms', 'first');

        $this->expectException(PageAccountFrozenException::class);
        PageAccessGate::verdict(AbstractHilosUserPage::class, self::ADMIN_ACCEPT_KEY);
    }

    /**
     * A frozen person may be taken over by default, and not once the row of the frozen is switched off (HIL-1170).
     *
     * The freeze is not a punishment and is a row of its own, apart from the block: a person who is
     * not frozen is not touched by it.
     */
    public function testAFrozenPersonIsTakenOverOnlyWhileThatRowIsOn(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $sessions = new StandingImpersonationLibrary();

        $sessions->mayImpersonate(self::ADMIN_USER_ID, self::USER_ID);

        StandingIntegrationSettings::$impersonateFrozen = false;
        $sessions->mayImpersonate(self::ADMIN_USER_ID, self::OTHER_USER_ID);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(ImpersonationMessages::FROZEN_OFF);

        $sessions->mayImpersonate(self::ADMIN_USER_ID, self::USER_ID);
    }

    /** @throws HilosException When the takeover fixture or an action fails */
    public function testATakeoverOfAFrozenPersonClosesExitsButLeavesReadingAndStopOpen(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)->actions->setImpersonator(self::ADMIN_USER_ID);
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        $router = $this->pageRouter(new StandingTestPageFactory($this->library));

        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, [], 'req-cancel'),
            SignalSource::WEBSOCKET,
        );
        $refusal = $this->queued(SignalConstants::ACTION_ERROR);
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal);
        self::assertSame('account_frozen', $refusal->errorCode);
        self::assertNotNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));

        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, [], 'req-read'),
            SignalSource::WEBSOCKET,
        );
        $read = $this->queued(SignalConstants::ACTION_SUCCESS);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $read);
        self::assertSame('req-read', $read->requestId);

        $frames = $this->dispatchAgentAction(new StandingSessionsLibrary(), new ImpersonateStopActionDTO());
        self::assertArrayNotHasKey(SignalConstants::ACTION_ERROR, $frames);
        $state = $frames[HilosSignalConstants::HILOS_SESSION_STATE][0] ?? null;
        self::assertInstanceOf(SessionStateSignalData::class, $state);
        self::assertSame(self::ADMIN_USER_ID, $state->userId);
        self::assertSame(self::ADMIN_USER_ID, Hilos::$db->sessions[$state->sessionId]->userId);
        self::assertNull(Hilos::$db->sessions[$state->sessionId]->impersonatorUserId);
    }

    public function testAFrozenPersonsSubscriptionIsRefusedWithTheFreezesCode(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $factory = new StandingTestPageFactory(new StandingTestAgent());

        $this->pageRouter($factory)->dispatchPageSubscribe(
            new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, StandingTestProductPage::PAGE, []),
            SignalSource::WEBSOCKET,
            StandingTestProductPage::PAGE,
        );
        $this->pageRouter($factory)->dispatchPageSubscribe(
            new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, StandingTestExitPage::PAGE, []),
            SignalSource::WEBSOCKET,
            StandingTestExitPage::PAGE,
        );

        $product = $factory->getPage(StandingTestProductPage::PAGE);
        self::assertInstanceOf(StandingTestProductPage::class, $product);
        self::assertFalse($product->subscribed);
        $exit = $factory->getPage(StandingTestExitPage::PAGE);
        self::assertInstanceOf(StandingTestExitPage::class, $exit);
        self::assertTrue($exit->subscribed);
        $error = $this->queued(SignalConstants::SUBSCRIPTION_PAGE_ERROR);
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
        self::assertSame(403, $error->httpCode);
        self::assertSame('account_frozen', $error->errorCode);
    }

    public function testAPublicPageClosesItsWritesToAFrozenPersonAndLeavesItsExits(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $factory = new StandingTestPageFactory(new StandingTestAgent());
        $router = $this->pageRouter($factory);

        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, StandingTestPublicPage::WRITE), SignalSource::WEBSOCKET);
        $page = $factory->getPage(StandingTestPublicPage::PAGE);
        self::assertInstanceOf(StandingTestPublicPage::class, $page);
        self::assertSame([], $page->handled);
        self::assertInstanceOf(ActionAccountFrozenException::class, $page->actionException);

        $page->actionException = null;
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, StandingTestPublicPage::GUEST_WRITE), SignalSource::WEBSOCKET);
        self::assertSame([], $page->handled);
        self::assertInstanceOf(ActionAccountFrozenException::class, $page->actionException);

        $page->actionException = null;
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, StandingTestPublicPage::EXIT), SignalSource::WEBSOCKET);
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, StandingTestPublicPage::READ), SignalSource::WEBSOCKET);
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, StandingTestExitPage::WRITE), SignalSource::WEBSOCKET);
        self::assertSame([StandingTestPublicPage::EXIT, StandingTestPublicPage::READ], $page->handled);
        self::assertNull($page->actionException);
        $exit = $factory->getPage(StandingTestExitPage::PAGE);
        self::assertInstanceOf(StandingTestExitPage::class, $exit);
        self::assertSame([StandingTestExitPage::WRITE], $exit->handled);
    }

    /** @throws HilosException When the deletion fixture or a frame fails */
    public function testTheLibraryClosesItsCommandsToAFrozenPersonButTheCancelOfTheirDeletion(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        $router = $this->pageRouter(new StandingTestPageFactory($this->library));

        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::HILOS_ACCOUNT_DELETION_OPEN, [], 'req-open'),
            SignalSource::WEBSOCKET,
        );
        $refusal = $this->queued(SignalConstants::ACTION_ERROR);
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal);
        self::assertSame('req-open', $refusal->requestId);
        self::assertSame('account_frozen', $refusal->errorCode);

        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::HILOS_ACCOUNT_DELETION_CANCEL, [], 'req-cancel'),
            SignalSource::WEBSOCKET,
        );
        $answer = null;
        foreach ($this->drainSignals() as $signal) {
            if ($answer !== null || $signal->signalName->getName() !== SignalConstants::ACTION_SUCCESS) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $answer = $signal->data->data;
        }
        self::assertInstanceOf(PageActionSuccessSignalData::class, $answer);
        self::assertSame('req-cancel', $answer->requestId);
        self::assertNull(Hilos::$db->accountDeletions->liveOf(self::USER_ID));
    }

    /** @throws HilosException When a session action or its fixture fails */
    public function testAFrozenPersonMayDismissAToastAndSignOut(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $sessions = new StandingSessionsLibrary();

        $dismissed = $this->dispatchAgentAction($sessions, new DismissSessionToastActionDTO('absent-toast'));
        self::assertArrayNotHasKey(SignalConstants::ACTION_ERROR, $dismissed);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $dismissed[SignalConstants::ACTION_SUCCESS][0] ?? null);

        $signedOut = $this->dispatchAgentAction($sessions, new LogoutActionDTO());
        self::assertArrayNotHasKey(SignalConstants::ACTION_ERROR, $signedOut);
        $state = $signedOut[HilosSignalConstants::HILOS_SESSION_STATE][0] ?? null;
        self::assertInstanceOf(SessionStateSignalData::class, $state);
        self::assertNull($state->userId);
        self::assertNotSame(self::SESSION_TOKEN, $state->sessionToken);
    }

    /** @throws HilosException When the fixture or dispatch fails */
    public function testAFrozenPersonCannotSignInAgainOrStartAnUpload(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $login = $this->dispatchAgentAction($this->library, new LoginActionDTO('frozen@example.test', 'password'));
        $loginRefusal = $login[SignalConstants::ACTION_ERROR][0] ?? null;
        self::assertInstanceOf(PageActionErrorSignalData::class, $loginRefusal);
        self::assertSame('account_frozen', $loginRefusal->errorCode);

        $upload = $this->dispatchAgentAction(new UploadsAgent(), new UploadInitActionDTO('attachment', 'frozen', 'file.txt', 'text/plain', 4));
        $uploadRefusal = $upload[SignalConstants::ACTION_ERROR][0] ?? null;
        self::assertInstanceOf(PageActionErrorSignalData::class, $uploadRefusal);
        self::assertSame('account_frozen', $uploadRefusal->errorCode);
    }

    /** @throws HilosException When the fixture or dispatch fails */
    public function testAFrozenPersonMayConfirmExportAndReachTheResetCancelLink(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $opened = $this->dispatchAgentAction($this->library, new StepUpStartActionDTO(StepUpOperationKey::EXPORT_DATA));
        self::assertArrayNotHasKey(SignalConstants::ACTION_ERROR, $opened);
        $reply = $opened[SignalConstants::ACTION_SUCCESS][0] ?? null;
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply);
        self::assertFalse($reply->reply['required']);

        $confirmed = $this->dispatchAgentAction(
            $this->library,
            new StepUpConfirmActionDTO(StepUpOperationKey::EXPORT_DATA, StepUpMethod::PASSWORD, '', false, '', null),
        );
        self::assertArrayNotHasKey(SignalConstants::ACTION_ERROR, $confirmed);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $confirmed[SignalConstants::ACTION_SUCCESS][0] ?? null);

        $canceled = $this->dispatchAgentAction($this->library, new SecondFactorResetCancelLinkActionDTO('invalid-reset-token'));
        $refusal = $canceled[SignalConstants::ACTION_ERROR][0] ?? null;
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal);
        self::assertSame(HilosSignalConstants::HILOS_SECOND_FACTOR_RESET_CANCEL_LINK, $refusal->action);
        self::assertNotSame('account_frozen', $refusal->errorCode);
    }

    /**
     * Both step-up entrances refuse before asking for proof or returning an existing confirmation (HIL-1290).
     *
     * @param bool $confirm Whether to submit proof instead of opening the step
     * @param bool $alreadyConfirmed Whether the browser already holds a live confirmation
     * @throws HilosException When the fixture or dispatch fails
     */
    #[DataProvider('frozenStepUpEntrances')]
    public function testAFrozenPersonCannotStartOrConfirmAnOperationThatIsNotAnExit(bool $confirm, bool $alreadyConfirmed): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        Hilos::$db->identities->createPasswordIdentity(self::USER_ID, 'frozen@example.test', 'frozen-person-password')->markVerified();
        if ($alreadyConfirmed) {
            $this->confirmStepUp(StepUpOperationKey::DELETE_ACCOUNT);
        }
        $this->drained();
        $dto = $confirm
            ? new StepUpConfirmActionDTO(StepUpOperationKey::DELETE_ACCOUNT, StepUpMethod::PASSWORD, '', false, 'frozen-person-password', null)
            : new StepUpStartActionDTO(StepUpOperationKey::DELETE_ACCOUNT);

        $this->pageRouter(new StandingTestPageFactory($this->library))->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, $dto->getAction(), $dto->toArray(), 'req-frozen-step-up'),
            SignalSource::WEBSOCKET,
        );

        $frames = $this->drained();
        $refusal = $frames[SignalConstants::ACTION_ERROR][0] ?? null;
        self::assertInstanceOf(PageActionErrorSignalData::class, $refusal);
        self::assertSame('req-frozen-step-up', $refusal->requestId);
        self::assertSame('account_frozen', $refusal->errorCode);
        self::assertSame([SignalConstants::ACTION_ERROR], array_keys($frames), 'A refusal must not hand proof or a confirmation to another agent');
        self::assertSame([], $this->mailer->sent);
    }

    /** @return array<string, array{bool, bool}> Both entrances with and without a live confirmation */
    public static function frozenStepUpEntrances(): array
    {
        return [
            'start without confirmation' => [false, false],
            'confirm without confirmation' => [true, false],
            'start already confirmed' => [false, true],
            'confirm already confirmed' => [true, true],
        ];
    }

    public function testAFrozenPersonReadsTheNewTermsAndAcceptsThemPastTheGate(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::accept(self::USER_ID, 'privacy', 'privacy');
        $router = $this->pageRouter(new StandingTestPageFactory($this->library));

        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LEGAL_RECONSENT, [], 'req-read'),
            SignalSource::WEBSOCKET,
        );
        $read = $this->queued(SignalConstants::ACTION_SUCCESS);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $read);
        self::assertSame('req-read', $read->requestId);

        $router->dispatchAction(
            new WebSocketActionSignalDTO(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_LEGAL_ACCEPT,
                ['acceptedRevisions' => ['terms' => 'second']],
                'req-accept',
            ),
            SignalSource::WEBSOCKET,
        );
        $accepted = $this->queued(SignalConstants::ACTION_SUCCESS);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $accepted);
        self::assertSame('req-accept', $accepted->requestId);
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
    }

    public function testATickTellsEverySessionOfAPersonWhoseStandingMovedAndReDecidesTheirPages(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $sessions = new StandingSessionsLibrary();

        // Seen for the first time: the tabs were given the standing with the frame that brought them.
        $sessions->onTick();
        self::assertSame([], $this->drained()[HilosSignalConstants::HILOS_SESSION_STATE] ?? []);

        $this->library->legalAcceptanceCommands()->accept(self::USER_ID, ['terms' => 'second']);
        $this->drained();
        $sessions->onTick();

        $drained = $this->drained();
        $states = $drained[HilosSignalConstants::HILOS_SESSION_STATE] ?? [];
        $acceptKeys = array_map(static fn (SessionStateSignalData $state): array => $state->acceptKeys, $states);
        sort($acceptKeys);
        self::assertSame([[self::ACCEPT_KEY], [self::OTHER_ACCEPT_KEY]], $acceptKeys);
        foreach ($states as $state) {
            self::assertSame(self::USER_ID, $state->userId);
            self::assertSame('none', $state->accountStanding[AccountStanding::shown] ?? null);
            self::assertFalse($state->accountStanding[AccountStanding::frozen] ?? null);
        }
        self::assertSame(
            [self::USER_ID],
            array_map(
                static fn (PageAccessReassessUserSignalData $reassess): int => $reassess->userId,
                $drained[SignalConstants::PAGE_ACCESS_REASSESS_USER] ?? [],
            ),
        );

        $sessions->onTick();
        self::assertSame([], $this->drained()[HilosSignalConstants::HILOS_SESSION_STATE] ?? []);
    }

    public function testAChangeThatLeavesTheFreezeAloneTellsTheTabsWithoutReDecidingThePages(): void
    {
        $sessions = new StandingSessionsLibrary();
        $sessions->onTick();

        Hilos::$db->accountDeletions->actions->request(
            self::USER_ID,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        $sessions->onTick();

        $drained = $this->drained();
        $states = $drained[HilosSignalConstants::HILOS_SESSION_STATE] ?? [];
        self::assertCount(2, $states);
        foreach ($states as $state) {
            self::assertSame('deletion_scheduled', $state->accountStanding[AccountStanding::shown] ?? null);
            self::assertIsInt($state->accountStanding[AccountStanding::deletionEffectiveAt] ?? null);
            self::assertSame(1, $state->accountStanding[AccountStanding::deletionGraceDays]);
        }
        self::assertArrayNotHasKey(SignalConstants::PAGE_ACCESS_REASSESS_USER, $drained);

        Hilos::$db->accountDeletions->liveOf(self::USER_ID)->actions->cancel();
        $sessions->onTick();
        $canceled = $this->drained()[HilosSignalConstants::HILOS_SESSION_STATE] ?? [];
        self::assertCount(2, $canceled);
        foreach ($canceled as $state) {
            self::assertNull($state->accountStanding[AccountStanding::deletionEffectiveAt]);
            self::assertNull($state->accountStanding[AccountStanding::deletionGraceDays]);
        }
    }

    public function testAccountStandingStateWireContract(): void
    {
        self::accept(self::USER_ID, 'terms', 'second');
        self::accept(self::USER_ID, 'privacy', 'privacy');
        $agent = new StandingTestAgent();
        try {
            AccountStandingAudience::addSubscriber(self::ADMIN_ACCEPT_KEY, self::USER_ID);
            Hilos::$db->accountDeletions->actions->request(
                self::USER_ID,
                TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
            );
            AccountStandingAudience::onAgentTick($agent);
            $scheduled = $this->standingCardFrame();

            Hilos::$db->accountDeletions->liveOf(self::USER_ID)->actions->cancel();
            AccountStandingAudience::onAgentTick($agent);
            $canceled = $this->standingCardFrame();

            WireContract::read('frame/hilos_account_standing_state.json')->prove([
                'scheduled' => static fn (WireContractCase $case) => $case->assertSent($scheduled),
                'canceled' => static fn (WireContractCase $case) => $case->assertSent($canceled),
            ]);
        } finally {
            AccountStandingAudience::removeSubscriber(self::ADMIN_ACCEPT_KEY);
        }
    }

    public function testHoldCommandCausesLapseAndFreezesAccountAndNotifiesSessions(): void
    {
        self::accept(self::USER_ID, 'terms', 'second');
        self::accept(self::USER_ID, 'privacy', 'privacy');
        $sessions = new StandingSessionsLibrary();
        $sessions->onTick();
        $this->drained();

        $this->library->onSignalCommand(
            new CommandRequestDTO('corr-1', CliCommands::LEGAL_TEST_HOLD, [
                LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            ]),
            '',
            '',
        );
        $this->carryPersonFrames($this->library);

        $drained = $this->drained();
        self::assertCount(1, $drained['corr-1'] ?? []);
        $reply = $drained['corr-1'][0] ?? null;
        self::assertInstanceOf(CommandReplyDTO::class, $reply);
        self::assertTrue($reply->isOk());
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            LegalHoldCommandConstants::FIELD_STANDING => 'lapsed',
            LegalHoldCommandConstants::FIELD_DEADLINE => '2026-03-01',
            LegalHoldCommandConstants::FIELD_FROZEN => true,
        ], $reply->payload);

        $byDoc = [];
        foreach (Hilos::$db->legalAcceptances->ofUser(self::USER_ID) as $acceptance) {
            $byDoc[$acceptance->document][] = $acceptance->revisionId;
        }
        self::assertSame(['first'], $byDoc['terms'] ?? []);
        self::assertSame(['privacy'], $byDoc['privacy'] ?? []);

        self::assertSame(AccountStandingKind::FROZEN, AccountStandingResolver::of(self::USER_ID)->shown);
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
        self::assertNotEmpty($drained[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);

        $sessions->onTick();
        $drainedSessions = $this->drained();
        $states = $drainedSessions[HilosSignalConstants::HILOS_SESSION_STATE] ?? [];
        self::assertCount(2, $states);
        foreach ($states as $state) {
            self::assertSame(self::USER_ID, $state->userId);
            self::assertTrue($state->accountStanding[AccountStanding::frozen] ?? false);
        }
        self::assertSame(
            [self::USER_ID],
            array_map(
                static fn (PageAccessReassessUserSignalData $reassess): int => $reassess->userId,
                $drainedSessions[SignalConstants::PAGE_ACCESS_REASSESS_USER] ?? [],
            ),
        );
    }

    public function testHoldCommandUnderNotYetInForceCatalogOpensWindowWithoutFreezing(): void
    {
        try {
            StandingNotYetInForceHilos::initBrowser(new StandingIntegrationBrowser());
            self::accept(self::USER_ID, 'terms', 'second');
            self::accept(self::USER_ID, 'privacy', 'privacy');

            $this->library->onSignalCommand(
                new CommandRequestDTO('corr-1', CliCommands::LEGAL_TEST_HOLD, [
                    LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                    LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                    LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
                ]),
                '',
                '',
            );
            $this->carryPersonFrames($this->library);

            $drained = $this->drained();
            self::assertCount(1, $drained['corr-1'] ?? []);
            $reply = $drained['corr-1'][0] ?? null;
            self::assertInstanceOf(CommandReplyDTO::class, $reply);
            self::assertTrue($reply->isOk());
            self::assertSame([
                LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
                LegalHoldCommandConstants::FIELD_STANDING => 'window',
                LegalHoldCommandConstants::FIELD_DEADLINE => '2999-01-01',
                LegalHoldCommandConstants::FIELD_FROZEN => false,
            ], $reply->payload);
        } finally {
            StandingIntegrationHilos::initBrowser(new StandingIntegrationBrowser());
        }
    }

    public function testHoldCommandToCurrentRevisionCoversAndPreservesEarlierAcceptance(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');

        $this->library->onSignalCommand(
            new CommandRequestDTO('corr-1', CliCommands::LEGAL_TEST_HOLD, [
                LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'second',
            ]),
            '',
            '',
        );
        $this->carryPersonFrames($this->library);

        $drained = $this->drained();
        self::assertCount(1, $drained['corr-1'] ?? []);
        $reply = $drained['corr-1'][0] ?? null;
        self::assertInstanceOf(CommandReplyDTO::class, $reply);
        self::assertTrue($reply->isOk());
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'second',
            LegalHoldCommandConstants::FIELD_STANDING => 'covered',
            LegalHoldCommandConstants::FIELD_DEADLINE => null,
            LegalHoldCommandConstants::FIELD_FROZEN => false,
        ], $reply->payload);

        $revisions = [];
        foreach (Hilos::$db->legalAcceptances->ofUser(self::USER_ID) as $acceptance) {
            if ($acceptance->document === 'terms') {
                $revisions[] = $acceptance->revisionId;
            }
        }
        self::assertContains('first', $revisions);
        self::assertContains('second', $revisions);
    }

    public function testHoldCommandUnderRemindSettingLapsesWithoutFreezing(): void
    {
        try {
            StandingIntegrationSettings::$refusal = LegalSettings::REFUSAL_REMIND;
            self::accept(self::USER_ID, 'terms', 'second');

            $this->library->onSignalCommand(
                new CommandRequestDTO('corr-1', CliCommands::LEGAL_TEST_HOLD, [
                    LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                    LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                    LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
                ]),
                '',
                '',
            );
            $this->carryPersonFrames($this->library);

            $drained = $this->drained();
            self::assertCount(1, $drained['corr-1'] ?? []);
            $reply = $drained['corr-1'][0] ?? null;
            self::assertInstanceOf(CommandReplyDTO::class, $reply);
            self::assertTrue($reply->isOk());
            self::assertSame([
                LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
                LegalHoldCommandConstants::FIELD_STANDING => 'lapsed',
                LegalHoldCommandConstants::FIELD_DEADLINE => '2026-03-01',
                LegalHoldCommandConstants::FIELD_FROZEN => false,
            ], $reply->payload);
        } finally {
            StandingIntegrationSettings::$refusal = LegalSettings::REFUSAL_FREEZE;
        }
    }

    public function testHoldCommandRefusalsLeaveAcceptanceCountUnchanged(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        $countBefore = count(Hilos::$db->legalAcceptances);

        $this->library->onSignalCommand(
            new CommandRequestDTO('corr-1', CliCommands::LEGAL_TEST_HOLD, [
                LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'cookies',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            ]),
            '',
            '',
        );
        $this->carryPersonFrames($this->library);
        $drained = $this->drained();
        self::assertCount(1, $drained['corr-1'] ?? []);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET, $drained);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $drained);
        $reply1 = $drained['corr-1'][0] ?? null;
        self::assertInstanceOf(CommandReplyDTO::class, $reply1);
        self::assertFalse($reply1->isOk());
        self::assertSame('Legal document cookies is not declared in this installation', $reply1->payload[CommandConstants::FIELD_MESSAGE] ?? null);
        self::assertSame($countBefore, count(Hilos::$db->legalAcceptances));

        $this->library->onSignalCommand(
            new CommandRequestDTO('corr-2', CliCommands::LEGAL_TEST_HOLD, [
                LegalHoldCommandConstants::FIELD_USER_ID => 999999,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            ]),
            '',
            '',
        );
        $this->carryPersonFrames($this->library);
        $drained = $this->drained();
        self::assertCount(1, $drained['corr-2'] ?? []);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET, $drained);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $drained);
        $reply2 = $drained['corr-2'][0] ?? null;
        self::assertInstanceOf(CommandReplyDTO::class, $reply2);
        self::assertFalse($reply2->isOk());
        self::assertSame('No such user: 999999', $reply2->payload[CommandConstants::FIELD_MESSAGE] ?? null);
        self::assertSame($countBefore, count(Hilos::$db->legalAcceptances));

        $this->library->onSignalCommand(
            new CommandRequestDTO('corr-3', CliCommands::LEGAL_TEST_HOLD, [
                LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
                LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
                LegalHoldCommandConstants::FIELD_REVISION_ID => 'third',
            ]),
            '',
            '',
        );
        $this->carryPersonFrames($this->library);
        $drained = $this->drained();
        self::assertCount(1, $drained['corr-3'] ?? []);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET, $drained);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $drained);
        $reply3 = $drained['corr-3'][0] ?? null;
        self::assertInstanceOf(CommandReplyDTO::class, $reply3);
        self::assertFalse($reply3->isOk());
        self::assertSame('Legal document terms declares no revision third', $reply3->payload[CommandConstants::FIELD_MESSAGE] ?? null);
        self::assertSame($countBefore, count(Hilos::$db->legalAcceptances));
    }

    public function testHoldChangesOnlyTheSelectedPersonsDocumentAndRepeatKeepsTheOriginalRow(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::accept(self::USER_ID, 'terms', 'second');
        self::accept(self::USER_ID, 'privacy', 'privacy');
        self::accept(self::OTHER_USER_ID, 'terms', 'second');
        $before = $this->acceptanceRows();
        $this->startHold();
        $queued = $this->drained();
        self::assertArrayNotHasKey('corr-1', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        self::assertCount(1, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        $ask = $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
        self::assertSame($before, $this->acceptanceRows());

        $this->forgetForHold($ask);
        $this->carryPersonFrames($this->library);
        $frames = $this->drained();
        self::assertCount(1, $frames['corr-1'] ?? []);
        self::assertTrue($frames['corr-1'][0]->isOk());
        $expected = array_values(array_filter($before, static fn (array $row): bool =>
            (int)$row['user_id'] !== self::USER_ID || $row['document'] !== 'terms' || $row['revision_id'] !== 'second'));
        self::assertSame($expected, $this->acceptanceRows());
        self::assertFalse($this->personAgent(self::USER_ID)->shouldStop());

        $this->startHold(correlationId: 'corr-repeat');
        $this->carryPersonFrames($this->library);
        $repeated = $this->drained();
        self::assertCount(1, $repeated['corr-repeat'] ?? []);
        self::assertTrue($repeated['corr-repeat'][0]->isOk());
        self::assertSame($expected, $this->acceptanceRows());
    }

    public function testOwnerRefusalKeepsThePreparedAcceptanceAndAnswersWithoutPublishing(): void
    {
        self::accept(self::USER_ID, 'terms', 'second');
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
        $before = $this->acceptanceRows();
        $this->startHold();
        $queued = $this->drained();
        self::assertArrayNotHasKey('corr-1', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        self::assertCount(1, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        $ask = $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
        $prepared = $this->acceptanceRows();
        self::assertCount(2, $prepared);
        self::assertSame($before[0], $prepared[0]);
        self::assertSame(self::USER_ID, (int)$prepared[1]['user_id']);
        self::assertSame('terms', $prepared[1]['document']);
        self::assertSame('first', $prepared[1]['revision_id']);
        AccountStandingResolver::forget(self::USER_ID);
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
        // A refusal after validation: the owner receives a document it cannot handle.
        $this->forgetForHold(new UserLegalHoldForgetSignalData(
            $ask->userId, 'cookies', $ask->revisionId, $ask->replySignal, $ask->correlationId,
        ));
        $answers = $this->drained();
        self::assertCount(1, $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE] ?? []);
        self::assertArrayNotHasKey('corr-1', $answers);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $answers);
        $done = $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE][0];
        self::assertInstanceOf(UserLegalHoldForgetDoneSignalData::class, $done);
        self::assertSame('Legal document cookies is not declared in this installation', $done->error);
        $this->finishHoldAnswer($done);

        $frames = $this->drained();
        self::assertCount(1, $frames['corr-1'] ?? []);
        self::assertFalse($frames['corr-1'][0]->isOk());
        self::assertSame($done->error, $frames['corr-1'][0]->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame($prepared, $this->acceptanceRows());
        AccountStandingResolver::forget(self::USER_ID);
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $frames);
    }

    public function testAFailedFinishKeepsTheOwnersRemovalAndARetryConverges(): void
    {
        StandingLapsedHoldHilos::initBrowser(new StandingIntegrationBrowser());
        self::accept(self::USER_ID, 'terms', 'second');
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
        $sessions = new StandingSessionsLibrary();
        $sessions->onTick();
        $this->drained();
        $before = $this->acceptanceRows();
        $this->startHold();
        $queued = $this->drained();
        self::assertArrayNotHasKey('corr-1', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        self::assertCount(1, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        $ask = $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
        $prepared = $this->acceptanceRows();
        self::assertCount(2, $prepared);
        self::assertSame($before[0], $prepared[0]);
        self::assertSame(self::USER_ID, (int)$prepared[1]['user_id']);
        self::assertSame('terms', $prepared[1]['document']);
        self::assertSame('first', $prepared[1]['revision_id']);
        AccountStandingResolver::forget(self::USER_ID);
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
        $sessions->onTick();
        $beforeRemoval = $this->drained();
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_SESSION_STATE, $beforeRemoval);
        self::assertArrayNotHasKey(SignalConstants::PAGE_ACCESS_REASSESS_USER, $beforeRemoval);
        $this->forgetForHold($ask);
        $answers = $this->drained();
        self::assertArrayNotHasKey('corr-1', $answers);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $answers);
        self::assertCount(1, $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE] ?? []);
        $done = $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE][0];
        self::assertInstanceOf(UserLegalHoldForgetDoneSignalData::class, $done);
        self::assertNull($done->error);
        self::assertSame([$prepared[1]], $this->acceptanceRows());
        AccountStandingResolver::forget(self::USER_ID);
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
        $sessions->onTick();
        $between = $this->drained();
        $states = $between[HilosSignalConstants::HILOS_SESSION_STATE] ?? [];
        self::assertCount(2, $states);
        foreach ($states as $state) {
            self::assertInstanceOf(SessionStateSignalData::class, $state);
            self::assertTrue($state->accountStanding[AccountStanding::frozen]);
        }
        self::assertArrayNotHasKey(SignalConstants::PAGE_ACCESS_REASSESS_USER, $between);
        $this->finishHoldAnswer(UserLegalHoldForgetDoneSignalData::ok(new UserLegalHoldForgetSignalData(
            $ask->userId, $ask->document, 'third', $ask->replySignal, $ask->correlationId,
        )));

        $failed = $this->drained();
        self::assertCount(1, $failed['corr-1'] ?? []);
        self::assertFalse($failed['corr-1'][0]->isOk());
        self::assertSame('Legal document terms declares no revision third', $failed['corr-1'][0]->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $failed);
        self::assertSame([$prepared[1]], $this->acceptanceRows());
        self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));

        $this->startHold(correlationId: 'corr-retry');
        $this->carryPersonFrames($this->library);
        $retried = $this->drained();
        self::assertCount(1, $retried['corr-retry'] ?? []);
        self::assertTrue($retried['corr-retry'][0]->isOk());
        self::assertNotEmpty($retried[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            LegalHoldCommandConstants::FIELD_STANDING => 'lapsed',
            LegalHoldCommandConstants::FIELD_DEADLINE => '2026-03-01',
            LegalHoldCommandConstants::FIELD_FROZEN => true,
        ], $retried['corr-retry'][0]->payload);
        self::assertSame([$prepared[1]], $this->acceptanceRows());
    }

    public function testAFailedFrozenReadAnswersWithoutPublishingAndARetryKeepsThePreparedRow(): void
    {
        self::accept(self::USER_ID, LegalDocument::TERMS->value, 'second');
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
        $this->startHold();
        $queued = $this->drained();
        self::assertArrayNotHasKey('corr-1', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        self::assertCount(1, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        $ask = $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
        $prepared = $this->acceptanceRows();
        self::assertCount(2, $prepared);
        self::assertSame('first', $prepared[1]['revision_id']);

        $this->forgetForHold($ask);
        $answers = $this->drained();
        self::assertArrayNotHasKey('corr-1', $answers);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $answers);
        self::assertCount(1, $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE] ?? []);
        $done = $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE][0];
        self::assertInstanceOf(UserLegalHoldForgetDoneSignalData::class, $done);
        self::assertNull($done->error);
        self::assertSame([$prepared[1]], $this->acceptanceRows());

        $settings = Hilos::$setting;
        Hilos::$setting = new class (StandingIntegrationSettingsCatalog::class) extends SettingsAccessor {
            /**
             * @param string $key Setting key
             * @return mixed An unreadable refusal value, or the ordinary value of another key
             */
            public function effectiveValueFor(string $key): mixed
            {
                return $key === LegalSettings::REFUSAL_KEY ? [] : parent::effectiveValueFor($key);
            }
        };
        try {
            $this->finishHoldAnswer($done);
        } finally {
            Hilos::$setting = $settings;
        }

        $failed = $this->drained();
        self::assertCount(1, $failed['corr-1'] ?? []);
        self::assertInstanceOf(CommandReplyDTO::class, $failed['corr-1'][0]);
        self::assertFalse($failed['corr-1'][0]->isOk());
        self::assertSame(
            "Setting 'legal.refusal_after_deadline' value cannot be converted to string",
            $failed['corr-1'][0]->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $failed);
        self::assertSame([$prepared[1]], $this->acceptanceRows());

        $this->startHold(correlationId: 'corr-retry');
        $this->carryPersonFrames($this->library);
        $retried = $this->drained();
        self::assertCount(1, $retried['corr-retry'] ?? []);
        self::assertTrue($retried['corr-retry'][0]->isOk());
        self::assertCount(1, $retried[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            LegalHoldCommandConstants::FIELD_STANDING => 'lapsed',
            LegalHoldCommandConstants::FIELD_DEADLINE => '2026-03-01',
            LegalHoldCommandConstants::FIELD_FROZEN => true,
        ], $retried['corr-retry'][0]->payload);
        self::assertSame([$prepared[1]], $this->acceptanceRows());
    }

    public function testIntersectingHoldsRefuseAMissingHeldRevisionOrALaterAcceptanceWithoutPublishing(): void
    {
        self::accept(self::USER_ID, 'terms', 'second');
        $this->startHold('second', 'corr-current');
        $this->startHold('first', 'corr-earlier');
        $queued = $this->drained();
        self::assertCount(2, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        self::assertArrayNotHasKey('corr-current', $queued);
        self::assertArrayNotHasKey('corr-earlier', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        $prepared = $this->acceptanceRows();
        self::assertSame(['second', 'first'], array_column($prepared, 'revision_id'));
        foreach ($queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] as $ask) {
            self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
            $this->forgetForHold($ask);
        }
        $answers = $this->drained();
        self::assertCount(2, $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE] ?? []);
        self::assertArrayNotHasKey('corr-current', $answers);
        self::assertArrayNotHasKey('corr-earlier', $answers);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $answers);
        self::assertSame([$prepared[1]], $this->acceptanceRows());
        $currentDone = $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE][0];
        $earlierDone = $answers[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE][1];
        self::assertInstanceOf(UserLegalHoldForgetDoneSignalData::class, $currentDone);
        self::assertInstanceOf(UserLegalHoldForgetDoneSignalData::class, $earlierDone);
        self::assertNull($currentDone->error);
        self::assertNull($earlierDone->error);
        self::assertSame('corr-current', $currentDone->request->correlationId);
        self::assertSame('corr-earlier', $earlierDone->request->correlationId);
        $this->finishHoldAnswer($currentDone);
        $missing = $this->drained();
        self::assertCount(1, $missing['corr-current'] ?? []);
        self::assertFalse($missing['corr-current'][0]->isOk());
        self::assertSame(
            'Legal hold overlapped another command; please retry',
            $missing['corr-current'][0]->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertArrayNotHasKey('corr-earlier', $missing);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $missing);
        self::assertSame([$prepared[1]], $this->acceptanceRows());

        // A retry of the current hold creates its acceptance while the earlier answer is still parked.
        $this->startHold('second', 'corr-current-retry');
        $retryQueued = $this->drained();
        self::assertCount(1, $retryQueued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        self::assertArrayNotHasKey('corr-current-retry', $retryQueued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $retryQueued);
        $retryAsk = $retryQueued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $retryAsk);
        $withLater = $this->acceptanceRows();
        self::assertSame(['first', 'second'], array_column($withLater, 'revision_id'));
        self::assertSame($prepared[1], $withLater[0]);
        $this->finishHoldAnswer($earlierDone);
        $later = $this->drained();
        self::assertCount(1, $later['corr-earlier'] ?? []);
        self::assertFalse($later['corr-earlier'][0]->isOk());
        self::assertSame('Legal hold overlapped another command; please retry', $later['corr-earlier'][0]->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertArrayNotHasKey('corr-current-retry', $later);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $later);
        self::assertSame($withLater, $this->acceptanceRows());

        $this->forgetForHold($retryAsk);
        $this->carryPersonFrames($this->library);
        $current = $this->drained();
        self::assertCount(1, $current['corr-current-retry'] ?? []);
        self::assertTrue($current['corr-current-retry'][0]->isOk());
        self::assertNotEmpty($current[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'second',
            LegalHoldCommandConstants::FIELD_STANDING => 'covered',
            LegalHoldCommandConstants::FIELD_DEADLINE => null,
            LegalHoldCommandConstants::FIELD_FROZEN => false,
        ], $current['corr-current-retry'][0]->payload);
        self::assertSame($withLater, $this->acceptanceRows());

        $this->startHold(correlationId: 'corr-earlier-retry');
        $this->carryPersonFrames($this->library);
        $earlier = $this->drained();
        self::assertCount(1, $earlier['corr-earlier-retry'] ?? []);
        self::assertTrue($earlier['corr-earlier-retry'][0]->isOk());
        self::assertNotEmpty($earlier[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'first',
            LegalHoldCommandConstants::FIELD_STANDING => 'lapsed',
            LegalHoldCommandConstants::FIELD_DEADLINE => '2026-03-01',
            LegalHoldCommandConstants::FIELD_FROZEN => true,
        ], $earlier['corr-earlier-retry'][0]->payload);
        self::assertSame([$prepared[1]], $this->acceptanceRows());
    }

    /**
     * The overlap fits between two reads of one handler, shorter than a stand tick. The missing
     * participant is the personal owner, not an external service, so a pipe drives that same
     * owner through both requests in another PHP process at the existing settings read seam.
     */
    public function testHoldFinishesFromOneSnapshotWhenTheOwnerCommitsAnotherHoldBetweenReads(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::accept(self::USER_ID, 'terms', 'second');
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
        $before = $this->acceptanceRows();
        $this->startHold('second', 'corr-current');
        $this->startHold('first', 'corr-earlier');
        $queued = $this->drained();
        self::assertCount(2, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        self::assertArrayNotHasKey('corr-current', $queued);
        self::assertArrayNotHasKey('corr-earlier', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        self::assertSame($before, $this->acceptanceRows());
        [$currentAsk, $earlierAsk] = $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $currentAsk);
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $earlierAsk);

        $owner = new StandingHoldOwnerProcess();
        $settings = Hilos::$setting;
        try {
            $current = $owner->remove($currentAsk);
            self::assertNull($current->error);
            self::assertSame($before, $owner->rows);
            self::assertSame($before, $this->acceptanceRows());
            $earlier = null;
            $scriptedSettings = new class (StandingIntegrationSettingsCatalog::class) extends SettingsAccessor {
                public ?Closure $beforeRefusal = null;

                /**
                 * @param string $key Setting key
                 * @return mixed Ordinary value after the scripted owner step
                 */
                public function effectiveValueFor(string $key): mixed
                {
                    if ($key === LegalSettings::REFUSAL_KEY && $this->beforeRefusal !== null) {
                        $step = $this->beforeRefusal;
                        $this->beforeRefusal = null;
                        $step();
                    }

                    return parent::effectiveValueFor($key);
                }
            };
            Hilos::$setting = $scriptedSettings;
            $scriptedSettings->beforeRefusal = function () use ($owner, $earlierAsk, $before, &$earlier): void {
                // The first result read has finished; the frozen verdict is about to be composed.
                self::assertSame($before, $this->acceptanceRows());
                $earlier = $owner->remove($earlierAsk);
                self::assertNull($earlier->error);
                self::assertSame([$before[0]], $owner->rows);
            };
            $this->finishHoldAnswer($current);
        } finally {
            Hilos::$setting = $settings;
            $owner->close();
        }

        self::assertInstanceOf(UserLegalHoldForgetDoneSignalData::class, $earlier);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([$before[0]], $this->acceptanceRows());
        $finished = $this->drained();
        self::assertCount(1, $finished['corr-current'] ?? []);
        self::assertTrue($finished['corr-current'][0]->isOk());
        self::assertSame([
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => 'terms',
            LegalHoldCommandConstants::FIELD_REVISION_ID => 'second',
            LegalHoldCommandConstants::FIELD_STANDING => 'covered',
            LegalHoldCommandConstants::FIELD_DEADLINE => null,
            LegalHoldCommandConstants::FIELD_FROZEN => false,
        ], $finished['corr-current'][0]->payload);
        self::assertArrayNotHasKey('corr-earlier', $finished);
        self::assertCount(1, $finished[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);
        $documents = $finished[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE][0]->toArray()['documents'];
        self::assertSame('second', $documents[0]['held']['revisionId']);
        self::assertSame('covered', $documents[0]['standing']);
        self::assertNull($documents[0]['deadline']);
        self::assertSame(['first', 'second'], array_column($documents[0]['accepted'], 'revisionId'));

        $this->finishHoldAnswer($earlier);
        $later = $this->drained();
        self::assertCount(1, $later['corr-earlier'] ?? []);
        self::assertTrue($later['corr-earlier'][0]->isOk());
        self::assertTrue($later['corr-earlier'][0]->payload[LegalHoldCommandConstants::FIELD_FROZEN]);
        self::assertSame('lapsed', $later['corr-earlier'][0]->payload[LegalHoldCommandConstants::FIELD_STANDING]);
        self::assertSame('2026-03-01', $later['corr-earlier'][0]->payload[LegalHoldCommandConstants::FIELD_DEADLINE]);
        self::assertCount(1, $later[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE] ?? []);
        self::assertSame('first', $later[HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE][0]->toArray()['documents'][0]['held']['revisionId']);

        $this->startHold('second', 'corr-retry');
        $this->carryPersonFrames($this->library);
        $retried = $this->drained();
        self::assertCount(1, $retried['corr-retry'] ?? []);
        self::assertTrue($retried['corr-retry'][0]->isOk());
        self::assertSame($finished['corr-current'][0]->payload, $retried['corr-retry'][0]->payload);
        self::assertSame(['first', 'second'], array_column($this->acceptanceRows(), 'revision_id'));
        self::assertSame($before[0], $this->acceptanceRows()[0]);
        self::assertFalse(Database::hasOpenTransactions());
    }

    public function testHoldRefreshesFrozenWhenTheHeldAcceptanceAlreadyExists(): void
    {
        self::accept(self::USER_ID, 'terms', 'first');
        self::accept(self::USER_ID, 'terms', 'second');
        self::accept(self::USER_ID, 'privacy', 'privacy');
        self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
        $before = $this->acceptanceRows();
        // Keep the library's remembered verdict while the owner writes, as before foreign DB sync arrives.
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        try {
            $this->startHold();
            $ask = $this->drained()[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
            self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
            $this->forgetForHold($ask);
            self::assertFalse(AccountStandingResolver::isFrozen(self::USER_ID));
            $this->carryPersonFrames($this->library);
            $frames = $this->drained();
            self::assertCount(1, $frames['corr-1'] ?? []);
            self::assertTrue($frames['corr-1'][0]->isOk());
            self::assertTrue($frames['corr-1'][0]->payload[LegalHoldCommandConstants::FIELD_FROZEN]);
            self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
            self::assertSame(
                array_values(array_filter($before, static fn (array $row): bool => $row['revision_id'] !== 'second')),
                $this->acceptanceRows(),
            );
        } finally {
            SourceChangeBus::subscribe(new AccountStandingChangeSubscriber());
        }
    }

    public function testHoldStillRepairsAFoldedAccountButRenameStaysRefused(): void
    {
        self::accept(self::USER_ID, 'terms', 'second');
        self::accept(self::USER_ID, 'privacy', 'privacy');
        Hilos::$db->userMerges->actions->add(self::USER_ID, self::OTHER_USER_ID);
        $before = $this->acceptanceRows();
        OwnershipDeclaration::claimAll($this->library);
        try {
            ExecutionContext::run(new ExecutionFrame(agentId: $this->library->getId()), fn () => $this->startHold());
        } finally {
            TruthSourceRegistry::unregisterAgent($this->library->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
        }
        $queued = $this->drained();
        self::assertCount(1, $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET] ?? []);
        self::assertArrayNotHasKey('corr-1', $queued);
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_LEGAL_AGREEMENTS_STATE, $queued);
        $prepared = $this->acceptanceRows();
        self::assertCount(3, $prepared);
        self::assertSame($before, array_slice($prepared, 0, 2));
        self::assertSame(self::USER_ID, (int)$prepared[2]['user_id']);
        self::assertSame('terms', $prepared[2]['document']);
        self::assertSame('first', $prepared[2]['revision_id']);
        $ask = $queued[HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET][0];
        self::assertInstanceOf(UserLegalHoldForgetSignalData::class, $ask);
        $this->forgetForHold($ask);
        $this->carryPersonFrames($this->library);
        $frames = $this->drained();
        self::assertCount(1, $frames['corr-1'] ?? []);
        self::assertTrue($frames['corr-1'][0]->isOk());
        self::assertFalse($this->personAgent(self::USER_ID)->shouldStop());
        $rows = $this->acceptanceRows();
        self::assertCount(2, $rows);
        self::assertSame(['privacy', 'first'], array_column($rows, 'revision_id'));
        self::assertSame([$prepared[1], $prepared[2]], $rows);

        $this->asPerson(self::USER_ID, static fn (AbstractUserAgent $agent) => $agent->onSignalAgent(
            new AgentSignalData(new UserRenameSignalData(
                self::USER_ID, 'Changed', self::USER_ID, HilosSignalConstants::HILOS_USER_RENAME_DONE,
                self::ACCEPT_KEY, null, HilosSignalConstants::HILOS_USER_UPDATE, null, null,
            )),
            'test',
            HilosSignalConstants::HILOS_USER_RENAME,
        ));
        $rename = $this->drained()[HilosSignalConstants::HILOS_USER_RENAME_DONE][0];
        self::assertSame('Failed to update user: ' . AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE, $rename->error);
        self::assertSame('Person', Database::sql('SELECT `name` FROM `hilos_user` WHERE `id` = ?', [self::USER_ID])->rows()[0]['name']);
        self::assertSame($rows, $this->acceptanceRows());
    }

    public function testUsersLibraryCannotRemoveLaterAcceptancesItself(): void
    {
        self::accept(self::USER_ID, 'terms', 'second');
        $before = $this->acceptanceRows();
        OwnershipDeclaration::claimAll($this->library);
        try {
            try {
                ExecutionContext::run(new ExecutionFrame(agentId: $this->library->getId()), static fn () =>
                    Hilos::$db->legalAcceptances->actions->forgetLaterThan(self::USER_ID, LegalDocument::TERMS, 'first'));
                self::fail('The users library must not remove acceptances');
            } catch (WriteNotAllowedException) {
                self::assertSame($before, $this->acceptanceRows());
            }
        } finally {
            TruthSourceRegistry::unregisterAgent($this->library->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
        }
    }

    public function testUsersLibraryDeclaresLegalTestHoldCommand(): void
    {
        self::assertContains(CliCommands::LEGAL_TEST_HOLD, ProfileIntegrationLibrary::AGENT_COMMANDS);
    }

    /**
     * @param string $revisionId Revision the test command holds
     * @param string $correlationId Parked command id
     */
    private function startHold(string $revisionId = 'first', string $correlationId = 'corr-1'): void
    {
        $this->library->onSignalCommand(new CommandRequestDTO($correlationId, CliCommands::LEGAL_TEST_HOLD, [
            LegalHoldCommandConstants::FIELD_USER_ID => self::USER_ID,
            LegalHoldCommandConstants::FIELD_DOCUMENT => LegalDocument::TERMS->value,
            LegalHoldCommandConstants::FIELD_REVISION_ID => $revisionId,
        ]), '', '');
    }

    /** @param UserLegalHoldForgetSignalData $ask Owner request to deliver */
    private function forgetForHold(UserLegalHoldForgetSignalData $ask): void
    {
        $this->asPerson($ask->userId, static fn (AbstractUserAgent $agent) => $agent->onSignalAgent(
            new AgentSignalData($ask), 'test', HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET,
        ));
    }

    /** @param UserLegalHoldForgetDoneSignalData $done Owner answer to deliver */
    private function finishHoldAnswer(UserLegalHoldForgetDoneSignalData $done): void
    {
        $this->library->onSignalAgent(new AgentSignalData($done), 'test', HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET_DONE);
    }

    /** @return list<array<string, mixed>> Stored acceptance rows, including their original id and moment */
    private function acceptanceRows(): array
    {
        return Database::sql('SELECT * FROM `hilos_legal_acceptance` ORDER BY `id`')->rows();
    }

    /**
     * Inserts an acceptance the way a record made before the case would lie in the table.
     *
     * @param int $userId Person who accepted
     * @param string $document Stored document key
     * @param string $revisionId Revision accepted
     * @throws HilosException When the insert fails
     */
    private static function accept(int $userId, string $document, string $revisionId): void
    {
        Database::sqlRun(
            'INSERT INTO `hilos_legal_acceptance` (`user_id`, `document`, `revision_id`, `accepted_at`) VALUES (?, ?, ?, ?)',
            [$userId, $document, $revisionId, 1767312000000],
        );
    }

    /**
     * @param StandingTestPageFactory $factory Pages and agent the router serves
     * @return PageSignalRouter Router with the fixture pages' actions registered
     */
    private function pageRouter(StandingTestPageFactory $factory): PageSignalRouter
    {
        return new PageSignalRouter($factory, new ActionRouteConfig([
            StandingTestPublicPage::WRITE => StandingTestPublicPage::PAGE,
            StandingTestPublicPage::EXIT => StandingTestPublicPage::PAGE,
            StandingTestPublicPage::READ => StandingTestPublicPage::PAGE,
            StandingTestPublicPage::GUEST_WRITE => StandingTestPublicPage::PAGE,
            StandingTestExitPage::WRITE => StandingTestExitPage::PAGE,
        ]));
    }

    /**
     * @param PageAgentInterface $agent Owner of the action
     * @param ActionPayloadDTO $dto Payload submitted by the frozen person's tab
     * @return array<string, list<SignalDataInterface>> Frames queued by the dispatch, by signal name
     * @throws HilosException When dispatch fails outside the action's answer
     */
    private function dispatchAgentAction(PageAgentInterface $agent, ActionPayloadDTO $dto): array
    {
        $this->pageRouter(new StandingTestPageFactory($agent))->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, $dto->getAction(), $dto->toArray(), 'req-' . $dto->getAction()),
            SignalSource::WEBSOCKET,
        );

        return $this->drained();
    }

    /**
     * Drains the queue and files every payload by its signal name, whether it went to a socket or to an agent.
     *
     * @return array<string, list<SignalDataInterface>> Payloads in queue order, by signal name
     */
    private function drained(): array
    {
        $found = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $found[$signal->signalName->getName()][] = $signal->data instanceof AgentSignalData || $signal->data instanceof WebSocketSignalData
                ? $signal->data->data
                : $signal->data;
        }

        return $found;
    }

    /** @return string Serialized update sent to the administrator's open card */
    private function standingCardFrame(): string
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_ACCOUNT_STANDING_STATE) {
                $frames[] = $signal;
            }
        }
        self::assertCount(1, $frames);
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame(self::ADMIN_ACCEPT_KEY, $frames[0]->data->targetAcceptKey);

        return WireContractServer::frame($frames[0]);
    }

    /**
     * Drains the queue and returns the first payload sent under one signal name.
     *
     * @param string $signalName Signal name to match
     * @return ?object Wrapped payload, or null when none was queued
     */
    private function queued(string $signalName): ?object
    {
        $found = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            if ($found === null && $signal->signalName->getName() === $signalName && $signal->data instanceof WebSocketSignalData) {
                $found = $signal->data->data;
            }
        }

        return $found;
    }
}

/** One personal owner serves both holds on its own connection, with pipe replies as deterministic barriers. */
final class StandingHoldOwnerProcess
{
    /** @var list<array<string, mixed>> Rows committed by the last owner request */
    public array $rows = [];

    /** @var resource PHP child running the personal owner */
    private $process;

    /** @var array<int, resource> Request, response and diagnostic pipes */
    private array $pipes = [];

    /** Starts the isolated owner without recreating the case's tables or rows. */
    public function __construct()
    {
        $this->process = proc_open([
            PHP_BINARY,
            '-r',
            'require $argv[1]; require $argv[2]; Hilos\\Tests\\Integration\\StandingHoldOwnerProcess::serve();',
            dirname(__DIR__, 2) . '/backend/Bootstrap/phpunit.php',
            __FILE__,
        ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $this->pipes);
        Assert::assertIsResource($this->process);
        fwrite($this->pipes[0], json_encode(get_object_vars(Database::getConnectionConfig(Database::getCurrentIndex())), JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param UserLegalHoldForgetSignalData $ask Request addressed to the same personal owner
     * @return UserLegalHoldForgetDoneSignalData Answer after that owner's real commit
     */
    public function remove(UserLegalHoldForgetSignalData $ask): UserLegalHoldForgetDoneSignalData
    {
        fwrite($this->pipes[0], json_encode($ask->toArray(), JSON_THROW_ON_ERROR) . "\n");
        $line = fgets($this->pipes[1]);
        if ($line === false) {
            Assert::fail(stream_get_contents($this->pipes[2]));
        }
        $answer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        Assert::assertNotSame(getmypid(), $answer['pid']);
        Assert::assertFalse($answer['transactionOpen']);
        $this->rows = $answer['rows'];

        return UserLegalHoldForgetDoneSignalData::fromArray($answer['reply']);
    }

    /** Ends the owner after closing its request stream, and reports any child failure. */
    public function close(): void
    {
        fclose($this->pipes[0]);
        fclose($this->pipes[1]);
        $diagnostic = stream_get_contents($this->pipes[2]);
        fclose($this->pipes[2]);
        $exit = proc_close($this->process);
        if ($exit !== 0) {
            Assert::fail($diagnostic);
        }
    }

    /** Child entry point: one DB context and one owner across both parked commands. */
    public static function serve(): void
    {
        Database::configure(...json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR));
        StandingIntegrationHilos::initBrowser(new StandingIntegrationBrowser());
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        Hilos::$sr = new StandingIntegrationSignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $owner = new IntegrationUserAgent((string)AccountStandingIntegrationTest::USER_ID);
        OwnershipDeclaration::claimAll($owner);
        while (($line = fgets(STDIN)) !== false) {
            $ask = UserLegalHoldForgetSignalData::fromArray(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            Database::handlerStart();
            try {
                ExecutionContext::run(new ExecutionFrame(agentId: $owner->getId()), static fn () => $owner->onSignalAgent(
                    new AgentSignalData($ask), 'test', HilosSignalConstants::HILOS_USER_LEGAL_HOLD_FORGET,
                ));
            } finally {
                Assert::assertSame([], Database::handlerEnd());
            }
            $replies = [];
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof UserLegalHoldForgetDoneSignalData) {
                    $replies[] = $signal->data->data;
                }
            }
            Assert::assertCount(1, $replies);
            fwrite(STDOUT, json_encode([
                'pid' => getmypid(),
                'reply' => $replies[0]->toArray(),
                'rows' => Database::sql('SELECT * FROM `hilos_legal_acceptance` ORDER BY `id`')->rows(),
                'transactionOpen' => Database::hasOpenTransactions(),
            ], JSON_THROW_ON_ERROR) . "\n");
        }
    }
}

/** Terms whose second substantial revision has been in force since March; privacy in one revision. */
final class StandingIntegrationCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture declarations */
    public static function revisions(): array
    {
        return [
            'terms' => [
                new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::TERMS, 'second', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2026-03-01', []),
            ],
            'privacy' => [
                new LegalRevision(LegalDocument::PRIVACY, 'privacy', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            ],
        ];
    }
}

/** The second terms revision is already lapsed while a hold prepares the missing first one. */
final class StandingLapsedHoldCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture declarations with a later substantial deadline */
    public static function revisions(): array
    {
        $revisions = StandingIntegrationCatalog::revisions();
        $revisions['terms'][] = new LegalRevision(
            LegalDocument::TERMS, 'later', '2026-03-01', 1, LegalSignificance::SUBSTANTIAL, '2026-04-01', [],
        );

        return $revisions;
    }
}

/** The same terms, with the second revision published and not yet in force. */
final class StandingNotYetInForceCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture declarations */
    public static function revisions(): array
    {
        return [
            'terms' => [
                new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::TERMS, 'second', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2999-01-01', []),
            ],
        ];
    }
}

/** A catalog whose declaration is refused. */
final class StandingBrokenCatalog implements LegalCatalogProviderInterface
{
    /**
     * @return array Never returns
     * @throws UnknownRevisionException Always refuses the fixture catalog
     */
    public static function revisions(): array
    {
        throw new UnknownRevisionException('Broken standing catalog');
    }
}

/** Binds the in-force catalog and the users library whose actions the router dispatches. */
abstract class StandingIntegrationHilos extends Hilos
{
    public const array AGENTS = [
        ProfileIntegrationLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => ProfileIntegrationLibrary::class],
        StandingSessionsLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => StandingSessionsLibrary::class],
        UploadsAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => UploadsAgent::class],
    ];

    public const array PAGES = [HilosPageConstants::HILOS_USER => StandingTestUserPage::class];

    protected const ?string LEGAL_CATALOG = StandingIntegrationCatalog::class;
}

/** User card serving its live standing to the fixture administrator. */
final class StandingTestUserPage extends AbstractHilosUserPage
{
}

/** Binds the catalog that keeps the person frozen throughout both hold phases. */
abstract class StandingLapsedHoldHilos extends StandingIntegrationHilos
{
    protected const ?string LEGAL_CATALOG = StandingLapsedHoldCatalog::class;
}

/** Binds the catalog whose second revision is not in force yet. */
abstract class StandingNotYetInForceHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = StandingNotYetInForceCatalog::class;
}

/** Binds the refused catalog. */
abstract class StandingBrokenCatalogHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = StandingBrokenCatalog::class;
}

/** Signal router reading agent actions from the fixture facade. */
final class StandingIntegrationSignalRouter extends SignalRouter
{
    /**
     * @return string Fixture facade holding the users library
     */
    protected function hilosClass(): string
    {
        return StandingIntegrationHilos::class;
    }
}

/** The profile's settings with the legal ones, the refusal treatment scripted by the case. */
final class StandingIntegrationSettingsCatalog implements CatalogProviderInterface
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
            LegalSettingsCatalog::getCatalog(),
            ImpersonationSettingsCatalog::getCatalog(),
        );
    }
}

/** Settings whose refusal treatment a case switches at the persistence seam. */
final class StandingIntegrationSettings extends SettingsAccessor
{
    /** Treatment of a refusal after the deadline the case has set. */
    public static string $refusal = LegalSettings::REFUSAL_FREEZE;

    /** Whether a frozen person may be taken over, as the case has set it (HIL-1170). */
    public static bool $impersonateFrozen = true;

    /**
     * @param string $key Setting key
     * @return mixed The scripted refusal treatment or takeover of the frozen, or the stored value of any other key
     * @throws HilosException When another key cannot be read
     */
    public function effectiveValueFor(string $key): mixed
    {
        return match ($key) {
            LegalSettings::REFUSAL_KEY => self::$refusal,
            ImpersonationSettings::FROZEN_KEY => self::$impersonateFrozen,
            default => parent::effectiveValueFor($key),
        };
    }
}

/** Resolves the fixture tabs to their people. */
final class StandingIntegrationBrowser extends BrowserContext
{
    /**
     * @param string $acceptKey Acting connection accept key
     * @return ConnectionIdentity Settled identity of the tab
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(match ($acceptKey) {
            ProfileIntegrationTestCase::ACCEPT_KEY => ProfileIntegrationTestCase::USER_ID,
            ProfileIntegrationTestCase::ADMIN_ACCEPT_KEY => ProfileIntegrationTestCase::ADMIN_USER_ID,
            AccountStandingIntegrationTest::STANDING_ACCEPT_KEY => AccountStandingIntegrationTest::STANDING_USER_ID,
            default => null,
        });
    }
}

/** Payload of every fixture page action; they carry no data. */
final class StandingTestActionDTO extends ActionPayloadDTO
{
    /**
     * @return string Action name this payload stands for
     */
    public function getAction(): string
    {
        return StandingTestPublicPage::WRITE;
    }

    /**
     * @return array<string, mixed> Empty wire payload
     */
    public function toArray(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data Wire payload (unused by the fixture)
     * @return static Payload instance
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}

/** Records what reached the handlers of a fixture page. */
abstract class StandingTestPage extends AbstractPage
{
    public bool $subscribed = false;

    /** @var list<string> Actions whose handler ran, in order */
    public array $handled = [];

    public ?Throwable $actionException = null;

    /**
     * @param string $acceptKey WebSocket accept key (unused)
     * @param PageRouteParams $params Route params (unused)
     */
    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->subscribed = true;
    }

    /**
     * @param string $acceptKey WebSocket accept key (unused)
     * @param string $action Action whose handler ran
     * @param ActionPayloadDTO $dto Action payload (unused)
     * @return ?ActionReplyDTO Always null
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        $this->handled[] = $action;

        return null;
    }

    /**
     * @param string $acceptKey WebSocket accept key (unused)
     * @param string $action Action name (unused)
     * @param ActionPayloadDTO $dto Action payload (unused)
     * @param Throwable $e Refusal the dispatcher raised
     */
    public function onActionException(string $acceptKey, string $action, ActionPayloadDTO $dto, Throwable $e): void
    {
        $this->actionException = $e;
    }
}

/** A page of the product for signed-in people. */
final class StandingTestProductPage extends StandingTestPage
{
    public const string PAGE = 'standing_product';

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;
}

/** A page for signed-in people that is one of the exits, with a write of its own. */
final class StandingTestExitPage extends StandingTestPage
{
    public const string PAGE = 'standing_exit';
    public const string WRITE = 'standing_exit_write';

    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED;

    public const bool OPEN_WHILE_FROZEN = true;

    public const array ACTIONS = [self::WRITE => StandingTestActionDTO::class];

    public const array AUTH_ACTIONS = [self::WRITE];
}

/** A page everyone reads, whose writes need a signed-in person - the shape of the chat's main page. */
final class StandingTestPublicPage extends StandingTestPage
{
    public const string PAGE = 'standing_public';
    public const string WRITE = 'standing_public_write';
    public const string EXIT = 'standing_public_exit';
    public const string READ = 'standing_public_read';
    public const string GUEST_WRITE = 'standing_public_guest_write';

    public const array ACTIONS = [
        self::WRITE => StandingTestActionDTO::class,
        self::EXIT => StandingTestActionDTO::class,
        self::READ => StandingTestActionDTO::class,
        self::GUEST_WRITE => StandingTestActionDTO::class,
    ];

    public const array AUTH_ACTIONS = [self::WRITE, self::EXIT];

    public const array READING_ACTIONS = [self::READ];

    public const array FROZEN_EXIT_ACTIONS = [self::EXIT];
}

/**
 * Fixture pages over whichever agent the case hands in.
 *
 * @extends AbstractPageFactory<PageAgentInterface>
 */
final class StandingTestPageFactory extends AbstractPageFactory
{
    /**
     * @param string $pageName Page name
     * @return AbstractPage Fixture page
     * @throws PageNotFoundException When an unexpected page is requested
     */
    protected function createPage(string $pageName): AbstractPage
    {
        return match ($pageName) {
            StandingTestProductPage::PAGE => new StandingTestProductPage($this->agent),
            StandingTestExitPage::PAGE => new StandingTestExitPage($this->agent),
            StandingTestPublicPage::PAGE => new StandingTestPublicPage($this->agent),
            default => throw new PageNotFoundException($pageName),
        };
    }

    /**
     * @param string $pageName Page name
     * @return bool Whether the page is one of the fixtures
     */
    public function hasPage(string $pageName): bool
    {
        return in_array($pageName, [StandingTestProductPage::PAGE, StandingTestExitPage::PAGE, StandingTestPublicPage::PAGE], true);
    }
}

/** An agent that is only a signal source for the fixture pages. */
final class StandingTestAgent implements PageAgentInterface
{
    /**
     * @return string Agent id
     */
    public function getId(): string
    {
        return 'standing-test-agent';
    }

    /**
     * @return SignalSourceInterface Signal source
     */
    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, 'standing-test');
    }
}

/** The sessions library of the fixture, with nothing of a project in it. */
final class StandingSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public function onStop(): void
    {
    }
}

/** The framework's sessions library with its takeover check opened to the case (HIL-1170). */
final class StandingImpersonationLibrary extends AbstractSessionsLibraryAgent
{
    /**
     * Opens the protected takeover check to the test.
     *
     * @param int $adminUserId User the acting session currently carries
     * @param int $targetUserId User that session asks to act as
     * @throws HilosException Whatever the framework's check raises
     */
    public function mayImpersonate(int $adminUserId, int $targetUserId): void
    {
        $this->assertImpersonationAllowed($adminUserId, $targetUserId);
    }
}

/** The profile's tabs over a node with the session features mounted, so the holder's tick runs whole. */
final class StandingIntegrationRtContext extends RtContext
{
    /**
     * Mounts the two tabs of the person, the administrator's and the signed-out one.
     *
     * @throws HilosException When the acting tab's session cannot be read
     */
    public function configure(): void
    {
        $connections = ProfileIntegrationConnections::init();
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::ACCEPT_KEY,
            ProfileIntegrationTestCase::USER_ID,
            ProfileIntegrationTestCase::SESSION_TOKEN,
            Hilos::$db->sessions->findByToken(ProfileIntegrationTestCase::SESSION_TOKEN)?->id,
        ));
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::OTHER_ACCEPT_KEY,
            ProfileIntegrationTestCase::USER_ID,
            ProfileIntegrationTestCase::OTHER_SESSION_TOKEN,
        ));
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::ADMIN_ACCEPT_KEY,
            ProfileIntegrationTestCase::ADMIN_USER_ID,
        ));
        $connections->add(ProfileIntegrationConnection::create(
            ProfileIntegrationTestCase::ANONYMOUS_ACCEPT_KEY,
            null,
            ProfileIntegrationTestCase::ANONYMOUS_SESSION_TOKEN,
        ));
        $this->_stateCollections[ProfileIntegrationConnections::RT_COLLECTION] = $connections;
    }
}
