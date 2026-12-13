<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Mail\Frame\MailLetterFrameSettings;
use Hilos\Notification\Delivery\DeliveryChannelRegistry;
use Hilos\Notification\Delivery\DeliveryStatus;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
use Hilos\Notification\DTO\DeliveryRetrySignalData;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\HilosNotifier;
use Hilos\Pages\Communications\AbstractHilosCommunicationsChannelPage;
use Hilos\Pages\Communications\AbstractHilosCommunicationsDeliveriesPage;
use Hilos\Pages\Communications\DTO\HilosChannelSettingResetActionDTO;
use Hilos\Pages\Communications\DTO\HilosChannelSettingUpdateActionDTO;
use Hilos\Pages\Communications\DTO\HilosChannelTestActionDTO;
use Hilos\Pages\Communications\DTO\HilosDeliveryRetryActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingResolver;

/** The admin's real socket actions and their final answers after the page or the corresponding writer finishes. */
#[IntegrationTest]
final class HilosCommunicationsActionsWireContractTest extends CommunicationsActionsWireEnvironment
{
    private const string FRAME = '<main>[[:content]]</main>';
    private const string INCOMPLETE_FRAME = '<main>Welcome</main>';
    private const string UNKNOWN_FIELD = 'smtp_hostname';

    public function testSetActionWireContract(): void
    {
        $router = $this->pageRouter();
        $set = new HilosChannelSettingUpdateActionDTO(MailDeliveryChannel::NAME, MailLetterFrameSettings::FIELD, self::FRAME);
        $reset = new HilosChannelSettingResetActionDTO(MailDeliveryChannel::NAME, MailLetterFrameSettings::FIELD);
        $invalid = new HilosChannelSettingUpdateActionDTO(
            MailDeliveryChannel::NAME, MailLetterFrameSettings::FIELD, self::INCOMPLETE_FRAME,
        );
        WireContract::read('action/communications_channel_set.json')->prove([
            'request' => function (WireContractCase $case) use ($router, $set, $reset): void {
                $this->writeSetting($router, $this->request($reset));
                $this->writeSetting($router, $this->receive($case, $set));
                self::assertSame(self::FRAME, $this->savedFrame());
            },
            'saved' => function (WireContractCase $case) use ($router, $set, $reset): void {
                $this->writeSetting($router, $this->request($reset));
                $case->assertSent($this->writeSetting($router, $this->request($set)));
                self::assertSame(self::FRAME, $this->savedFrame());
            },
            'invalid-request' => function (WireContractCase $case) use ($router, $set, $invalid): void {
                $this->writeSetting($router, $this->request($set));
                $router->dispatchAction($this->receive($case, $invalid), SignalSource::WEBSOCKET);
                $this->browserAnswer();
                self::assertSame(self::FRAME, $this->savedFrame());
            },
            'refused' => function (WireContractCase $case) use ($router, $set, $invalid): void {
                $this->writeSetting($router, $this->request($set));
                $router->dispatchAction($this->request($invalid), SignalSource::WEBSOCKET);
                $case->assertSent($this->browserAnswer());
                self::assertSame(self::FRAME, $this->savedFrame());
            },
        ]);
    }

    public function testResetActionWireContract(): void
    {
        $router = $this->pageRouter();
        $seed = new HilosChannelSettingUpdateActionDTO(MailDeliveryChannel::NAME, MailLetterFrameSettings::FIELD, self::FRAME);
        $reset = new HilosChannelSettingResetActionDTO(MailDeliveryChannel::NAME, MailLetterFrameSettings::FIELD);
        $invalid = new HilosChannelSettingResetActionDTO(MailDeliveryChannel::NAME, self::UNKNOWN_FIELD);
        WireContract::read('action/communications_channel_reset.json')->prove([
            'request' => function (WireContractCase $case) use ($router, $seed, $reset): void {
                $this->writeSetting($router, $this->request($seed));
                self::assertSame(self::FRAME, $this->savedFrame());
                $this->writeSetting($router, $this->receive($case, $reset));
                self::assertNull($this->savedFrame());
            },
            'reset' => function (WireContractCase $case) use ($router, $seed, $reset): void {
                $this->writeSetting($router, $this->request($seed));
                $case->assertSent($this->writeSetting($router, $this->request($reset)));
                self::assertNull($this->savedFrame());
            },
            'invalid-request' => function (WireContractCase $case) use ($router, $seed, $invalid): void {
                $this->writeSetting($router, $this->request($seed));
                $router->dispatchAction($this->receive($case, $invalid), SignalSource::WEBSOCKET);
                $this->browserAnswer();
                self::assertSame(self::FRAME, $this->savedFrame());
            },
            'refused' => function (WireContractCase $case) use ($router, $seed, $invalid): void {
                $this->writeSetting($router, $this->request($seed));
                $router->dispatchAction($this->request($invalid), SignalSource::WEBSOCKET);
                $case->assertSent($this->browserAnswer());
                self::assertSame(self::FRAME, $this->savedFrame());
            },
        ]);
    }

