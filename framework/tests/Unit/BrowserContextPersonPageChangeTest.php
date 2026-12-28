<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\View\Collection\Identities;
use Hilos\Database\View\Item\Identity;
use Hilos\Hilos;
use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;
use Hilos\Pages\AbstractHilosProfileAgreementsPage;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Users\Agent\UserProfileMemory;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HilosConnectionsViewTest.php';

/** Committed facts of a person re-send the open profile sections that person's own agent serves, and nobody else's. */
final class BrowserContextPersonPageChangeTest extends TestCase
{
    private const int PERSON = 41;
    private const int OTHER_PERSON = 42;

    protected function tearDown(): void
    {
        RtStaleness::reset();
        Hilos::$db = null;
        Hilos::$rt = null;
        Hilos::$sr = null;
        Hilos::resetBrowser();

        parent::tearDown();
    }

    public function testAFactReachesOnlyItsPersonsOwnSectionAndOncePerPass(): void
    {
        $context = $this->mount(new PersonPageTestBrowserContext());
        $agreements = HilosPageConstants::HILOS_PROFILE_AGREEMENTS;
        $this->open('own', self::PERSON, $agreements, self::PERSON);
        $this->open('other', self::OTHER_PERSON, $agreements, self::OTHER_PERSON);
        $this->open('signed-in-anew', self::PERSON, $agreements, self::OTHER_PERSON);
        $this->open('stale', self::PERSON, $agreements, self::PERSON);
        RtStaleness::mark(PersonPageTestRtContext::connections, ['stale'], 1.0);
        $this->open('shared', self::PERSON, HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY, null);
        $this->open('another-section', self::PERSON, HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS, self::PERSON);

        self::assertSame(['own'], $this->answeredBy($context, $this->acceptance('1', self::PERSON), $this->acceptance('2', self::PERSON)));
        self::assertSame([], $this->answeredBy($context, $this->acceptance('3', 43)));
        // A cleared collection and a fact that names nobody leave each person's own section to be checked again.
        self::assertSame(['own', 'other'], $this->answeredBy($context, SourceChange::dbCleared(HilosDbContext::legalAcceptances)));
        self::assertSame(['own', 'other'], $this->answeredBy($context, SourceChange::dbDeleted(HilosDbContext::legalAcceptances, '4')));
    }

    public function testAProjectHookThatSkipsItsParentKeepsTheProfileUpdates(): void
    {
        $context = $this->mount(new PersonPageProjectHookBrowserContext());
        $this->open('profile', self::PERSON, HilosPageConstants::HILOS_PROFILE_AGREEMENTS, self::PERSON);
        $this->open('project', self::PERSON, PersonPageProjectHookBrowserContext::PROJECT_PAGE, null);

        self::assertSame(['profile'], $this->answeredBy($context, $this->acceptance('1', self::PERSON)));
        self::assertSame(['project'], $this->answeredBy($context, SourceChange::dbCreated(
            PersonPageProjectHookBrowserContext::PROJECT_COLLECTION,
            '1',
            [],
        )));
    }

    public function testAnAddressUpdateWithoutItsOwnerFindsThemByTheRowKey(): void
    {
        $entity = new EntityIdentity();
        $entity->id = 7;
        $entity->user_id = self::PERSON;
        $identities = $this->createPartialMock(Identities::class, ['offsetExists', 'offsetGet']);
        $identities->method('offsetExists')->willReturnCallback(static fn (int $id): bool => $id === $entity->id);
        $identities->method('offsetGet')->with($entity->id)->willReturn(new Identity(ObjectIdentity::fromEntity($entity)));
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->with(HilosDbContext::identities)->willReturn($identities);
        $context = $this->mount(new PersonPageTestBrowserContext());
        Hilos::$db = $db;
        $notifications = HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS;
        $this->open('own', self::PERSON, $notifications, self::PERSON);
        $this->open('other', self::OTHER_PERSON, $notifications, self::OTHER_PERSON);

        self::assertSame(['own'], $this->answeredBy($context, $this->verification('7')));
        // A row that is gone names nobody, so both people's sections are checked again.
        self::assertSame(['own', 'other'], $this->answeredBy($context, $this->verification('8')));
    }

    /**
     * @param BrowserContext $context Context under test
     * @return BrowserContext The same context over a fresh router and an empty connection roster
     */
    private function mount(BrowserContext $context): BrowserContext
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new PersonPageTestRtContext();
        Hilos::$rt->configure();
        $context->bindHilosFacade(PersonPageTestHilos::class);
        Hilos::$browser = $context;

