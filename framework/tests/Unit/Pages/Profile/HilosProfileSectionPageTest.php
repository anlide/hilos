<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Profile;

use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageConflictException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\LegalAcceptance as EntityLegalAcceptance;
use Hilos\Database\Object\Item\LegalAcceptance as ObjectLegalAcceptance;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\View\Collection\LegalAcceptances;
use Hilos\Database\View\Item\LegalAcceptance;
use Hilos\Hilos;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\I18n\Translation\TranslationTags;
use Hilos\Legal\LegalAgreementsGroup;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\LegalStanding;
use Hilos\Legal\LegalWire;
use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;
use Hilos\Pages\AbstractHilosProfileAgreementsPage;
use Hilos\Pages\AbstractHilosProfileDataPage;
use Hilos\Pages\AbstractHilosProfileDevicesPage;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;
use Hilos\Pages\AbstractHilosProfilePage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\AbstractHilosProfileSecurityPage;
use Hilos\Pages\AbstractHilosProfileSessionsPage;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Tests\Unit\RosterConnection;
use Hilos\Tests\Unit\RosterRtContext;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once __DIR__ . '/../../ConnectionRosterReconcilerTest.php';

/** The common profile contract cannot be bypassed by a section or a project body hook. */
final class HilosProfileSectionPageTest extends TestCase
{
    public function testEveryFrameworkSectionInheritsCommonAccessSourcesAndFinalWrappers(): void
    {
        foreach ([
            AbstractHilosProfilePage::class,
            AbstractHilosProfileSignInPage::class,
            AbstractHilosProfileNotificationsPage::class,
            AbstractHilosProfileSessionsPage::class,
            AbstractHilosProfileDevicesPage::class,
            AbstractHilosProfileSecurityPage::class,
            AbstractHilosProfileAgreementsPage::class,
            AbstractHilosProfileAgreementsHistoryPage::class,
            AbstractHilosProfileDataPage::class,
        ] as $page) {
            self::assertTrue(is_subclass_of($page, AbstractHilosProfileSectionPage::class));
            self::assertSame(PageAccessLevel::AUTHENTICATED, $page::ACCESS_LEVEL);
            self::assertSame(PageReach::ROUTE, $page::REACH);
            self::assertSame([HilosProfileIdentitiesBrowserList::class], $page::REQUIRED_LISTS);
            foreach ([
                HilosDbContext::secondFactors,
                HilosDbContext::secondFactorBackupCodes,
                HilosDbContext::secondFactorResets,
                HilosDbContext::secondFactorSettings,
            ] as $collection) {
                self::assertSame(1, count(array_keys($page::READS_DB, $collection, true)), $page . ': ' . $collection);
            }
            foreach (['buildPagePayload', 'onSubscribeAfterResponse'] as $method) {
                self::assertTrue(new ReflectionMethod($page, $method)->isFinal());
            }
        }
        self::assertSame('profilePhoto', AbstractHilosProfilePage::PROFILE_PHOTO_SECTION);
        self::assertSame('secondFactor', AbstractHilosProfileSecurityPage::SECOND_FACTOR_SECTION);
    }

    public function testAGuestCannotReachEitherPersonalProjectHookOrJoinAGroup(): void
    {
        $previousBrowser = Hilos::$browser;
        $previousRouter = Hilos::$sr;
        try {
            Hilos::$browser = $this->createMock(BrowserContext::class);
            Hilos::$browser->method('resolveActionUserId')->willReturn(null);
            Hilos::$sr = new SignalRouter();
            $page = new ProfileSectionGuestTestPage($this->createMock(PageAgentInterface::class));
            self::assertNull($page->snapshot());
            $page->afterResponse();
            self::assertFalse($page->bodyCalled);
            self::assertFalse($page->afterCalled);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            Hilos::$browser = $previousBrowser;
            Hilos::$sr = $previousRouter;
        }
    }