    public function testChannelTestActionWireContract(): void
    {
        $router = $this->pageRouter();
        $test = new HilosChannelTestActionDTO(MailDeliveryChannel::NAME);
        WireContract::read('action/communications_channel_test.json')->prove([
            'request' => function (WireContractCase $case) use ($router, $test): void {
                $router->dispatchAction($this->receive($case, $test), SignalSource::WEBSOCKET);
                $this->assertTestDraft();
                $this->browserAnswer();
            },
            'queued' => function (WireContractCase $case) use ($router, $test): void {
                $router->dispatchAction($this->request($test), SignalSource::WEBSOCKET);
                $this->assertTestDraft();
                $case->assertSent($this->browserAnswer());
            },
            'no-address' => function (WireContractCase $case) use ($router, $test): void {
                $browser = Hilos::$browser;
                CommunicationsActionsWireApp::initBrowser(new IdentityTestBrowser(self::ADMIN_WITHOUT_ADDRESS, true));
                try {
                    $router->dispatchAction($this->request($test), SignalSource::WEBSOCKET);
                    $case->assertSent($this->browserAnswer());
                } finally {
                    Hilos::$browser = $browser;
                }
            },
        ]);
    }

    public function testRetryActionWireContract(): void
    {
        $router = $this->pageRouter();
        $deliveryId = $this->failedDelivery();
        $retry = new HilosDeliveryRetryActionDTO($deliveryId);
        WireContract::read('action/communications_delivery_retry.json')->prove([
            'request' => function (WireContractCase $case) use ($router, $retry): void {
                $this->retryDelivery($router, $this->receive($case, $retry), $retry->deliveryId, true);
            },
            'retried' => function (WireContractCase $case) use ($router): void {
                $id = $this->failedDelivery();
                $case->assertSent($this->retryDelivery($router, $this->request(new HilosDeliveryRetryActionDTO($id)), $id, true));
            },
            'still-pending' => function (WireContractCase $case) use ($router): void {
                $id = Hilos::$db->notificationDeliveries->actions->createPending($this->notificationId, MailDeliveryChannel::NAME, 0)->id;
                $case->assertSent($this->retryDelivery($router, $this->request(new HilosDeliveryRetryActionDTO($id)), $id, false));
            },
        ]);
    }

    protected function setUpInTransaction(): void
    {
        parent::setUpInTransaction();
        Database::sql('INSERT INTO hilos_user (id, name) VALUES (?, ?)', [self::ADMIN_WITHOUT_ADDRESS, 'Admin without email']);
    }

