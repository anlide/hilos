<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Integrations;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\SecretPayloadMask;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Cluster\ClusterContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalogConstants;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoReplyDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\TestCase;

final class HilosIntegrationsSecretsPageTest extends TestCase
{
    private ?HilosDbContext $previousDb;
    private ?EnvAccessor $previousEnv;
    private ?ClusterContext $previousCluster;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousFacade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousFacade = Hilos::appClass();
        Hilos::$db = null;
        Hilos::$env = null;
        Hilos::$cluster = null;
        Hilos::$sr = new ServiceKeysTestRouter();
        ServiceKeysPageTestHilos::initBrowser(new ServiceKeysTestBrowser(false));
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$sr = $this->previousRouter;
        $this->previousFacade::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testPageDeclaresRouteAdminAccessSubscriptionAndProviderReads(): void
    {
        self::assertSame('hilos_integrations_secrets', ServiceKeysTestPage::PAGE);
        self::assertSame(PageReach::ROUTE, ServiceKeysTestPage::REACH);
        self::assertSame(PageAccessLevel::ADMIN, ServiceKeysTestPage::ACCESS_LEVEL);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS_SECRETS,
        ], ServiceKeysTestPage::BROWSER);
        self::assertSame([HilosDbContext::oauthProviders, HilosDbContext::llmProviderKeys], ServiceKeysTestPage::READS_DB);
        self::assertSame([
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET => HilosIntegrationsServiceKeySetActionDTO::class,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO => HilosIntegrationsServiceKeyResetInfoActionDTO::class,
            HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET => HilosIntegrationsServiceKeyResetActionDTO::class,
        ], ServiceKeysTestPage::ACTIONS);
        self::assertSame([HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO], ServiceKeysTestPage::READING_ACTIONS);
    }

    public function testSetActionKeepsTheValueInTheInboundPayloadOnly(): void
    {
        $payload = ['code' => 'example-key', 'value' => ' example-value '];
        $dto = HilosIntegrationsServiceKeySetActionDTO::fromArray([SignalPayloadConstants::FIELD_DATA => $payload]);

        self::assertSame('integrations_service_key_set', $dto->getAction());
        self::assertSame(' example-value ', $dto->value);
        self::assertSame(['code' => 'example-key'], $dto->toArray());
        self::assertSame(
            ['code' => 'example-key', 'value' => SecretPayloadMask::MASK],
            SecretPayloadMask::apply($payload, HilosIntegrationsServiceKeySetActionDTO::SECRET_FIELDS),
        );
    }

    public function testResetRequestsReadOnlyTheirNamedFieldsAndRequireTheConfirmationFlag(): void
    {
        $request = ['code' => 'example-key', 'expectedAfterSource' => 'env', 'warningShown' => false];
        $preview = HilosIntegrationsServiceKeyResetInfoActionDTO::fromArray([SignalPayloadConstants::FIELD_DATA => $request]);
        $reset = HilosIntegrationsServiceKeyResetActionDTO::fromArray($request + ['note' => 'a fixture note']);

        self::assertSame('integrations_service_key_reset_info', $preview->getAction());
        self::assertSame(['code' => 'example-key'], $preview->toArray());
        self::assertSame('integrations_service_key_reset', $reset->getAction());
        self::assertSame(ServiceKeySource::ENV, $reset->expectedAfterSource);
        self::assertSame($request, $reset->toArray());

        unset($request['warningShown']);
        $this->expectException(InvalidFormatException::class);
        HilosIntegrationsServiceKeyResetActionDTO::fromArray($request);
    }

    public function testResetReplyPreservesTheAlternativeShapesAndRequiresTheNullableWarning(): void
    {
        $replies = [
            ['source' => 'here', 'afterSource' => 'env', 'warning' => null],
            ['source' => 'here', 'afterSource' => 'none', 'warning' => 'Sign-in will stop.'],
            ['source' => 'env', 'reason' => 'From the environment.'],
            ['source' => 'none', 'reason' => 'No configured value.'],
        ];
        foreach ($replies as $reply) {
            $dto = HilosIntegrationsServiceKeyResetInfoReplyDTO::fromArray($reply + ['note' => 'a fixture note']);
            self::assertSame($reply, $dto->toArray());
            self::assertSame($reply, HilosIntegrationsServiceKeyResetInfoReplyDTO::fromArray($dto->toArray())->toArray());
        }

        $this->expectException(InvalidFormatException::class);
        HilosIntegrationsServiceKeyResetInfoReplyDTO::fromArray(['source' => 'here', 'afterSource' => 'env']);
    }

    public function testPageAnswerHasItsIdentitySharedIntegrationsHeadAndOrderedSectionOptions(): void
    {
        $response = $this->subscribe();
        $data = $response->payload->data;

        self::assertSame('hilos_integrations_secrets', $response->pageKey);
        self::assertSame('Service keys', $data[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame('Keys the project holds for outside services.', $data[PageCatalogConstants::WIRE_PAGE_LEAD]);
        self::assertSame(HilosPageConstants::HILOS_INTEGRATIONS, $data[PageCatalogConstants::WIRE_PAGE_HEAD_OWNER]['page']);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_INTEGRATIONS, 'label' => 'Integrations'],
        ], $data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_INTEGRATIONS, 'label' => 'Overview'],
            ['page' => 'hilos_integrations_secrets', 'label' => 'Service keys'],
        ], $data[PageCatalogConstants::WIRE_PAGE_TABS]);

        self::assertSame(['sections' => [
            ['value' => HilosPageConstants::HILOS_SETTINGS, 'label' => 'Settings'],
            ['value' => ServiceKeysPageTestCatalog::SECTION, 'label' => 'Project mail'],
            ['value' => HilosPageConstants::HILOS_BACKUP, 'label' => 'Backups'],
            ['value' => 'none', 'label' => 'Outside sections'],
        ]], $data['integrationsServiceKeys']);
    }

    public function testOutsideSectionsIsOmittedWhenAllRowsHaveASection(): void
    {
        LinkedServiceKeysPageTestHilos::initBrowser(new ServiceKeysTestBrowser(false));

        self::assertSame(['sections' => [
            ['value' => HilosPageConstants::HILOS_SETTINGS, 'label' => 'Settings'],
            ['value' => ServiceKeysPageTestCatalog::SECTION, 'label' => 'Project mail'],
            ['value' => HilosPageConstants::HILOS_BACKUP, 'label' => 'Backups'],
        ]], $this->subscribe()->payload->data['integrationsServiceKeys']);
    }

    public function testViewerReceivesTheSameSectionOptions(): void
    {
        $admin = $this->subscribe()->payload->data['integrationsServiceKeys'];

        ServiceKeysPageTestHilos::initBrowser(new ServiceKeysTestBrowser(true));

        self::assertSame($admin, $this->subscribe()->payload->data['integrationsServiceKeys']);
    }

    /** The page's real answer to an admin's subscription leaves for the socket as the frame of its wire contract sample. */
    public function testSendsThePageAnswerOfItsWireContractSample(): void
    {
        WireContract::read('page/hilos_integrations_secrets.json')->prove([
            'admin' => function (WireContractCase $case): void {
                $case->assertSent(WireContractServer::frame($this->pageAnswerFrame()));
            },
        ]);
    }

    /** @return PageResponseSignalData First page response sent through the real subscription path */
    private function subscribe(): PageResponseSignalData
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('integrations-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new ServiceKeysTestPage($agent))->onSubscribe('service-keys-reader', new PageRouteParams([]));

        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
        self::assertSame('service-keys-reader', $frame->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);

        return $frame->data->data;
    }

    /** @return SignalDTO The one frame the real subscription path queues for the page answer */
    private function pageAnswerFrame(): SignalDTO
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('integrations-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        (new ServiceKeysTestPage($agent))->onSubscribe('service-keys-reader', new PageRouteParams([]));

        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $frame;
    }
}

abstract class LinkedServiceKeysPageTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_INTEGRATIONS => ServiceKeysTestOverviewPage::class,
        ServiceKeysTestPage::PAGE => ServiceKeysTestPage::class,
        HilosPageConstants::HILOS_SETTINGS => ServiceKeysTestPage::class,
        HilosPageConstants::HILOS_BACKUP => ServiceKeysTestPage::class,
        ServiceKeysPageTestCatalog::CHILD => ServiceKeysTestPage::class,
    ];

    protected const string PAGE_CATALOG = ServiceKeysPageTestCatalog::class;
    protected const string SERVICE_KEY_CATALOG = LinkedServiceKeysTestCatalog::class;
}

abstract class ServiceKeysPageTestHilos extends LinkedServiceKeysPageTestHilos
{
    protected const string SERVICE_KEY_CATALOG = ServiceKeysTestCatalog::class;
}

final class ServiceKeysTestPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ServiceKeysTestOverviewPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ServiceKeysTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade bound for this subscription */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class ServiceKeysTestBrowser extends IdentityTestBrowser
{
    public function __construct(private readonly bool $viewer)
    {
        parent::__construct(1, !$viewer);
    }

    /**
     * @param PageAccessLevel $level Access level of the subscribed page
     * @param string $acceptKey Connection receiving the response
     * @return bool Whether the subscription is viewed in admin view mode
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

final class ServiceKeysPageTestCatalog implements PageCatalogProviderInterface
{
    public const string SECTION = 'project_mail';
    public const string CHILD = 'project_mail_delivery';

    /** @return array<string, array{label: string, lead: string, parent: string}> Project section and its child */
    public static function pages(): array
    {
        return [
            self::SECTION => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Project mail',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Mail sent by the project.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            ],
            self::CHILD => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Delivery',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Outgoing mail delivery.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::SECTION,
            ],
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> Empty dashboard section list */
    public static function dashboardSections(): array
    {
        return [];
    }
}

class LinkedServiceKeysTestCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, string>> Keys linked to sections in fixture order */
    public static function getCatalog(): array
    {
        return [
            EnvConstants::MAIL_SMTP_USERNAME->name => self::entry('SMTP username', HilosPageConstants::HILOS_SETTINGS),
            EnvConstants::MAIL_SMTP_PASSWORD->name => self::entry('SMTP password', ServiceKeysPageTestCatalog::CHILD),
            EnvConstants::LLM_EXTERNAL_API_KEY->name => self::entry('Model key', HilosPageConstants::HILOS_SETTINGS),
            EnvConstants::BACKUP_SHIP_SSH_KEY->name => self::entry('Off-site copy SSH key', HilosPageConstants::HILOS_BACKUP),
        ];
    }

    /**
     * @param string $label Key label
     * @param string $page Linked catalog page
     * @return array<string, string> Service key declaration
     */
    private static function entry(string $label, string $page): array
    {
        return [
            ServiceKeyCatalogConstants::ENTRY_LABEL => $label,
            ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Fixture service',
            ServiceKeyCatalogConstants::ENTRY_PAGE => $page,
        ];
    }
}

final class ServiceKeysTestCatalog extends LinkedServiceKeysTestCatalog
{
    /** @return array<string, array<string, string>> Catalog with an unlinked key before the linked keys */
    public static function getCatalog(): array
    {
        return [
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Watchdog SMTP password',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Watchdog alert mail',
            ],
        ] + parent::getCatalog();
    }
}