    public function testNotificationsTranslateOnlyAnExistingAddressCard(): void
    {
        $page = new ProfileNotificationsTestPage($this->createMock(PageAgentInterface::class));
        $catalog = TranslationCatalog::fromDeclarations([], [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_PROFILE_SIGN_IN => [
                    TranslationKey::TEXT => [
                        'ru' => [
                            TranslationKey::LABEL => 'Способы входа',
                            TranslationKey::LEAD => 'Добавьте адрес для уведомлений.',
                        ],
                    ],
                ],
            ],
        ]);
        $reader = new TranslationReader($catalog, new TranslationTags('ru', null, 'en'));
        $data = [ProfileNotificationsTestPage::NOTIFICATION_SECTION => ['email' => true]];
        $key = ProfileNotificationsTestPage::ADDRESS_SECTION;
        $link = [PageCatalogConstants::WIRE_CHILD_PAGE => HilosPageConstants::HILOS_PROFILE_SIGN_IN];
        $card = $link + ['label' => 'Ways to sign in', 'lead' => 'Add a notification address.'];

        self::assertSame(
            $data + [$key => $link + ['label' => 'Способы входа', 'lead' => 'Добавьте адрес для уведомлений.']],
            $page->cards($data + [$key => $card], $reader),
        );
        self::assertSame($data + [$key => null], $page->cards($data + [$key => null], $reader));
        self::assertSame($data, $page->cards($data, $reader));
    }

    /** The base itself takes the address of the person's agent, so a section that names nothing is served there. */
    public function testTheBaseTakesTheAddressOfThePersonsAgent(): void
    {
        self::assertSame(HilosAgentType::HILOS_USER, AbstractHilosProfileSectionPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(
            [
                PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER,
                PageAgentIndexKey::FALLBACK_AGENT_TYPE => HilosAgentType::HILOS_USERS_LIBRARY,
            ],
            AbstractHilosProfileSectionPage::SUBSCRIPTION_AGENT_INDEX,
        );
    }

    /** A section moved to the person's agent is refused at a shared agent and at another person's: no body, no answer, no group. */
    public function testAMovedSectionIsRefusedAtAnyAgentButThePersonsOwn(): void
    {
        $previousBrowser = Hilos::$browser;
        $previousRouter = Hilos::$sr;
        try {
            Hilos::$browser = $this->createMock(BrowserContext::class);
            Hilos::$browser->method('resolveActionUserId')->willReturn(41);
            foreach ([$this->createMock(PageAgentInterface::class), new ProfileSectionTestUserAgent('42')] as $agent) {
                Hilos::$sr = new SignalRouter();
                $page = new ProfileSectionMovedTestPage($agent);
                try {
                    $page->onSubscribe('tab', new PageRouteParams([]));
                    self::fail('The section was answered at ' . $agent::class);
                } catch (PageConflictException $refusal) {
                    self::assertSame(
                        ['The profile owner is not available at this agent', 409, 'conflict'],
                        [$refusal->getMessage(), $refusal->httpCode, $refusal->errorCode],
                    );
                }
                self::assertFalse($page->bodyCalled);
                self::assertFalse($page->afterCalled);
                self::assertNull(Hilos::$sr->takeNextQueuedSignal());
            }
        } finally {
            Hilos::$browser = $previousBrowser;
            Hilos::$sr = $previousRouter;
        }
    }

    /** The section's own address alone decides whether its worker joins the second-factor and the agreements group. */
    public function testOnlyASectionAtASharedAgentJoinsItsGroupsAtTheWorker(): void
    {
        self::assertTrue(AbstractHilosProfileAgreementsPage::servedByPerson());
        $previousBrowser = Hilos::$browser;
        $previousRouter = Hilos::$sr;
        $previousRt = Hilos::$rt;
        try {
            Hilos::$browser = $this->createMock(BrowserContext::class);
            Hilos::$browser->method('resolveActionUserId')->willReturn(41);
            Hilos::$rt = new RosterRtContext();
            Hilos::$rt->configure();
            Hilos::$rt->connectionsSource()->add(RosterConnection::create('tab', 41));
            $shared = $this->createMock(PageAgentInterface::class);
            $personal = new ProfileSectionTestUserAgent('41');
            $workerJoins = [SecondFactorGroup::forUser(41), LegalAgreementsGroup::forUser(41)];
            foreach ([
                [new ProfileAgreementsSharedTestPage($shared), false, $workerJoins],
                [new ProfileAgreementsHistoryTestPage($shared), false, $workerJoins],
                [new ProfileAgreementsMovedTestPage($personal), true, []],
                [new ProfileAgreementsHistoryMovedTestPage($personal), true, []],
            ] as [$page, $servedByPerson, $expectedJoins]) {
                Hilos::$sr = new SignalRouter();
                self::assertSame($servedByPerson, $page::servedByPerson());
                new ReflectionMethod($page, 'onSubscribeAfterResponse')->invoke($page, 'tab', new PageRouteParams([]));
                $joins = [];
                while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
                    self::assertInstanceOf(GroupOperationDispatch::class, $signal);
                    $joins[] = $signal->operation->group;
                }
                self::assertSame($expectedJoins, $joins, $page::class);
            }
        } finally {
            Hilos::$browser = $previousBrowser;
            Hilos::$sr = $previousRouter;
            Hilos::$rt = $previousRt;
        }
    }

    /** Acceptances change the two agreements sections, addresses the notifications one, and no other section is re-sent by a fact. */
    public function testEachSectionNamesTheFactsThatChangeItsFullAnswer(): void
    {
        $accepted = SourceChange::dbCreated(HilosDbContext::legalAcceptances, '1', [UserProfileMemory::PERSON_COLUMN => 41]);
        $addressAdded = SourceChange::dbCreated(HilosDbContext::identities, '1', [UserProfileMemory::PERSON_COLUMN => 41]);
        $factorAdded = SourceChange::dbCreated(HilosDbContext::secondFactors, '1', [UserProfileMemory::PERSON_COLUMN => 41]);
        foreach ([
            [AbstractHilosProfileAgreementsPage::class, [true, false, false]],
            [AbstractHilosProfileAgreementsHistoryPage::class, [true, false, false]],
            [AbstractHilosProfileNotificationsPage::class, [false, true, false]],
            [AbstractHilosProfilePage::class, [false, false, false]],
            [AbstractHilosProfileSignInPage::class, [false, false, false]],
            [AbstractHilosProfileSessionsPage::class, [false, false, false]],
            [AbstractHilosProfileDevicesPage::class, [false, false, false]],
            [AbstractHilosProfileSecurityPage::class, [false, false, false]],
            [AbstractHilosProfileDataPage::class, [false, false, false]],
        ] as [$page, $expected]) {
            self::assertSame($expected, [
                $page::observesPersonChange($accepted),
                $page::observesPersonChange($addressAdded),
                $page::observesPersonChange($factorAdded),
            ], $page);
        }
        self::assertFalse(AbstractHilosProfileAgreementsPage::observesPersonChange(
            SourceChange::rtCreated(HilosDbContext::legalAcceptances, '1', []),
        ));
    }

    /** Agreements on the person's agent builds both sections from one owner read without DB fallback; a shared agent keeps the wrappers. */
    public function testProfileAgreementsPageReadsOwnerAcceptancesOnceAndKeepsSharedFallback(): void
    {
        $previousBrowser = Hilos::$browser;
        $previousDb = Hilos::$db;
        ProfileAgreementsPageTestHilos::initBrowser();
        try {
            Hilos::$browser = $this->createMock(BrowserContext::class);
            Hilos::$browser->method('resolveActionUserId')->willReturn(41);
            Hilos::$db = null;

            $entity = new EntityLegalAcceptance();
            $entity->id = 7;
            $entity->user_id = 41;
            $entity->document = LegalDocument::TERMS->value;
            $entity->revision_id = 'first';
            $entity->accepted_at = 1_767_225_600_000;
            $acceptance = new LegalAcceptance(ObjectLegalAcceptance::fromEntity($entity));

            $owner = new ProfileAgreementsTestUserAgent('41', [$acceptance]);
            $payload = new ProfileAgreementsMovedTestPage($owner)->profilePayload('tab');
            self::assertNotNull($payload);
            self::assertSame([41], $owner->askedUsers);
            self::assertSame(
                LegalStanding::COVERED->value,
                $payload->data[LegalAgreementsProjector::SECTION]['documents'][0]['standing'],
            );
            self::assertSame(
                'first',
                $payload->data[LegalAgreementsProjector::SECTION]['documents'][0]['held']['revisionId'],
            );
            self::assertNull($payload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);

            $refusingOwner = new ProfileAgreementsTestUserAgent('41', [], new ValidationException('Merged account'));
            try {
                new ProfileAgreementsMovedTestPage($refusingOwner)->profilePayload('tab');
                self::fail('Owner refusal must propagate without DB fallback');
            } catch (ValidationException $refusal) {
                self::assertSame('Merged account', $refusal->getMessage());
            }

            $collection = $this->createPartialMock(LegalAcceptances::class, ['ofUser']);
            $collection->expects(self::exactly(2))
                ->method('ofUser')
                ->with(41)
                ->willReturnCallback(static function () use ($collection, $acceptance): LegalAcceptances {
                    $set = $collection::initEmpty();
                    $set->add($acceptance);

                    return $set;
                });
            $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
            $db->method('__get')->with(HilosDbContext::legalAcceptances)->willReturn($collection);
            Hilos::$db = $db;

            $sharedPayload = new ProfileAgreementsSharedTestPage($this->createMock(PageAgentInterface::class))->profilePayload('tab');
            self::assertNotNull($sharedPayload);
            self::assertSame(
                LegalStanding::COVERED->value,
                $sharedPayload->data[LegalAgreementsProjector::SECTION]['documents'][0]['standing'],
            );
            self::assertNull($sharedPayload->data[LegalAgreementsProjector::TEXTS_SECTION]['documents'][0]['held']);
        } finally {
            Hilos::$browser = $previousBrowser;
            Hilos::$db = $previousDb;
            Hilos::initBrowser();
            Hilos::resetBrowser();
        }
    }

    /** History pairs one complete owner read per answer with the ordered catalog and keeps the shared collection path. */
    public function testProfileAgreementsHistoryReadsOwnerAcceptancesOnceAndKeepsSharedFallback(): void
    {
        $previousBrowser = Hilos::$browser;
        $previousApp = Hilos::appClass();
        $previousDb = Hilos::$db;
        try {
            $browser = $this->createMock(BrowserContext::class);
            $browser->method('resolveActionUserId')->with('tab')->willReturn(41);
            ProfileAgreementsHistoryTestHilos::initBrowser($browser);
            Hilos::$db = null;

            $acceptances = [];
            foreach ([
                [LegalDocument::TERMS, 'first', 1_767_312_000_000],
                [LegalDocument::PRIVACY, 'first', 1_767_398_400_000],
                [LegalDocument::TERMS, 'second', 1_770_076_800_000],
                [LegalDocument::TERMS, 'undeclared', 1_770_163_200_000],
            ] as $id => [$document, $revisionId, $acceptedAt]) {
                $entity = new EntityLegalAcceptance();
                $entity->id = $id + 1;
                $entity->user_id = 41;
                $entity->document = $document->value;
                $entity->revision_id = $revisionId;
                $entity->accepted_at = $acceptedAt;
                $acceptances[] = new LegalAcceptance(ObjectLegalAcceptance::fromEntity($entity));
            }

            $catalog = ProfileAgreementsHistoryTestCatalog::revisions();
            [$firstTerms, $secondTerms, $currentTerms] = array_map(LegalWire::revision(...), $catalog['terms']);
            $currentPrivacy = LegalWire::revision($catalog['privacy'][0]);
            $expectedRevisions = ['documents' => [
                ['document' => 'terms', 'revisions' => [
                    [...$firstTerms, 'origin' => 'first', 'previousSetVersion' => null],
                    [...$secondTerms, 'origin' => 'project', 'previousSetVersion' => 1],
                    [...$currentTerms, 'origin' => 'project', 'previousSetVersion' => 1],
                ]],
                ['document' => 'privacy', 'revisions' => [
                    [...$currentPrivacy, 'origin' => 'first', 'previousSetVersion' => null],
                ]],
            ]];
            $expected = [
                'legalAgreements' => ['documents' => [
                    [
                        'document' => 'terms',
                        'current' => $currentTerms,
                        'held' => $secondTerms,
                        'acceptedAt' => 1_770_076_800_000,
                        'accepted' => [
                            ['revisionId' => 'first', 'acceptedAt' => 1_767_312_000_000],
                            ['revisionId' => 'second', 'acceptedAt' => 1_770_076_800_000],
                        ],
                        'standing' => 'covered',
                        'deadline' => null,
                    ],
                    [
                        'document' => 'privacy',
                        'current' => $currentPrivacy,
                        'held' => $currentPrivacy,
                        'acceptedAt' => 1_767_398_400_000,
                        'accepted' => [['revisionId' => 'first', 'acceptedAt' => 1_767_398_400_000]],
                        'standing' => 'covered',
                        'deadline' => null,
                    ],
                ]],
                'legalRevisions' => $expectedRevisions,
            ];

            $owner = new ProfileAgreementsTestUserAgent('41', $acceptances);
            $page = new ProfileAgreementsHistoryTestPage($owner);
            self::assertSame($expected, $page->profilePayload('tab')?->data);
            self::assertSame([41], $owner->askedUsers);
            self::assertSame($expected, $page->profilePayload('tab')?->data);
            self::assertSame([41, 41], $owner->askedUsers);

            $emptyOwner = new ProfileAgreementsTestUserAgent('41', []);
            $emptyPayload = new ProfileAgreementsHistoryTestPage($emptyOwner)->profilePayload('tab');
            self::assertNotNull($emptyPayload);
            self::assertSame([41], $emptyOwner->askedUsers);
            self::assertSame($expectedRevisions, $emptyPayload->data['legalRevisions']);
            self::assertSame([[], []], array_column($emptyPayload->data['legalAgreements']['documents'], 'accepted'));
            self::assertSame([null, null], array_column($emptyPayload->data['legalAgreements']['documents'], 'held'));

            $refusal = new ValidationException('Merged account');
            $refusingOwner = new ProfileAgreementsTestUserAgent('41', [], $refusal);
            try {
                new ProfileAgreementsHistoryTestPage($refusingOwner)->profilePayload('tab');
                self::fail('Owner refusal must propagate without DB fallback');
            } catch (ValidationException $failure) {
                self::assertSame($refusal, $failure);
            }
            self::assertSame([41], $refusingOwner->askedUsers);

            Hilos::initBrowser($browser);
            self::assertSame([
                'legalAgreements' => ['documents' => []],
                'legalRevisions' => ['documents' => []],
            ], $page->profilePayload('tab')?->data);
            self::assertSame([41, 41, 41], $owner->askedUsers);

            $collection = $this->createPartialMock(LegalAcceptances::class, ['ofUser']);
            $set = $collection::initEmpty();
            foreach ($acceptances as $acceptance) {
                $set->add($acceptance);
            }
            $collection->expects(self::once())->method('ofUser')->with(41)->willReturn($set);
            $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
            $db->method('__get')->with(HilosDbContext::legalAcceptances)->willReturn($collection);
            Hilos::$db = $db;
            ProfileAgreementsHistoryTestHilos::initBrowser($browser);

            $sharedPage = new ProfileAgreementsHistoryTestPage($this->createMock(PageAgentInterface::class));
            self::assertSame($expected, $sharedPage->profilePayload('tab')?->data);
        } finally {
            Hilos::$db = $previousDb;
            $previousApp::initBrowser($previousBrowser);
            if ($previousBrowser === null) {
                Hilos::resetBrowser();
            }
        }
    }
}