    private function pageRouter(): PageSignalRouter
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(HilosAgentType::HILOS_INDEX);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new PageSignalRouter(
            new HilosPageFactory($agent, CommunicationsActionsWireApp::class),
            new ActionRouteConfig([
                HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET => CommunicationsActionsWireChannelPage::PAGE,
                HilosSignalConstants::COMMUNICATIONS_CHANNEL_RESET => CommunicationsActionsWireChannelPage::PAGE,
                HilosSignalConstants::COMMUNICATIONS_CHANNEL_TEST => CommunicationsActionsWireChannelPage::PAGE,
                HilosSignalConstants::COMMUNICATIONS_DELIVERY_RETRY => CommunicationsActionsWireDeliveriesPage::PAGE,
            ]),
            new SignalRouteConfig([SignalTypeConstants::AGENT_SIGNAL => [
                HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE => CommunicationsActionsWireChannelPage::PAGE,
                HilosSignalConstants::HILOS_DELIVERY_RETRY_DONE => CommunicationsActionsWireDeliveriesPage::PAGE,
            ]]),
        );
    }

    /** @param ActionPayloadDTO $dto Action input */
    private function request(ActionPayloadDTO $dto): WebSocketActionSignalDTO
    {
        return new WebSocketActionSignalDTO(self::ACCEPT_KEY, $dto->getAction(), $dto->toArray(), '1');
    }

    /**
     * @param WireContractCase $case Browser's sample request
     * @param ActionPayloadDTO $expected Input prepared by the scenario
     * @return WebSocketActionSignalDTO The request queued by the real socket reader
     */
    private function receive(
        WireContractCase $case,
        ActionPayloadDTO $expected,
    ): WebSocketActionSignalDTO {
        $socket = WebSocketClientTestProbe::createSocketless();
        $socket->acceptKey = self::ACCEPT_KEY;
        $socket->acceptedActions = [$expected->getAction()];
        $socket->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame(
            $this->request($expected)->toArray(),
            $signal->data->toArray(),
            "The {$expected->getAction()} case \"{$case->name}\" must reach the dispatcher with its original values.",
        );
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal->data;
    }

    /**
     * @param PageSignalRouter $router Page's action and handover entry
     * @param WebSocketActionSignalDTO $request Set or reset request from the browser
     * @return string The one final answer after the settings library writes
     */
    private function writeSetting(PageSignalRouter $router, WebSocketActionSignalDTO $request): string
    {
        $router->dispatchAction($request, SignalSource::WEBSOCKET);
        $ask = $this->agentSignal($request->action === HilosSignalConstants::COMMUNICATIONS_CHANNEL_SET
            ? HilosSignalConstants::HILOS_SETTING_WRITE : HilosSignalConstants::HILOS_SETTING_RESET);
        $writer = new SettingsLibraryAgent();
        ExecutionContext::run(new ExecutionFrame(agentId: $writer->getId()), static fn () => $writer->onSignalAgent(
            $ask->data, SignalSource::describe($ask->signalSource), $ask->signalName->getName(),
        ));
        $this->returnToPage($router, HilosSignalConstants::HILOS_CHANNEL_SETTING_WRITE_DONE);

        return $this->browserAnswer();
    }

    private function savedFrame(): ?string
    {
        return Database::sql(
            'SELECT value FROM hilos_setting WHERE `key` = ?', [MailLetterFrameSettings::SETTING_KEY],
        )->rows()[0]['value'] ?? null;
    }

    private function assertTestDraft(): void
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(HilosSignalConstants::HILOS_NOTIFICATION_EMIT, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $draft = $signal->data->data;
        self::assertInstanceOf(NotificationEmitSignalData::class, $draft);
        self::assertSame(self::ADMIN_ID, $draft->userId);
        self::assertSame('notifications.channel_test', $draft->type);
        self::assertSame('Test notification: Email', $draft->title);
        self::assertSame([MailDeliveryChannel::NAME], $draft->channels);
    }

    /**
     * @param PageSignalRouter $router Page which forwards the retry and returns the owner verdict
     * @param WebSocketActionSignalDTO $request Browser's retry request
     * @param int $id Saved delivery picked by the admin
     * @param bool $failed Whether the delivery may be taken back
     * @return string Final browser response after the library and owner have run
     */
    private function retryDelivery(PageSignalRouter $router, WebSocketActionSignalDTO $request, int $id, bool $failed): string
    {
        $router->dispatchAction($request, SignalSource::WEBSOCKET);
        $signal = $this->agentSignal(HilosSignalConstants::HILOS_DELIVERY_RETRY);
        $retry = $signal->data->data;
        self::assertInstanceOf(DeliveryRetrySignalData::class, $retry);
        self::assertSame($id, $retry->deliveryId);

        $library = new DeliveryRetryTestLibrary();
        ExecutionContext::run(new ExecutionFrame(agentId: $library->getId()), static fn () => $library->onSignalAgent(
            $signal->data, SignalSource::describe($signal->signalSource), $signal->signalName->getName(),
        ));
        $ask = $this->agentSignal(HilosSignalConstants::HILOS_MAIL_DELIVERY_RETRY)->data->data;
        self::assertInstanceOf(NotificationDeliveryRetrySignalData::class, $ask);
        self::assertSame($id, $ask->deliveryId);
        self::assertSame(1, $ask->shardKey);

        $this->changes->list = [];
        $owner = new RetryOwnerMailAgent('1');
        $this->deliverRetry($owner, $ask);
        self::assertSame($failed ? [$id] : [], self::queued($owner));
        self::assertCount($failed ? 1 : 0, $this->changes->list);
        self::assertSame([['status' => DeliveryStatus::PENDING, 'attempts' => '0', 'last_error' => null]], Database::sql(
            'SELECT status, attempts, last_error FROM hilos_notification_delivery WHERE id = ?', [$id],
        )->rows());

        $this->returnToPage($router, HilosSignalConstants::HILOS_DELIVERY_RETRY_DONE);

        return $this->browserAnswer();
    }

    /** @param string $name Expected agent signal while the browser is still waiting */
    private function agentSignal(string $name): SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal;
    }

    private function returnToPage(PageSignalRouter $router, string $name): void
    {
        $answer = $this->agentSignal($name);
        self::assertNull($router->dispatchAgentSignal($answer->data, SignalSource::describe($answer->signalSource), $name));
    }

    private function browserAnswer(): string
    {
        $answer = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($answer);
        self::assertInstanceOf(WebSocketSignalData::class, $answer->data);
        self::assertSame(self::ACCEPT_KEY, $answer->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($answer);
    }
}

