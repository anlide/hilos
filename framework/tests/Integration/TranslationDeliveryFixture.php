<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Group\GroupSubscriptionDispatcher;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\GroupSubscription;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Groups\AbstractHilosStringsGroup;
use Hilos\Hilos;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Tests\Unit\PageTranslationSocket;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use LogicException;
use PHPUnit\Framework\Assert;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

/** The page worker shares the session harness's router. Membership and physical writes belong to the separate socket master. */
final class TranslationDeliveryFixture extends WorkerManager
{
    public const string LAYOUT = 'hilos_strings:layout';

    public readonly GroupSocketFixture $sockets;

    private readonly DaemonManager $master;
    private readonly WorkerClient $origin;
    private readonly WorkerDaemonClient $ipc;
    private readonly ?BrowserContext $previousBrowser;

    /**
     * @param I18nLibraryAgent $library Owner of both the fixture pages and the translated groups
     * @param ?BrowserContext $browser Optional page access policy
     */
    public function __construct(private readonly I18nLibraryAgent $library, ?BrowserContext $browser = null)
    {
        parent::__construct(1);
        SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());
        $this->previousBrowser = Hilos::$browser;
        Hilos::appClass()::initBrowser($browser ?? new class extends BrowserContext {});
        Hilos::$browser->bindPageResender($this);
        $this->sockets = new GroupSocketFixture();
        $this->master = new ReflectionProperty(GroupSocketFixture::class, 'master')->getValue($this->sockets);
        $this->origin = new ReflectionProperty(GroupSocketFixture::class, 'origin')->getValue($this->sockets);
        $this->ipc = new ReflectionProperty(GroupSocketFixture::class, 'ipc')->getValue($this->sockets);
        $daemon = new I18nLibraryAgentDaemon();
        $daemon->setWorkerClient($this->origin);
        $agents = $this->master->getAgentManagerDaemon();
        $agents->addAgent($library->getId(), $daemon, 1, true);
        $agents->handleAgentStarted(new WorkerAgentStartedDTO($library->getId(), $library->getId()));
    }

    /** Release the page readers and the socket master's IPC and browser pairs. */
    public function close(): void
    {
        foreach (array_keys($this->pairs()) as $key) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page($key));
        }
        Hilos::$browser = $this->previousBrowser;
        $this->sockets->close();
    }

    /**
     * @param string $key Live browser address
     * @param string $page Page registered in the current test topology
     * @param ?Closure(): void $beforeAnswer Work between socket admission and the page worker turn
     * @return list<SignalDTO> Page answer and completion, held before the socket queue
     */
    public function open(string $key, string $page, ?Closure $beforeAnswer = null): array
    {
        $this->sockets->open($key);
        [$client] = $this->pairs()[$key];
        $client->acceptJson(json_encode([
            'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => (object)[],
        ], JSON_THROW_ON_ERROR));
        $request = PageTranslationSocket::take(SignalTypeConstants::PAGE_SUBSCRIBE, $page);
        Assert::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request->data);
        Assert::assertSame($key, $request->data->acceptKey);
        Assert::assertSame($client->pageOpeningId($page), $request->data->deliveryId);
        $this->sockets->router->subscribeToPage($page, $request->data);
        $beforeAnswer?->__invoke();
        $this->dispatchToLibrary(new DaemonAgentMessageDTO($this->library->getId(), $request), $key);
        $status = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::RT_STALENESS);
        Assert::assertSame($key, $status->data->targetAcceptKey);
        $answer = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
        $complete = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalConstants::DELIVERY_COMPLETE);
        Assert::assertSame($request->data->deliveryId, $complete->data->data->deliveryId);
        Assert::assertSame($key, $complete->data->targetAcceptKey);
        Assert::assertNull(Hilos::$sr->getNextQueuedSignal());

        return [$answer, $complete];
    }

    /**
     * @param string $key Socket that requested the group
     * @param string $group Full group name; only a strings group leaves a first-use record
     * @return Closure(): SignalDTO Resume the owner when it receives the socket's actual receipt
     */
    public function startJoin(string $key, string $group): Closure
    {
        $this->sockets->open($key);
        $generation = TabTranslationDecision::capture($key)->generation;
        $frame = new ExecutionFrame(agentId: $this->library->getId(), acceptKey: $key);
        ExecutionContext::run($frame, fn () => new GroupSubscriptionDispatcher($this->library)->dispatchSubscribe(
            new WebSocketGroupSubscribeSignalDTO($key, $group), $group, $generation, static fn (): bool => true, static function (): void {},
        ));
        $order = Hilos::$sr->takeNextQueuedSignal();
        Assert::assertInstanceOf(GroupOperationDispatch::class, $order);
        Assert::assertNull(Hilos::$sr->takeNextQueuedSignal());
        $receipt = $this->sockets->apply($order);
        Assert::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
        Assert::assertNotNull($receipt->groupOperationId);

        return function () use ($key, $group, $frame, $order, $receipt, $generation): SignalDTO {
            $catalogKey = explode(':', $group, 2)[1] ?? null;
            $first = $catalogKey !== null && !isset(Hilos::$rt->hilosUsedStringGroups[$catalogKey]);
            ExecutionContext::run($frame, static fn () => ($order->complete)($receipt->groupResult, $receipt->groupOperationId));
            if ($first) {
                $mark = Hilos::$sr->getNextQueuedSignal();
                Assert::assertInstanceOf(RtSyncCreatedSignalData::class, $mark?->data);
                Assert::assertSame(HilosUsedStringGroup::RT_COLLECTION, $mark->data->collectionKey);
                Assert::assertSame($catalogKey, $mark->data->stateId);
            }
            return $this->groupAnswer($key, $group, $generation, $receipt->groupOperationId);
        };
    }

    /**
     * @param string $key Exact socket address
     * @param string $group Full group name
     * @param string $operation Original Applied receipt id
     * @return ?GroupSubscription Membership retained by the socket master
     */
    public function membership(string $key, string $group, string $operation): ?GroupSubscription
    {
        $server = new ReflectionProperty(GroupSocketFixture::class, 'server')->getValue($this->sockets);
        Assert::assertInstanceOf(WebSocketServer::class, $server);

        return $this->sockets->router->confirmedGroupDestination(
            $server->clientTarget($key), $group, TabTranslationDecision::capture($key)->generation, $operation,
        )?->subscription;
    }

    /**
     * @param string $key Socket giving up the membership
     * @param string $group Full group name
     */
    public function leave(string $key, string $group): void
    {
        $this->sockets->router->unsubscribeFromGroup($group, new WebSocketGroupUnsubscribeSignalDTO($key, $group));
    }

    /**
     * @param list<SignalDTO> $events Session and runtime output in original order
     * @return list<SignalDTO> Whole page answers and group refreshes, still independently reorderable
     */
    public function responses(array $events): array
    {
        foreach ($events as $event) {
            $signal = SignalDTO::fromArray($event->toArray());
            if ($signal->data instanceof RtSyncUpdatedSignalData) {
                new ReflectionMethod(WorkerManager::class, 'recordBrowserSourceChange')->invoke($this, $signal->data);
            } elseif ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof HandshakeResponseSignalData
                && isset($this->pairs()[$signal->data->targetAcceptKey])) {
                $this->send($signal);
            } elseif ($signal->signalType->getType() === SignalTypeConstants::WS_GROUP) {
                $this->onMaster(fn () => $this->sockets->router->queueWorkerSignal($signal, null));
            }
        }
        Assert::assertSame([], Hilos::$browser->flushToSignalRouter());
        $answers = [];
        while (Hilos::$sr->getQueuedSignalCount() > 0) {
            $answers[] = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
        }
        return [...$answers, ...$this->refreshes()];
    }

    /** @return list<SignalDTO> Actual replies to the master's addressed IPC requests */
    public function refreshes(): array
    {
        $answers = [];
        if ($this->origin->hasPendingWrite()) {
            $this->origin->write();
            $this->ipc->read();
        }
        while (($request = $this->ipc->getNextMessage()) !== null) {
            Assert::assertInstanceOf(DaemonAgentMessageDTO::class, $request);
            Assert::assertSame($this->library->getId(), $request->agentId);
            Assert::assertNotNull($request->deliveryId);
            Assert::assertSame(HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH, $request->signal->signalName->getName());
            Assert::assertInstanceOf(AgentSignalData::class, $request->signal->data);
            $data = $request->signal->data->data;
            Assert::assertInstanceOf(TranslatedGroupRefreshSignalData::class, $data);
            $this->dispatchToLibrary($request, $data->acceptKey);
            $answer = $this->groupAnswer($data->acceptKey, $data->group, $data->membershipGeneration, $data->groupOperationId);
            Assert::assertSame($data->translationRevision, $answer->data->data->translationRevision);
            $answers[] = $answer;
            $this->ipc->send(new WorkerAgentSignalOutcomeDTO($request->deliveryId, DeliveryOutcome::Done));
            $this->ipc->write();
            $this->onMaster(fn () => $this->origin->read());
        }
        return $answers;
    }

    /** @param SignalDTO ...$signals Restored replies in the order they reach the master */
    public function send(SignalDTO ...$signals): void
    {
        foreach ($signals as $signal) {
            Assert::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
            Assert::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $key = $signal->data->targetAcceptKey;
            Assert::assertArrayHasKey($key, $this->pairs());
            if ($signal->data->data instanceof PageResponseSignalData && $signal->data->data->translationRevision !== null) {
                $page = $signal->data->data->pageKey;
                Assert::assertSame($page, $signal->meta[WebSocketPageSubscribeSignalDTO::PAGE]);
                Assert::assertSame($this->pairs()[$key][0]->pageOpeningId($page), $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
            }
            $this->onMaster(fn () => $this->master->deliverSignalToClient($key, $signal));
        }
    }

    /**
     * @param string $key Browser end to read
     * @param bool $waiting Whether an unconfirmed copy should still hold the queue
     * @return array<string, array<string, mixed>> Payloads keyed by type, with duplicate deliveries rejected
     */
    public function read(string $key, bool $waiting = false): array
    {
        [$client, $peer] = $this->pairs()[$key];
        $this->onMaster(static function () use ($client): void {
            $client->now += 1000;
            for ($step = 0; $step < 8 && $client->hasPendingWrite(); ++$step) {
                $client->write();
            }
        });
        Assert::assertSame($waiting, $client->hasPendingWrite(), $key);
        $bytes = '';
        $transport = new PlainSocketTransport($peer);
        while (($chunk = $transport->read(65536)) !== false && $chunk !== '') {
            $bytes .= $chunk;
        }
        $result = [];
        while ($bytes !== '') {
            Assert::assertSame(129, ord($bytes[0]));
            $length = ord($bytes[1]);
            Assert::assertLessThan(127, $length);
            $offset = $length === 126 ? 4 : 2;
            if ($length === 126) {
                $length = unpack('n', substr($bytes, 2, 2))[1];
            }
            Assert::assertGreaterThanOrEqual($length + $offset, strlen($bytes));
            $frame = json_decode(substr($bytes, $offset, $length), true, flags: JSON_THROW_ON_ERROR);
            $bytes = substr($bytes, $offset + $length);
            foreach ($frame['type'] === SignalTypeConstants::SIGNAL_BATCH ? $frame['data']['frames'] : [$frame] as $entry) {
                Assert::assertArrayNotHasKey($entry['type'], $result, $key);
                $result[$entry['type']] = $entry['data'];
            }
        }
        return $result;
    }

    /** @param bool $awaiting Whether the master has an unconfirmed copy */
    public function awaitCopy(bool $awaiting): void
    {
        $this->onMaster(function () use ($awaiting): void {
            $this->master->rtCopyConfirmation()->awaitPeers($awaiting);
            $this->master->noteSignalWorkerFact(null);
        });
    }

    /** @return SignalRouter Session worker's ordinary topology */
    protected function createSignalRouter(): SignalRouter
    {
        return Hilos::$sr;
    }

    /** @return AgentManager The library already mounted by the session test */
    protected function createAgentManager(): AgentManager
    {
        $manager = new class extends AgentManager {
            /**
             * @param string $agentType Unexpected agent type
             * @param ?string $agentIndex Unexpected agent index
             * @return AgentInterface No additional agent can start in this fixture
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                throw new LogicException('The library is already registered');
            }
        };
        $manager->addAgent($this->library->getId(), $this->library);
        return $manager;
    }

    /**
     * @param AgentInterface $agent Registered library
     * @return PageSignalRouter Production factory over the current fixture pages
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(new HilosPageFactory($agent, Hilos::appClass()), new ActionRouteConfig());
    }

    /** @return array<string, array{DeliveryTestClient, Socket}> Physical socket pairs on the fixture master */
    private function pairs(): array
    {
        return new ReflectionProperty(GroupSocketFixture::class, 'sockets')->getValue($this->sockets);
    }

    private function dispatchToLibrary(DaemonAgentMessageDTO $message, string $key): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $this->library->getId(), acceptKey: $key),
            fn () => new ReflectionMethod(WorkerManager::class, 'handleAgentMessage')->invoke($this, $message));
    }

    private function groupAnswer(string $key, string $group, int $generation, string $operation): SignalDTO
    {
        $answer = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::GROUP_RESPONSE);
        Assert::assertSame($key, $answer->data->targetAcceptKey);
        Assert::assertInstanceOf(GroupResponseSignalData::class, $answer->data->data);
        Assert::assertSame($group, $answer->data->data->group);
        Assert::assertSame([
            SignalDTO::GROUP_MEMBERSHIP_GENERATION => $generation, SignalDTO::GROUP_OPERATION_ID => $operation,
            SignalDTO::RESOLVED_GROUP => $group,
        ], SignalDTO::groupMeta($answer->meta));
        Assert::assertNull(Hilos::$sr->getNextQueuedSignal());
        return $answer;
    }

    /** @param Closure(): void $work One turn under the socket master's own router */
    private function onMaster(Closure $work): void
    {
        $previous = Hilos::$sr;
        Hilos::$sr = $this->sockets->router;
        try {
            $work();
            $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
            for ($step = 0; $step < 100 && $runnable->invoke($this->master); ++$step) {
                new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->master);
            }
            Assert::assertFalse($runnable->invoke($this->master));
        } finally {
            Hilos::$sr = $previous;
        }
    }
}

final class TranslationDirectoryPage extends AbstractPage
{
    public const string PAGE = HilosPageConstants::HILOS_USERS;
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

final class TranslationProfilePage extends AbstractPage
{
    public const string PAGE = HilosPageConstants::HILOS_PROFILE;
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

final class TranslationLayoutGroup extends AbstractHilosStringsGroup
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

final class TranslationProfileCatalog implements CatalogProviderInterface
{
    /** @return array<string, mixed> Profile with its own heading and a distinct regional string */
    public static function getCatalog(): array
    {
        return [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_PROFILE => [
                    TranslationKey::TEXT => [
                        'en' => [TranslationKey::LABEL => 'Profile', TranslationKey::LEAD => 'Account settings'],
                        'ru' => [TranslationKey::LABEL => 'Профиль', TranslationKey::LEAD => 'Настройки аккаунта'],
                    ],
                    TranslationKey::STRINGS => [
                        'profile_heading' => [
                            TranslationKey::TEXT => ['en' => 'My account', 'ru' => 'Мой аккаунт', 'ru-RU' => 'Моя учётная запись'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
