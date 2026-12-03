<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\PageErrorCode;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Tests the master's answer when no project page owns a subscription key.
 */
final class DaemonManagerUnservedSubscriptionTest extends TestCase
{
    /** @var ?SignalRouter Router in place before the case */
    private ?SignalRouter $previousRouter = null;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
    }

    protected function tearDown(): void
    {
        Hilos::initBrowser();
        Hilos::resetBrowser();
        Hilos::$sr = $this->previousRouter;

        parent::tearDown();
    }

    public function testAnUnservedSubscriptionIsAnsweredWithNotFound(): void
    {
        new DaemonManagerUnservedSubscriptionTestManager()->answer($this->subscribeSignal('missing', 'ak-1'));

        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
        $this->assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $signal->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertSame('ak-1', $signal->data->targetAcceptKey);
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $signal->data->data);
        $this->assertSame('missing', $signal->data->data->page);
        $this->assertSame(HttpConstants::HTTP_NOT_FOUND, $signal->data->data->httpCode);
        $this->assertSame(PageErrorCode::NOT_SERVED, $signal->data->data->errorCode);
        $this->assertSame('Page Not Found', $signal->data->data->title);
        $this->assertSame('The page you are looking for does not exist.', $signal->data->data->message);
        $this->assertNull($signal->data->data->pageBreadcrumb);
        $this->assertArrayNotHasKey(PageCatalogConstants::WIRE_PAGE_BREADCRUMB, $signal->data->data->toArray());
    }

    /**
     * A key the project's catalog places outside the admin tree, with no page serving it, is
     * answered with its static trail from the master's in-memory catalog.
     */
    public function testAnUnservedCatalogPageOutsideTheAdminTreeCarriesItsTrail(): void
    {
        DaemonManagerUnservedSubscriptionTestHilos::initBrowser();

        new DaemonManagerUnservedSubscriptionTestManager()->answer(
            $this->subscribeSignal(DaemonManagerUnservedSubscriptionTestCatalog::ARCHIVE_ISSUE, 'ak-1'),
        );

        $error = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(WebSocketSignalData::class, $error);
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $error->data);
        $this->assertSame(PageErrorCode::NOT_SERVED, $error->data->errorCode);
        $this->assertSame([
            ['page' => DaemonManagerUnservedSubscriptionTestCatalog::ARCHIVE, 'label' => 'Archive'],
            ['page' => DaemonManagerUnservedSubscriptionTestCatalog::ARCHIVE_ISSUE, 'label' => 'Issue'],
        ], $error->data->toArray()[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
    }

    /**
     * The dashboard and every page under one of its sections - framework or project - are answered
     * without a trail when no page serves them, so the admin tree is not named to that client.
     */
    public function testAnUnservedAdminPageCarriesNoTrail(): void
    {
        DaemonManagerUnservedSubscriptionTestHilos::initBrowser();

        foreach ([
            HilosPageConstants::HILOS_DASHBOARD,
            HilosPageConstants::HILOS_SETTINGS,
            DaemonManagerUnservedSubscriptionTestCatalog::REPORTS_QUEUE,
        ] as $page) {
            new DaemonManagerUnservedSubscriptionTestManager()->answer($this->subscribeSignal($page, 'ak-1'));

            $error = Hilos::$sr->getNextQueuedSignal()?->data;
            $this->assertInstanceOf(WebSocketSignalData::class, $error, $page);
            $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $error->data, $page);
            $this->assertSame(PageErrorCode::NOT_SERVED, $error->data->errorCode, $page);
            $this->assertArrayNotHasKey(PageCatalogConstants::WIRE_PAGE_BREADCRUMB, $error->data->toArray(), $page);
        }
    }

    public function testThePageNameFallsBackToTheSignalName(): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('missing'),
            new WebSocketPageSubscribeSignalDTO('ak-1'),
        );

        new DaemonManagerUnservedSubscriptionTestManager()->answer($signal);

        $targeting = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(WebSocketSignalData::class, $targeting);
        $this->assertInstanceOf(PageSubscriptionErrorSignalData::class, $targeting->data);
        $this->assertSame('missing', $targeting->data->page);
    }

    public function testANonSubscriptionIsAnsweredWithNothing(): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('missing'),
            new SignalData(),
        );

        new DaemonManagerUnservedSubscriptionTestManager()->answer($signal);

        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testAnUnroutedPushReturnsNoAgentWithoutAnAddressee(): void
    {
        $manager = new DaemonManagerUnservedSubscriptionTestManager();
        $roster = $manager->getAgentManagerDaemon();
        $server = new class extends WorkerServer {
            public function __construct()
            {
            }

            protected function onStart(): void
            {
            }
        };
        $manager->registerServer($server);
        $sender = new LocalSignalRefusalTestSender($server, $roster);
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::AGENT, LocalSignalRefusalTestSender::TYPE, LocalSignalRefusalTestSender::INDEX),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('unrouted-push'),
            new SignalData(),
        );

        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($manager);

        self::assertCount(1, $sender->frames());
        $frame = $sender->frames()[0];
        self::assertInstanceOf(DaemonAgentSignalOutcomeDTO::class, $frame);
        self::assertSame(LocalSignalRefusalTestSender::ID, $frame->agentId);
        self::assertSame('unrouted-push', $frame->signalName);
        self::assertNull($frame->addressee);
        self::assertSame(DeliveryRefusalReason::NoAgent, $frame->refusal->reason);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @return iterable<string, array{string, bool}> Every early refusal entry point on both request types */
    public static function refusals(): iterable
    {
        foreach (['unserved', 'start', 'unreachable'] as $path) {
            yield $path . '-subscribe' => [$path, false];
            yield $path . '-update' => [$path, true];
        }
    }

    #[DataProvider('refusals')]
    public function testTrackedEarlyRefusalQueuesCompletionAfterAnyError(string $path, bool $update): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType($update ? SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION : SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('missing'),
            $update ? new WebSocketPageUpdateSubscriptionSignalDTO('ak-1', deliveryId: 'token')
                : new WebSocketPageSubscribeSignalDTO('ak-1', deliveryId: 'token'),
        );
        new DaemonManagerUnservedSubscriptionTestManager()->refuse($path, $signal);
        if (!$update) {
            self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, Hilos::$sr->getNextQueuedSignal()?->signalName->getName());
        }
        $marker = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($marker);
        self::assertSame(SignalTypeConstants::WS_USER, $marker->signalType->getType());
        self::assertSame(SignalConstants::DELIVERY_COMPLETE, $marker->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $marker->data);
        self::assertSame('ak-1', $marker->data->targetAcceptKey);
        self::assertInstanceOf(DeliveryCompleteSignalData::class, $marker->data->data);
        self::assertSame('missing', $marker->data->data->page);
        self::assertSame('token', $marker->data->data->deliveryId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param string $page Page being subscribed to
     * @param string $acceptKey Connection that sent the subscription
     * @return SignalDTO Subscribe signal as the daemon routes it
     */
    private function subscribeSignal(string $page, string $acceptKey): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page),
            new WebSocketPageSubscribeSignalDTO($acceptKey, $page),
        );
    }
}

