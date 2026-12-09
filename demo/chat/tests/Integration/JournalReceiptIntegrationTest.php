<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Closure;
use Demo\Chat\Database\Database;
use Demo\Chat\Database\Settings\SettingsCatalog;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Error;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\DatabaseNames;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database as FrameworkDatabase;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Entity\Item\ChangeLogEntry as EntityChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt as EntityChangeLogReceipt;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\SqlRuntime\DataTooLongException;
use Hilos\Database\Migration;
use Hilos\Database\MysqlClientErrorCode;
use Hilos\Database\Object\Collection\ChangeLogReceipts;
use Hilos\Database\Object\Objects;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\TriggerCatalog;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** Real journal triggers and migration files under the receipt scope. */
final class JournalReceiptIntegrationTest extends IntegrationTestCase
{
    private const string KEY_PREFIX = 'journal.receipt.hil1449.';

    /** First file on an empty disposable track. */
    private const int EARLY_MIGRATION_INDEX = 1;

    private const string EARLY_PROBE_TABLE = 'early_receipt_probe';

    private const string WRITER_AGENT_ID = 'receipt-orm-writer';

    private const string INITIATOR_AGENT_ID = 'receipt-orm-initiator';

    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    /** @var array<string, int> Journal high water marks before the case */
    private array $baseline = [];

    private ?TriggerFixtureState $triggerFixture = null;

    private bool $triggerInstallationStarted = false;

    /** @var list<array<string, mixed>> Trigger definitions present before this case */
    private array $originalTriggers = [];

    private ?string $migrationRoot = null;

    /** @var list<int> Test people, removed after their sessions */
    private array $userIds = [];

    /** @var list<int> Test sessions */
    private array $sessionIds = [];

    private ?ChatPageRuntime $runtime = null;

