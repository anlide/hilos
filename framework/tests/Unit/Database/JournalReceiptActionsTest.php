<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Actions\Collection\ChangeLogReceiptsActions;
use Hilos\Database\Actions\Item\ChangeLogReceiptActions;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Collection\ChangeLogReceipts as ObjectChangeLogReceipts;
use Hilos\Database\Object\Item\ChangeLogReceipt as ObjectChangeLogReceipt;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Collection\ChangeLogReceipts as DbChangeLogReceipts;
use Hilos\Database\View\Item\ChangeLogReceipt as DbChangeLogReceipt;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Receipt actions over a recording object seam: the grant is asked before the mutation,
 * and forMigration does not open a connection or initialize Hilos.
 */
final class JournalReceiptActionsTest extends TestCase
{
    private const string AGENT = 'journal-receipt-actions';

    private const string BUSINESS = 'business-writer';

    private const string FOREIGN = 'foreign-receipt-holder';

    private const string ACCEPT = 'accept-scope';

    private const string REQUEST = 'request-scope';

    private const string RUNNER_MARK = 'journal_receipt_scope:';

    /** @var array<string, mixed> Database configuration restored after each case */
    private array $previousConfiguration = [];

    private ?HilosDbContext $previousDb = null;

    private ?string $outerAgent = null;

    private ?string $outerAccept = null;