/**
 * Daemon fixture exposing the unserved-subscription answer without opening sockets.
 */
final class DaemonManagerUnservedSubscriptionTestManager extends DaemonManager
{
    /**
     * @param SignalDTO $signal Signal with no page route
     */
    public function answer(SignalDTO $signal): void
    {
        $this->answerUnservedSubscription($signal);
    }

    public function refuse(string $path, SignalDTO $signal): void
    {
        match ($path) {
            'unserved' => $this->answerUnservedSubscription($signal),
            'start' => $this->answerStartRefusedSubscription($signal),
            'unreachable' => $this->answerUnreachableSubscription($signal),
        };
    }

    /**
     * @return SignalRouter Empty fixture router
     */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /**
     * @return AgentManagerDaemon Agent manager these cases never call
     */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new DaemonManagerUnservedSubscriptionTestAgentManagerDaemon();
    }
}

/**
 * Agent manager fixture these cases never reach.
 */
final class DaemonManagerUnservedSubscriptionTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type that was asked for
     * @param ?string $agentIndex Agent index that was asked for
     * @return AgentDaemonInterface Never returned; these cases start no agent
     * @throws AgentDaemonCreationFailedException Always
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('not used in test');
    }
}

/**
 * Project catalog fixture: a branch of its own outside the admin tree, and a project section with
 * a page under the dashboard.
 */
final class DaemonManagerUnservedSubscriptionTestCatalog implements PageCatalogProviderInterface
{
    public const string ARCHIVE = 'archive';

    public const string ARCHIVE_ISSUE = 'archive_issue';

    public const string REPORTS = 'reports';

    public const string REPORTS_QUEUE = 'reports_queue';

    /**
     * @return array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Pages of the fixture project
     */
    public static function pages(): array
    {
        return [
            self::ARCHIVE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Archive',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Past issues of the newsletter.',
            ],
            self::ARCHIVE_ISSUE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Issue',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'One past issue.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::ARCHIVE,
            ],
            self::REPORTS => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Reports',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reported messages.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            ],
            self::REPORTS_QUEUE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Queue',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reports waiting for a moderator.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::REPORTS,
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> No dashboard sections
     */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** Facade binding the fixture catalog; it serves no page, so every subscription is unserved. */
abstract class DaemonManagerUnservedSubscriptionTestHilos extends Hilos
{
    protected const string PAGE_CATALOG = DaemonManagerUnservedSubscriptionTestCatalog::class;
}
