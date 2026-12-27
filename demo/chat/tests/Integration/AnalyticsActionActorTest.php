<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Composer\InstalledVersions;
use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\LoginActionDTO;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use ReflectionProperty;

/** Relates Chat's accepted actions to the identity events its session library commits. */
final class AnalyticsActionActorTest extends IntegrationTestCase
{
    private const string PASSWORD = 'correct horse battery';
    private const string REQUEST_ID = 'actor-request';
    private const int TRACE_STRING_LIMIT = 15;

    private ?AnalyticsCollector $previousCollector;
    private ?BrowserContext $previousBrowser;
    private ?SignalRouter $previousRouter;
    private ?string $previousAgentId;
    private AnalyticsCollector $collector;
    private ChatWorkerManager $worker;
    private ChatAgent $holder;
    private string $acceptKey;
    private int $sessionId;
    private ?string $initialSessionToken = null;
    private string $actionKey;

    /** @var list<string> Journal lines already queued while the action was being answered */
    private array $journalLines = [];

    public function testGuestLoginKeepsGuestEvidenceAndRecordsAnUnkeyedSignIn(): void
    {
        $email = RandomHelper::hex(8) . '@example.test';
        $userId = $this->seedPasswordAccount($email);
        $tab = $this->openTab();
        $action = $this->acceptAction($tab, HilosSignalConstants::HILOS_LOGIN, new LoginActionDTO($email, self::PASSWORD)->toArray());

        $this->deliver($action, $this->usersLibrary());
        $this->deliverPersonAgentFrames();
        // The grant commits before the connection holder receives the new state and answers the request.
        Database::transaction(DatabaseNames::PRIMARY, fn () => $this->deliverLibraryFrames($this->holder));
        $this->deliverLibraryFrames($this->holder);

        self::assertInstanceOf(PageActionSuccessSignalData::class, $this->actionReply($action));
        self::assertSame($userId, $this->sessionOf($this->acceptKey)?->userId);
        self::assertSame($userId, Hilos::$rt->connections[$this->acceptKey]->userId);
        $this->loadJournal();
        $this->assertActor($action, AnalyticsActionActorKind::Guest);
        self::assertSame([[AnalyticsPersonEvent::SIGN_IN, $userId, null, null, null]], $this->personEvents());
    }

    public function testWrongPasswordKeepsTheSessionAndAttemptAnonymous(): void
    {
        $email = RandomHelper::hex(8) . '@example.test';
        $this->seedPasswordAccount($email);
        $tab = $this->openTab();
        $action = $this->acceptAction($tab, HilosSignalConstants::HILOS_LOGIN, new LoginActionDTO($email, 'not the password')->toArray());
        $usersLibrary = $this->usersLibrary();
        $host = $usersLibrary->actionHostName();

        $diagnostic = $this->captureActionTrace(function () use ($action, $usersLibrary): void {
            $this->deliver($action, $usersLibrary);
            $this->deliverPersonAgentFrames();
            $this->deliverLibraryFrames($this->holder);
        });

        $reply = $this->actionReply($action);
        self::assertInstanceOf(PageActionErrorSignalData::class, $reply);
        self::assertSame(AuthMessages::WRONG_PASSWORD, $reply->reason);
        $session = $this->sessionOf($this->acceptKey);
        self::assertSame($this->sessionId, $session?->id);
        self::assertNull($session->userId);
        self::assertNull(Hilos::$rt->connections[$this->acceptKey]->userId);
        $this->loadJournal();
        $this->assertActor($action, AnalyticsActionActorKind::Guest);
        self::assertSame([], $this->personEvents());

        // Keep captured logs out of PHPUnit's failure output.
        $refusalLines = array_values(array_filter(
            explode("\n", trim($diagnostic)),
            static fn (string $line): bool => str_contains($line, 'host=' . $host)
                && str_contains($line, 'action=' . HilosSignalConstants::HILOS_LOGIN),
        ));
        self::assertCount(1, $refusalLines, 'The login owner and action must have one refusal log entry');
        $expectedRefusal = '/^\\[[^]]+\\] \\[INFO\\] Action refused: host=' . preg_quote($host, '/') . ', action='
            . preg_quote(HilosSignalConstants::HILOS_LOGIN, '/')
            . ', exception=ValidationException, reason=' . preg_quote(AuthMessages::WRONG_PASSWORD, '/') . '$/';
        self::assertTrue(
            preg_match($expectedRefusal, $refusalLines[0]) === 1,
            'The sole login refusal must match the complete INFO log contract',
        );
        self::assertFalse(str_contains($diagnostic, 'PageSignalRouter->dispatchAction('), 'The refusal must not include a stack trace');
        self::assertFalse(str_contains($diagnostic, self::REQUEST_ID), 'The refusal must not include trace arguments');
        self::assertFalse(str_contains($diagnostic, $this->actionKey), 'The log must omit the full attempt key');
        self::assertFalse(
            str_contains($diagnostic, substr($this->actionKey, 0, self::TRACE_STRING_LIMIT)),
            'The log must omit the truncated attempt key',
        );
    }