    protected function setUp(): void
    {
        $this->runtime = new ChatPageRuntime();
        parent::setUp();
        $this->triggerFixture = new TriggerFixtureState();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->originalTriggers = TriggerCatalog::read();
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql("SELECT COALESCE(MAX(`id`), 0) AS `id` FROM {$database}.`{$table}`");
            $this->baseline[$table] = (int) Database::field('id');
        }
        $this->triggerInstallationStarted = true;
        JournalTriggerInstaller::apply();
    }

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if (!$this->triggerInstallationStarted) {
                    return;
                }
                $rows = [];
                foreach ($this->sessionIds as $id) {
                    $rows[] = static function () use ($id): void {
                        if (isset(Hilos::$db->sessions[$id])) {
                            Hilos::$db->sessions[$id]->actions->delete();
                        }
                    };
                }
                foreach ($this->userIds as $id) {
                    $rows[] = static function () use ($id): void {
                        if (isset(Hilos::$db->users[$id])) {
                            Hilos::$db->users[$id]->actions->delete();
                        }
                    };
                }
                $rows[] = static fn () => Database::sqlRun('DELETE FROM `hilos_setting` WHERE `key` LIKE ?', [self::KEY_PREFIX . '%']);
                TriggerFixtureState::cleanUpJournal($this->baseline, ...$rows);
            },
            fn () => $this->triggerFixture?->restoreAfter($this->triggerInstallationStarted
                ? fn () => TriggerCatalog::replace($this->originalTriggers)
                : null),
            function (): void {
                if ($this->migrationRoot !== null) {
                    FixtureCleanup::removeTree($this->migrationRoot);
                }
            },
            fn () => parent::tearDown(),
            fn () => $this->runtime?->close(),
        );
    }

    public function testWebReceiptCarriesBothPeopleAndDoesNotLeakToTheNextAction(): void
    {
        $firstId = JournalReceiptScope::run(
            JournalReceiptData::web(11, 22, 31, 'setting.first', 'test-agent'),
            function (): ?int {
                Database::sqlRun('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                    [self::KEY_PREFIX . 'first', 'string', 'first']);
                return JournalReceiptScope::currentId();
            },
        );
        $this->assertNotNull($firstId);
        $this->assertNull(JournalReceiptScope::currentId());

        $secondId = JournalReceiptScope::run(
            JournalReceiptData::web(44, null, 32, 'setting.second', 'test-agent'),
            function (): ?int {
                Database::sqlRun('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                    [self::KEY_PREFIX . 'second', 'string', 'second']);
                return JournalReceiptScope::currentId();
            },
        );
        $this->assertNotNull($secondId);
        $this->assertNotSame($firstId, $secondId);
        $this->assertSame(['11', '22', '31', 'web', 'setting.first', 'test-agent', 'session #31'],
            $this->receiptFields($firstId));
        $this->assertSame(['44', null, '32', 'web', 'setting.second', 'test-agent', 'session #32'],
            $this->receiptFields($secondId));
        $this->assertSame(1, $this->logCount($firstId));
        $this->assertSame(1, $this->logCount($secondId));
        Database::sql('SELECT @hilos_receipt AS `id`');
        $this->assertNull(Database::field('id'));
    }

    public function testRouterAttributesImpersonationAndLeavesRefusalsAndNoOpsEmpty(): void
    {
        $this->runtime->open(self::INTEGRATION_WRITER, new JournalReceiptSyncRouter(), self::INTEGRATION_WRITER, adminView: false);
        $administratorId = $this->newUser();
        $subjectId = $this->newUser();
        $otherId = $this->newUser();
        $firstSession = $this->newSession('receipt-ak-one', $subjectId, $administratorId);
        $secondSession = $this->newSession('receipt-ak-two', $otherId);

        $router = new PageSignalRouter(
            new JournalReceiptTestPageFactory(new JournalReceiptTestAgent()),
            new ActionRouteConfig([
                JournalReceiptTestPage::WRITE_ACTION => JournalReceiptTestPage::PAGE,
                JournalReceiptTestPage::NOOP_ACTION => JournalReceiptTestPage::PAGE,
                JournalReceiptTestPage::FAIL_ACTION => JournalReceiptTestPage::PAGE,
            ]),
        );
        $previousAgent = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId('receipt-agent');
        try {
            foreach (['receipt-ak-one', 'receipt-ak-two'] as $acceptKey) {
                $router->dispatchAction(new WebSocketActionSignalDTO(
                    $acceptKey, JournalReceiptTestPage::WRITE_ACTION, [], 'request-' . $acceptKey,
                ), 'websocket');
            }
            $router->dispatchAction(new WebSocketActionSignalDTO(
                'receipt-ak-one', JournalReceiptTestPage::NOOP_ACTION, [], 'request-noop',
            ), 'websocket');
            $router->dispatchAction(new WebSocketActionSignalDTO(
                'receipt-ak-one', JournalReceiptTestPage::FAIL_ACTION, [], 'request-fail',
            ), 'websocket');
            $router->dispatchAction(new WebSocketActionSignalDTO(
                'receipt-ak-guest', JournalReceiptTestPage::WRITE_ACTION, [], 'request-denied',
            ), 'websocket');
        } finally {
            ExecutionContext::setCurrentAgentId($previousAgent);
        }

        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT `id` FROM {$database}.`hilos_change_log_receipt` WHERE `id` > ? ORDER BY `id`",
            [$this->baseline['hilos_change_log_receipt']]);
        $rows = Database::rows();
        $this->assertCount(2, $rows);
        $this->assertSame([
            (string) $administratorId, (string) $subjectId, (string) $firstSession,
            'web', JournalReceiptTestPage::WRITE_ACTION, 'receipt-agent', 'session #' . $firstSession,
        ], $this->receiptFields((int) $rows[0]['id']));
        $this->assertSame([
            (string) $otherId, null, (string) $secondSession,
            'web', JournalReceiptTestPage::WRITE_ACTION, 'receipt-agent', 'session #' . $secondSession,
        ], $this->receiptFields((int) $rows[1]['id']));
        $this->assertSame(1, $this->logCount((int) $rows[0]['id']));
        $this->assertSame(1, $this->logCount((int) $rows[1]['id']));
    }

    /**
     * @param bool $partial Whether the fixture stops before its first RT registration
     */
    #[DataProvider('receiptRuntimeExits')]
    public function testReceiptCleanupReturnsTheIncomingWriterAndQueue(bool $partial): void
    {
        $outer = new ChatPageRuntime();
        $leaf = new self(__FUNCTION__);
        $incoming = new SignalRouter();
        $outerAnnouncement = new RuntimeException('An outer announcement is awaiting handler cleanup');
        $nextAnnouncement = new RuntimeException('The outer ORM commit released its announcement');
        FixtureCleanup::run(
            function () use ($outer, $leaf, $incoming, $partial, $outerAnnouncement, $nextAnnouncement): void {
                $outer->open('receipt-surrounding-connections', new SignalRouter(), self::INTEGRATION_WRITER);
                $outer->registerConnection('receipt-surrounding-browser', null);
                $outer->setAdminView(true);
                Hilos::initSignalRouter($incoming);
                $incoming->queueDbSyncSignal(SignalConstants::DB_SYNC_DELETED, new DbSyncDeletedSignalData(HilosDbContext::users, '101'));
                $incoming->queueDbSyncSignal(SignalConstants::DB_SYNC_DELETED, new DbSyncDeletedSignalData(HilosDbContext::users, '102'));
                self::assertSame(2, $incoming->getQueuedSignalCount());
                $contexts = [Hilos::$rt, Hilos::$browser, Hilos::$sr];
                $claims = [
                    new ReflectionProperty(TruthSourceRegistry::class, 'sources'),
                    new ReflectionProperty(RtTruthSourceRegistry::class, 'sources'),
                ];
                $originalClaims = array_map(static fn (ReflectionProperty $property) => $property->getValue(), $claims);
                Database::transaction(DatabaseNames::PRIMARY, static function () use ($outerAnnouncement): void {
                    Database::afterCommit(static fn () => throw $outerAnnouncement);
                });

                Database::transaction(DatabaseNames::PRIMARY, function () use (
                    $leaf, $partial, $nextAnnouncement, $contexts, $claims, $originalClaims, $incoming,
                ): void {
                    // This transaction stays lazy until the outer case writes through its own handler again.
                    Database::afterCommit(static fn () => throw $nextAnnouncement);
                    $this->assertNestedReceiptCase($leaf, $partial);
                    self::assertTrue(Database::hasOpenTransactions());
                    self::assertSame(self::INTEGRATION_WRITER, ExecutionContext::currentAgentId());
                    self::assertSame($contexts, [Hilos::$rt, Hilos::$browser, Hilos::$sr]);
                    self::assertSame($originalClaims, array_map(static fn (ReflectionProperty $property) => $property->getValue(), $claims));
                    self::assertTrue(isset(Hilos::$rt->connections['receipt-surrounding-browser']));
                    self::assertTrue(Hilos::$rt->hilosAdminViewModeRuntime->enabled);
                    self::assertSame('101', $incoming->getNextQueuedSignal()?->data->idString);
                    self::assertSame('102', $incoming->getNextQueuedSignal()?->data->idString);
                    self::assertNull($incoming->getNextQueuedSignal());
                    $nextUser = $this->newUser();
                    self::assertTrue(isset(Hilos::$db->users[$nextUser]));
                    Hilos::$db->users[$nextUser]->actions->delete();
                });
            },
            static function () use ($outerAnnouncement, $nextAnnouncement): void {
                $owed = Database::handlerEnd();
                Database::handlerStart();
                self::assertSame([$outerAnnouncement, $nextAnnouncement],
                    array_map(static fn (Throwable $failure) => $failure->getPrevious(), $owed));
            },
            $outer->close(...),
        );
    }

    /**
     * @param self $leaf Receipt case using its own database slots and handler
     * @param bool $partial Whether the leaf stops before registering its connection
     */
    private function assertNestedReceiptCase(self $leaf, bool $partial): void
    {
        $pair = new ChatDatabasePair();
        $incoming = Hilos::$sr;
        $pairRouter = new SignalRouter();
        FixtureCleanup::run(
            static function () use ($pair, $leaf, $partial, $incoming, $pairRouter): void {
                Hilos::$sr = $pairRouter;
                $pair->open();
                $pair->migrateProject();
                Hilos::$sr = $incoming;
                $interrupted = new RuntimeException('Receipt fixture stopped before registering its connection');
                $userId = null;
                $sessionId = null;
                try {
                    FixtureCleanup::run(
                        static function () use ($leaf, $partial, $interrupted, &$userId, &$sessionId): void {
                            $leaf->setUp();
                            $leaf->runtime->open(
                                self::INTEGRATION_WRITER, new JournalReceiptSyncRouter(), self::INTEGRATION_WRITER, adminView: false,
                            );
                            $userId = $leaf->newUser();
                            if ($partial) {
                                throw $interrupted;
                            }
                            $sessionId = $leaf->newSession('receipt-nested-browser', $userId);
                            self::assertTrue(isset(Hilos::$rt->connections['receipt-nested-browser']));
                        },
                        $leaf->tearDown(...),
                    );
                    self::assertFalse($partial, 'The fixture interruption must survive cleanup');
                } catch (RuntimeException $caught) {
                    self::assertSame($interrupted, $caught);
                }
                self::assertSame($incoming, Hilos::$sr);
                self::assertNotNull($userId);
                self::assertFalse(isset(Hilos::$db->users[$userId]));
                if (!$partial) {
                    self::assertNotNull($sessionId);
                    self::assertFalse(isset(Hilos::$db->sessions[$sessionId]));
                }
            },
            static fn () => Hilos::$sr = $pairRouter,
            $pair->close(...),
            $pair->close(...),
            static fn () => Hilos::$sr = $incoming,
        );
    }

    /** @return iterable<string, array{bool}> Completed and interrupted browser cases */
    public static function receiptRuntimeExits(): iterable
    {
        yield 'normal' => [false];
        yield 'partial' => [true];
    }

    /** A delete blocked by a dependent row leaves the first failure and allows the other delete to run. */
    public function testSettingsWriterReturnsTheIncomingGrantAndKeepsTheBodyFailure(): void
    {
        $this->withIsolatedJournal(function (): void {
            $blocked = self::KEY_PREFIX . 'blocked-cleanup';
            $removable = self::KEY_PREFIX . 'independent-cleanup';
            $other = self::KEY_PREFIX . 'incoming-claim';
            $previousWriter = ExecutionContext::currentAgentId();
            $previousRouter = Hilos::$sr;
            $sources = new ReflectionProperty(TruthSourceRegistry::class, 'sources');
            $previousClaims = $sources->getValue();
            $router = new SignalRouter();
            $interrupted = new RuntimeException('Settings fixture stopped after creating both keys');
            FixtureCleanup::run(
                function () use ($blocked, $removable, $other, $router, $sources, $interrupted): void {
                    Database::sql('CREATE TABLE receipt_setting_reference (setting_id INT UNSIGNED NOT NULL, '
                        . 'FOREIGN KEY (setting_id) REFERENCES hilos_setting (id))');
                    TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::listed($other), self::WRITER_AGENT_ID,
                        TruthSourceOperations::of(TruthSourceOperation::Update));
                    TruthSourceRegistry::register(HilosDbContext::users, TruthSourceKeys::listed('101'), self::WRITER_AGENT_ID,
                        TruthSourceOperations::of(TruthSourceOperation::Remove));
                    $incomingClaims = $sources->getValue();
                    ExecutionContext::setCurrentAgentId(self::WRITER_AGENT_ID);
                    Hilos::initSignalRouter($router);
                    $router->queueDbSyncSignal(SignalConstants::DB_SYNC_DELETED, new DbSyncDeletedSignalData(HilosDbContext::users, '101'));

                    $caught = null;
                    try {
                        $this->withSettingsWriter(function () use ($blocked, $removable, $router, $interrupted): void {
                            self::assertNotSame($router, Hilos::$sr);
                            Database::sqlRun('INSERT INTO receipt_setting_reference (setting_id) VALUES (?)', [$this->createSetting($blocked)]);
                            $this->createSetting($removable);
                            throw $interrupted;
                        }, [$blocked, $removable]);
                    } catch (Throwable $failure) {
                        $caught = $failure;
                    }

                    self::assertSame($interrupted, $caught);
                    self::assertSame($incomingClaims, $sources->getValue());
                    self::assertSame(self::WRITER_AGENT_ID, ExecutionContext::currentAgentId());
                    self::assertSame($router, Hilos::$sr);
                    self::assertSame('101', $router->getNextQueuedSignal()?->data->idString);
                    self::assertNull($router->getNextQueuedSignal());
                    self::assertSame([['key' => $blocked]], Database::sql(
                        'SELECT `key` FROM hilos_setting WHERE `key` IN (?, ?)', [$blocked, $removable],
                    )->rows());
                },
                static fn () => $sources->setValue(null, $previousClaims),
                static fn () => ExecutionContext::setCurrentAgentId($previousWriter),
                static fn () => Hilos::$sr = $previousRouter,
            );
        }, migrated: true);
    }

    /** Real ORM frames keep their attribution on every transport and clear it after the scope. */
    public function testOrmRowFramesCarryReceiptAndWriterThroughTransportWithoutLeaking(): void
    {
        $key = self::KEY_PREFIX . 'orm-transport';
        $this->withSettingsWriter(function () use ($key): void {
            $rowId = null;
            $receiptId = JournalReceiptScope::run(
                JournalReceiptData::agent('setting.orm-transport', self::INITIATOR_AGENT_ID),
                function () use ($key, &$rowId): ?int {
                    $rowId = $this->writeSettingLifecycle($key);
                    return JournalReceiptScope::currentId();
                },
            );
            $this->assertNotNull($receiptId);
            $this->assertNotNull($rowId);
            $this->assertNull(JournalReceiptScope::currentId());
            $this->assertSame(3, $this->logCount($receiptId));
            $frames = $this->drainDbFrames();
            $this->assertCount(5, $frames);
            $this->assertReceiptStoredFrame(
                $frames[0],
                SignalConstants::DB_SYNC_CREATED,
                $receiptId,
                'setting.orm-transport',
                null,
                null,
            );
            $this->assertReceiptHoldReleased($frames[4], $receiptId);
            $settings = [$frames[1], $frames[2], $frames[3]];
            $this->assertSettingLifecycleFrames($settings, $key, $rowId, $receiptId, self::WRITER_AGENT_ID);
            foreach ($frames as $frame) {
                $this->assertTransportPreservesFrame($frame);
            }

            $nextRowId = $this->writeSettingLifecycle($key);
            $this->assertNotSame($rowId, $nextRowId);
            $frames = $this->drainSettingsFrames();
            $this->assertSettingLifecycleFrames($frames, $key, $nextRowId, null, null);
            foreach ($frames as $frame) {
                $this->assertTransportPreservesFrame($frame);
            }
        }, [$key]);
    }

    /** A nested receipt replaces the outer one only for its own write. */
    public function testNestedOrmWritesUseTheCurrentReceiptAndRestoreTheOuterOne(): void
    {
        $key = self::KEY_PREFIX . 'orm-nested';
        $this->withSettingsWriter(function () use ($key): void {
            $innerId = null;
            $rowId = null;
            $outerId = JournalReceiptScope::run(
                JournalReceiptData::agent('setting.orm-outer', self::INITIATOR_AGENT_ID),
                function () use ($key, &$innerId, &$rowId): ?int {
                    $outerId = JournalReceiptScope::currentId();
                    $rowId = $this->createSetting($key);
                    $innerId = JournalReceiptScope::run(
                        JournalReceiptData::agent('setting.orm-inner', self::INITIATOR_AGENT_ID),
                        static function () use ($key): ?int {
                            Hilos::$db->settings[$key]->actions->updateValue('after');
                            return JournalReceiptScope::currentId();
                        },
                    );
                    $this->assertSame($outerId, JournalReceiptScope::currentId());
                    Hilos::$db->settings[$key]->actions->delete();
                    return $outerId;
                },
            );
            $this->assertNotNull($outerId);
            $this->assertNotNull($innerId);
            $this->assertNotNull($rowId);
            $this->assertNotSame($outerId, $innerId);
            $this->assertNull(JournalReceiptScope::currentId());
            $frames = $this->drainDbFrames();
            $this->assertCount(7, $frames);
            $this->assertReceiptStoredFrame(
                $frames[0],
                SignalConstants::DB_SYNC_CREATED,
                $outerId,
                'setting.orm-outer',
                null,
                null,
            );
            $this->assertSettingsFrame($frames[1], SignalConstants::DB_SYNC_CREATED, $rowId, $outerId, self::WRITER_AGENT_ID);
            $this->assertReceiptStoredFrame(
                $frames[2],
                SignalConstants::DB_SYNC_CREATED,
                $innerId,
                'setting.orm-inner',
                $outerId,
                'journal_receipt_scope:',
            );
            $this->assertSettingsFrame($frames[3], SignalConstants::DB_SYNC_UPDATED, $rowId, $innerId, self::WRITER_AGENT_ID);
            $this->assertReceiptHoldReleased($frames[4], $innerId, $outerId);
            $this->assertSettingsFrame($frames[5], SignalConstants::DB_SYNC_DELETED, $rowId, $outerId, self::WRITER_AGENT_ID);
            $this->assertReceiptHoldReleased($frames[6], $outerId);
            $this->assertSame(2, $this->logCount($outerId));
            $this->assertSame(1, $this->logCount($innerId));
        }, [$key]);
    }

    /** A handed-over receipt belongs to the initiator; the row frames name the executing writer. */
    public function testJoinedOrmWritesKeepTheReceiptAndNameTheReceivingAgent(): void
    {
        $key = self::KEY_PREFIX . 'orm-joined';
        $this->withSettingsWriter(function () use ($key): void {
            ExecutionContext::setCurrentAgentId(self::INITIATOR_AGENT_ID);
            $receiptId = JournalReceiptScope::run(
                JournalReceiptData::agent('setting.orm-handover', self::INITIATOR_AGENT_ID),
                static fn (): ?int => JournalReceiptScope::stampHandover(),
            );
            $this->assertNotNull($receiptId);
            $this->assertNull(JournalReceiptScope::currentId());
            $this->assertSame([
                null, null, null, 'agent', 'setting.orm-handover', self::INITIATOR_AGENT_ID, self::INITIATOR_AGENT_ID,
            ], $this->receiptFields($receiptId));

            ExecutionContext::setCurrentAgentId(self::WRITER_AGENT_ID);
            $rowId = JournalReceiptScope::join($receiptId, self::WRITER_AGENT_ID, function () use ($key, $receiptId): int {
                $this->assertSame($receiptId, JournalReceiptScope::currentId());
                return $this->writeSettingLifecycle($key);
            });
            $this->assertNull(JournalReceiptScope::currentId());
            $this->assertSame(3, $this->logCount($receiptId));
            $frames = $this->drainDbFrames();
            $this->assertCount(5, $frames);
            $this->assertReceiptStoredFrame(
                $frames[0],
                SignalConstants::DB_SYNC_CREATED,
                $receiptId,
                'setting.orm-handover',
                null,
                null,
            );
            $this->assertSettingLifecycleFrames(
                [$frames[1], $frames[2], $frames[3]],
                $key,
                $rowId,
                $receiptId,
                self::WRITER_AGENT_ID,
            );
            $this->assertReceiptHoldReleased($frames[4], $receiptId);
            $this->assertSame([
                null, null, null, 'agent', 'setting.orm-handover', self::INITIATOR_AGENT_ID, self::INITIATOR_AGENT_ID,
            ], $this->receiptFields($receiptId));
            Hilos::$sr->deliverTo();
            $this->assertSame([
                null, null, null, 'agent', 'setting.orm-handover', self::WRITER_AGENT_ID, self::INITIATOR_AGENT_ID,
            ], $this->receiptFields($receiptId));
            $attribution = $this->drainDbFrames();
            $this->assertCount(1, $attribution);
            $this->assertReceiptUpdatedFrame($attribution[0], $receiptId, [
                EntityChangeLogReceipt::agent => self::WRITER_AGENT_ID,
            ], []);
        }, [$key]);
    }

    /** A receipt outside an agent callback retains its number without inventing a writer. */
    public function testOrmWritesWithoutAnAgentCarryTheReceiptAndANullWriter(): void
    {
        $key = self::KEY_PREFIX . 'orm-no-agent';
        $this->withSettingsWriter(function () use ($key): void {
            ExecutionContext::setCurrentAgentId(null);
            $rowId = null;
            $receiptId = JournalReceiptScope::run(
                JournalReceiptData::agent('setting.orm-no-agent', self::INITIATOR_AGENT_ID),
                function () use ($key, &$rowId): ?int {
                    $rowId = $this->writeSettingLifecycle($key);
                    return JournalReceiptScope::currentId();
                },
            );
            $this->assertNotNull($receiptId);
            $this->assertNotNull($rowId);
            $this->assertSame(3, $this->logCount($receiptId));
            $frames = $this->drainDbFrames();
            $this->assertCount(5, $frames);
            $this->assertReceiptStoredFrame(
                $frames[0],
                SignalConstants::DB_SYNC_CREATED,
                $receiptId,
                'setting.orm-no-agent',
                null,
                null,
            );
            $this->assertSettingLifecycleFrames(
                [$frames[1], $frames[2], $frames[3]],
                $key,
                $rowId,
                $receiptId,
                null,
            );
            $this->assertReceiptHoldReleased($frames[4], $receiptId);
        }, [$key]);
    }

    /** afterCommit releases the snapshots taken before both the receipt and agent changed. */
    public function testCommitReleasesOrmFramesWithTheOriginalReceiptAndWriter(): void
    {
        $key = self::KEY_PREFIX . 'orm-commit';
        $this->withSettingsWriter(function () use ($key): void {
            $rowId = null;
            Database::transactionStart();
            try {
                $receiptId = JournalReceiptScope::run(
                    JournalReceiptData::agent('setting.orm-commit', self::INITIATOR_AGENT_ID),
                    function () use ($key, &$rowId): ?int {
                        $rowId = $this->writeSettingLifecycle($key);
                        return JournalReceiptScope::currentId();
                    },
                );
                $this->assertNotNull($receiptId);
                $this->assertNotNull($rowId);
                $this->assertNull(JournalReceiptScope::currentId());
                ExecutionContext::setCurrentAgentId(self::INITIATOR_AGENT_ID);
                $this->assertSame([], $this->drainSettingsFrames());
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }

            $frames = $this->drainDbFrames();
            $this->assertCount(5, $frames);
            $this->assertReceiptStoredFrame(
                $frames[0],
                SignalConstants::DB_SYNC_CREATED,
                $receiptId,
                'setting.orm-commit',
                null,
                null,
            );
            $this->assertReceiptHoldReleased($frames[4], $receiptId);
            $settings = [$frames[1], $frames[2], $frames[3]];
            $this->assertSettingLifecycleFrames($settings, $key, $rowId, $receiptId, self::WRITER_AGENT_ID);
            foreach ($frames as $frame) {
                $this->assertTransportPreservesFrame($frame);
                $this->assertTrue(Hilos::$sr->shouldSkipDbSyncApply($frame->data->emitter));
            }
            $this->assertSame(3, $this->logCount($receiptId));
        }, [$key]);
    }

    /** Rollback discards all three row frames. */
    public function testRollbackDropsOrmFrames(): void
    {
        $key = self::KEY_PREFIX . 'orm-rollback';
        $this->withSettingsWriter(function () use ($key): void {
            $rowId = null;
            Database::transactionStart();
            try {
                $receiptId = JournalReceiptScope::run(
                    JournalReceiptData::agent('setting.orm-rollback', self::INITIATOR_AGENT_ID),
                    function () use ($key, &$rowId): ?int {
                        $rowId = $this->writeSettingLifecycle($key);
                        return JournalReceiptScope::currentId();
                    },
                );
                $this->assertNotNull($receiptId);
                $this->assertNotNull($rowId);
                $this->assertNull(JournalReceiptScope::currentId());
                ExecutionContext::setCurrentAgentId(self::INITIATOR_AGENT_ID);
                $this->assertSame([], $this->drainSettingsFrames());
                Database::transactionRollback();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }

            $this->assertSame([], $this->drainSettingsFrames());
            $this->assertArrayNotHasKey($key, Hilos::$db->settings);
            $this->assertNull($this->receiptFields($receiptId));
            $this->assertSame(0, $this->logCount($receiptId));
        }, [$key]);
    }

    /** A no-op update and an INSERT refused by MySQL must not announce a row change. */
    public function testNoOpAndFailedOrmSqlQueueNoFrames(): void
    {
        $key = self::KEY_PREFIX . 'orm-noop';
        $tooLongKey = self::KEY_PREFIX . str_repeat('x', 101);
        $this->withSettingsWriter(function () use ($key, $tooLongKey): void {
            $this->createSetting($key);
            $this->assertCount(1, $this->drainSettingsFrames());
            $emptyId = JournalReceiptScope::run(
                JournalReceiptData::agent('setting.orm-noop', self::INITIATOR_AGENT_ID),
                static function () use ($key): ?int {
                    Hilos::$db->settings[$key]->actions->updateValue('before');
                    return JournalReceiptScope::currentId();
                },
            );
            $this->assertNotNull($emptyId);
            $emptyFrames = $this->drainDbFrames();
            $this->assertCount(3, $emptyFrames);
            $this->assertReceiptStoredFrame(
                $emptyFrames[0],
                SignalConstants::DB_SYNC_CREATED,
                $emptyId,
                'setting.orm-noop',
                null,
                null,
            );
            $this->assertReceiptHoldReleased($emptyFrames[1], $emptyId);
            $this->assertReceiptStoredFrame(
                $emptyFrames[2],
                SignalConstants::DB_SYNC_DELETED,
                $emptyId,
                'setting.orm-noop',
                null,
                null,
            );
            $this->assertNull($this->receiptFields($emptyId));
            $this->assertSame(0, $this->logCount($emptyId));

            $failedId = null;
            try {
                JournalReceiptScope::run(
                    JournalReceiptData::agent('setting.orm-failed', self::INITIATOR_AGENT_ID),
                    function () use ($tooLongKey, &$failedId): void {
                        $failedId = JournalReceiptScope::currentId();
                        $this->createSetting($tooLongKey);
                    },
                );
                self::fail('MySQL must refuse an orphan key wider than hilos_setting.key');
            } catch (DataTooLongException) {
                $this->assertNotNull($failedId);
            }
            $this->assertNull(JournalReceiptScope::currentId());
            $failedFrames = $this->drainDbFrames();
            $this->assertCount(3, $failedFrames);
            $this->assertReceiptStoredFrame(
                $failedFrames[0],
                SignalConstants::DB_SYNC_CREATED,
                $failedId,
                'setting.orm-failed',
                null,
                null,
            );
            $this->assertReceiptHoldReleased($failedFrames[1], $failedId);
            $this->assertReceiptStoredFrame(
                $failedFrames[2],
                SignalConstants::DB_SYNC_DELETED,
                $failedId,
                'setting.orm-failed',
                null,
                null,
            );
            $this->assertArrayNotHasKey($tooLongKey, Hilos::$db->settings);
            $this->assertNull($this->receiptFields($failedId));
            $this->assertSame(0, $this->logCount($failedId));
        }, [$key, $tooLongKey]);
    }

    public function testNoOpAndErrorLeaveOnlyReceiptsWithJournalRows(): void
    {
        Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
            [self::KEY_PREFIX . 'noop', 'string', 'unchanged']);
        $emptyId = JournalReceiptScope::run(
            JournalReceiptData::web(11, null, 31, 'setting.noop', null),
            static function (): ?int {
                Database::sql('UPDATE `hilos_setting` SET `value` = `value` WHERE `key` = ?',
                    [self::KEY_PREFIX . 'noop']);
                return JournalReceiptScope::currentId();
            },
        );
        $this->assertNotNull($emptyId);
        $this->assertNull($this->receiptFields($emptyId));

        $writtenId = null;
        try {
            JournalReceiptScope::run(
                JournalReceiptData::web(11, null, 31, 'setting.failed', null),
                static function () use (&$writtenId): void {
                    $writtenId = JournalReceiptScope::currentId();
                    Database::sqlRun('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                        [self::KEY_PREFIX . 'failed', 'string', 'written']);
                    throw new RuntimeException('handler failed after its write');
                },
            );
            self::fail('The handler must fail');
        } catch (RuntimeException $failure) {
            $this->assertSame('handler failed after its write', $failure->getMessage());
        }
        $this->assertNotNull($writtenId);
        $this->assertSame(1, $this->logCount($writtenId));
        $this->assertNotNull($this->receiptFields($writtenId));
        Database::sql('SELECT @hilos_receipt AS `id`');
        $this->assertNull(Database::field('id'));
    }

    public function testNestedScopeRestoresTheOuterReceipt(): void
    {
        $outerId = JournalReceiptScope::run(
            JournalReceiptData::web(61, null, 62, 'setting.outer', null),
            function (): ?int {
                $outerId = JournalReceiptScope::currentId();
                $innerId = JournalReceiptScope::run(
                    JournalReceiptData::web(63, null, 64, 'setting.inner', null),
                    static fn (): ?int => JournalReceiptScope::currentId(),
                );
                $this->assertNotSame($outerId, $innerId);
                $this->assertNull($this->receiptFields($innerId));
                $this->assertSame($outerId, JournalReceiptScope::currentId());
                Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                    [self::KEY_PREFIX . 'outer', 'string', 'written']);
                return $outerId;
            },
        );
        $this->assertNotNull($outerId);
        $this->assertSame(1, $this->logCount($outerId));
    }

    public function testScopeRestoresTheActiveIndexWithoutAttributingTheJournalLink(): void
    {
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        try {
            Database::sql('SET @hilos_receipt = NULL');
            $id = JournalReceiptScope::run(
                JournalReceiptData::web(null, null, null, 'setting.secondary', null),
                function (): ?int {
                    $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
                    Database::sql('SELECT @hilos_receipt AS `id`');
                    $this->assertNull(Database::field('id'));
                    return JournalReceiptScope::currentId();
                },
            );
            $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        } finally {
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
        $this->assertNotNull($id);
        $this->assertNull($this->receiptFields($id));
    }

    public function testLostPrimaryLinkRestoresReceiptBeforeTheNextWrite(): void
    {
        DatabaseFixtureScope::run(function (): void {
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $receiptId = JournalReceiptScope::run(
                JournalReceiptData::web(51, null, 52, 'setting.reconnected', null),
                function (): ?int {
                    $id = JournalReceiptScope::currentId();
                    $this->killPrimaryConnection();

                    Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                        [self::KEY_PREFIX . 'reconnected', 'string', 'written']);
                    return $id;
                },
            );
            $this->assertNotNull($receiptId);
            $this->assertSame(1, $this->logCount($receiptId));
        }, DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /**
     * A link killed before the operation loses the receipt INSERT; none is found on the new link,
     * it is sent once more, and the work runs under one receipt.
     */
    public function testReceiptOpensOnANewLinkAfterTheOldOneDied(): void
    {
        DatabaseFixtureScope::run(function (): void {
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::sql('SELECT CONNECTION_ID() AS `id`');
            $previousConnectionId = (int) Database::field('id');
            $this->killPrimaryConnection();
            $handlerRan = false;

            $id = JournalReceiptScope::run(
                JournalReceiptData::web(57, null, 58, 'setting.after-lost-link', null),
                static function () use (&$handlerRan): ?int {
                    $handlerRan = true;
                    Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                        [self::KEY_PREFIX . 'after-lost-link', 'string', 'written']);
                    return JournalReceiptScope::currentId();
                },
            );

            $this->assertTrue($handlerRan);
            $this->assertNotNull($id);
            $this->assertSame(1, $this->logCount($id));
            $this->assertSame(1, $this->receiptCount('setting.after-lost-link'));
            Database::sql('SELECT CONNECTION_ID() AS `id`');
            $this->assertNotSame($previousConnectionId, (int) Database::field('id'));
        }, DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /** A reply lost after the receipt was stored finds that row: the operation runs under it, nothing is inserted twice. */
    public function testLostReceiptReplyFindsTheStoredRowAndInsertsNothing(): void
    {
        DatabaseFixtureScope::run(function (): void {
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $mounted = Hilos::$db->getDbItemCollection(HilosDbContext::changeLogReceipts);
            $original = $mounted->getObjectCollection();
            $losing = JournalReceiptReplyLostAfterInsert::initDB(Objects::LAZY_STRATEGY_KEY);
            $losing->afterSend = $this->loseLinkAfterSend(...);
            $mounted->setObjectCollection($losing);
            try {
                $handlerId = JournalReceiptScope::run(
                    JournalReceiptData::web(53, null, 54, 'setting.lost-insert', null),
                    static function (): ?int {
                        Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                            [self::KEY_PREFIX . 'lost-insert', 'string', 'written']);
                        return JournalReceiptScope::currentId();
                    },
                );
            } finally {
                $mounted->setObjectCollection($original);
            }

            $this->assertNotNull($handlerId);
            $this->assertSame(1, $this->receiptCount('setting.lost-insert'));
            $this->assertSame($handlerId, $this->newestReceiptId());
            $this->assertSame(1, $this->logCount($handlerId));

            $nextId = JournalReceiptScope::run(
                JournalReceiptData::web(55, null, 56, 'setting.next', null),
                static fn (): ?int => JournalReceiptScope::currentId(),
            );
            $this->assertNotNull($nextId);
            $this->assertNull($this->receiptFields($nextId));
            Database::sql('SELECT @hilos_receipt AS `id`');
            $this->assertNull(Database::field('id'));
        }, DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /** Two stored rows that match a lost reply cannot tell which one is this receipt: the operation is refused. */
    public function testLostReceiptReplyMatchingTwoRowsRefusesTheOperation(): void
    {
        DatabaseFixtureScope::run(function (): void {
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $mounted = Hilos::$db->getDbItemCollection(HilosDbContext::changeLogReceipts);
            $original = $mounted->getObjectCollection();
            $losing = JournalReceiptReplyLostAfterInsert::initDB(Objects::LAZY_STRATEGY_KEY);
            $losing->afterSend = function (string $insert, array $params, int $connectionIndex): void {
                $twin = $this->openSideConnection();
                FixtureCleanup::run(
                    static fn () => $twin->execute_query($insert, $params),
                    $twin->close(...),
                );
                $this->loseLinkAfterSend($insert, $params, $connectionIndex);
            };
            $mounted->setObjectCollection($losing);
            $handlerRan = false;
            try {
                JournalReceiptScope::run(
                    JournalReceiptData::web(53, null, 54, 'setting.lost-insert-twice', null),
                    static function () use (&$handlerRan): void {
                        $handlerRan = true;
                    },
                );
                self::fail('A lost receipt reply matching two rows must fail');
            } catch (DatabaseRuntimeException $failure) {
                $this->assertTrue(MysqlClientErrorCode::isConnectionLost($failure->getCode()));
                $this->assertSame(DatabaseSql::PING, $failure->getQuery());
            } finally {
                $mounted->setObjectCollection($original);
            }

            $this->assertFalse($handlerRan);
            $this->assertSame(2, $this->receiptCount('setting.lost-insert-twice'));

            $nextId = JournalReceiptScope::run(
                JournalReceiptData::web(55, null, 56, 'setting.next', null),
                static fn (): ?int => JournalReceiptScope::currentId(),
            );
            $this->assertNotNull($nextId);
            Database::sql('SELECT @hilos_receipt AS `id`');
            $this->assertNull(Database::field('id'));
        }, DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    public function testMigrationUpDownAndRetryUseTheFileNameAndSeparateReceipts(): void
    {
        $this->withIsolatedJournal(function (): void {
            $current = Migration::getCurrentIndex();
            $index = $current + 1;
            $this->migrationRoot = sys_get_temp_dir() . '/hil-1449-migration-' . bin2hex(random_bytes(6));
            mkdir($this->migrationRoot . '/Schema', recursive: true);
            $upName = "{$index}_receipt_probe.sql";
            $downName = "{$index}_receipt_probe_down.sql";
            $upFile = $this->migrationRoot . '/Schema/' . $upName;
            $downFile = $this->migrationRoot . '/Schema/' . $downName;
            file_put_contents($upFile, "INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES ('"
                . self::KEY_PREFIX . "migration', 'string', 'first');\n");
            file_put_contents($downFile, "DELETE FROM `hilos_setting` WHERE `key` = '"
                . self::KEY_PREFIX . "migration';\n");
            Migration::setMigrationListPath($this->migrationRoot);
            Migration::setMigrationName('Schema');

            $this->assertSame(1, Migration::migrateUp($index));
            $upReceipt = $this->newestReceiptId();
            $this->assertSame([null, null, null, 'migration', "migration.up.{$index}", null, $upName],
                $this->receiptFields($upReceipt));
            $this->assertSame(1, Migration::migrateDown($current));
            $downReceipt = $this->newestReceiptId();
            $this->assertNotSame($upReceipt, $downReceipt);
            $this->assertSame([null, null, null, 'migration', "migration.down.{$index}", null, $downName],
                $this->receiptFields($downReceipt));

            file_put_contents($upFile, 'SELECT * FROM `hil1449_missing`;');
            try {
                Migration::migrateUp($index);
                self::fail('The missing table must fail before any journaled write');
            } catch (DatabaseException) {
                $this->assertSame($downReceipt, $this->newestReceiptId());
            }

            file_put_contents($upFile, "INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES ('"
                . self::KEY_PREFIX . "migration', 'string', 'partial');\nSELECT * FROM `hil1449_missing`;\n");
            try {
                Migration::retryFailed($index);
                self::fail('The second statement must fail');
            } catch (DatabaseException) {
                $partialReceipt = $this->newestReceiptId();
                $this->assertSame(1, $this->logCount($partialReceipt));
            }
            file_put_contents($upFile, "UPDATE `hilos_setting` SET `value` = 'retried' WHERE `key` = '"
                . self::KEY_PREFIX . "migration';\n");
            Migration::retryFailed($index);
            $retryReceipt = $this->newestReceiptId();
            $this->assertNotSame($partialReceipt, $retryReceipt);
            $this->assertSame(1, $this->logCount($retryReceipt));
            $this->assertSame(1, Migration::migrateDown($current));
        }, migrated: true);
    }

    public function testMigrationBeforeReceiptTableExistsRunsWithoutOne(): void
    {
        $this->withIsolatedJournal(function (): void {
            $baseline = $this->newestReceiptId();
            $current = Migration::getCurrentIndex();
            $index = $current + 1;
            $this->migrationRoot = sys_get_temp_dir() . '/hil-1449-early-' . bin2hex(random_bytes(6));
            mkdir($this->migrationRoot . '/Schema', recursive: true);
            file_put_contents($this->migrationRoot . "/Schema/{$index}_early.sql", 'SELECT 1;');
            file_put_contents($this->migrationRoot . "/Schema/{$index}_early_down.sql", 'SELECT 1;');
            Migration::setMigrationListPath($this->migrationRoot);
            Migration::setMigrationName('Schema');

            $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
            Database::sql("RENAME TABLE {$database}.`hilos_change_log_receipt` "
                . "TO {$database}.`hilos_change_log_receipt_hil1449_hold`");
            FixtureCleanup::run(
                function () use ($index, $current): void {
                    $this->assertSame(1, Migration::migrateUp($index));
                    $this->assertSame(1, Migration::migrateDown($current));
                },
                static fn () => Database::sql("RENAME TABLE {$database}.`hilos_change_log_receipt_hil1449_hold` "
                    . "TO {$database}.`hilos_change_log_receipt`"),
            );

            $this->assertSame($baseline, $this->newestReceiptId());
        }, migrated: true);
    }

    public function testMigrationCreatingReceiptTableDoesNotOpenItsOwnReceipt(): void
    {
        $this->withIsolatedJournal(function (): void {
            $baseline = $this->newestReceiptId();
            $current = Migration::getCurrentIndex();
            $index = $current + 1;
            $this->migrationRoot = sys_get_temp_dir() . '/hil-1449-boundary-' . bin2hex(random_bytes(6));
            mkdir($this->migrationRoot . '/Schema', recursive: true);
            file_put_contents($this->migrationRoot . "/Schema/{$index}_boundary.sql",
                'CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_receipt` (`id` INT);');
            file_put_contents($this->migrationRoot . "/Schema/{$index}_boundary_down.sql", 'SELECT 1;');
            Migration::setMigrationListPath($this->migrationRoot);
            Migration::setMigrationName('Schema');

            $this->assertSame(1, Migration::migrateUp($index));
            $this->assertSame($baseline, $this->newestReceiptId());
            $this->assertSame(1, Migration::migrateDown($current));
        }, migrated: true);
    }

    /** @param bool $partial Whether the second pair loses its control session between schema creates */
    #[DataProvider('secondPairExits')]
    public function testDisposablePairReturnsTheStandAfterAnIndependentSchemaFailure(bool $partial): void
    {
        $markers = $this->captureStandMarkers();
        $binding = Database::getDatabase(DatabaseNames::PRIMARY);
        $source = CustomTriggerWriteColumnSource::forWrite($binding);
        self::assertNotNull($source);
        $connectionId = Database::sql('SELECT CONNECTION_ID() AS id', index: DatabaseConnectionDefaults::PRIMARY_INDEX)->field('id');
        $config = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $control = new mysqli($config->host, 'root', $this->rootPassword(), '', $config->port, $config->socket);
        $primary = 'hilos-journal-fixture-' . bin2hex(random_bytes(6));
        $journal = ChangeLogDatabase::name($primary);
        $journalIdentifier = ChangeLogDatabase::identifier($journal);
        $journalCreated = false;
        $first = new ChatDatabasePair($primary);
        $second = new ChatDatabasePair($primary);
        $result = Database::sql('SELECT 1 AS marker UNION ALL SELECT 2', index: DatabaseConnectionDefaults::PRIMARY_INDEX)->first();
        $this->assertEquals(['marker' => 1], $result->row());
        $findSchemas = static fn () => $control->execute_query(
            'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME IN (?, ?) ORDER BY SCHEMA_NAME',
            [$primary, $journal],
        )->fetch_all();
        FixtureCleanup::run(
            function () use (
                $first, $second, $control, $config, $journal, $journalIdentifier, $result, $partial, $findSchemas, &$journalCreated,
            ): void {
                $control->query('CREATE DATABASE ' . $journalIdentifier);
                $journalCreated = true;
                try {
                    FixtureCleanup::run(
                        fn () => $first->open($this->rootPassword(), applicationUser: true),
                        $first->close(...),
                        $first->close(...),
                    );
                    self::fail('Opening the already provisioned journal must fail');
                } catch (mysqli_sql_exception $failure) {
                    self::assertStringContainsString('exists', $failure->getMessage());
                }
                self::assertSame($result, Database::getCachedResultSet(DatabaseConnectionDefaults::PRIMARY_INDEX));
                self::assertEquals(['marker' => 2], $result->row());
                self::assertSame([[$journal]], $findSchemas());

                $control->query('DROP DATABASE ' . $journalIdentifier);
                $journalCreated = false;
                $interrupted = new RuntimeException('Control session lost before creating the second schema');
                if ($partial) {
                    $lostControl = new JournalReceiptInterruptedControl($config, $this->rootPassword(), $journalIdentifier, $interrupted);
                    new ReflectionProperty(ChatDatabasePair::class, 'control')->setValue($second, $lostControl);
                }
                try {
                    FixtureCleanup::run(
                        function () use ($second, $control, $journalIdentifier): void {
                            $second->open($this->rootPassword());
                            $control->query('DROP DATABASE ' . $journalIdentifier);
                            try {
                                $second->close();
                                self::fail('The already removed journal must be reported');
                            } catch (mysqli_sql_exception $failure) {
                                self::assertStringContainsString('exist', $failure->getMessage());
                            }
                        },
                        $second->close(...),
                        $second->close(...),
                    );
                    self::assertFalse($partial, 'The fixture interruption must survive cleanup');
                } catch (RuntimeException $failure) {
                    self::assertTrue($partial);
                    self::assertSame($interrupted, $failure);
                }
                self::assertSame($result, Database::getCachedResultSet(DatabaseConnectionDefaults::PRIMARY_INDEX));
                self::assertSame([], $findSchemas());
            },
            static function () use ($control, $journalIdentifier, &$journalCreated): void {
                if ($journalCreated) {
                    $control->query('DROP DATABASE ' . $journalIdentifier);
                }
            },
            $control->close(...),
            fn () => $this->assertStandRestored($markers),
            static function () use ($config, $connectionId, $source, $binding): void {
                self::assertSame($source, CustomTriggerWriteColumnSource::forWrite($binding));
                self::assertSame($config, Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX));
                self::assertSame($connectionId,
                    Database::sql('SELECT CONNECTION_ID() AS id', index: DatabaseConnectionDefaults::PRIMARY_INDEX)->field('id'));
            },
        );
    }

    /** @return iterable<string, array{bool}> Physical exits from the second pair */
    public static function secondPairExits(): iterable
    {
        yield 'journal already removed' => [false];
        yield 'control lost during open' => [true];
    }

    /** A failed physical release leaves its address while the stand already has its original state. */
    public function testDisposableApplicationPairRetriesWithTheStandAlreadyRestored(): void
    {
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $config = Database::getConnectionConfig($primary);
        $journalConfig = Database::getConnectionConfig($journal);
        $control = new mysqli($config->host, 'root', $this->rootPassword(), '', $config->port, $config->socket);
        $database = 'hilos-journal-fixture-' . bin2hex(random_bytes(6));
        $schemas = [$database, ChangeLogDatabase::name($database)];
        $pair = new ChatDatabasePair($database);
        $selector = Database::getCurrentIndex();
        $bindings = new ReflectionProperty(FrameworkDatabase::class, 'databaseBindings');
        $previousBindings = $bindings->getValue();
        $source = CustomTriggerWriteColumnSource::forWrite(Database::getDatabase(DatabaseNames::PRIMARY));
        $journalId = Database::sql('SELECT CONNECTION_ID() AS id', index: $journal)->field('id');
        $result = Database::sql('SELECT CONNECTION_ID() AS id UNION ALL SELECT CONNECTION_ID()', index: $primary)->first();
        $primaryId = $result->row()['id'];
        $findSchemas = static fn () => $control->execute_query(
            'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME IN (?, ?) ORDER BY SCHEMA_NAME',
            $schemas,
        )->fetch_all();
        $findGrants = static fn () => $control->execute_query('SELECT Db FROM mysql.db WHERE Db IN (?, ?) ORDER BY Db', $schemas)->fetch_all();
        FixtureCleanup::run(
            function () use ($pair, $findSchemas, $findGrants, $schemas, $primary, $source): void {
                $alias = 'receipt_fixture_primary';
                Database::registerDatabase($alias, $primary);
                $binding = Database::getDatabase($alias);
                $pair->open(applicationUser: true);
                new ReflectionProperty(ChatDatabasePair::class, 'control')->getValue($pair)->close();
                try {
                    $pair->close();
                    self::fail('The unavailable control connection must be reported');
                } catch (Error $failure) {
                    self::assertStringContainsString('mysqli object is already closed', $failure->getMessage());
                }
                self::assertSame([[$schemas[0]], [$schemas[1]]], $findSchemas());
                self::assertSame([[$schemas[0]], [$schemas[1]]], $findGrants());
                self::assertSame($binding, Database::getDatabase($alias));
                self::assertSame($source, CustomTriggerWriteColumnSource::forWrite($binding));
            },
            static function () use ($primary, $journal, $config, $journalConfig, $selector, $result, $primaryId): void {
                self::assertSame($selector, Database::getCurrentIndex());
                self::assertSame($config, Database::getConnectionConfig($primary));
                self::assertSame($journalConfig, Database::getConnectionConfig($journal));
                self::assertSame($result, Database::getCachedResultSet($primary));
                self::assertSame(['id' => $primaryId], $result->row());
            },
            $pair->close(...),
            $pair->close(...),
            static function () use ($findSchemas, $findGrants, $primary, $journal, $primaryId, $journalId): void {
                self::assertSame([], $findSchemas());
                self::assertSame([], $findGrants());
                self::assertSame($primaryId, Database::sql('SELECT CONNECTION_ID() AS id', index: $primary)->field('id'));
                self::assertSame($journalId, Database::sql('SELECT CONNECTION_ID() AS id', index: $journal)->field('id'));
            },
            static fn () => $bindings->setValue(null, $previousBindings),
            $control->close(...),
        );
    }

    /**
     * @param bool $partial Whether the disposable journal stops before queueing anything
     */
    #[DataProvider('receiptRuntimeExits')]
    public function testIsolatedJournalDrainsOnlyItsOwnQueue(bool $partial): void
    {
        $previousRouter = Hilos::$sr;
        $incoming = new SignalRouter();
        Hilos::initSignalRouter($incoming);
        FixtureCleanup::run(
            function () use ($incoming, $partial): void {
                $incoming->queueDbSyncSignal(SignalConstants::DB_SYNC_DELETED, new DbSyncDeletedSignalData(HilosDbContext::users, '101'));
                $interrupted = new RuntimeException('Disposable journal stopped before queueing');
                $local = null;
                try {
                    $this->withIsolatedJournal(static function () use ($incoming, $partial, $interrupted, &$local): void {
                        $local = Hilos::$sr;
                        self::assertNotSame($incoming, $local);
                        if ($partial) {
                            throw $interrupted;
                        }
                        $local->queueDbSyncSignal(SignalConstants::DB_SYNC_DELETED, new DbSyncDeletedSignalData(HilosDbContext::users, '102'));
                        self::assertSame(1, $local->getQueuedSignalCount());
                    });
                    self::assertFalse($partial, 'The fixture interruption must survive cleanup');
                } catch (RuntimeException $caught) {
                    self::assertSame($interrupted, $caught);
                }
                self::assertSame($incoming, Hilos::$sr);
                self::assertNotNull($local);
                self::assertNull($local->getNextQueuedSignal());
                self::assertSame('101', $incoming->getNextQueuedSignal()?->data->idString);
                self::assertNull($incoming->getNextQueuedSignal());
            },
            static fn () => Hilos::$sr = $previousRouter,
        );
    }

    /**
     * A migration with no mounted context inserts and deletes a receipt on a schema that has no handover column.
     */
    public function testEarlyMigrationWithoutHandoverColumnInsertsAndCleansUp(): void
    {
        $agent = ExecutionContext::currentAgentId();
        $accept = ExecutionContext::currentAcceptKey();
        $request = ExecutionContext::currentRequestId();
        $standJournal = ChangeLogDatabase::configuredName();
        $this->withIsolatedJournal(function () use ($agent, $accept, $request, $standJournal): void {
            $this->assertNotSame($standJournal, ChangeLogDatabase::configuredName());
            $this->installLegacyJournalTables();
            $this->assertFalse($this->columnExists(
                ChangeLogDatabase::configuredName(),
                EntityChangeLogReceipt::_table,
                EntityChangeLogReceipt::open_handovers,
            ));
            Database::sql(
                'CREATE TABLE `' . self::EARLY_PROBE_TABLE . '` (`seen` INT NOT NULL, `channel` VARCHAR(16) NULL) '
                . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX,
            );
            $receipt = EntityChangeLogReceipt::_table;
            $this->writeEarlyMigration(
                'INSERT INTO `' . self::EARLY_PROBE_TABLE . '` (`seen`, `channel`) SELECT COUNT(*), MAX(`channel`) FROM '
                . '{{change_log_database}}.`' . $receipt . "`;\n",
                "SELECT 1;\n",
            );
            $this->assertSame(1, Migration::migrateUp(self::EARLY_MIGRATION_INDEX));
            Database::sql('SELECT `seen`, `channel` FROM `' . self::EARLY_PROBE_TABLE . '`');
            $probe = Database::row();
            $this->assertNotNull($probe);
            $this->assertSame(1, (int) $probe['seen']);
            $this->assertSame(JournalReceiptData::CHANNEL_MIGRATION, $probe['channel']);
            $this->assertSame(0, $this->receiptRowCount());
            $this->assertIsolatedProcessHeld($agent, $accept, $request);
        });
    }

    public function testMigrationReceiptWaitsForTheBigintColumn(): void
    {
        $this->withIsolatedJournal(function (): void {
            $this->installLegacyJournalTables();
            $receipt = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()) . '.`hilos_change_log_receipt`';
            Database::sql('ALTER TABLE ' . $receipt . ' MODIFY `created_at` DATETIME(6) NOT NULL');
            Database::sql('CREATE TABLE `' . self::EARLY_PROBE_TABLE . '` (`seen` INT NOT NULL) '
                . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
            $this->writeEarlyMigration(
                'INSERT INTO `' . self::EARLY_PROBE_TABLE . '` SELECT COUNT(*) FROM ' . $receipt . ";\n",
                'DELETE FROM `' . self::EARLY_PROBE_TABLE . "`;\n",
            );
            $this->assertSame(1, Migration::migrateUp(self::EARLY_MIGRATION_INDEX));
            $this->assertSame(0, (int)Database::sql('SELECT `seen` FROM `' . self::EARLY_PROBE_TABLE . '`')->field('seen'));
            $this->assertSame(0, $this->receiptRowCount());
            $this->assertSame(1, Migration::migrateDown(0));
            Database::sql('ALTER TABLE ' . $receipt . ' MODIFY `created_at` BIGINT NOT NULL');
            $this->assertSame(1, Migration::migrateUp(self::EARLY_MIGRATION_INDEX));
            $this->assertSame(1, (int)Database::sql('SELECT `seen` FROM `' . self::EARLY_PROBE_TABLE . '`')->field('seen'));
            $this->assertSame(0, $this->receiptRowCount());
        });
    }

    /**
     * A failing migration still removes the empty receipt, and the process stamp is clear afterwards.
     */
    public function testEarlyMigrationFailureCleansUpWithoutTheHandoverColumn(): void
    {
        $agent = ExecutionContext::currentAgentId();
        $accept = ExecutionContext::currentAcceptKey();
        $request = ExecutionContext::currentRequestId();
        $this->withIsolatedJournal(function () use ($agent, $accept, $request): void {
            $this->installLegacyJournalTables();
            $this->writeEarlyMigration("SELECT * FROM `hil1616_missing`;\n", "SELECT 1;\n");
            try {
                Migration::migrateUp(self::EARLY_MIGRATION_INDEX);
                $this->fail('The missing table must fail the migration');
            } catch (DatabaseException) {
                $this->assertSame(0, $this->receiptRowCount());
                $this->assertFalse($this->columnExists(
                    ChangeLogDatabase::configuredName(),
                    EntityChangeLogReceipt::_table,
                    EntityChangeLogReceipt::open_handovers,
                ));
                Database::sql('SELECT `failed` FROM `migration` WHERE `index` = ?', [self::EARLY_MIGRATION_INDEX]);
                $this->assertSame(1, (int) Database::field('failed'));
                $this->assertIsolatedProcessHeld($agent, $accept, $request);
            }
        });
    }

    /**
     * A file that runs before the receipt table exists does not open a receipt.
     */
    public function testEarlyFileBeforeTheReceiptTableRunsWithoutAReceipt(): void
    {
        $agent = ExecutionContext::currentAgentId();
        $accept = ExecutionContext::currentAcceptKey();
        $request = ExecutionContext::currentRequestId();
        $this->withIsolatedJournal(function () use ($agent, $accept, $request): void {
            $schema = ChangeLogDatabase::configuredName();
            $this->assertFalse($this->tableExists($schema, EntityChangeLogReceipt::_table));
            $this->writeEarlyMigration("SELECT 1;\n", "SELECT 1;\n");
            $this->assertSame(1, Migration::migrateUp(self::EARLY_MIGRATION_INDEX));
            $this->assertFalse($this->tableExists($schema, EntityChangeLogReceipt::_table));
            $this->assertSame(1, Migration::migrateDown(0));
            $this->assertIsolatedProcessHeld($agent, $accept, $request);
        });
    }

    /**
     * Creating or dropping the receipt table is the schema boundary and does not open a receipt.
     */
    public function testReceiptTableCreateAndDropDoNotOpenAReceipt(): void
    {
        $agent = ExecutionContext::currentAgentId();
        $accept = ExecutionContext::currentAcceptKey();
        $request = ExecutionContext::currentRequestId();
        $this->withIsolatedJournal(function () use ($agent, $accept, $request): void {
            $receipt = EntityChangeLogReceipt::_table;
            $this->writeEarlyMigration(
                'CREATE TABLE {{change_log_database}}.`' . $receipt . "` (\n"
                . "    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n"
                . "    `created_at` DATETIME(6) NOT NULL,\n"
                . "    `channel` VARCHAR(16) NOT NULL,\n"
                . "    PRIMARY KEY (`id`, `created_at`)\n"
                . ");\n",
                'DROP TABLE {{change_log_database}}.`' . $receipt . "`;\n",
            );
            $schema = ChangeLogDatabase::configuredName();
            $this->assertFalse($this->tableExists($schema, $receipt));
            $this->assertSame(1, Migration::migrateUp(self::EARLY_MIGRATION_INDEX));
            $this->assertTrue($this->tableExists($schema, $receipt));
            $this->assertSame(0, $this->receiptRowCount());
            $this->assertFalse($this->columnExists($schema, $receipt, EntityChangeLogReceipt::open_handovers));
            $this->assertSame(1, Migration::migrateDown(0));
            $this->assertFalse($this->tableExists($schema, $receipt));
            $this->assertIsolatedProcessHeld($agent, $accept, $request);
        });
    }

    /**
     * Retry of a file from before the receipt table exists still does not insert a receipt.
     */
    public function testEarlyMigrationRetryBeforeTheReceiptTableDoesNotInsert(): void
    {
        $agent = ExecutionContext::currentAgentId();
        $accept = ExecutionContext::currentAcceptKey();
        $request = ExecutionContext::currentRequestId();
        $this->withIsolatedJournal(function () use ($agent, $accept, $request): void {
            $schema = ChangeLogDatabase::configuredName();
            $receipt = EntityChangeLogReceipt::_table;
            $this->writeEarlyMigration("SELECT * FROM `hil1616_missing`;\n", "SELECT 1;\n");
            try {
                Migration::migrateUp(self::EARLY_MIGRATION_INDEX);
                $this->fail('The missing table must fail before a receipt exists');
            } catch (DatabaseException) {
                $this->assertFalse($this->tableExists($schema, $receipt));
                $this->assertIsolatedProcessHeld($agent, $accept, $request);
            }
            file_put_contents(
                $this->migrationRoot . '/Schema/' . self::EARLY_MIGRATION_INDEX . "_early.sql",
                "SELECT 1;\n",
            );
            Migration::retryFailed(self::EARLY_MIGRATION_INDEX);
            $this->assertFalse($this->tableExists($schema, $receipt));
            Database::sql('SELECT `failed` FROM `migration` WHERE `index` = ?', [self::EARLY_MIGRATION_INDEX]);
            $this->assertSame(0, (int) Database::field('failed'));
            $this->assertIsolatedProcessHeld($agent, $accept, $request);
        });
    }

    /**
     * A business continuation whose receipt row is already gone still runs, and does not insert another row.
     */
    public function testMissingReceiptRowRunsTheBusinessCallbackAndRestoresAfterAnError(): void
    {
        $markers = $this->captureStandMarkers();
        $before = $this->newestReceiptId();
        $missingId = $before + 1000000;
        $written = JournalReceiptScope::runPart(
            $missingId,
            'receipt-missing-row',
            function (): string {
                Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                    [self::KEY_PREFIX . 'missing-row', 'string', 'written']);
                return 'ran';
            },
        );
        $this->assertSame('ran', $written);
        Database::sql('SELECT `value` FROM `hilos_setting` WHERE `key` = ?', [self::KEY_PREFIX . 'missing-row']);
        $this->assertSame('written', Database::field('value'));
        $this->assertSame($before, $this->newestReceiptId());
        $this->assertNull(JournalReceiptScope::currentId());
        $this->assertStandRestored($markers);

        try {
            JournalReceiptScope::runPart($missingId, 'receipt-missing-row', static function (): void {
                throw new RuntimeException('business failed');
            });
            $this->fail('The business failure must leave the scope');
        } catch (RuntimeException) {
            $this->assertSame($before, $this->newestReceiptId());
            $this->assertNull(JournalReceiptScope::currentId());
            $this->assertStandRestored($markers);
        }
    }

    /**
     * @param callable(): void $body Case run with a real settings claim and a private signal queue
     * @param list<string> $keysToCleanup Only orphan keys this case may have created
     */
    private function withSettingsWriter(callable $body, array $keysToCleanup): void
    {
        $previousRouter = Hilos::$sr;
        $previousAgent = ExecutionContext::currentAgentId();
        $sources = new ReflectionProperty(TruthSourceRegistry::class, 'sources');
        $previousGrant = $sources->getValue()[HilosDbContext::settings][self::WRITER_AGENT_ID] ?? null;
        $router = new JournalReceiptSyncRouter();
        $steps = [
            static function () use ($body, $router): void {
                Hilos::$sr = $router;
                ExecutionContext::setCurrentAgentId(self::WRITER_AGENT_ID);
                $body();
            },
            static function () use ($router): void {
                Hilos::$sr = $router;
                ExecutionContext::setCurrentAgentId(self::WRITER_AGENT_ID);
            },
        ];
        foreach ($keysToCleanup as $key) {
            $steps[] = static function () use ($key): void {
                if (isset(Hilos::$db->settings[$key])) {
                    Hilos::$db->settings[$key]->actions->delete();
                }
            };
        }
        $steps[] = static function () use ($sources, $previousGrant): void {
            if ($previousGrant === null) {
                TruthSourceRegistry::unregister(HilosDbContext::settings, self::WRITER_AGENT_ID);
                return;
            }
            $claims = $sources->getValue();
            $claims[HilosDbContext::settings][self::WRITER_AGENT_ID] = $previousGrant;
            $sources->setValue(null, $claims);
        };
        $steps[] = static fn () => ExecutionContext::setCurrentAgentId($previousAgent);
        $steps[] = static fn () => Hilos::$sr = $previousRouter;
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::WRITER_AGENT_ID);
        FixtureCleanup::run(...$steps);
    }

    /**
     * @param string $key Uncataloged key owned by this case
     * @return int Primary key captured before the row is deleted
     */
    private function createSetting(string $key): int
    {
        return Hilos::$db->settings->actions->addOrphan(
            $key, SettingsCatalogConstants::TYPE_STRING, 'before', SettingsCatalog::getCatalog(),
        )->id;
    }

    /**
     * @param string $key Uncataloged key owned by this case
     * @return int Primary key of the created, updated and deleted row
     */
    private function writeSettingLifecycle(string $key): int
    {
        $id = $this->createSetting($key);
        Hilos::$db->settings[$key]->actions->updateValue('after');
        Hilos::$db->settings[$key]->actions->delete();
        return $id;
    }

    /** @return list<SignalDTO> Actual ORM row frames, in queue order */
    private function drainDbFrames(): array
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $this->assertSame(SignalSource::DB, $frame->signalSource->getSource());
            $this->assertInstanceOf(DbSyncSignalDataInterface::class, $frame->data);
            $frames[] = $frame;
        }
        return $frames;
    }

    /** @return list<SignalDTO> Queued frames, each one a settings row */
    private function drainSettingsFrames(): array
    {
        $frames = $this->drainDbFrames();
        foreach ($frames as $frame) {
            $this->assertSame(HilosDbContext::settings, $frame->data->collectionKey);
        }
        return $frames;
    }

    /**
     * @param SignalDTO $frame Receipt create or delete announced by the bookkeeping actions
     * @param string $name DB sync signal name
     * @param int $id Receipt row id
     * @param string $action Stored receipt action
     * @param ?int $attributedReceipt Receipt stamped on the frame, null when the scope is not current
     * @param ?string $writerPrefix Runner prefix when the frame names the bookkeeping runner, null when the writer is null
     */
    private function assertReceiptStoredFrame(
        SignalDTO $frame,
        string $name,
        int $id,
        string $action,
        ?int $attributedReceipt,
        ?string $writerPrefix,
    ): void {
        $this->assertSame($name, $frame->signalType->getType());
        $this->assertSame($name, $frame->signalName->getName());
        $this->assertInstanceOf(match ($name) {
            SignalConstants::DB_SYNC_CREATED => DbSyncCreatedSignalData::class,
            SignalConstants::DB_SYNC_DELETED => DbSyncDeletedSignalData::class,
        }, $frame->data);
        $this->assertSame(HilosDbContext::changeLogReceipts, $frame->data->collectionKey);
        $this->assertSame((string) $id, $frame->data->idString);
        $this->assertSame($attributedReceipt, $frame->data->receiptId);
        if ($writerPrefix === null) {
            $this->assertNull($frame->data->writerAgentId);
        } else {
            $this->assertStringStartsWith($writerPrefix, (string) $frame->data->writerAgentId);
        }
        $this->assertSame($id, $frame->data->row[EntityChangeLogReceipt::id]);
        $this->assertSame('agent', $frame->data->row[EntityChangeLogReceipt::channel]);
        $this->assertSame($action, $frame->data->row[EntityChangeLogReceipt::action]);
        $this->assertSame(self::INITIATOR_AGENT_ID, $frame->data->row[EntityChangeLogReceipt::agent]);
        $this->assertSame(self::INITIATOR_AGENT_ID, $frame->data->row[EntityChangeLogReceipt::source]);
        $this->assertNull($frame->data->row[EntityChangeLogReceipt::actor_user_id]);
        $this->assertNull($frame->data->row[EntityChangeLogReceipt::subject_user_id]);
        $this->assertNull($frame->data->row[EntityChangeLogReceipt::session_id]);
        $this->assertSame(
            $name === SignalConstants::DB_SYNC_CREATED ? 1 : 0,
            $frame->data->row[EntityChangeLogReceipt::open_handovers],
        );
        $this->assertIsInt($frame->data->row[EntityChangeLogReceipt::created_at]);
    }

    /** Receipt release publishes the atomic one-to-zero change. */
    private function assertReceiptHoldReleased(SignalDTO $frame, int $id, ?int $outerReceipt = null): void
    {
        $this->assertReceiptUpdatedFrame(
            $frame,
            $id,
            [EntityChangeLogReceipt::open_handovers => 0],
            [EntityChangeLogReceipt::open_handovers => 1],
            $outerReceipt,
        );
    }

    /**
     * @param SignalDTO $frame Receipt update announced by a handover action
     * @param int $id Receipt row id
     * @param array<string, int|string|null> $row Changed columns
     * @param array<string, int|string|null> $previous Previous values of those columns
     * @param ?int $outerReceipt Surrounding attribution, if this update closes a nested scope
     */
    private function assertReceiptUpdatedFrame(SignalDTO $frame, int $id, array $row, array $previous, ?int $outerReceipt = null): void
    {
        $this->assertSame(SignalConstants::DB_SYNC_UPDATED, $frame->signalType->getType());
        $this->assertSame(SignalConstants::DB_SYNC_UPDATED, $frame->signalName->getName());
        $this->assertInstanceOf(DbSyncUpdatedSignalData::class, $frame->data);
        $this->assertSame(HilosDbContext::changeLogReceipts, $frame->data->collectionKey);
        $this->assertSame((string) $id, $frame->data->idString);
        $this->assertSame($outerReceipt, $frame->data->receiptId);
        if ($outerReceipt === null) {
            $this->assertNull($frame->data->writerAgentId);
        } else {
            $this->assertStringStartsWith('journal_receipt_scope:', (string)$frame->data->writerAgentId);
        }
        $this->assertSame($row, $frame->data->row);
        $this->assertSame($previous, $frame->data->previous);
    }

    /**
     * @param list<SignalDTO> $frames Captured ORM frames
     * @param string $key Setting business key carried in the full rows
     * @param int $rowId Primary key of the setting
     * @param ?int $receiptId Expected write receipt, or null outside a scope
     * @param ?string $writerAgentId Expected executing agent, or null without attribution
     */
    private function assertSettingLifecycleFrames(array $frames, string $key, int $rowId, ?int $receiptId, ?string $writerAgentId): void
    {
        $this->assertCount(3, $frames);
        foreach ([SignalConstants::DB_SYNC_CREATED, SignalConstants::DB_SYNC_UPDATED, SignalConstants::DB_SYNC_DELETED] as $index => $name) {
            $this->assertSettingsFrame($frames[$index], $name, $rowId, $receiptId, $writerAgentId);
        }
        $this->assertSame([
            Setting::id => $rowId, Setting::key => $key, Setting::type => SettingsCatalogConstants::TYPE_STRING, Setting::value => 'before',
        ], $frames[0]->data->row);
        $this->assertSame([Setting::value => 'after'], $frames[1]->data->row);
        $this->assertSame([Setting::value => 'before'], $frames[1]->data->previous);
        $this->assertSame([
            Setting::id => $rowId, Setting::key => $key, Setting::type => SettingsCatalogConstants::TYPE_STRING, Setting::value => 'after',
        ], $frames[2]->data->row);
    }

    /**
     * @param SignalDTO $frame Captured ORM frame
     * @param string $name Expected DB sync type and name
     * @param int $rowId Primary key announced by the frame
     * @param ?int $receiptId Expected write receipt, or null outside a scope
     * @param ?string $writerAgentId Expected executing agent, or null without attribution
     */
    private function assertSettingsFrame(SignalDTO $frame, string $name, int $rowId, ?int $receiptId, ?string $writerAgentId): void
    {
        $this->assertSame($name, $frame->signalType->getType());
        $this->assertSame($name, $frame->signalName->getName());
        $this->assertInstanceOf(match ($name) {
            SignalConstants::DB_SYNC_CREATED => DbSyncCreatedSignalData::class,
            SignalConstants::DB_SYNC_UPDATED => DbSyncUpdatedSignalData::class,
            SignalConstants::DB_SYNC_DELETED => DbSyncDeletedSignalData::class,
        }, $frame->data);
        $this->assertSame(HilosDbContext::settings, $frame->data->collectionKey);
        $this->assertSame((string) $rowId, $frame->data->idString);
        $this->assertSame($receiptId, $frame->data->receiptId);
        $this->assertSame($writerAgentId, $frame->data->writerAgentId);
        $this->assertSame(Hilos::$sr->getEmitter(), $frame->data->emitter);
    }

    /** @param SignalDTO $frame Actual ORM frame to pass through worker, peer and replica envelopes */
    private function assertTransportPreservesFrame(SignalDTO $frame): void
    {
        $signal = SignalDTO::fromJson($frame->toJson());
        $this->assertSame($frame->toArray(), $signal->toArray());
        $this->assertInstanceOf($frame->data::class, $signal->data);
        $peer = PeerDTO::fromWire((new PeerDbSyncDTO('receipt-origin-node', $signal->signalType->getType(), $signal))->toJson());
        $this->assertInstanceOf(PeerDbSyncDTO::class, $peer);
        $this->assertSame('receipt-origin-node', $peer->originNodeId);
        $this->assertSame($frame->toArray(), $peer->signal->toArray());
        $this->assertInstanceOf($frame->data::class, $peer->signal->data);
        $message = match (true) {
            $peer->signal->data instanceof DbSyncCreatedSignalData => new WorkerDbSyncCreatedMessageDTO($peer->signal->data, $peer->originNodeId),
            $peer->signal->data instanceof DbSyncUpdatedSignalData => new WorkerDbSyncUpdatedMessageDTO($peer->signal->data, $peer->originNodeId),
            $peer->signal->data instanceof DbSyncDeletedSignalData => new WorkerDbSyncDeletedMessageDTO($peer->signal->data, $peer->originNodeId),
        };
        $worker = WorkerDTO::factoryWorkerDTO($message->toJson());
        $this->assertInstanceOf($message::class, $worker);
        $this->assertSame($peer->originNodeId, $worker->originNodeId);
        foreach ([$signal->data, $peer->signal->data, $worker->signalData] as $payload) {
            $this->assertSame($frame->data->toArray(), $payload->toArray());
            $this->assertSame($frame->data->receiptId, $payload->receiptId);
            $this->assertSame($frame->data->writerAgentId, $payload->writerAgentId);
        }
    }

    /** @return ?list<?string> Scalar receipt fields in stored order, or null when it was deleted */
    private function receiptFields(int $id): ?array
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT `actor_user_id`, `subject_user_id`, `session_id`, `channel`, `action`, `agent`, `source` "
            . "FROM {$database}.`hilos_change_log_receipt` WHERE `id` = ?", [$id]);
        $row = Database::row();
        return $row === null ? null : array_values($row);
    }

    private function logCount(int $id): int
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT COUNT(*) AS `count` FROM {$database}.`hilos_change_log` WHERE `receipt_id` = ?", [$id]);
        return (int) Database::field('count');
    }

    private function newestReceiptId(): int
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT MAX(`id`) AS `id` FROM {$database}.`hilos_change_log_receipt`");
        return (int) Database::field('id');
    }

    private function newUser(): int
    {
        $id = (int) Hilos::$db->users->actions->createWithName('Receipt fixture')->id;
        $this->userIds[] = $id;
        return $id;
    }

    private function newSession(string $acceptKey, int $userId, ?int $administratorId = null): int
    {
        $token = RandomHelper::hex(16);
        $session = Hilos::$db->sessions->actions->createAnonymous($token);
        $id = (int) $session->id;
        $this->sessionIds[] = $id;
        $session->actions->bindUser($userId);
        if ($administratorId !== null) {
            $session->actions->setImpersonator($administratorId);
        }
        $this->runtime->registerConnection($acceptKey, $userId, $token, $id);
        return $id;
    }

    private function killPrimaryConnection(): void
    {
        Database::sql('SELECT CONNECTION_ID() AS `id`');
        $connectionId = (int) Database::field('id');
        $killer = $this->openSideConnection();
        FixtureCleanup::run(
            static fn () => $killer->query("KILL {$connectionId}"),
            $killer->close(...),
        );
    }

    private function openSideConnection(): mysqli
    {
        return new mysqli(
            Hilos::$env[EnvConstants::DB_HOST]->string(),
            Hilos::$env[EnvConstants::DB_USERNAME]->string(),
            Hilos::$env[EnvConstants::DB_PASSWORD]->string(),
            Hilos::$env[EnvConstants::DB_DATABASE]->string(),
            Hilos::$env[EnvConstants::DB_PORT]->int(),
        );
    }

    /**
     * Kills the link a receipt insert has just used, then lets a real statement on it, sent without
     * a reconnect, report the loss out of the send.
     *
     * @param string $insert Receipt INSERT the seam sent
     * @param list<mixed> $params Values the seam sent
     * @param int $connectionIndex Receipt binding connection
     */
    private function loseLinkAfterSend(string $insert, array $params, int $connectionIndex): void
    {
        $this->killPrimaryConnection();
        FrameworkDatabase::sql(DatabaseSql::PING, tryReconnect: false, index: $connectionIndex);
    }

    private function receiptCount(string $action): int
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT COUNT(*) AS `count` FROM {$database}.`hilos_change_log_receipt` WHERE `action` = ?", [$action]);
        return (int) Database::field('count');
    }

    /**
     * Runs one case on a disposable primary and journal pair, with the application context unset.
     *
     * The journal name is the one derived from that temporary primary, which is the name the
     * receipt binding accepts. The stand schema is not altered. Connections, bindings and the
     * mounted context are put back afterwards, including when the case fails.
     *
     * @param callable(): void $case Journal case
     * @param bool $migrated Whether to install the project's current schema and triggers first
     */
    private function withIsolatedJournal(callable $case, bool $migrated = false): void
    {
        $markers = $this->captureStandMarkers();
        $pair = new ChatDatabasePair();
        $previousRouter = Hilos::$sr;
        $router = new SignalRouter();
        Hilos::$sr = $router;
        FixtureCleanup::run(
            function () use ($pair, $case, $migrated): void {
                $pair->open($this->rootPassword());
                if ($migrated) {
                    $pair->migrateProject();
                    JournalTriggerInstaller::apply();
                }
                $case();
            },
            $pair->close(...),
            $pair->close(...),
            fn () => $this->assertStandRestored($markers),
            static function () use ($router): void {
                while ($router->getNextQueuedSignal() !== null) {
                }
            },
            static fn () => Hilos::$sr = $previousRouter,
        );
    }

    /**
     * Receipt table as it stood before the handover column, plus the entry table cleanup reads.
     */
    private function installLegacyJournalTables(): void
    {
        $suffix = DatabaseConnectionDefaults::DDL_TABLE_SUFFIX;
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        Database::sql(
            'CREATE TABLE `' . EntityChangeLogReceipt::_table . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`created_at` BIGINT NOT NULL, '
            . '`actor_user_id` INT UNSIGNED NULL, '
            . '`subject_user_id` INT UNSIGNED NULL, '
            . '`session_id` INT UNSIGNED NULL, '
            . '`channel` VARCHAR(16) NOT NULL, '
            . '`action` VARCHAR(255) NOT NULL, '
            . '`agent` VARCHAR(255) NULL, '
            . '`source` VARCHAR(512) NULL, '
            . 'PRIMARY KEY (`id`, `created_at`)) ' . $suffix,
        );
        Database::sql(
            'CREATE TABLE `' . EntityChangeLogEntry::_table . '` (`receipt_id` BIGINT UNSIGNED NULL) ' . $suffix,
        );
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /**
     * @param string $up SQL applied forward
     * @param string $down SQL applied backward
     */
    private function writeEarlyMigration(string $up, string $down): void
    {
        $this->migrationRoot = sys_get_temp_dir() . '/hil-1616-early-' . bin2hex(random_bytes(6));
        mkdir($this->migrationRoot . '/Schema', recursive: true);
        $index = self::EARLY_MIGRATION_INDEX;
        file_put_contents($this->migrationRoot . "/Schema/{$index}_early.sql", $up);
        file_put_contents($this->migrationRoot . "/Schema/{$index}_early_down.sql", $down);
        Migration::setMigrationListPath($this->migrationRoot);
        Migration::setMigrationName('Schema');
    }

    /**
     * @param ?string $agent Agent at entry
     * @param ?string $accept Accept key at entry
     * @param ?string $request Request id at entry
     */
    private function assertIsolatedProcessHeld(?string $agent, ?string $accept, ?string $request): void
    {
        $this->assertNull(Hilos::$db);
        $this->assertSame(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getCurrentIndex());
        $this->assertSame($agent, ExecutionContext::currentAgentId());
        $this->assertSame($accept, ExecutionContext::currentAcceptKey());
        $this->assertSame($request, ExecutionContext::currentRequestId());
        Database::sql('SELECT @hilos_receipt AS `id`');
        $this->assertNull(Database::field('id'));
    }

    /** @param JournalReceiptStandMarkers $markers Stand process captured before the disposable pair */
    private function assertStandRestored(JournalReceiptStandMarkers $markers): void
    {
        $this->assertSame($markers->db, Hilos::$db);
        $this->assertSame($markers->index, Database::getCurrentIndex());
        $this->assertSame($markers->agent, ExecutionContext::currentAgentId());
        $this->assertSame($markers->accept, ExecutionContext::currentAcceptKey());
        $this->assertSame($markers->request, ExecutionContext::currentRequestId());
        $this->assertSame($markers->journal, ChangeLogDatabase::configuredName());
        $this->assertSame(
            $markers->journal,
            Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX)->database,
        );
        $this->assertSame($markers->stamp,
            Database::sql('SELECT @hilos_receipt AS id', index: DatabaseConnectionDefaults::PRIMARY_INDEX)->field('id'));
        $this->assertTrue($this->columnExists(
            $markers->journal,
            EntityChangeLogReceipt::_table,
            EntityChangeLogReceipt::open_handovers,
        ));
    }

    /** @return JournalReceiptStandMarkers Stand context, stamp and journal name */
    private function captureStandMarkers(): JournalReceiptStandMarkers
    {
        return new JournalReceiptStandMarkers(
            Hilos::$db,
            Database::getCurrentIndex(),
            ExecutionContext::currentAgentId(),
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            Database::sql('SELECT @hilos_receipt AS id', index: DatabaseConnectionDefaults::PRIMARY_INDEX)->field('id'),
            ChangeLogDatabase::configuredName(),
        );
    }

    /** @return int Rows in the journal receipt table the binding currently names */
    private function receiptRowCount(): int
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql('SELECT COUNT(*) AS `count` FROM ' . $database . '.`' . EntityChangeLogReceipt::_table . '`');

        return (int) Database::field('count');
    }

    /**
     * @param string $schema Schema name
     * @param string $table Table name
     * @return bool Whether that table is present
     */
    private function tableExists(string $schema, string $table): bool
    {
        Database::sql(
            'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1',
            [$schema, $table],
        );

        return Database::row() !== null;
    }

    /**
     * @param string $schema Schema name
     * @param string $table Table name
     * @param string $column Column name
     * @return bool Whether that column is present
     */
    private function columnExists(string $schema, string $table, string $column): bool
    {
        Database::sql(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$schema, $table, $column],
        );

        return Database::row() !== null;
    }

}