    private ?string $outerRequest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        foreach (['configurations', 'databaseBindings', 'connections', 'resultSets', 'lastSql', 'closedByHand',
            'transactionIndex', 'currentIndex', 'journalReceiptId'] as $property) {
            $reflection = new ReflectionProperty(Database::class, $property);
            $this->previousConfiguration[$property] = $reflection->getValue();
        }
        Database::configure(database: 'journal_receipt_actions');
        Database::configure(index: 1, database: ChangeLogDatabase::configuredName());
    }

    protected function tearDown(): void
    {
        TruthSourceRegistry::unregister(HilosDbContext::changeLogReceipts, self::AGENT);
        TruthSourceRegistry::unregister(HilosDbContext::changeLogReceipts, self::FOREIGN);
        SourceInterestRegistry::releaseConsumer(SourceConsumer::agent(self::FOREIGN));
        new ReflectionProperty(JournalReceiptScope::class, 'ids')->setValue(null, []);
        Hilos::$db = $this->previousDb;
        foreach ($this->previousConfiguration as $property => $value) {
            new ReflectionProperty(Database::class, $property)->setValue(null, $value);
        }
        parent::tearDown();
    }

    public function testForMigrationBuildsTheActionChainWithoutSqlOrHilosInit(): void
    {
        $db = Hilos::$db;
        $env = Hilos::$env;
        $receipts = DbChangeLogReceipts::forMigration();

        self::assertSame($db, Hilos::$db);
        self::assertSame($env, Hilos::$env);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
        self::assertSame(ChangeLogReceiptsActions::class, $receipts->getActionsClass());
        self::assertSame(ChangeLogReceiptActions::class, $receipts->getItemActionsClass());
        $objects = $receipts->getObjectCollection();
        self::assertInstanceOf(ObjectChangeLogReceipts::class, $objects);
        self::assertSame(ObjectChangeLogReceipts::class, $objects::class);
        self::assertSame(Objects::LAZY_STRATEGY_KEY, $objects->getLazyStrategy());
        self::assertFalse($objects->cachesRows());

        try {
            $receipts->actions->createReceipt(JournalReceiptData::agent('tick', 'agent-1'));
            self::fail('create without a grant returned');
        } catch (CreateNotAllowedException) {
            self::assertFalse(Database::isConnected(0));
            self::assertFalse(Database::isConnected(1));
        }
    }

    public function testCreateRequiresAddAndRefusesBeforeTheInsert(): void
    {
        $objects = JournalReceiptSeamObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $receipts = $this->receiptsOver($objects);
        $data = JournalReceiptData::migration('up', 3, '/tmp/0003.sql');

        try {
            $receipts->actions->createReceipt($data);
            self::fail('create without a grant returned');
        } catch (CreateNotAllowedException) {
            self::assertFalse($objects->inserted);
        }

        $this->grant(TruthSourceOperation::Update);
        try {
            $receipts->actions->createReceipt($data);
            self::fail('create under an update grant returned');
        } catch (CreateNotAllowedException) {
            self::assertFalse($objects->inserted);
        }

        $this->grant(TruthSourceOperation::Add);
        $created = $receipts->actions->createReceipt($data, true);
        self::assertInstanceOf(DbChangeLogReceipt::class, $created);
        self::assertTrue($objects->inserted);
        self::assertTrue($objects->retainLocal);
        self::assertSame($data, $objects->data);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    /** Attribution requires Update alone, before the collection mutation or any row read. */
    public function testRecordWriterRequiresUpdateAndRefusesBeforeTheMutation(): void
    {
        $objects = JournalReceiptSeamObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $receipts = $this->receiptsOver($objects);

        try {
            $receipts->actions->recordWriter(41, self::BUSINESS);
            self::fail('recordWriter without a grant returned');
        } catch (WriteNotAllowedException) {
            self::assertSame([], $objects->writers);
        }

        foreach ([TruthSourceOperation::Add, TruthSourceOperation::Remove] as $operation) {
            $this->grant($operation);
            try {
                $receipts->actions->recordWriter(41, self::BUSINESS);
                self::fail('recordWriter without an update grant returned');
            } catch (WriteNotAllowedException) {
                self::assertSame([], $objects->writers);
            }
        }

        $this->grant(TruthSourceOperation::Update);
        $receipts->actions->recordWriter(41, self::BUSINESS);
        self::assertSame([[41, self::BUSINESS]], $objects->writers);
        self::assertFalse($objects->inserted);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    /** The object door independently refuses before opening its row connection. */
    public function testRecordWriterObjectDoorRequiresUpdateBeforeSql(): void
    {
        $objects = ObjectChangeLogReceipts::initDB(Objects::LAZY_STRATEGY_KEY);
        foreach ([null, TruthSourceOperation::Add, TruthSourceOperation::Remove] as $operation) {
            if ($operation !== null) {
                $this->grant($operation);
            }
            try {
                $objects->recordWriter(41, self::BUSINESS);
                self::fail('object recordWriter without an update grant returned');
            } catch (WriteNotAllowedException) {
                self::assertFalse(Database::isConnected(0));
                self::assertFalse(Database::isConnected(1));
            }
        }
    }

    public function testHandoverChangesRequireUpdateAndRefuseBeforeTheMutation(): void
    {
        $objects = JournalReceiptSeamObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $receipts = $this->receiptsOver($objects);
        $item = $this->storedReceipt($receipts);
        $seam = $item->object;
        self::assertInstanceOf(JournalReceiptSeam::class, $seam);

        try {
            $item->actions->adjustHandovers(-1);
            self::fail('adjust without a grant returned');
        } catch (WriteNotAllowedException) {
            self::assertSame([], $seam->calls);
        }

        $this->grant(TruthSourceOperation::Add);
        try {
            $item->actions->adjustHandovers(1);
            self::fail('adjust under an add grant returned');
        } catch (WriteNotAllowedException) {
            self::assertSame([], $seam->calls);
        }

        $this->grant(TruthSourceOperation::Update);
        $item->actions->adjustHandovers(-2);
        $item->actions->adjustHandovers(1);
        self::assertSame(['adjustHandovers', 'adjustHandovers'], $seam->calls);
        self::assertSame([-2, 1], $seam->deltas);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    public function testCleanupRequiresRemoveAndRefusesBeforeTheMutation(): void
    {
        $objects = JournalReceiptSeamObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $receipts = $this->receiptsOver($objects);
        $item = $this->storedReceipt($receipts);
        $seam = $item->object;
        self::assertInstanceOf(JournalReceiptSeam::class, $seam);

        try {
            $item->actions->deleteIfEmpty();
            self::fail('delete without a grant returned');
        } catch (WriteNotAllowedException) {
            self::assertSame([], $seam->calls);
        }

        $this->grant(TruthSourceOperation::Update);
        try {
            $item->actions->deleteEmptyMigrationReceipt();
            self::fail('migration cleanup under an update grant returned');
        } catch (WriteNotAllowedException) {
            self::assertSame([], $seam->calls);
        }

        $this->grant(TruthSourceOperation::Remove);
        $item->actions->deleteIfEmpty();
        $item->actions->deleteEmptyMigrationReceipt();
        self::assertSame(['deleteIfEmpty', 'deleteEmptyMigrationReceipt'], $seam->calls);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    public function testCallbackKeepsTheCallerAndReleasesOnlyItsGrant(): void
    {
        $objects = $this->mountSeam();
        $during = null;
        $result = null;

        $this->underCaller(function () use ($objects, &$during, &$result): void {
            $result = JournalReceiptScope::run(
                JournalReceiptData::agent('scope-run', self::BUSINESS),
                function () use ($objects, &$during): string {
                    $during = ExecutionContext::currentAgentId();
                    self::assertSame(self::ACCEPT, ExecutionContext::currentAcceptKey());
                    self::assertSame(self::REQUEST, ExecutionContext::currentRequestId());
                    self::assertSame([], $this->scopeConsumers());
                    try {
                        $this->receiptsOver($objects)->actions->createReceipt(
                            JournalReceiptData::agent('inside', self::BUSINESS),
                        );
                        self::fail('callback held the framework grant');
                    } catch (CreateNotAllowedException) {
                        self::assertSame(self::BUSINESS, ExecutionContext::currentAgentId());
                    }

                    return 'kept';
                },
            );
            $this->assertCallerFrame();
        });

        self::assertSame('kept', $result);
        self::assertSame(self::BUSINESS, $during);
        $this->assertOuterFrame();
        self::assertCount(1, $objects->created);
        self::assertTrue($objects->retainLocal);
        self::assertSame(['adjustHandovers', 'deleteIfEmpty'], $objects->created[0]->calls);
        self::assertSame([-1], $objects->created[0]->deltas);
        $insertAgent = $objects->insertAgents[0] ?? null;
        self::assertIsString($insertAgent);
        $this->assertRunner($insertAgent);
        self::assertIsString($objects->created[0]->cleanupAgent);
        $this->assertRunner($objects->created[0]->cleanupAgent);
        self::assertNotSame($objects->insertAgents[0], $objects->created[0]->cleanupAgent);
        self::assertSame(self::ACCEPT, $objects->insertAccept);
        self::assertSame(self::REQUEST, $objects->insertRequest);
        self::assertSame(self::ACCEPT, $objects->created[0]->cleanupAccept);
        self::assertSame(self::REQUEST, $objects->created[0]->cleanupRequest);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    public function testCallbackFailureReleasesTheGrantAndRestoresTheFrame(): void
    {
        $objects = $this->mountSeam();

        $this->underCaller(function () use ($objects): void {
            try {
                JournalReceiptScope::run(
                    JournalReceiptData::agent('scope-fail', self::BUSINESS),
                    static function (): void {
                        throw new RuntimeException('business failed');
                    },
                );
                self::fail('callback exception was swallowed');
            } catch (RuntimeException $failure) {
                self::assertSame('business failed', $failure->getMessage());
            }
            $this->assertCallerFrame();
        });

        $this->assertOuterFrame();
        self::assertCount(1, $objects->created);
        self::assertTrue($objects->retainLocal);
        self::assertSame(['adjustHandovers', 'deleteIfEmpty'], $objects->created[0]->calls);
        self::assertSame([-1], $objects->created[0]->deltas);
        $insertAgent = $objects->insertAgents[0] ?? null;
        self::assertIsString($insertAgent);
        $this->assertRunner($insertAgent);
        self::assertIsString($objects->created[0]->cleanupAgent);
        $this->assertRunner($objects->created[0]->cleanupAgent);
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    public function testNestedRunReleasesOnlyItsOwnGrant(): void
    {
        $objects = $this->mountSeam();
        $data = JournalReceiptData::agent('scope-outer', self::BUSINESS);
        $innerAgent = null;

        $this->underCaller(function () use ($data, &$innerAgent): void {
            JournalReceiptScope::run($data, function () use ($data, &$innerAgent): void {
                self::assertSame([], $this->scopeConsumers());
                self::assertSame(self::BUSINESS, ExecutionContext::currentAgentId());
                JournalReceiptScope::run($data, function () use (&$innerAgent): void {
                    $innerAgent = ExecutionContext::currentAgentId();
                    self::assertSame([], $this->scopeConsumers());
                    self::assertContains(
                        SourceConsumer::agent(self::FOREIGN),
                        SourceInterestRegistry::consumersOf(SourceChange::KIND_DB, HilosDbContext::changeLogReceipts),
                    );
                });
                self::assertSame([], $this->scopeConsumers());
                self::assertSame(self::BUSINESS, ExecutionContext::currentAgentId());
            });
            self::assertSame(self::BUSINESS, $innerAgent);
            $this->assertCallerFrame();
        });

        $this->assertOuterFrame();
        self::assertCount(2, $objects->created);
        self::assertCount(2, $objects->insertAgents);
        self::assertNotSame($objects->insertAgents[0], $objects->insertAgents[1]);
        foreach ($objects->created as $index => $receipt) {
            $insertAgent = $objects->insertAgents[$index] ?? null;
            self::assertIsString($insertAgent);
            $this->assertRunner($insertAgent);
            self::assertIsString($receipt->cleanupAgent);
            $this->assertRunner($receipt->cleanupAgent);
            self::assertNotSame($objects->insertAgents[$index], $receipt->cleanupAgent);
            self::assertSame(['adjustHandovers', 'deleteIfEmpty'], $receipt->calls);
            self::assertSame([-1], $receipt->deltas);
        }
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    /** A failed release keeps the handler failure and never repeats the counter update. */
    public function testRunPreservesTheHandlerFailureWhenTheHoldCannotBeReleased(): void
    {
        $objects = $this->mountSeam();
        $businessFailure = new RuntimeException('business failed');
        $this->underCaller(function () use ($objects, $businessFailure): void {
            try {
                JournalReceiptScope::run(
                    JournalReceiptData::agent('run-release-failed', self::BUSINESS),
                    static function () use ($objects, $businessFailure): void {
                        $objects->created[0]->releaseFailure = new DatabaseException('receipt update outcome was lost');
                        throw $businessFailure;
                    },
                );
                self::fail('The handler failure was lost');
            } catch (RuntimeException $caught) {
                self::assertSame($businessFailure, $caught);
            }

            self::assertSame([-1], $objects->created[0]->deltas);
            self::assertSame(['adjustHandovers'], $objects->created[0]->calls);
            $this->assertCallerFrame();
        });
        self::assertNull(JournalReceiptScope::currentId());
    }

    /** One outgoing frame takes over the local hold, while several increase the counter once. */
    public function testRunPublishesOnlyItsNetHandoverDelta(): void
    {
        $objects = $this->mountSeam();
        $this->underCaller(function () use ($objects): void {
            foreach ([1 => 0, 3 => 2] as $outgoing => $delta) {
                $id = JournalReceiptScope::run(
                    JournalReceiptData::agent('run-handover', self::BUSINESS),
                    static function () use ($outgoing): ?int {
                        $id = JournalReceiptScope::currentId();
                        for ($frame = 0; $frame < $outgoing; ++$frame) {
                            self::assertSame($id, JournalReceiptScope::stampHandover());
                        }
                        return $id;
                    },
                );
                $receipt = $objects[(string)$id];
                self::assertTrue($objects->retainLocal);
                self::assertSame(['adjustHandovers'], $receipt->calls);
                self::assertSame([$delta], $receipt->deltas);
            }
        });
    }

    /** Existing parts publish only their net handover delta under the short-lived runner. */
    public function testExistingPartsKeepNetDeltasCleanupAndTheBusinessFailure(): void
    {
        $objects = $this->mountSeam();
        $this->underCaller(function () use ($objects): void {
            $id = JournalReceiptScope::start(JournalReceiptData::agent('parts', self::BUSINESS));
            self::assertSame(41, $id);
            $receipt = $objects->created[0];
            self::assertSame('kept', JournalReceiptScope::runPart($id, self::BUSINESS, function () use ($id): string {
                self::assertSame(self::BUSINESS, ExecutionContext::currentAgentId());
                self::assertSame([], $this->scopeConsumers());
                self::assertSame($id, JournalReceiptScope::stampHandover());
                self::assertSame($id, JournalReceiptScope::stampHandover());

                return 'kept';
            }));
            self::assertSame([2], $receipt->deltas);
            $failure = new RuntimeException('part failed');
            try {
                JournalReceiptScope::join($id, self::BUSINESS, static function () use ($failure): void {
                    JournalReceiptScope::stampHandover();
                    throw $failure;
                });
                self::fail('The callback failure was lost');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertSame([2, 0], $receipt->deltas);
            self::assertSame(['adjustHandovers', 'adjustHandovers', 'deleteIfEmpty'], $receipt->calls);
            JournalReceiptScope::join($id, self::BUSINESS, static fn (): string => 'empty');
            self::assertSame([2, 0, -1], $receipt->deltas);
            self::assertSame(['adjustHandovers', 'adjustHandovers', 'deleteIfEmpty', 'adjustHandovers', 'deleteIfEmpty'], $receipt->calls);
            $this->assertCallerFrame();
        });
        $this->assertOuterFrame();
        self::assertFalse(Database::isConnected(0));
        self::assertFalse(Database::isConnected(1));
    }

    private function receiptsOver(JournalReceiptSeamObjects $objects): DbChangeLogReceipts
    {
        $receipts = DbChangeLogReceipts::forMigration();
        $receipts->setObjectCollection($objects);

        return $receipts;
    }

    private function storedReceipt(DbChangeLogReceipts $receipts): DbChangeLogReceipt
    {
        $object = JournalReceiptSeam::create();
        $object->standAsStored();
        $item = new DbChangeLogReceipt($object);
        $item->setCollection($receipts);
        $item->setActionsClass($receipts->getItemActionsClass());

        return $item;
    }

    private function grant(TruthSourceOperation ...$operations): void
    {
        TruthSourceRegistry::register(
            HilosDbContext::changeLogReceipts,
            TruthSourceKeys::all(),
            self::AGENT,
            TruthSourceOperations::of(...$operations),
        );
    }

    /**
     * The production context is abstract, so the seam sits on an empty fixture.
     * That fixture does not repeat the framework mount.
     */
    private function mountSeam(): JournalReceiptSeamObjects
    {
        $objects = JournalReceiptSeamObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $receipts = $this->receiptsOver($objects);
        $context = new JournalReceiptScopeContext();
        $context->mountReceipts($receipts);
        Hilos::$db = $context;

        return $objects;
    }

    /**
     * The request id has no ambient setter. The caller's frame is pushed whole, and the scope
     * has to put that same frame back when its own runner returns.
     *
     * @param callable(): void $work
     */
    private function underCaller(callable $work): void
    {
        $this->outerAgent = ExecutionContext::currentAgentId();
        $this->outerAccept = ExecutionContext::currentAcceptKey();
        $this->outerRequest = ExecutionContext::currentRequestId();
        TruthSourceRegistry::register(
            HilosDbContext::changeLogReceipts,
            TruthSourceKeys::all(),
            self::FOREIGN,
            TruthSourceOperations::of(
                TruthSourceOperation::Add,
                TruthSourceOperation::Update,
                TruthSourceOperation::Remove,
            ),
        );
        SourceInterestRegistry::register(
            SourceChange::KIND_DB,
            HilosDbContext::changeLogReceipts,
            SourceConsumer::agent(self::FOREIGN),
        );
        ExecutionContext::run(new ExecutionFrame(self::BUSINESS, self::ACCEPT, self::REQUEST), $work);
    }

    private function assertOuterFrame(): void
    {
        self::assertSame($this->outerAgent, ExecutionContext::currentAgentId());
        self::assertSame($this->outerAccept, ExecutionContext::currentAcceptKey());
        self::assertSame($this->outerRequest, ExecutionContext::currentRequestId());
        self::assertSame([], $this->scopeConsumers());
    }

    /** @return list<string> Runner consumers still registered for the receipt collection */
    private function scopeConsumers(): array
    {
        $found = [];
        foreach (
            SourceInterestRegistry::consumersOf(SourceChange::KIND_DB, HilosDbContext::changeLogReceipts) as $consumer
        ) {
            if (str_contains($consumer, self::RUNNER_MARK)) {
                $found[] = $consumer;
            }
        }

        return $found;
    }

    private function assertCallerFrame(): void
    {
        self::assertSame(self::BUSINESS, ExecutionContext::currentAgentId());
        self::assertSame(self::ACCEPT, ExecutionContext::currentAcceptKey());
        self::assertSame(self::REQUEST, ExecutionContext::currentRequestId());
        self::assertSame([], $this->scopeConsumers());
        self::assertContains(
            SourceConsumer::agent(self::FOREIGN),
            SourceInterestRegistry::consumersOf(SourceChange::KIND_DB, HilosDbContext::changeLogReceipts),
        );
        self::assertNull(JournalReceiptScope::currentId());
    }

    private function assertRunner(string $agent): void
    {
        self::assertNotSame(self::BUSINESS, $agent);
        self::assertStringStartsWith(self::RUNNER_MARK, $agent);
    }
}

/**
 * Object item that records receipt mutations and does not touch SQL.
 */
final class JournalReceiptSeam extends ObjectChangeLogReceipt
{
    /** @var list<string> Mutation and read names that ran */
    public array $calls = [];

    public ?int $delta = null;

    /** @var list<int> Every net delta passed by the scope */
    public array $deltas = [];

    public ?string $cleanupAgent = null;

    public ?string $cleanupAccept = null;

    public ?string $cleanupRequest = null;

    public ?DatabaseException $releaseFailure = null;

    /** Marks the row stored so an item action asks for update or remove, not create. */
    public function standAsStored(): void
    {
        $this->entity->id = 41;
        $this->entity->created_at = 1792758896123;
        $this->entity->channel = 'page';
        $this->entity->action = 'rename';
        $this->entity->flushRelated();
    }

    public function adjustHandovers(int $delta): void
    {
        $this->calls[] = 'adjustHandovers';
        $this->delta = $delta;
        $this->deltas[] = $delta;
        if ($this->releaseFailure !== null) {
            throw $this->releaseFailure;
        }
    }

    public function standInserted(int $id): void
    {
        $this->standAsStored();
        $this->entity->id = $id;
        $this->entity->flushRelated();
    }

    public function deleteIfEmpty(): void
    {
        $this->calls[] = 'deleteIfEmpty';
        $this->cleanupAgent = ExecutionContext::currentAgentId();
        $this->cleanupAccept = ExecutionContext::currentAcceptKey();
        $this->cleanupRequest = ExecutionContext::currentRequestId();
    }

    public function deleteEmptyMigrationReceipt(): void
    {
        $this->calls[] = 'deleteEmptyMigrationReceipt';
    }
}

/**
 * Object collection that records an insert and does not touch SQL.
 */
final class JournalReceiptSeamObjects extends ObjectChangeLogReceipts
{
    public bool $inserted = false;

    public ?JournalReceiptData $data = null;

    public ?bool $retainLocal = null;

    /** @var list<array{int, string}> Receipt ids and writers passed to the mutation */
    public array $writers = [];

    /** @var list<JournalReceiptSeam> Receipts this collection handed to a scope */
    public array $created = [];

    /** @var list<?string> Agent current while each insert ran */
    public array $insertAgents = [];

    public ?string $insertAccept = null;

    public ?string $insertRequest = null;

    public int $nextId = 41;

    /**
     * @param mixed $offset Existing receipt key
     * @return bool Whether this fixture inserted that receipt
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->offsetGet($offset) !== null;
    }

    /**
     * @param mixed $offset Existing receipt key
     * @return ?ObjectChangeLogReceipt Recorded inserted receipt, without SQL
     */
    public function offsetGet(mixed $offset): ?ObjectChangeLogReceipt
    {
        foreach ($this->created as $receipt) {
            if ((string)$receipt->id === (string)$offset) {
                return $receipt;
            }
        }

        return null;
    }

    public function insertReceipt(JournalReceiptData $data, bool $retainLocal): ObjectChangeLogReceipt
    {
        $this->inserted = true;
        $this->data = $data;
        $this->retainLocal = $retainLocal;
        $this->insertAgents[] = ExecutionContext::currentAgentId();
        $this->insertAccept = ExecutionContext::currentAcceptKey();
        $this->insertRequest = ExecutionContext::currentRequestId();
        $receipt = JournalReceiptSeam::create();
        $receipt->standInserted($this->nextId);
        $this->nextId++;
        $this->created[] = $receipt;

        return $receipt;
    }

    /**
     * Records a writer without looking up the receipt or touching SQL.
     *
     * @param int $receiptId Global receipt row id
     * @param string $writerAgentId Agent supplied by the caller
     */
    public function recordWriter(int $receiptId, string $writerAgentId): void
    {
        $this->writers[] = [$receiptId, $writerAgentId];
    }
}

/** Empty context so a unit case can hand the seam to JournalReceiptScope. */
final class JournalReceiptScopeContext extends HilosDbContext
{
    public function configure(): void
    {
    }

    public function mountReceipts(DbChangeLogReceipts $receipts): void
    {
        $this->_dbItemCollections[self::changeLogReceipts] = $receipts;
    }
}