/** A person's agent with nothing of a project in it. */
final class ProfileSectionTestUserAgent extends AbstractUserAgent
{
}

/** A section served by the agent of the person behind the connection, recording which of its hooks ran. */
final class ProfileSectionMovedTestPage extends AbstractHilosProfileSectionPage
{
    public bool $bodyCalled = false;
    public bool $afterCalled = false;

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters
     * @return ?PagePayload Nothing of its own; the call is recorded
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $this->bodyCalled = true;

        return null;
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters
     */
    protected function onProfileSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->afterCalled = true;
    }
}

final class ProfileSectionGuestTestPage extends AbstractHilosProfileSectionPage
{
    public bool $bodyCalled = false;
    public bool $afterCalled = false;

    /** @return ?PagePayload Common wrapper's guest result */
    public function snapshot(): ?PagePayload
    {
        return $this->buildPagePayload('guest', new PageRouteParams([]));
    }

    /** Runs the common after-response wrapper for a guest. */
    public function afterResponse(): void
    {
        $this->onSubscribeAfterResponse('guest', new PageRouteParams([]));
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters
     * @return ?PagePayload Deliberately personal project body
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $this->bodyCalled = true;

        return new PagePayload(data: ['personal' => 'must stay private']);
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Route parameters
     */
    protected function onProfileSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->afterCalled = true;
    }
}

