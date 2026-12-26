<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\Exception\ActionUnauthorizedException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Collection\HilosSessionConnections as SessionConnectionViews;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosSessionConnection as SessionConnectionView;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** Loads actor evidence and personal action events from frames accepted on actual WebSocket clients. */
final class AnalyticsActionActorChainIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    use IsolatedTestTimeLimit;

    private const int USER = 42;
    private const int ADMIN = 97;
    private const int MEMBER_SESSION = 11;
    private const int GUEST_SESSION = 12;
    private const string MEMBER_TOKEN = 'fixture-member-token';
    private const string GUEST_TOKEN = 'fixture-guest-token';
    private const int SESSION_CREATED_MS = 1_767_225_600_000;
    private const array SESSION_TABLES = ['hilos_user', 'hilos_session', 'hilos_setting'];

    private ?AnalyticsCollector $previousCollector;
    private ?BrowserContext $previousBrowser;
    private ?RtContext $previousRt;
    private ?DbContext $previousDb;
    private ?EnvAccessor $previousEnv;

    private AnalyticsCollector $collector;
    private ActionActorChainRouter $master;
    private ActionActorChainWorker $worker;

    /** Mounts a clean collector, socket registry, and session schema for each chain. */
    protected function setUp(): void
    {
        $this->previousCollector = Hilos::$ac;
        $this->previousBrowser = Hilos::$browser;
        $this->previousRt = Hilos::$rt;
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;

        parent::setUp();
        $this->runSessionStubs(down: true);
        $this->runSessionStubs(down: false);
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();

        Database::sqlRun(
            'INSERT INTO hilos_user (id, name, admin) VALUES (?, ?, 0), (?, ?, 1)',
            [self::USER, 'Member', self::ADMIN, 'Administrator'],
        );
        Database::sqlRun(
            'INSERT INTO hilos_session (id, token, user_id, created_at, last_seen_at) VALUES (?, ?, ?, ?, ?), (?, ?, NULL, ?, ?)',
            [
                self::MEMBER_SESSION, self::MEMBER_TOKEN, self::USER, self::SESSION_CREATED_MS, self::SESSION_CREATED_MS,
                self::GUEST_SESSION, self::GUEST_TOKEN, self::SESSION_CREATED_MS, self::SESSION_CREATED_MS,
            ],
        );

        Hilos::$ac = $this->collector = new AnalyticsCollector();
        Hilos::$browser = new ActionActorChainBrowser();
        $this->observeConnections();
        $this->master = new ActionActorChainRouter();
        $this->worker = new ActionActorChainWorker();
    }

    /** Releases the test's schema and restores the facades even when a case fails. */
    protected function tearDown(): void
    {
        Hilos::$ac = $this->previousCollector;
        Hilos::$browser = $this->previousBrowser;
        Hilos::$rt = $this->previousRt;
        Hilos::$db = $this->previousDb;
        try {
            $this->runSessionStubs(down: true);
        } finally {
            try {
                parent::tearDown();
            } finally {
                Hilos::$env = $this->previousEnv;
            }
        }
    }

    /** Both tabs confirm the same person at intake. One has signed out when the owner checks it. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTwoTabsWithTheSameActionAndIntakeMillisecondKeepDistinctKeys(): void
    {
        require __DIR__ . '/AnalyticsActionActorChainClock.php';

        $first = $this->openTab();
        $second = $this->openTab();
        $firstMember = $this->memberConnection($first);
        $this->observeConnections($firstMember, $this->memberConnection($second));
        $allowed = $this->acceptAction($first, 'allowed');
        $refused = $this->acceptAction($second, 'refused');
        self::assertNotSame($this->attemptKey($allowed), $this->attemptKey($refused));

        $this->observeConnections($firstMember, $this->guestConnection($second));
        $this->worker->deliver($allowed);
        $this->assertSuccess($allowed);
        // PHPUnit treats stderr from an isolated case as an error, including the expected 401 log.
        $logFile = tempnam(sys_get_temp_dir(), 'actor-chain-401-');
        self::assertIsString($logFile);
        Logger::setLogFile($logFile);
        try {
            $this->worker->deliver($refused);
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
        $error = $this->reply($refused);
        self::assertInstanceOf(PageActionErrorSignalData::class, $error);
        self::assertSame(ActionUnauthorizedException::ERROR_CODE, $error->errorCode);
        self::assertSame(ActionActorChainPage::ACTION, $error->action);
        $this->loadOutbox();

        $this->assertAttempts($allowed, $refused);
        self::assertSame([['1767225600000'], ['1767225600000']], $this->rows(
            'SELECT created_ts FROM hilos_analytics_user_action ORDER BY id',
        ));
        self::assertSame([
            $this->actorRow($allowed, 'account', self::USER),
            $this->actorRow($refused, 'account', self::USER),
        ], $this->actors());
        self::assertSame([$this->personRow($allowed, self::USER)], $this->personalActions());
    }

    /** Evidence is available while the worker is still waiting for the identity used by the guard. */
    public function testGuestEvidenceSurvivesSignInDuringTheIdentityWait(): void
    {
        $tab = $this->openTab();
        $this->observeConnections($this->guestConnection($tab));
        $action = $this->acceptAction($tab, 'signing-in');
        $this->loadOutbox();
        $this->assertAttempts($action);
        self::assertSame([], $this->actors());
        self::assertSame([], $this->personalActions());

        $this->observeConnections();
        $this->worker->deliver($action);
        self::assertNull($this->reply($action));
        $this->loadOutbox();
        self::assertSame([$this->actorRow($action, 'guest')], $this->actors());
        self::assertSame([], $this->personalActions());

        $this->observeConnections($this->memberConnection($tab));
        $this->worker->releaseIdentityWait();
        $this->assertSuccess($action);
        $this->loadOutbox();
        $this->assertAttempts($action);
        self::assertSame([$this->actorRow($action, 'guest')], $this->actors());
        self::assertSame([$this->personRow($action, self::USER)], $this->personalActions());
    }

    /** Both deliveries write evidence, and a distinct journal file exercises row-level deduplication. */
    public function testRepeatedDeliveryAndJournalReplayKeepTheOriginalRows(): void
    {
        $tab = $this->openTab();
        $this->observeConnections($this->memberConnection($tab));
        $action = $this->acceptAction($tab, 'redelivered');
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());

        $this->worker->deliver($action);
        $this->assertSuccess($action);
        $first = $this->outbox();
        $loaded = $loader->load('', '000000000001-0000000000000000.jsonl', $first);
        self::assertFalse($loaded->alreadyLoaded);
        self::assertSame([], $loaded->skipped);
        $this->assertAttempts($action);
        self::assertSame([$this->actorRow($action, 'account', self::USER)], $this->actors());
        self::assertSame([$this->personRow($action, self::USER)], $this->personalActions());
        $eventIdsAndTimes = 'SELECT id, created_ts FROM hilos_analytics_person_event ORDER BY id';
        $originalEvent = $this->rows($eventIdsAndTimes);

        $this->worker->deliver($action);
        $this->assertSuccess($action);
        $repeat = $this->outbox();
        $firstEvidence = $this->recordsOfType($first, 'action_actor');
        self::assertCount(1, $firstEvidence);
        self::assertSame($firstEvidence, $this->recordsOfType($repeat, 'action_actor'));
        $repeatEvents = $this->recordsOfType($repeat, 'person_event');
        self::assertSame([$this->attemptKey($action)], array_column($repeatEvents, 'actionKey'));

        $loaded = $loader->load('', '000000000002-0000000000000000.jsonl', [...$first, ...$repeat]);
        self::assertFalse($loaded->alreadyLoaded);
        self::assertSame([], $loaded->skipped);
        $this->assertAttempts($action);
        self::assertSame([$this->actorRow($action, 'account', self::USER)], $this->actors());
        self::assertSame([$this->personRow($action, self::USER)], $this->personalActions());
        self::assertSame($originalEvent, $this->rows($eventIdsAndTimes));
    }

    /** A shell action can arrive without a page or remain associated with the page left behind. */
    public function testAnAttemptKeepsThePageItHadAtIntake(): void
    {
        $tab = $this->openTab();
        $this->observeConnections($this->guestConnection($tab));
        $beforeSubscribe = $this->acceptAction($tab, 'before-subscribe', ActionActorChainAgent::ACTION);
        $this->subscribe($tab, ActionActorChainPage::PAGE);
        $beforeNavigation = $this->acceptAction($tab, 'before-navigation', ActionActorChainAgent::ACTION);
        $this->subscribe($tab, ActionActorChainNextPage::PAGE);

        foreach ([$beforeSubscribe, $beforeNavigation] as $action) {
            $this->worker->deliver($action);
            $this->assertSuccess($action);
        }
        $this->loadOutbox();

        $this->assertAttempts($beforeSubscribe, $beforeNavigation);
        $pages = $this->rows('SELECT p.page_name, LOWER(HEX(s.session_key)), s.closed_ts IS NULL
            FROM hilos_analytics_page_session s JOIN hilos_analytics_page p ON p.id = s.page_id ORDER BY s.id');
        self::assertSame([
            [ActionActorChainPage::PAGE, '0'],
            [ActionActorChainNextPage::PAGE, '1'],
        ], array_map(static fn (array $page): array => [$page[0], $page[2]], $pages));
        $original = $pages[0][1];
        self::assertNotNull($original);
        self::assertNotSame($original, $pages[1][1]);
        self::assertSame([
            [$this->attemptKey($beforeSubscribe), null, null],
            [$this->attemptKey($beforeNavigation), $original, $original],
        ], $this->rows('SELECT LOWER(HEX(a.action_key)), LOWER(HEX(a.page_key)), LOWER(HEX(p.session_key))
            FROM hilos_analytics_user_action a
            LEFT JOIN hilos_analytics_page_session p ON p.id = a.page_session_id ORDER BY a.id'));
        self::assertSame([
            $this->actorRow($beforeSubscribe, 'guest'),
            $this->actorRow($beforeNavigation, 'guest'),
        ], $this->actors());
        self::assertSame([], $this->personalActions());
    }

    /** An agent route uses the same keyed journal chain as a page route. */
    public function testAgentOwnedActionCarriesEvidenceAndPersonalEvent(): void
    {
        $tab = $this->openTab();
        $this->observeConnections($this->memberConnection($tab));
        $action = $this->acceptAction($tab, 'agent-action', ActionActorChainAgent::ACTION);

        $this->worker->deliver($action);
        $this->assertSuccess($action);
        self::assertSame([$tab->acceptKey], $this->worker->owner->handled);
        $this->loadOutbox();

        $this->assertAttempts($action);
        self::assertSame([$this->actorRow($action, 'account', self::USER)], $this->actors());
        self::assertSame([$this->personRow($action, self::USER)], $this->personalActions());
    }

    /** The worker confirms a takeover only while the stored session still names the intake person. */
    public function testTakeoverChangedSessionOwnerAndUnconfirmedConnection(): void
    {
        $session = Hilos::$db->sessions[self::MEMBER_SESSION];
        $session->actions->setImpersonator(self::ADMIN);
        $tab = $this->openTab();
        $member = $this->memberConnection($tab);
        $this->observeConnections($member);

        $takeover = $this->acceptAction($tab, 'takeover');
        $this->worker->deliver($takeover);
        $this->assertSuccess($takeover);

        $changed = $this->acceptAction($tab, 'owner-changed');
        $session->actions->bindUser(self::ADMIN);
        $session->actions->setImpersonator(null);
        $administrator = ActionActorChainConnection::create($tab->acceptKey, self::ADMIN, self::MEMBER_TOKEN, self::MEMBER_SESSION);
        $this->observeConnections($administrator);
        $this->worker->deliver($changed);
        $this->assertSuccess($changed);

        $this->observeConnections();
        $unconfirmed = $this->acceptAction($tab, 'unconfirmed');
        self::assertSame(['userActionKey' => $this->attemptKey($unconfirmed)], $this->analyticsMeta($unconfirmed));
        $this->observeConnections($administrator);
        $this->worker->deliver($unconfirmed);
        $this->assertSuccess($unconfirmed);
        $this->loadOutbox();

        $this->assertAttempts($takeover, $changed, $unconfirmed);
        self::assertSame([$this->actorRow($takeover, 'takeover', self::ADMIN, self::USER)], $this->actors());
        self::assertSame([
            $this->personRow($takeover, self::ADMIN, self::USER),
            $this->personRow($changed, self::ADMIN),
            $this->personRow($unconfirmed, self::ADMIN),
        ], $this->personalActions());
    }

    /** Turning collection off at both entry points leaves the tracked success reply intact. */
    public function testCollectionCanBeOffAtTheMasterAndTheWorker(): void
    {
        Hilos::$ac = null;
        $tab = $this->openTab();
        $this->observeConnections($this->memberConnection($tab));
        $action = $this->acceptAction($tab, 'collection-off');

        self::assertSame([], $this->analyticsMeta($action));
        $this->worker->deliver($action);
        $this->assertSuccess($action);
        self::assertSame([], $this->outbox());
        $this->assertAttempts();
        self::assertSame([], $this->actors());
        self::assertSame([], $this->personalActions());
    }

    /** The inbound body and browser details stay outside the analytics context and evidence. */
    public function testTheAnalyticsContextAndActorRecordHaveOnlyTheirDeclaredFields(): void
    {
        $tab = $this->openTab();
        $this->observeConnections($this->memberConnection($tab));
        $this->subscribe($tab, ActionActorChainPage::PAGE);
        Hilos::$ac = null;
        try {
            $plainMeta = $this->acceptAction($tab, 'fields-without-collection')->meta;
        } finally {
            Hilos::$ac = $this->collector;
        }
        $action = $this->acceptAction($tab, 'fields');
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $action->data);
        self::assertSame(['label' => 'Browser input'], $action->data->data);
        self::assertSame($tab->peerIp, $action->data->clientIp);
        $key = $this->attemptKey($action);
        $ts = $this->confirmedAt($action);
        self::assertSame([
            'userActionKey' => $key,
            'userActionContextTs' => $ts,
            'userActionContextUserId' => self::USER,
            'userActionContextSessionId' => self::MEMBER_SESSION,
        ], array_diff_key($action->meta, $plainMeta));

        $this->worker->deliver($action);
        $this->assertSuccess($action);
        $lines = $this->outbox();
        self::assertSame([[
            't' => 'action_actor',
            'actionKey' => $key,
            'actorKind' => 'account',
            'userId' => self::USER,
            'subjectUserId' => null,
            'ts' => $ts,
        ]], $this->recordsOfType($lines, 'action_actor'));
        self::assertSame([], (new AnalyticsJournalLoader(new AnalyticsStore()))
            ->load('', '000000000001-0000000000000000.jsonl', $lines)->skipped);
        $this->assertAttempts($action);
        self::assertSame([$this->actorRow($action, 'account', self::USER)], $this->actors());
        self::assertSame([$this->personRow($action, self::USER)], $this->personalActions());
    }

    /** @param ActionActorChainConnection ...$rows Connections visible in the current process */
    private function observeConnections(ActionActorChainConnection ...$rows): void
    {
        $connections = ActionActorChainConnections::init();
        foreach ($rows as $row) {
            $connections->add($row);
        }
        Hilos::$rt = new ActionActorChainRuntime($connections);
        Hilos::$rt->configure();
    }

    /** @param bool $down Whether to remove the source tables in reverse dependency order */
    private function runSessionStubs(bool $down): void
    {
        $pattern = $down ? 'create_%s_down.sql' : 'create_%s.sql';
        $tables = $down ? array_reverse(self::SESSION_TABLES) : self::SESSION_TABLES;
        foreach ($tables as $table) {
            $stub = dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/' . sprintf($pattern, $table);
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /** @return WebSocketClientTestProbe Upgraded browser socket using the master's queue */
    private function openTab(): WebSocketClientTestProbe
    {
        Hilos::$sr = $this->master;
        $tab = WebSocketClientTestProbe::createSocketless();
        $tab->acceptedActions = [ActionActorChainPage::ACTION, ActionActorChainAgent::ACTION];
        $tab->feedBrowserUpgrade(null);
        self::assertTrue($tab->handshakeDone());

        return $tab;
    }

    /**
     * @param WebSocketClientTestProbe $tab Browser tab that opens the page
     * @param string $page Registered page the tab visits
     */
    private function subscribe(WebSocketClientTestProbe $tab, string $page): void
    {
        Hilos::$sr = $this->master;
        $tab->feed(WebSocketClientTestProbe::browserTextFrame(json_encode([
            'type' => 'page_subscribe',
            'page' => $page,
            'params' => [],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param WebSocketClientTestProbe $tab Browser tab originating the action
     * @param string $requestId Browser correlation id
     * @param string $name Declared page or agent action
     * @return SignalDTO Actual signal taken from the master's outbound queue
     */
    private function acceptAction(WebSocketClientTestProbe $tab, string $requestId, string $name = ActionActorChainPage::ACTION): SignalDTO
    {
        Hilos::$sr = $this->master;
        $tab->feed(WebSocketClientTestProbe::browserTextFrame(json_encode([
            'type' => 'action',
            'action' => $name,
            'requestId' => $requestId,
            'data' => ['label' => 'Browser input'],
        ], JSON_THROW_ON_ERROR)));
        while (($queued = $this->master->getNextQueuedSignal()) !== null) {
            $data = $queued->data;
            if ($queued->signalType->getType() === SignalTypeConstants::ACTION && $data instanceof WebSocketActionSignalDTO
                && $data->acceptKey === $tab->acceptKey && $data->requestId === $requestId) {
                self::assertSame($name, $queued->signalName->getName());
                $destinations = $this->master->getDestinations($queued);
                self::assertCount(1, $destinations);
                self::assertInstanceOf(AgentAddressedDestination::class, $destinations[0]);
                self::assertSame(ActionActorChainAgent::AGENT_TYPE, $destinations[0]->agentType);
                self::assertNull($destinations[0]->agentIndex);

                return $queued;
            }
        }

        self::fail("No ACTION queued for request {$requestId}");
    }

    /**
     * @param SignalDTO $action Action whose addressed response the worker should send
     * @return PageActionSuccessSignalData|PageActionErrorSignalData|null Matching response, if available
     */
    private function reply(SignalDTO $action): PageActionSuccessSignalData|PageActionErrorSignalData|null
    {
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $action->data);
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $envelope = $queued->data;
            if (!$envelope instanceof WebSocketSignalData) {
                continue;
            }

            $reply = $envelope->data;
            if (($reply instanceof PageActionSuccessSignalData || $reply instanceof PageActionErrorSignalData)
                && $reply->requestId === $action->data->requestId) {
                self::assertSame($action->data->acceptKey, $envelope->targetAcceptKey);
                self::assertSame($reply instanceof PageActionSuccessSignalData ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR,
                    $queued->signalName->getName());

                return $reply;
            }
        }

        return null;
    }

    /** @param SignalDTO $action Action expected to answer successfully */
    private function assertSuccess(SignalDTO $action): void
    {
        $reply = $this->reply($action);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply);
        self::assertSame($action->signalName->getName(), $reply->action);
    }

    /**
     * @param WebSocketClientTestProbe $tab Upgraded tab
     * @return ActionActorChainConnection The tab's signed-in session replica
     */
    private function memberConnection(WebSocketClientTestProbe $tab): ActionActorChainConnection
    {
        return ActionActorChainConnection::create($tab->acceptKey, self::USER, self::MEMBER_TOKEN, self::MEMBER_SESSION);
    }

    /**
     * @param WebSocketClientTestProbe $tab Upgraded tab
     * @return ActionActorChainConnection The tab's anonymous session replica
     */
    private function guestConnection(WebSocketClientTestProbe $tab): ActionActorChainConnection
    {
        return ActionActorChainConnection::create($tab->acceptKey, null, self::GUEST_TOKEN, self::GUEST_SESSION);
    }

    /** Flushes the outbox into the analytics schema after the addressed replies have been read. */
    private function loadOutbox(): void
    {
        self::assertSame([], $this->loadJournal($this->collector)->skipped);
    }

    /** @return list<string> Journal lines from the collector's actual outbox */
    private function outbox(): array
    {
        $this->collector->flush();

        return $this->queuedJournalLines();
    }

    /**
     * @param list<string> $lines Outbox journal file
     * @param string $type Journal record kind
     * @return list<array<string, mixed>> Records of the chosen kind
     */
    private function recordsOfType(array $lines, string $type): array
    {
        $records = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);

        return array_values(array_filter($records, static fn (array $record): bool => $record['t'] === $type));
    }

    /**
     * @param SignalDTO $action Master signal carrying the accepted key
     * @return string Exact action key to match across storage tables
     */
    private function attemptKey(SignalDTO $action): string
    {
        $key = $action->meta['userActionKey'] ?? null;
        self::assertIsString($key);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);

        return $key;
    }

    /**
     * @param SignalDTO $action Master signal carrying the confirmation time
     * @return int Confirmation time in epoch milliseconds
     */
    private function confirmedAt(SignalDTO $action): int
    {
        $ts = $action->meta['userActionContextTs'] ?? null;
        self::assertIsInt($ts);
        self::assertGreaterThan(0, $ts);

        return $ts;
    }

    /**
     * @param SignalDTO $action Queued master signal
     * @return array<string, mixed> Analytics fields in the internal envelope
     */
    private function analyticsMeta(SignalDTO $action): array
    {
        return array_filter($action->meta, static fn (string $key): bool => str_starts_with($key, 'userAction'), ARRAY_FILTER_USE_KEY);
    }

    /** @param SignalDTO ...$actions Master signals in arrival order */
    private function assertAttempts(SignalDTO ...$actions): void
    {
        $expected = [];
        foreach ($actions as $action) {
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $action->data);
            $expected[] = [$this->attemptKey($action), $action->data->acceptKey, $action->data->action];
        }
        self::assertSame($expected, $this->rows('SELECT LOWER(HEX(a.action_key)), c.accept_key, n.name
            FROM hilos_analytics_user_action a
            JOIN hilos_analytics_ws_connection c ON c.id = a.ws_connection_id
            JOIN hilos_analytics_action_name n ON n.id = a.action_name_id ORDER BY a.id'));
    }

    /**
     * @param SignalDTO $action Master signal carrying the key and confirmation moment
     * @param string $kind Expected actor kind
     * @param ?int $user Expected acting person
     * @param ?int $subject Expected takeover target
     * @return list<?string> Row as read from storage
     */
    private function actorRow(SignalDTO $action, string $kind, ?int $user = null, ?int $subject = null): array
    {
        return [$this->attemptKey($action), $kind, $user === null ? null : (string)$user,
            $subject === null ? null : (string)$subject, (string)$this->confirmedAt($action)];
    }

    /**
     * @param SignalDTO $action Master signal carrying the accepted key
     * @param int $user Expected acting person when the handler runs
     * @param ?int $subject Expected takeover target
     * @return list<?string> Row as read from storage
     */
    private function personRow(SignalDTO $action, int $user, ?int $subject = null): array
    {
        return [$this->attemptKey($action), (string)$user, $subject === null ? null : (string)$subject, $action->signalName->getName()];
    }

    /** @return list<list<?string>> All evidence, including evidence without an attempt */
    private function actors(): array
    {
        return $this->rows('SELECT LOWER(HEX(action_key)), actor_kind, user_id, subject_user_id, created_ts
            FROM hilos_analytics_user_action_actor ORDER BY id');
    }

    /** @return list<list<?string>> All personal actions, including events without an attempt key */
    private function personalActions(): array
    {
        return $this->rows("SELECT LOWER(HEX(e.action_key)), e.user_id, e.subject_user_id, n.name
            FROM hilos_analytics_person_event e LEFT JOIN hilos_analytics_action_name n ON n.id = e.action_name_id
            WHERE e.event_kind = 'action' ORDER BY e.id");
    }

    /**
     * @param string $sql Query observing the persisted analytics
     * @return list<list<?string>> Columns in select order, with SQL NULL preserved
     */
    private function rows(string $sql): array
    {
        $rows = [];
        foreach (Database::sql($sql)->rows() as $row) {
            $rows[] = array_map(static fn (mixed $value): ?string => $value === null ? null : (string)$value, array_values($row));
        }

        return $rows;
    }
}

/** Sends an actual queued envelope through the worker's addressed ACTION entry. */
final class ActionActorChainWorker extends WorkerManager
{
    private readonly SignalRouter $router;
    public readonly ActionActorChainAgent $owner;

    /** Starts one worker with the page and agent action owner already mounted. */
    public function __construct()
    {
        parent::__construct(1);
        $this->router = Hilos::$sr;
        $this->owner = new ActionActorChainAgent();
        $this->agentManager->addAgent($this->owner->getId(), $this->owner);
    }

    /** @param SignalDTO $queued Original ACTION envelope taken from the master's queue */
    public function deliver(SignalDTO $queued): void
    {
        Hilos::$sr = $this->router;
        $signal = SignalDTO::fromArray($queued->toArray());
        $agentId = $this->owner->getId();
        $dispatch = Closure::bind(static function (self $worker, DaemonAgentMessageDTO $message): void {
            $worker->handleAgentMessage($message);
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId),
            fn () => $dispatch($this, new DaemonAgentMessageDTO($agentId, $signal)));
    }

    /** Lets the production pending frame queue observe the latest connection replica. */
    public function releaseIdentityWait(): void
    {
        $agentId = $this->owner->getId();
        $release = Closure::bind(static function (self $worker, string $agentId): void {
            $worker->releaseDeferredWork($agentId);
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId), fn () => $release($this, $agentId));
    }

    /** @return SignalRouter The worker's separate outbound queue over the fixture routes */
    protected function createSignalRouter(): SignalRouter
    {
        return new ActionActorChainRouter();
    }

    /** @return AgentManager Local registry populated by the worker fixture */
    protected function createAgentManager(): AgentManager
    {
        return new class extends AgentManager {
            /**
             * @param string $agentType Declared fixture type
             * @param ?string $agentIndex Unused index of the singleton owner
             * @return AgentInterface Fixture owner
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                return new ActionActorChainAgent();
            }
        };
    }

    /**
     * @param AgentInterface $agent Registered owner of both action routes
     * @return PageSignalRouter Production dispatcher over the fixture topology
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(
            new HilosPageFactory($agent, ActionActorChainHilos::class),
            new ActionRouteConfig(ActionActorChainHilos::getPageActionRoutes()),
            new SignalRouteConfig(ActionActorChainHilos::getPageSignalRoutes()),
        );
    }
}

/** Local declarations of action and page ownership for the socket and the worker. */
abstract class ActionActorChainHilos extends Hilos
{
    public const array AGENTS = [
        ActionActorChainAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => ActionActorChainAgent::class],
    ];
    public const array PAGES = [
        ActionActorChainPage::PAGE => ActionActorChainPage::class,
        ActionActorChainNextPage::PAGE => ActionActorChainNextPage::class,
    ];
}

/** Runs normal routing with the test topology. */
final class ActionActorChainRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade declaring the fixture routes */
    protected function hilosClass(): string
    {
        return ActionActorChainHilos::class;
    }
}

/** Owns the fixture page and a page-independent read action. */
final class ActionActorChainAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'action_actor_chain';
    public const string ACTION = 'action_actor_chain_agent';
    public const array AGENT_ACTIONS = [self::ACTION => ActionActorChainAgentPayload::class];
    public const array READING_ACTIONS = [self::ACTION];

    /** @var list<string> Tabs served by the agent action handler */
    public array $handled = [];

    /** The fixture has no work to release. */
    public function onStop(): void
    {
    }

    /**
     * @param string $acceptKey Acting tab
     * @param string $action Owned read action
     * @param ActionPayloadDTO $dto Parsed browser payload
     * @return ?ActionReplyDTO No extra data on the tracked success reply
     */
    public function onAgentAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        $this->handled[] = $acceptKey;

        return null;
    }
}

/** A page action with the ordinary sign-in guard. */
final class ActionActorChainPage extends AbstractPage
{
    public const string PAGE = 'actor-chain';
    public const string SUBSCRIPTION_AGENT_TYPE = ActionActorChainAgent::AGENT_TYPE;
    public const string ACTION = 'action_actor_chain_page';
    public const array ACTIONS = [self::ACTION => ActionActorChainPagePayload::class];
    public const array AUTH_ACTIONS = [self::ACTION];
    public const array READING_ACTIONS = [self::ACTION];

    /**
     * @param string $acceptKey Acting tab
     * @param string $action Owned read action
     * @param ActionPayloadDTO $dto Parsed browser payload
     * @return ?ActionReplyDTO No extra data on the tracked success reply
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        return null;
    }
}

/** Second page the tab can navigate to while a previously accepted action is in flight. */
final class ActionActorChainNextPage extends AbstractPage
{
    public const string PAGE = 'actor-chain-next';
    public const string SUBSCRIPTION_AGENT_TYPE = ActionActorChainAgent::AGENT_TYPE;
}

/** Wrapped browser input for the fixture's page action. */
class ActionActorChainPagePayload extends ActionPayloadDTO
{
    protected const string ACTION = ActionActorChainPage::ACTION;

    /** @param string $label Label supplied by the browser */
    public function __construct(private readonly string $label)
    {
    }

    /** @return string Name of the declared action */
    public function getAction(): string
    {
        return static::ACTION;
    }

    /** @return array{label: string} Browser payload */
    public function toArray(): array
    {
        return ['label' => $this->label];
    }

    /**
     * @param array<string, mixed> $data Browser payload
     * @return static Parsed label
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireString($data, 'label'));
    }
}

/** The agent action takes the same label as the page action. */
final class ActionActorChainAgentPayload extends ActionActorChainPagePayload
{
    protected const string ACTION = ActionActorChainAgent::ACTION;
}

/** Uses the replica visible at intake or dispatch to resolve the current tab identity. */
final class ActionActorChainBrowser extends BrowserContext
{
    /**
     * @param string $acceptKey Acting tab
     * @return ConnectionIdentity Settled identity when the replica has arrived
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        $row = Hilos::$rt->connectionsSource()->get($acceptKey);

        return $row === null ? ConnectionIdentity::pending() : ConnectionIdentity::resolved($row->userId);
    }
}

/** Session-stage replica with no project-specific connection fields. */
final class ActionActorChainConnection extends HilosSessionConnection
{
    /** @return Generator<int, RtWork, int, void> No additional fields to initialize */
    protected function initOwn(): Generator
    {
        yield from [];
    }

    /**
     * @param RtRowReader $row Replica data
     * @return Generator<int, RtWork, int, void> No additional fields to hydrate
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield from [];
    }

    /**
     * @param RtRowWriter $out Replica destination
     * @return Generator<int, RtWork, int, void> No additional fields to export
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield from [];
    }

    /**
     * @param RtRowReader $diff Replica change
     * @return Generator<int, RtWork, int, void> No additional fields to update
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield from [];
    }
}

/** Holds the fixture connections visible in one replica. */
final class ActionActorChainConnections extends HilosSessionConnections
{
    public const string COLLECTION = 'actionActorChainConnections';
    public const string STATE_CLASS = ActionActorChainConnection::class;
}

/** Exposes the session-stage connection rows through a runtime view. */
final class ActionActorChainConnectionViews extends SessionConnectionViews
{
    /**
     * @param ActionActorChainConnection $state Backing replica
     * @return SessionConnectionView Session-stage view
     */
    protected function createRtItem(RtState $state): SessionConnectionView
    {
        return new class($state) extends SessionConnectionView {};
    }
}

/** Mounts a fixture snapshot as the current process's runtime. */
final class ActionActorChainRuntime extends RtContext
{
    /** @param ActionActorChainConnections $connections Connections already visible in this snapshot */
    public function __construct(private readonly ActionActorChainConnections $connections)
    {
        parent::__construct();
    }

    /** Represents the fixture's connection collection. */
    public function configure(): void
    {
        $this->_stateCollections[ActionActorChainConnections::COLLECTION] = $this->connections;
        $this->setRepresent(ActionActorChainConnections::COLLECTION, ActionActorChainConnectionViews::class);
    }
}
