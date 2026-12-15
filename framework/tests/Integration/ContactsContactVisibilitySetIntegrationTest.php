<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsContactVisibilitySetSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactsContactVisibilitySetActionDTO;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\MaintenanceActionWireProof;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;

/** Tracked visibility writes through the Contacts page, worker and owning library against MySQL. */
final class ContactsContactVisibilitySetIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ACCEPT = 'contacts-visibility-admin';
    private const string RT_OWNER = 'contacts-visibility-rt-owner';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousApp = Hilos::class;
    /** @var array<string, mixed> */
    private array $previousBus = [];
    /** @var array<string, mixed> */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactsContactVisibilitySetWorker $worker;
    private PageSignalRouter $gatekeeper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousDb = Hilos::$db;
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousSettings = Hilos::$setting;
        $this->previousBrowser = Hilos::$browser;
        foreach (['mirrors', 'reactions', 'provenance'] as $property) {
            $this->previousBus[$property] = new ReflectionProperty(SourceChangeBus::class, $property)->getValue();
        }
        foreach (['standings', 'lapsedUserIds', 'epoch'] as $property) {
            $this->previousStanding[$property] = new ReflectionProperty(AccountStandingResolver::class, $property)->getValue();
        }
        new ReflectionProperty(AccountStandingResolver::class, 'standings')->setValue(null, []);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsContactVisibilitySetHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        Hilos::$setting = null;

        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }

        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1)");
        Database::sqlRun(
            "INSERT INTO hilos_contact_block (id, title, description, position) VALUES "
            . "(1, 'General', 'Main desk', 1), (2, 'Project', NULL, 2)",
        );
        Database::sqlRun(
            'INSERT INTO hilos_contact (id, block_id, type, label, value, position, visible) VALUES '
            . '(1, 1, ?, ?, ?, 1, 1), (2, 1, ?, ?, ?, 2, 1), (3, 1, ?, ?, ?, 3, 0), (4, 2, ?, NULL, ?, 1, 1)',
            [
                ContactType::EMAIL->value, 'Support', 'support@example.com',
                ContactType::PHONE->value, 'Desk', '+15551234567',
                ContactType::TELEGRAM->value, 'Private', '@hilos_private',
                ContactType::GITHUB->value, 'hilos-dev/hilos',
            ],
        );

        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactsContactVisibilitySetDbContext();
        Hilos::$db->configure();

        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::RT_OWNER);
        Hilos::$rt = new ContactsContactVisibilitySetRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        ContactsContactVisibilitySetHilos::initBrowser(new IdentityTestBrowser(7, true));

        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsContactVisibilitySetWorker($this->owner);
        $this->gatekeeper = ContactsContactVisibilitySetWorker::pageRouter(new ContactsContactVisibilitySetGatekeeperAgent());
    }

    protected function tearDown(): void
    {
        try {
            Database::handlerEnd();
            foreach (array_reverse(self::TABLES) as $table) {
                $this->stub($table, true);
            }
        } finally {
            if (isset($this->owner)) {
                TruthSourceRegistry::unregisterAgent($this->owner->getId());
                SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->owner->getId()));
            }
            RtTruthSourceRegistry::unregisterAgent(self::RT_OWNER);
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousStanding as $property => $value) {
                new ReflectionProperty(AccountStandingResolver::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$sr = $this->previousRouter;
            Hilos::$setting = $this->previousSettings;
            $this->previousApp::initBrowser($this->previousBrowser);
            if ($this->previousBrowser === null) {
                Hilos::resetBrowser();
            }
            parent::tearDown();
        }
    }

    public function testHidingAndShowingOnlyChangesTheTargetsVisibility(): void
    {
        $before = $this->rows();
        $expectedHidden = $before;
        $expectedHidden[0]['visible'] = '0';

        $this->requestVisibility(1, false, 'hide-contact');
        self::assertSame($expectedHidden, $this->rows());

        $this->requestVisibility(1, true, 'show-contact');
        self::assertSame($before, $this->rows());
    }

    public function testRepeatingTheCurrentVisibilityAcknowledgesWithoutAnUpdate(): void
    {
        $updatesBeforeHide = $this->updateCount();
        $this->requestVisibility(1, false, 'first-hide');
        $hidden = $this->rows();
        $updatesAfterHide = $this->updateCount();
        self::assertSame($updatesBeforeHide + 1, $updatesAfterHide);

        $this->requestVisibility(1, false, 'repeat-hide');
        self::assertSame($updatesAfterHide, $this->updateCount());
        self::assertSame($hidden, $this->rows());
    }

    public function testTheFormerIdIsRefusedEvenWhenTheContactWasRecreated(): void
    {
        $replacementId = ExecutionContext::run(new ExecutionFrame(agentId: $this->owner->getId()), static function (): int {
            Hilos::$db->contacts[4]->actions->delete();

            return Hilos::$db->contacts->actions->create(2, ContactType::GITHUB, 'hilos-dev/hilos', null, visible: true)->id;
        });
        do {
            $frame = Hilos::$sr->getNextQueuedSignal();
        } while ($frame?->data instanceof DbSyncSignalDataInterface);
        self::assertNull($frame);
        self::assertNotSame(4, $replacementId);

        $before = $this->rows();
        $updates = $this->updateCount();
        $this->requestVisibility(4, false, 'stale-contact', 'This contact no longer exists.');
        self::assertSame($updates, $this->updateCount());
        self::assertSame($before, $this->rows());

        $this->requestVisibility($replacementId, false, 'hide-replacement');
        self::assertFalse(Hilos::$db->contacts[$replacementId]->visible);
    }

    public function testWireContractSampleMatchesTheTrackedActionPipeline(): void
    {
        $factory = new HilosPageFactory(new ContactsContactVisibilitySetGatekeeperAgent(), ContactsContactVisibilitySetHilos::class);

        WireContract::read('action/hilos_contacts_contact_visibility_set.json')->prove([
            'request' => static fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                $case,
                $factory,
                self::ACCEPT,
                HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET,
                HilosContactsContactVisibilitySetActionDTO::class,
                ['id' => 1, 'visible' => false],
            ),
            'reply' => fn (WireContractCase $case) => $case->assertSent(WireContractServer::frame(
                $this->requestVisibility(1, false, MaintenanceActionWireProof::REQUEST_ID),
            )),
            'refused' => fn (WireContractCase $case) => $case->assertSent(WireContractServer::frame(
                $this->requestVisibility(999999, false, MaintenanceActionWireProof::REQUEST_ID, 'This contact no longer exists.'),
            )),
        ]);
    }

    /**
     * @param int $id Saved contact id targeted by the browser
     * @param bool $visible Requested visibility
     * @param string $requestId Client correlation
     * @param ?string $reason Expected refusal sentence, null for a quiet success
     * @return SignalDTO Addressed browser acknowledgement
     */
    private function requestVisibility(int $id, bool $visible, string $requestId, ?string $reason = null): SignalDTO
    {
        $action = HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET;
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO(self::ACCEPT, $action, ['id' => $id, 'visible' => $visible], $requestId),
                SignalSource::WEBSOCKET,
            ),
        );
        $forwarded = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($forwarded);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The gatekeeper waits for the writer before acknowledging');
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET, $forwarded->signalName->getName());
        $ask = SignalDTO::fromArray($forwarded->toArray());
        self::assertInstanceOf(AgentSignalData::class, $ask->data);
        self::assertInstanceOf(ContactsContactVisibilitySetSignalData::class, $ask->data->data);
        self::assertSame([
            'id' => $id,
            'visible' => $visible,
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => self::ACCEPT,
            'requestId' => $requestId,
            'action' => $action,
            'successMessage' => null,
        ], $ask->data->data->toArray());
        $destinations = Hilos::$sr->getDestinations($ask);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $destinations[0]->agentType);

        $this->worker->deliver($ask, $this->owner->getId());
        do {
            $answer = Hilos::$sr->getNextQueuedSignal();
        } while ($answer?->data instanceof DbSyncSignalDataInterface);
        self::assertNotNull($answer);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'Only the gatekeeper answers the browser');
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE, $answer->signalName->getName());
        $done = SignalDTO::fromArray($answer->toArray());
        self::assertInstanceOf(AgentSignalData::class, $done->data);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $done->data->data);
        self::assertSame(self::ACCEPT, $done->data->data->acceptKey);
        self::assertSame($requestId, $done->data->data->requestId);
        self::assertSame($action, $done->data->data->action);
        self::assertSame($reason, $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);
        self::assertNull($done->data->data->successMessage);
        self::assertNull($done->data->data->reply);

        $this->worker->deliver($done, HilosAgentType::HILOS_INDEX);
        $ack = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($ack);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertInstanceOf(WebSocketSignalData::class, $ack->data);
        self::assertSame(self::ACCEPT, $ack->data->targetAcceptKey);
        if ($reason === null) {
            self::assertSame(SignalConstants::ACTION_SUCCESS, $ack->signalName->getName());
            self::assertInstanceOf(PageActionSuccessSignalData::class, $ack->data->data);
            self::assertNull($ack->data->data->message);
            self::assertNull($ack->data->data->reply);
        } else {
            self::assertSame(SignalConstants::ACTION_ERROR, $ack->signalName->getName());
            self::assertInstanceOf(PageActionErrorSignalData::class, $ack->data->data);
            self::assertSame($reason, $ack->data->data->reason);
            self::assertNull($ack->data->data->errorType);
            self::assertNull($ack->data->data->errorDetail);
        }
        self::assertSame($action, $ack->data->data->action);
        self::assertSame($requestId, $ack->data->data->requestId);

        return $ack;
    }

    /** @return list<array<string, ?string>> Committed contacts in display order */
    private function rows(): array
    {
        return Database::sql(
            'SELECT id, block_id, type, label, value, position, visible FROM hilos_contact ORDER BY block_id, position, id',
        )->rows();
    }

    /** @return int UPDATE statements executed on this test's DB connection */
    private function updateCount(): int
    {
        return (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_update'")->rows()[0]['Value'];
    }

    private function stub(string $table, bool $down): void
    {
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        $path = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
        Database::sqlRun((string) file_get_contents($path));
    }
}

abstract class ContactsContactVisibilitySetHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsContactVisibilitySetGatekeeperAgent::class],
    ];
    public const array PAGES = [ContactsContactVisibilitySetPage::PAGE => ContactsContactVisibilitySetPage::class];
    protected const array FEATURES = [HilosFeature::CONTACTS];
}

final class ContactsContactVisibilitySetDbContext extends HilosDbContext
{
}

final class ContactsContactVisibilitySetRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class ContactsContactVisibilitySetPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsContactVisibilitySetGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

final class ContactsContactVisibilitySetWorker extends WorkerManager
{
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    public function deliver(SignalDTO $frame, string $agentId): void
    {
        $dispatch = Closure::bind(static function (self $worker, string $agentId, SignalDTO $frame): void {
            $worker->handleAgentMessage(new DaemonAgentMessageDTO($agentId, $frame));
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId), fn () => $dispatch($this, $agentId, $frame));
    }

    public static function pageRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(
            new HilosPageFactory($agent, ContactsContactVisibilitySetHilos::class),
            new ActionRouteConfig(ContactsContactVisibilitySetHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsContactVisibilitySetHilos::getPageSignalRoutes()),
        );
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsContactVisibilitySetRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsContactVisibilitySetAgentManager();
        $agent = new ContactsContactVisibilitySetGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactsContactVisibilitySetAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactsContactVisibilitySetRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return ContactsContactVisibilitySetHilos::class;
    }
}
