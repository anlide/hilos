<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Browser\Data\SelfConnectionBrowserData;
use Demo\Chat\Constants\ConnectionRuntimeConstants;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Core\Router\DTO\SelfConnectionSignalData;
use Demo\Chat\Files\ChatAttachmentUploadTarget;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Object\Item\User;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use Hilos\Utils\Helpers\TimeHelper;
use ReflectionMethod;
use ReflectionProperty;

/** The production chat worker over a runtime of the case's own; its agents are started by the master's frame. */
abstract class ChatProfilePageOwnerEnvironment extends RollbackIntegrationTestCase
{
    protected const string FIRST = 'chat-profile-owner-first';
    protected const string SECOND = 'chat-profile-owner-second';

    /** Writes the connections and the uploads the way their owners do on other workers. */
    private const string RUNTIME_WRITER = 'chat-profile-owner-runtime';

    protected AgentManager $agents;

    /** @var array<string, list<string>> Groups each tab was put into by the frames last taken */
    protected array $joins = [];

    private ?ChatDatabaseReader $databaseReader = null;
    private ?ChatPageRuntime $runtime = null;
    private ChatWorkerManager $worker;

    /** @var list<array{ReflectionProperty, array<string, mixed>}> Reader interest of the process before the case */
    private array $previousInterest = [];