/** Exposes the notification card projection without reading personal preferences. */
final class ProfileNotificationsTestPage extends AbstractHilosProfileNotificationsPage
{
    /**
     * @param array<string, mixed> $data Notification data
     * @param TranslationReader $reader Texts for this response
     * @return array<string, mixed> Notification data after translating the card
     */
    public function cards(array $data, TranslationReader $reader): array
    {
        return $this->translatedPageCards($data, $reader);
    }
}

/** Stubbed personal owner exposing deterministic legal acceptances without DB access. */
final class ProfileAgreementsTestUserAgent extends AbstractUserAgent
{
    /** @var list<int> User ids passed to profileLegalAcceptances() */
    public array $askedUsers = [];

    /**
     * @param string $agentIndex Person id
     * @param list<LegalAcceptance> $acceptances Acceptances returned for this person
     * @param ?ValidationException $refusal Admission refusal to throw instead of returning acceptances
     */
    public function __construct(
        string $agentIndex,
        private readonly array $acceptances,
        private readonly ?ValidationException $refusal = null,
    ) {
        parent::__construct($agentIndex);
    }

    /**
     * @param int $userId Person whose legal acceptances are requested
     * @return ?list<LegalAcceptance> Acceptances for this agent's person, or null for another
     */
    public function profileLegalAcceptances(int $userId): ?array
    {
        $this->askedUsers[] = $userId;
        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        return $this->acceptances;
    }
}

