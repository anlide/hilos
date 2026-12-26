<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Profile;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageConflictException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\LegalAcceptance as EntityLegalAcceptance;
use Hilos\Database\Object\Item\LegalAcceptance as ObjectLegalAcceptance;
use Hilos\Database\View\Collection\LegalAcceptances;
use Hilos\Database\View\Item\LegalAcceptance;
use Hilos\Hilos;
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
use Hilos\Users\Agent\AbstractUserAgent;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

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

    /** The base offers the address of the person's agent and moves nobody to it: its own route stays empty. */
    public function testTheAddressOfThePersonsAgentIsOfferedAndNotTakenByTheBase(): void
    {
        self::assertSame(HilosAgentType::HILOS_USER, AbstractHilosProfileSectionPage::PERSON_SUBSCRIPTION_AGENT_TYPE);
        self::assertSame(
            [
                PageAgentIndexKey::SOURCE => PageAgentIndexSource::SESSION_USER,
                PageAgentIndexKey::FALLBACK_AGENT_TYPE => HilosAgentType::HILOS_USERS_LIBRARY,
            ],
            AbstractHilosProfileSectionPage::PERSON_SUBSCRIPTION_AGENT_INDEX,
        );
        self::assertSame('', AbstractHilosProfileSectionPage::SUBSCRIPTION_AGENT_TYPE);
        self::assertSame([], AbstractHilosProfileSectionPage::SUBSCRIPTION_AGENT_INDEX);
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
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;
    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;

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
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;
    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;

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
    /**
     * @param string $acceptKey Subscribing connection
     * @return ?PagePayload Legal history sections
     */
    public function profilePayload(string $acceptKey): ?PagePayload
    {
        return $this->buildProfilePagePayload($acceptKey, new PageRouteParams([]));
    }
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