/** Mounts the test channel, settings writer and administrator identity outside the rollback scope. */
abstract class CommunicationsActionsWireEnvironment extends DeliveryRetryOwnerIntegrationTestCase
{
    protected const int ADMIN_ID = 1910;
    protected const int ADMIN_WITHOUT_ADDRESS = 1911;

    private ?BrowserContext $previousBrowser;
    private ?SettingsAccessor $previousSettings;
    private ?TableContext $previousTables;
    private ?HilosNotifier $previousNotifier;
    private bool $mergeTableCreated = false;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        $this->previousTables = Hilos::$table;
        $this->previousNotifier = Hilos::$notify;
        parent::prepareIntegrationEnvironment();

        $this->runMergeTableStub('create_hilos_user_merge');
        $this->mergeTableCreated = true;
        Schema::reset();
        Schema::initialize();
        AccountStandingResolver::forgetAll();
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), SettingsLibraryAgent::AGENT_TYPE);
        CommunicationsActionsWireApp::initBrowser(new IdentityTestBrowser(self::ADMIN_ID, true));
        Hilos::$setting = new SettingsAccessor(CommunicationsFrameCatalog::class);
        Hilos::$notify = new HilosNotifier();
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
            }
        };
        Hilos::$table->configure();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            if ($this->mergeTableCreated) {
                $this->runMergeTableStub('create_hilos_user_merge_down');
            }
        } finally {
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                AccountStandingResolver::forgetAll();
                TruthSourceRegistry::unregister(HilosDbContext::settings, SettingsLibraryAgent::AGENT_TYPE);
                Hilos::$browser = $this->previousBrowser;
                Hilos::$setting = $this->previousSettings;
                Hilos::$table = $this->previousTables;
                Hilos::$notify = $this->previousNotifier;
            }
        }
    }

    /** @param string $stub Migration stub base name */
    private function runMergeTableStub(string $stub): void
    {
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$stub}.sql"));
    }
}

final class CommunicationsActionsWireChannelPage extends AbstractHilosCommunicationsChannelPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class CommunicationsActionsWireDeliveriesPage extends AbstractHilosCommunicationsDeliveriesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

abstract class CommunicationsActionsWireApp extends DeliveryOwnershipHilos
{
    public const array PAGES = [
        CommunicationsActionsWireChannelPage::PAGE => CommunicationsActionsWireChannelPage::class,
        CommunicationsActionsWireDeliveriesPage::PAGE => CommunicationsActionsWireDeliveriesPage::class,
    ];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = CommunicationsActionsWireRegistry::class;
}

final class CommunicationsActionsWireRegistry extends DeliveryChannelRegistry
{
    protected static function channels(): array
    {
        return [MailDeliveryChannel::NAME => new CommunicationsActionsWireMailChannel()];
    }
}

final class CommunicationsActionsWireMailChannel extends MailDeliveryChannel
{
    public function resolveAddress(int $userId): ?string
    {
        return $userId === 1910 ? 'communications-admin@example.test' : null;
    }

    public function poolSize(): int
    {
        return DeliveryOwnershipChannels::$width;
    }
}