/** Agreements section routed to the person's own agent, exposing buildProfilePagePayload(). */
final class ProfileAgreementsMovedTestPage extends AbstractHilosProfileAgreementsPage
{
    /**
     * @param string $acceptKey Subscribing connection
     * @return ?PagePayload Agreements sections
     */
    public function profilePayload(string $acceptKey): ?PagePayload
    {
        return $this->buildProfilePagePayload($acceptKey, new PageRouteParams([]));
    }
}

/** Agreements section staying on a shared agent, exposing buildProfilePagePayload(). */
final class ProfileAgreementsSharedTestPage extends AbstractHilosProfileAgreementsPage
{
    public const array SUBSCRIPTION_AGENT_INDEX = [];

    /**
     * @param string $acceptKey Subscribing connection
     * @return ?PagePayload Agreements sections
     */
    public function profilePayload(string $acceptKey): ?PagePayload
    {
        return $this->buildProfilePagePayload($acceptKey, new PageRouteParams([]));
    }
}

/** Minimal one-revision catalog for agreements page unit tests. */
final class ProfileAgreementsPageTestCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Single Terms declaration */
    public static function revisions(): array
    {
        return [LegalDocument::TERMS->value => [
            new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
        ]];
    }
}

/** Binds the agreements page test catalog. */
abstract class ProfileAgreementsPageTestHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = ProfileAgreementsPageTestCatalog::class;
}