    /** Mounts a worker that has declared its process-wide reads and holds no agent yet. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
        Hilos::$db->forgetLoadedDataForTest();
        $this->runtime = new ChatPageRuntime();
        // The claims other cases left stand for agents this worker does not run; the runtime fixture puts them back.
        foreach ([TruthSourceRegistry::class, RtTruthSourceRegistry::class] as $registry) {
            new ReflectionProperty($registry, 'sources')->setValue(null, []);
        }
        foreach (['states', 'byConsumer'] as $name) {
            $property = new ReflectionProperty(SourceInterestRegistry::class, $name);
            $this->previousInterest[] = [$property, $property->getValue()];
            $property->setValue(null, []);
        }
        $this->runtime->open(self::RUNTIME_WRITER, new SignalRouter(), self::RUNTIME_WRITER, adminView: false);
        ExecutionContext::setCurrentAgentId(null);
        RtTruthSourceRegistry::register(HilosUpload::RT_COLLECTION, TruthSourceKeys::all(), self::RUNTIME_WRITER);
        Hilos::$db->declareProcessWideReads();
        Hilos::$rt->declareProcessWideReads();

        $this->worker = new ChatWorkerManager(1);
        $this->agents = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($this->worker);
        Hilos::$browser->bindPageResender($this->worker);
        Hilos::$browser->bindSourceOwnerLocator($this->worker);
    }

    /** Returns the process to the state other cases expect. */
    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            static fn () => SourceInterestRegistry::readsWhatItMounts(),
            function (): void {
                foreach ($this->previousInterest as [$property, $value]) {
                    $property->setValue(null, $value);
                }
            },
            fn () => $this->runtime?->close(),
            fn () => $this->databaseReader?->restore(),
        );
    }

    /**
     * Starts the agent the page's own route names for a connection.
     *
     * @param ?int $userId Person behind the connection, or null for a guest
     * @return string Id of the started agent
     */
    protected function startOwner(?int $userId): string
    {
        $agentId = $userId === null
            ? $this->agents->buildAgentId(Hilos::getPageAgentIndexRoutes()[ProfilePage::PAGE]->fallbackAgentType, null)
            : $this->agents->buildAgentId(Hilos::getPageRoutes()[ProfilePage::PAGE], (string)$userId);
        self::assertNotNull($agentId);
        $this->receive(new AgentStartDTO($agentId, [self::FIRST, self::SECOND]));
        self::assertTrue($this->agents->hasAgent($agentId));

        return $agentId;
    }

    /**
     * @param string $agentId Agent the subscription is addressed to
     * @param string $tab Subscribing connection
     */
    protected function subscribe(string $agentId, string $tab): void
    {
        $this->deliver(
            $agentId, SignalTypeConstants::PAGE_SUBSCRIBE,
            new WebSocketPageSubscribeSignalDTO($tab, ProfilePage::PAGE),
            SignalSource::WEBSOCKET,
        );
    }

    /**
     * @param string $agentId Agent serving the tab
     * @param string $tab Connection leaving the page
     */
    protected function unsubscribe(string $agentId, string $tab): void
    {
        $this->deliver($agentId, SignalTypeConstants::PAGE_UNSUBSCRIBE, new WebSocketPageUnsubscribeSignalDTO($tab));
        $this->assertReleased($tab);
    }

    /**
     * Moves the first tab between owners the way the master does after its person changed.
     *
     * @param string $previous Agent the master releases
     * @param string $next Agent it asks to answer instead
     */
    protected function handoff(string $previous, string $next): void
    {
        self::assertNotNull(Hilos::$sr->pageSubscription(self::FIRST));
        $this->unsubscribe($previous, self::FIRST);
        $identity = PageHandoffIdentity::current(self::FIRST);
        self::assertNotNull($identity);
        $this->deliver(
            $next, SignalTypeConstants::PAGE_ACCESS_REASSESS,
            new WebSocketPageSubscribeSignalDTO(self::FIRST, ProfilePage::PAGE),
            meta: $identity->toMeta(),
        );
    }

    /**
     * Delivers a rename another worker wrote and ends the tick of this one.
     *
     * @param int $userId Person renamed
     * @param string $name New name
     */
    protected function rename(int $userId, string $name): void
    {
        self::storeName($userId, $name);
        $this->hearRename($userId, $name);
        $this->endTick();
    }

    /**
     * @param int $userId Person another worker renames
     * @param string $name New name
     */
    protected static function storeName(int $userId, string $name): void
    {
        Database::sql('UPDATE hilos_user SET name = ? WHERE id = ?', [$name, $userId]);
    }

    /**
     * @param int $userId Person renamed by another worker
     * @param string $name New name
     */
    protected function hearRename(int $userId, string $name): void
    {
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(HilosDbContext::users, (string)$userId, [User::name => $name])));
    }

    /** Sends the open pages what the worker heard, as the end of its tick does. */
    protected function endTick(): void
    {
        self::assertSame([], ExecutionContext::run(new ExecutionFrame(), static fn (): array => Hilos::$browser->flushToSignalRouter()));
    }

    /**
     * From here on the worker reads only what a master sends it: what is declared so far has arrived but for one copy,
     * and what is declared later is reported to the returned master and waited for.
     *
     * @param string $late RT collection whose copy is still on its way
     * @return ChatProfileOwnerMaster Master recording the worker's reports
     */
    protected function connectToMaster(string $late): ChatProfileOwnerMaster
    {
        $master = new ChatProfileOwnerMaster();
        self::markArrived(
            SourceInterestRegistry::collections(SourceChange::KIND_RT),
            SourceInterestRegistry::collections(SourceChange::KIND_DB),
            $late,
        );
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($this->worker, $master);
        SourceInterestRegistry::readsWhatIsDelivered();

        return $master;
    }

    /**
     * Sends the worker what it reported and handles the frames that waited for nothing else.
     *
     * @param WorkerSourceInterestDTO $report Collections the worker reads
     * @param ?string $late RT collection whose copy is still on its way, or null when all of them arrive
     */
    protected function answerReport(WorkerSourceInterestDTO $report, ?string $late = null): void
    {
        self::markArrived($report->rtCollections, $report->dbCollections, $late);
        // A pass of the worker's loop: it clears the execution context behind every frame, so it stands in no frame of the case.
        new ReflectionMethod(WorkerManager::class, 'releaseParkedFrames')->invoke($this->worker, microtime(true));
    }

    /**
     * @param string $tab Connection to open
     * @param ?int $userId Person signed in on it, or null for a guest
     * @return int Its session
     */
    protected function connect(string $tab, ?int $userId): int
    {
        $token = SessionToken::mint();
        $now = TimeHelper::nowMs();
        Database::sql('INSERT INTO hilos_session (token, created_at, last_seen_at, user_id) VALUES (?, ?, ?, ?)', [$token, $now, $now, $userId]);
        $sessionId = Database::lastInsertId();
        $this->runtime?->registerConnection($tab, $userId, $token, $sessionId);

        return $sessionId;
    }

    /** @param ?int $userId Person the first tab's session now belongs to, or null after a sign-out */
    protected function bindFirst(?int $userId): void
    {
        Database::sql('UPDATE hilos_session SET user_id = ? WHERE id = ?', [$userId, Hilos::$rt->connections[self::FIRST]->sessionId]);
        self::asRuntimeWriter(static fn () => Hilos::$rt->connections[self::FIRST]->actions->bindUser($userId));
    }

    /**
     * Leaves a tab with a draft whose last attachment was refused as a picture.
     *
     * @param string $tab Connection holding the draft
     * @param int $userId Person behind it
     * @param string $text Draft's text
     * @param string ...$filenames Its attachments, in order
     */
    protected static function refuseLastPicture(string $tab, int $userId, string $text, string ...$filenames): void
    {
        self::asRuntimeWriter(static function () use ($tab, $userId, $text, $filenames): void {
            foreach ($filenames as $filename) {
                Hilos::$rt->hilosUploads->actions->open(
                    $tab, "upload of {$filename}", ChatAttachmentUploadTarget::NAME, $userId, $filename, 'image/png', 1, "unused {$filename}",
                );
            }
            $uploads = array_map(static fn (string $filename): string => "upload of {$filename}", $filenames);
            Hilos::$rt->connections[$tab]->actions->startOutboundModeration($text, $uploads);
            Hilos::$rt->connections[$tab]->actions->failOutboundModeration(
                ConnectionRuntimeConstants::OUTBOUND_MODERATION_PHASE_REJECTED, 'violence', $uploads[array_key_last($uploads)],
            );
        });
    }

    /**
     * @param string $name Display name
     * @return int Id of the new person
     */
    protected static function person(string $name): int
    {
        Database::sql('INSERT INTO hilos_user (name, admin, block) VALUES (?, 0, 0)', [$name]);

        return Database::lastInsertId();
    }

    /** @return array<string, PageResponseSignalData|PageSubscriptionErrorSignalData> The one page frame each tab was sent, in the order of sending */
    protected function takeFrames(): array
    {
        $this->joins = [];
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch) {
                $this->joins[$signal->acceptKey][] = $signal->operation->group;
                continue;
            }
            $frame = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($frame instanceof PageResponseSignalData || $frame instanceof PageSubscriptionErrorSignalData) {
                $tab = $signal->data->targetAcceptKey;
                self::assertNotNull($tab);
                self::assertArrayNotHasKey($tab, $frames, 'One frame for a tab');
                $frames[$tab] = $frame;
            }
        }

        return $frames;
    }

    /**
     * Counts the SELECT statements of some work. The rollback scope asks for the session's SQL mode before every statement,
     * and that question is a SELECT too, so the count is taken off what counting alone costs, and zero means no statement at all.
     *
     * @param callable(): mixed $work Work to measure
     * @return int Zero when it made no statement, more otherwise
     */
    protected static function selectsOf(callable $work): int
    {
        $idle = self::selectCount();
        $before = self::selectCount();
        $work();

        return self::selectCount() - $before - ($before - $idle);
    }

    /** @return int SELECT statements made on the test connection so far */
    private static function selectCount(): int
    {
        return (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
    }

    /** @param string $tab Connection that must hold neither a subscription nor any source of its page */
    private function assertReleased(string $tab): void
    {
        self::assertNull(Hilos::$sr->pageSubscription($tab));
        foreach ([SourceChange::KIND_DB, SourceChange::KIND_RT] as $kind) {
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($tab), $kind));
        }
    }

    /**
     * @param string $agentId Agent addressed by the master
     * @param string $type Page signal type
     * @param SignalDataInterface $payload Page request
     * @param string $source Logical source of the request
     * @param array<string, int|string> $meta Handoff metadata
     */
    private function deliver(
        string $agentId,
        string $type,
        SignalDataInterface $payload,
        string $source = SignalSource::DAEMON,
        array $meta = [],
    ): void {
        $this->receive(new DaemonAgentMessageDTO($agentId, new SignalDTO(
            new SignalSource($source), new SignalType($type), new SignalName(ProfilePage::PAGE), $payload, $meta,
        )));
    }

    /** @param WorkerDTO $message Frame of the master, handled outside any agent */
    private function receive(WorkerDTO $message): void
    {
        ExecutionContext::run(new ExecutionFrame(), fn () => $this->worker->handleDaemonMessage($message));
    }

    /**
     * @param list<string> $rtCollections RT collections whose state arrived
     * @param list<string> $dbCollections DB collections whose word arrived
     * @param ?string $late RT collection to leave out
     */
    private static function markArrived(array $rtCollections, array $dbCollections, ?string $late): void
    {
        foreach ([
            SourceChange::KIND_RT => array_diff($rtCollections, [$late]),
            SourceChange::KIND_DB => $dbCollections,
        ] as $kind => $collectionKeys) {
            foreach ($collectionKeys as $collectionKey) {
                SourceInterestRegistry::markReady($kind, $collectionKey);
            }
        }
    }

    /** @param callable(): mixed $write Runtime write of an owner outside this worker */
    private static function asRuntimeWriter(callable $write): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::RUNTIME_WRITER), $write);
    }
}