/** Drops a live fixture control session immediately before the journal CREATE. */
final class JournalReceiptInterruptedControl extends mysqli
{
    /**
     * @param DatabaseConnectionConfig $config Stand endpoint
     * @param string $password Stand control password
     * @param string $journalIdentifier Quoted journal schema name
     * @param RuntimeException $interruption Failure observed by the acquiring owner
     */
    public function __construct(
        DatabaseConnectionConfig $config,
        string $password,
        private readonly string $journalIdentifier,
        private readonly RuntimeException $interruption,
    ) {
        parent::__construct($config->host, 'root', $password, '', $config->port, $config->socket);
    }

    /**
     * @param string $query Stand control query
     * @param int $result_mode Result buffering mode from mysqli
     * @return mysqli_result|bool Native result for queries before the interruption
     */
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if (str_starts_with($query, 'CREATE DATABASE ' . $this->journalIdentifier . ' ')) {
            $this->close();
            throw $this->interruption;
        }
        return parent::query($query, $result_mode);
    }
}

final class JournalReceiptReplyLostAfterInsert extends ChangeLogReceipts
{
    /** @var ?Closure(string, list<mixed>, int): void Runs once, after the first insert was stored */
    public ?Closure $afterSend = null;

    /**
     * Sends the insert, then lets the hook lose the reply; a repeat is sent as it is.
     *
     * @param string $insert Receipt INSERT statement
     * @param list<mixed> $params Sent values
     * @param int $connectionIndex Receipt binding connection
     * @return int Auto-increment id returned for the insert
     */
    protected function sendReceiptInsert(string $insert, array $params, int $connectionIndex): int
    {
        $receiptId = parent::sendReceiptInsert($insert, $params, $connectionIndex);
        $afterSend = $this->afterSend;
        $this->afterSend = null;
        if ($afterSend !== null) {
            $afterSend($insert, $params, $connectionIndex);
        }

        return $receiptId;
    }
}