    public function testStoppingTakeoverKeepsBothParticipantsAndSeparatesTheSessionEvent(): void
    {
        $tab = $this->openTab();
        $adminId = (int)Hilos::$db->users->actions->createWithName('Administrator')->id;
        Hilos::$db->users[$adminId]->actions->setAdmin(true);
        $targetId = (int)Hilos::$db->users->actions->createWithName('Target')->id;
        $this->rebindSession($this->holder, new SessionRebindSignalData(
            sessionToken: Hilos::$rt->connections[$this->acceptKey]->sessionToken,
            userId: $targetId,
            impersonatorUserId: $adminId,
        ));
        self::assertSame($targetId, Hilos::$rt->connections[$this->acceptKey]->userId);
        self::assertSame($adminId, $this->sessionOf($this->acceptKey)?->impersonatorUserId);
        $action = $this->acceptAction($tab, HilosSignalConstants::HILOS_IMPERSONATE_STOP, []);

        Database::transaction(DatabaseNames::PRIMARY, fn () => $this->deliver($action, $this->sessionsLibrary()));
        $this->deliverLibraryFrames($this->holder);

        self::assertInstanceOf(PageActionSuccessSignalData::class, $this->actionReply($action));
        $session = $this->sessionOf($this->acceptKey);
        self::assertSame($adminId, $session?->userId);
        self::assertNull($session->impersonatorUserId);
        self::assertSame($adminId, Hilos::$rt->connections[$this->acceptKey]->userId);
        $this->loadJournal();
        $this->assertActor($action, AnalyticsActionActorKind::Takeover, $adminId, $targetId);
        self::assertSame([
            [AnalyticsPersonEvent::ACTION, $adminId, $targetId, $this->actionKey, HilosSignalConstants::HILOS_IMPERSONATE_STOP],
            [AnalyticsPersonEvent::TAKEOVER_STOP, $adminId, $targetId, null, null],
        ], $this->personEvents());
    }