/** Exposes the legal sections independently of the common profile payload. */
final class ProfileAgreementsHistoryTestPage extends AbstractHilosProfileAgreementsHistoryPage
{
    public const array SUBSCRIPTION_AGENT_INDEX = [];

    /**
     * @param string $acceptKey Subscribing connection
     * @return ?PagePayload Legal history sections
     */
    public function profilePayload(string $acceptKey): ?PagePayload
    {
        return $this->buildProfilePagePayload($acceptKey, new PageRouteParams([]));
    }
}

/** History section routed to the person's own agent. */
final class ProfileAgreementsHistoryMovedTestPage extends AbstractHilosProfileAgreementsHistoryPage
{
}

/** Terms and Privacy share a revision id, and current Terms can differ from the accepted revision. */
final class ProfileAgreementsHistoryTestCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Declared revisions in catalog order */
    public static function revisions(): array
    {
        return [
            LegalDocument::TERMS->value => [
                new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::TERMS, 'second', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2026-02-01', []),
                new LegalRevision(LegalDocument::TERMS, 'third', '2026-03-01', 1, LegalSignificance::EDITORIAL, '2026-03-01', []),
            ],
            LegalDocument::PRIVACY->value => [
                new LegalRevision(LegalDocument::PRIVACY, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            ],
        ];
    }
}

/** Binds the revision-history test catalog. */
abstract class ProfileAgreementsHistoryTestHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = ProfileAgreementsHistoryTestCatalog::class;
}