/** @extends AbstractPageFactory<JournalReceiptTestAgent> */
final class JournalReceiptTestPageFactory extends AbstractPageFactory
{
    protected function createPage(string $pageName): AbstractPage
    {
        return $pageName === JournalReceiptTestPage::PAGE
            ? new JournalReceiptTestPage($this->agent)
            : throw new PageNotFoundException($pageName);
    }

    public function hasPage(string $pageName): bool
    {
        return $pageName === JournalReceiptTestPage::PAGE;
    }
}

final class JournalReceiptTestAgent implements PageAgentInterface
{
    public function getId(): string
    {
        return 'receipt-agent';
    }

    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, 'receipt-agent');
    }
}

final class JournalReceiptTestPage extends AbstractPage
{
    public const string PAGE = 'journal_receipt_test';
    public const string WRITE_ACTION = 'journal.receipt.write';
    public const string NOOP_ACTION = 'journal.receipt.noop';
    public const string FAIL_ACTION = 'journal.receipt.fail';

    public const array AUTH_ACTIONS = [self::WRITE_ACTION, self::NOOP_ACTION, self::FAIL_ACTION];

    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        if ($action === self::FAIL_ACTION) {
            throw new RuntimeException('receipt action failed');
        }
        if ($action === self::WRITE_ACTION) {
            Database::sql('INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)',
                ['journal.receipt.hil1449.' . $acceptKey, 'string', 'written']);
        }
        return null;
    }
}

/** Stand process captured around a disposable journal pair. */
final class JournalReceiptStandMarkers
{
    /**
     * @param mixed $db Mounted context
     * @param int $index Active connection index
     * @param ?string $agent Executing agent
     * @param ?string $accept Accept key
     * @param ?string $request Request id
     * @param mixed $stamp Primary receipt variable
     * @param string $journal Derived journal schema name
     */
    public function __construct(
        public readonly mixed $db,
        public readonly int $index,
        public readonly ?string $agent,
        public readonly ?string $accept,
        public readonly ?string $request,
        public readonly mixed $stamp,
        public readonly string $journal,
    ) {
    }
}