/**
 * The profile root of chat is served by the agent of the person behind the tab, and by the users library for a guest (HIL-2701).
 *
 * Every frame goes through the production chat worker, and the agents are the ones the page's route names.
 */
#[IntegrationTest]
final class ChatProfilePageOwnerIntegrationTest extends ChatProfilePageOwnerEnvironment
{
    /** A guest is refused at the users library: nobody's agent is started for the page, and the tab joins no group. */
    public function testAGuestIsRefusedAtTheUsersLibrary(): void
    {
        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null);
        self::assertSame(HilosAgentType::HILOS_USERS_LIBRARY, $library);
        $this->takeFrames();

        $this->subscribe($library, self::FIRST);

        $this->assertRefusedGuest();
        self::assertSame([$library], array_keys($this->agents->getAgents()));
    }

    /**
     * Signing in, changing the account and signing out hand the open page to the next owner. The owner before is
     * released with the sources of the page, and a later change of its person reaches the tab no more.
     */
    public function testTheOpenPageFollowsThePersonOfItsTab(): void
    {
        $alex = self::person('Alex');
        $robin = self::person('Robin');
        $this->connect(self::FIRST, null);
        $library = $this->startOwner(null);
        $ofAlex = $this->startOwner($alex);
        $ofRobin = $this->startOwner($robin);
        $this->takeFrames();
        $this->subscribe($library, self::FIRST);
        $this->assertRefusedGuest();

        $this->bindFirst($alex);
        $this->handoff($library, $ofAlex);
        $this->assertAnsweredBy($alex, 'Alex');
        $this->rename($alex, 'Alexis');
        self::assertSame([$alex, 'Alexis'], self::personIn($this->takeFrames()[self::FIRST]));

        $this->bindFirst($robin);
        $this->handoff($ofAlex, $ofRobin);
        $this->assertAnsweredBy($robin, 'Robin');
        $this->rename($alex, 'Alexandra');
        self::assertSame([], $this->takeFrames(), 'The person before is heard no more');
        $this->rename($robin, 'Robyn');
        self::assertSame([$robin, 'Robyn'], self::personIn($this->takeFrames()[self::FIRST]));

        $this->bindFirst(null);
        $this->handoff($ofRobin, $library);
        $this->assertRefusedGuest();
        $this->rename($robin, 'Robert');
        self::assertSame([], $this->takeFrames(), 'Nobody is heard after the sign-out');
    }

    /**
     * Both tabs of a person hear a rename without one statement to the database, and each keeps the fields of its own
     * connection. The file name of its refused picture is read from the uploads, so the page waits for their copy.
     */
    public function testARenameReachesBothTabsWithoutAReadAndKeepsWhatIsTheirOwn(): void
    {
        $userId = self::person('Alex');
        $sessions = [self::FIRST => $this->connect(self::FIRST, $userId), self::SECOND => $this->connect(self::SECOND, $userId)];
        self::refuseLastPicture(self::FIRST, $userId, 'The harbor', 'harbor.png');
        self::refuseLastPicture(self::SECOND, $userId, 'Two of them', 'street.png', 'square.png');
        $owner = $this->startOwner($userId);
        $this->takeFrames();
        $master = $this->connectToMaster(HilosUpload::RT_COLLECTION);

        $this->subscribe($owner, self::FIRST);
        $this->subscribe($owner, self::SECOND);
        $this->answerReport($master->lastReport(), HilosUpload::RT_COLLECTION);
        self::assertSame([], $this->takeFrames(), 'Both tabs wait for the copy of the uploads');
        $this->answerReport($master->lastReport());

        $opened = array_map(self::selfConnection(...), $this->takeFrames());
        self::assertSame([self::FIRST, self::SECOND], array_keys($opened));
        foreach ([
            self::FIRST => ['The harbor', 'Message rejected: attachment 1 (harbor.png) looks violent.'],
            self::SECOND => ['Two of them', 'Message rejected: attachment 2 (square.png) looks violent.'],
        ] as $tab => [$text, $reason]) {
            self::assertSame($tab, $opened[$tab][SelfConnectionSignalData::acceptKey]);
            self::assertSame($sessions[$tab], $opened[$tab][SelfConnectionSignalData::sessionId]);
            self::assertSame('Alex', $opened[$tab][User::name]);
            self::assertSame($text, $opened[$tab][SelfConnectionSignalData::outboundModerationState]['text']);
            self::assertSame($reason, $opened[$tab][SelfConnectionSignalData::outboundModerationState]['reason']);
        }

        self::storeName($userId, 'Sasha');
        self::assertSame(0, self::selectsOf(fn () => $this->hearRename($userId, 'Sasha')), 'The fact reads nothing');
        // A rename drops the standing the access gate judges a person by. Those reads are the gate's, not the page's, so they are made here.
        self::assertGreaterThan(0, self::selectsOf(static fn () => AccountStandingResolver::of($userId)));
        self::assertSame(0, self::selectsOf(fn () => $this->endTick()), 'The answers read nothing');

        self::assertSame(
            array_map(static fn (array $connection): array => array_replace($connection, [User::name => 'Sasha']), $opened),
            array_map(self::selfConnection(...), $this->takeFrames()),
        );
    }

    /** A tab that leaves the page is released alone: the other tab of the same person stays subscribed and hears the next change. */
    public function testATabThatLeavesReleasesItsOwnSubscriptionOnly(): void
    {
        $userId = self::person('Alex');
        $this->connect(self::FIRST, $userId);
        $this->connect(self::SECOND, $userId);
        $owner = $this->startOwner($userId);
        $this->subscribe($owner, self::FIRST);
        $this->subscribe($owner, self::SECOND);
        $this->takeFrames();
        $this->rename($userId, 'Alexis');
        self::assertSame([self::FIRST, self::SECOND], array_keys($this->takeFrames()));
        $kept = Hilos::$sr->pageSubscription(self::SECOND);
        self::assertNotNull($kept);
        $reads = SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_RT);
        self::assertContains(HilosUpload::RT_COLLECTION, $reads);

        $this->unsubscribe($owner, self::FIRST);

        self::assertSame($kept, Hilos::$sr->pageSubscription(self::SECOND));
        self::assertSame($reads, SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page(self::SECOND), SourceChange::KIND_RT));
        $this->rename($userId, 'Sasha');
        $frames = $this->takeFrames();
        self::assertSame([self::SECOND], array_keys($frames));
        self::assertSame([$userId, 'Sasha'], self::personIn($frames[self::SECOND]));
    }

    /** The first tab was sent the refusal of a guest and nothing else, and its subscription stays with the users library. */
    private function assertRefusedGuest(): void
    {
        $frames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frames));
        $refusal = $frames[self::FIRST];
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $refusal);
        self::assertSame(
            [ProfilePage::PAGE, HttpConstants::HTTP_UNAUTHORIZED, 'unauthorized'],
            [$refusal->page, $refusal->httpCode, $refusal->errorCode],
        );
        self::assertSame([], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USERS_LIBRARY, null);
    }

    /**
     * The first tab was answered as this person by their own agent, and joined to this person's groups alone.
     *
     * @param int $userId Person the tab is signed in as
     * @param string $name Their name
     */
    private function assertAnsweredBy(int $userId, string $name): void
    {
        $frames = $this->takeFrames();
        self::assertSame([self::FIRST], array_keys($frames));
        self::assertSame([$userId, $name], self::personIn($frames[self::FIRST]));
        self::assertSame([self::FIRST => [SecondFactorGroup::forUser($userId), AccountDeletionGroup::forUser($userId)]], $this->joins);
        $this->assertServedBy(HilosAgentType::HILOS_USER, (string)$userId);
    }

    /**
     * @param string $agentType Type of the agent the first tab's subscription must name
     * @param ?string $agentIndex Its instance, or null for the users library
     */
    private function assertServedBy(string $agentType, ?string $agentIndex): void
    {
        $subscription = Hilos::$sr->pageSubscription(self::FIRST);
        self::assertSame(
            [ProfilePage::PAGE, $agentType, $agentIndex],
            [$subscription?->page, $subscription?->agentType, $subscription?->agentIndex],
        );
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return array{int, string} Person the tab is shown as its own, and their name
     */
    private static function personIn(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): array
    {
        $connection = self::selfConnection($frame);

        return [$connection[SelfConnectionSignalData::userId], $connection[User::name]];
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @return array<string, mixed> The tab's own connection as the wire carries it
     */
    private static function selfConnection(PageResponseSignalData|PageSubscriptionErrorSignalData $frame): array
    {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame(ProfilePage::PAGE, $frame->pageKey);

        return PageResponseSignalData::fromArray($frame->toArray())->payload->data[SelfConnectionBrowserData::DATA];
    }
}

/** A master that is always connected and keeps what the worker sends it. */
final class ChatProfileOwnerMaster extends WorkerDaemonClient
{
    /** @var list<WorkerSourceInterestDTO> Reports of what the worker reads, in order */
    private array $reports = [];

    /** @param WorkerDTO|array<string, mixed> $data Frame of the worker */
    public function send(WorkerDTO|array $data): void
    {
        if ($data instanceof WorkerSourceInterestDTO) {
            $this->reports[] = $data;
        }
    }

    /** @return bool Always true: the link of the case never drops */
    public function isConnected(): bool
    {
        return true;
    }

    /** @return WorkerSourceInterestDTO What the worker last said it reads */
    public function lastReport(): WorkerSourceInterestDTO
    {
        return $this->reports[array_key_last($this->reports)];
    }
}