    protected function setUp(): void
    {
        $this->previousCollector = Hilos::$ac;
        $this->previousBrowser = Hilos::$browser;
        $this->previousRouter = Hilos::$sr;
        $this->previousAgentId = ExecutionContext::currentAgentId();
        parent::setUp();

        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::INTEGRATION_WRITER);
        ExecutionContext::setCurrentAgentId(self::INTEGRATION_WRITER);
        $this->worker = new ChatWorkerManager(1);
        $this->holder = new ChatAgent();
        Hilos::initBrowser();
        Hilos::$ac = $this->collector = new AnalyticsCollector();
    }

    protected function tearDown(): void
    {
        try {
            FixtureCleanup::run(
                $this->removeAnalyticsRows(...),
                function (): void {
                    if (isset($this->acceptKey, Hilos::$rt->connections[$this->acceptKey])) {
                        Hilos::$rt->connections[$this->acceptKey]->actions->unregister();
                    }
                },
                fn () => parent::tearDown(),
            );
        } finally {
            Hilos::$ac = $this->previousCollector;
            Hilos::$browser = $this->previousBrowser;
            Hilos::$sr = $this->previousRouter;
            ExecutionContext::setCurrentAgentId($this->previousAgentId);
        }
    }

    /** @param Closure(): void $deliver Operation expected to log its action failure */
    private function captureActionTrace(Closure $deliver): string
    {
        $mainLog = new ReflectionProperty(Logger::class, 'logFile');
        $errorLog = new ReflectionProperty(Logger::class, 'errorLogFile');
        $previousMainLog = $mainLog->getValue();
        $previousErrorLog = $errorLog->getValue();
        $previousWriteLevel = Logger::writeLevel();
        $showLogLevel = new ReflectionProperty(Logger::class, 'showLogLevel');
        $previousShowLogLevel = $showLogLevel->getValue();
        $logFile = tempnam(sys_get_temp_dir(), 'actor-action-');
        $errorLogFile = tempnam(sys_get_temp_dir(), 'actor-action-error-');
        self::assertIsString($logFile);
        self::assertIsString($errorLogFile);

        try {
            Logger::setWriteLevel(LogLevel::Debug);
            Logger::setShowLogLevel(true);
            Logger::setLogFile($logFile);
            Logger::setErrorLogFile($errorLogFile);
            $deliver();
            $diagnostic = file_get_contents($logFile);
            $errorDiagnostic = file_get_contents($errorLogFile);
            self::assertIsString($diagnostic);
            self::assertIsString($errorDiagnostic);
            self::assertTrue($errorDiagnostic === '', 'The refusal must not be written to the error log');

            return $diagnostic;
        } finally {
            $mainLog->setValue(null, $previousMainLog);
            $errorLog->setValue(null, $previousErrorLog);
            Logger::setWriteLevel($previousWriteLevel);
            Logger::setShowLogLevel($previousShowLogLevel);
            unlink($logFile);
            unlink($errorLogFile);
        }
    }

    private function seedPasswordAccount(string $email): int
    {
        $userId = (int)Hilos::$db->users->actions->createWithName('Password account')->id;
        Hilos::$db->identities->createPasswordIdentity($userId, $email, self::PASSWORD, verified: true);

        return $userId;
    }

    /** Opens the socket and hands its actual handshake to Chat's session fixture. */
    private function openTab(): WebSocketClientTestProbe
    {
        require_once InstalledVersions::getInstallPath('anlide/hilos') . '/framework/tests/Unit/WebSocketClientTestProbe.php';

        $tab = WebSocketClientTestProbe::createSocketless();
        $tab->acceptedActions = [HilosSignalConstants::HILOS_LOGIN, HilosSignalConstants::HILOS_IMPERSONATE_STOP];
        $tab->feedBrowserUpgrade(null);
        self::assertTrue($tab->handshakeDone());
        $this->acceptKey = $tab->acceptKey;
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $handshake = $queued->data;
            if ($handshake instanceof WebSocketHandshakeSignalDTO && $handshake->acceptKey === $this->acceptKey) {
                $this->deliver($queued, $this->sessionsLibrary());
                $this->deliverLibraryFrames($this->holder);
                $session = $this->sessionOf($this->acceptKey);
                self::assertNotNull($session);
                $this->sessionId = $session->id;
                $this->initialSessionToken = $session->token;
                self::assertNull($session->userId);

                return $tab;
            }
        }

        self::fail('The upgraded socket did not queue its handshake');
    }

    /** @param array<string, mixed> $data Browser action data */
    private function acceptAction(WebSocketClientTestProbe $tab, string $name, array $data): SignalDTO
    {
        $tab->feed(WebSocketClientTestProbe::browserTextFrame(json_encode([
            'type' => 'action',
            'action' => $name,
            'requestId' => self::REQUEST_ID,
            'data' => $data,
        ], JSON_THROW_ON_ERROR)));
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $dto = $queued->data;
            if ($queued->signalType->getType() === SignalTypeConstants::ACTION && $dto instanceof WebSocketActionSignalDTO
                && $dto->acceptKey === $this->acceptKey && $dto->requestId === self::REQUEST_ID) {
                self::assertSame($name, $queued->signalName->getName());
                $key = $this->collector->getSignalMetaKey($queued, AnalyticsCollector::META_USER_ACTION_KEY);
                self::assertNotNull($key);
                $this->actionKey = $key;

                return $queued;
            }
            $this->keepJournalBatch($queued);
        }

        self::fail('The socket did not queue the requested action');
    }

    /** Delivers the restored IPC envelope to the owner selected by Chat's routes. */
    private function deliver(SignalDTO $queued, AbstractAgent $owner): void
    {
        $destinations = Hilos::$sr->getDestinations($queued);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentAddressedDestination::class, $destinations[0]);
        self::assertSame($owner->getType(), $destinations[0]->agentType);
        self::assertSame($owner->getIndex(), $destinations[0]->agentIndex);

        $message = new DaemonAgentMessageDTO($owner->getId(), SignalDTO::fromArray($queued->toArray()));
        $dispatch = Closure::bind(
            static function (ChatWorkerManager $worker, AbstractAgent $owner, DaemonAgentMessageDTO $message): ?DeliveryRefusalReason {
                $worker->agentManager->addAgent($owner->getId(), $owner);

                return $worker->handleAgentMessage($message);
            },
            null,
            WorkerManager::class,
        );
        self::assertNull($this->underAgent($owner, fn () => $dispatch($this->worker, $owner, $message)));
    }

    /** Reads the addressed reply and retains batches flushed by a token rotation. */
    private function actionReply(SignalDTO $action): PageActionSuccessSignalData|PageActionErrorSignalData
    {
        $replies = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $this->keepJournalBatch($queued);
            $envelope = $queued->data;
            $reply = $envelope instanceof WebSocketSignalData ? $envelope->data : null;
            if (($reply instanceof PageActionSuccessSignalData || $reply instanceof PageActionErrorSignalData)
                && $reply->requestId === self::REQUEST_ID) {
                self::assertSame($this->acceptKey, $envelope->targetAcceptKey);
                self::assertSame($action->signalName->getName(), $reply->action);
                $replies[] = $reply;
            }
        }
        self::assertCount(1, $replies, 'Expected one reply to the submitted action');

        return $replies[0];
    }

    private function keepJournalBatch(SignalDTO $signal): void
    {
        $batch = $signal->data instanceof AgentSignalData ? $signal->data->data : null;
        if ($batch instanceof AnalyticsJournalAppendSignalData) {
            array_push($this->journalLines, ...$batch->lines);
        }
    }

    /** Loads the case's batches after the libraries have completed their writes. */
    private function loadJournal(): void
    {
        $this->collector->flush();
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $this->keepJournalBatch($queued);
        }

        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('', $this->acceptKey, $this->journalLines);
        self::assertSame([], $outcome->skipped);
    }

    private function assertActor(SignalDTO $action, AnalyticsActionActorKind $kind, ?int $user = null, ?int $subject = null): void
    {
        $context = $this->collector->getSignalActionContext($action);
        self::assertNotNull($context);
        $rows = Database::sql(
            'SELECT n.name, actor.actor_kind, actor.user_id, actor.subject_user_id, actor.created_ts
             FROM hilos_analytics_user_action a
             JOIN hilos_analytics_ws_connection c ON c.id = a.ws_connection_id
             JOIN hilos_analytics_action_name n ON n.id = a.action_name_id
             JOIN hilos_analytics_user_action_actor actor ON actor.action_key = a.action_key
             WHERE a.action_key = UNHEX(?) AND c.accept_key = ?',
            [$this->actionKey, $this->acceptKey],
        )->rows();
        self::assertCount(1, $rows);
        self::assertSame($action->signalName->getName(), $rows[0]['name']);
        self::assertSame($kind->value, $rows[0]['actor_kind']);
        self::assertSame($user, $rows[0]['user_id'] === null ? null : (int)$rows[0]['user_id']);
        self::assertSame($subject, $rows[0]['subject_user_id'] === null ? null : (int)$rows[0]['subject_user_id']);
        self::assertSame($context->ts, (int)$rows[0]['created_ts']);
    }

    /** @return list<array{string, int, ?int, ?string, ?string}> Kind, participants, attempt key and action name */
    private function personEvents(): array
    {
        $rows = Database::sql(
            'SELECT e.event_kind, e.user_id, e.subject_user_id, LOWER(HEX(e.action_key)) AS action_key, n.name
             FROM hilos_analytics_person_event e
             LEFT JOIN hilos_analytics_action_name n ON n.id = e.action_name_id
             WHERE e.session_id = ? OR e.action_key = UNHEX(?) ORDER BY e.id',
            [$this->sessionId, $this->actionKey],
        )->rows();

        return array_map(static fn (array $row): array => [
            $row['event_kind'],
            (int)$row['user_id'],
            $row['subject_user_id'] === null ? null : (int)$row['subject_user_id'],
            $row['action_key'],
            $row['name'],
        ], $rows);
    }

    /** @return list<string> Tokens in the rotation chain of this test's new guest session */
    private function analyticsSessionTokens(): array
    {
        $tokens = [];
        $token = $this->initialSessionToken;
        while ($token !== null && !isset($tokens[$token])) {
            $tokens[$token] = true;
            $alias = Database::sql(
                'SELECT new_token FROM hilos_analytics_browser_session_alias WHERE old_token = ?',
                [$token],
            )->row();
            $token = $alias['new_token'] ?? null;
        }

        return array_keys($tokens);
    }

    private function removeAnalyticsRows(): void
    {
        $tokens = $this->analyticsSessionTokens();
        $browserSessionIds = [];
        foreach ($tokens as $token) {
            $session = Database::sql('SELECT id FROM hilos_analytics_browser_session WHERE session_token = ?', [$token])->row();
            if ($session !== null) {
                $browserSessionIds[] = (int)$session['id'];
            }
        }

        if (isset($this->sessionId) || isset($this->actionKey)) {
            Database::sqlRun(
                'DELETE FROM hilos_analytics_person_event WHERE session_id = ? OR action_key = UNHEX(?)',
                [$this->sessionId ?? null, $this->actionKey ?? null],
            );
        }
        if (isset($this->actionKey)) {
            Database::sqlRun('DELETE FROM hilos_analytics_user_action_actor WHERE action_key = UNHEX(?)', [$this->actionKey]);
        }
        if (isset($this->acceptKey)) {
            Database::sqlRun('DELETE FROM hilos_analytics_ws_connection WHERE accept_key = ?', [$this->acceptKey]);
            Database::sqlRun('DELETE FROM hilos_analytics_journal_file WHERE node_id = ? AND file_name = ?', ['', $this->acceptKey]);
        }
        foreach ($browserSessionIds as $id) {
            Database::sqlRun('DELETE FROM hilos_analytics_browser_session WHERE id = ?', [$id]);
        }
        foreach ($tokens as $token) {
            Database::sqlRun('DELETE FROM hilos_analytics_browser_session_alias WHERE old_token = ?', [$token]);
        }
    }
}