        return $context;
    }

    /**
     * @param string $acceptKey Subscribing connection
     * @param int $userId Person its connection row names
     * @param string $page Open page
     * @param ?int $servingPerson Person whose own agent serves the subscription, or null at a shared agent
     */
    private function open(string $acceptKey, int $userId, string $page, ?int $servingPerson): void
    {
        Hilos::$rt->sessionConnectionsSource()->add(SessionViewConnection::create($acceptKey, $userId));
        Hilos::$sr->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($acceptKey, $page));
        Hilos::$sr->bindPageAgent(
            $acceptKey,
            $page,
            $servingPerson === null ? HilosAgentType::HILOS_INDEX : HilosAgentType::HILOS_USER,
            $servingPerson === null ? null : (string)$servingPerson,
        );
    }

    /**
     * @param BrowserContext $context Context under test
     * @param SourceChange ...$facts Facts of one pass
     * @return list<string> Connections given a whole answer in that pass, in order
     */
    private function answeredBy(BrowserContext $context, SourceChange ...$facts): array
    {
        $answered = [];
        $resender = $this->createMock(PageResender::class);
        $resender->method('resendPage')->willReturnCallback(
            static function (string $page, string $acceptKey) use (&$answered): PageResendOutcome {
                $answered[] = $acceptKey;

                return PageResendOutcome::Answered;
            },
        );
        $context->bindPageResender($resender);
        foreach ($facts as $fact) {
            $context->record($fact);
        }
        self::assertSame([], $context->flushToSignalRouter());

        return $answered;
    }

    /**
     * @param string $id Accepted row
     * @param int $userId Person who accepted
     * @return SourceChange Fact of the new acceptance
     */
    private function acceptance(string $id, int $userId): SourceChange
    {
        return SourceChange::dbCreated(HilosDbContext::legalAcceptances, $id, [UserProfileMemory::PERSON_COLUMN => $userId]);
    }

    /**
     * @param string $id Confirmed address row
     * @return SourceChange Fact that carries the changed column alone, without the row's owner
     */
    private function verification(string $id): SourceChange
    {
        return SourceChange::dbUpdated(
            HilosDbContext::identities,
            $id,
            [EntityIdentity::verified => true],
            previous: [EntityIdentity::verified => false],
        );
    }
}

/** Serves two sections from the person's own agent and one from a shared agent. */
abstract class PersonPageTestHilos extends Hilos
{
    public const array PAGES = [
        PersonPageTestAgreementsPage::PAGE => PersonPageTestAgreementsPage::class,
        PersonPageTestNotificationsPage::PAGE => PersonPageTestNotificationsPage::class,
        PersonPageTestSharedHistoryPage::PAGE => PersonPageTestSharedHistoryPage::class,
    ];
}

final class PersonPageTestAgreementsPage extends AbstractHilosProfileAgreementsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;
    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}

final class PersonPageTestNotificationsPage extends AbstractHilosProfileNotificationsPage
{
    /** Keeps the account standing, which the access gate would read from the database, out of these cases. */
    public const bool OPEN_WHILE_FROZEN = true;

    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;
    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;
}

final class PersonPageTestSharedHistoryPage extends AbstractHilosProfileAgreementsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

/** Resolves the person behind a connection from its runtime row and overrides no fan-out hook. */
class PersonPageTestBrowserContext extends BrowserContext
{
    /**
     * @param string $acceptKey Subscribing connection
     * @return ConnectionIdentity Person its runtime row names
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved((Hilos::$rt?->sessionConnectionsRegistry()[$acceptKey] ?? null)?->userId);
    }
}

/** A project whose own fan-out hook answers for its page alone and never calls its parent. */
final class PersonPageProjectHookBrowserContext extends PersonPageTestBrowserContext
{
    public const string PROJECT_PAGE = 'person_page_project';
    public const string PROJECT_COLLECTION = 'personPageProjectRows';

    /**
     * @param string $page Subscribed page
     * @param string $acceptKey Subscribing connection
     * @param SourceChange $change Grouped source fact
     * @return bool Whether the project's own page needs a new answer
     */
    protected function observesOwnPageChange(string $page, string $acceptKey, SourceChange $change): bool
    {
        return $page === self::PROJECT_PAGE && $change->sourceKey === self::PROJECT_COLLECTION;
    }
}

/** Session-stage connections behind the subscriptions. */
final class PersonPageTestRtContext extends RtContext
{
    public const string connections = 'personPageConnections';

    /** Mounts the connection rows and their view. */
    public function configure(): void
    {
        $this->_stateCollections[self::connections] = SessionViewStates::init();
        $this->setRepresent(self::connections, SessionViewConnections::class);
    }
}
