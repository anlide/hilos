<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Actions\Item\ChangeLogBatchActions;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseConnectionPolicy;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Collection\ChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Files\ContentHash;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class HilosChangeLogArchiverAgentTest extends TestCase
{
    private const string MONTH = '2001-03';
    private const string TRANSFER_LIST = 'archive change log: list interrupted months';
    private const string RETURN_SCAN = 'return change log: verify';
    private const string CLEANUP_FAILURE = 'Cannot clean up unpublished change log return portions: Not connected to database at index '
        . ChangeLogDatabase::CONNECTION_INDEX;
    private const float PORTION_SECONDS = 120.0;

    private ?HilosDbContext $previousDb;

    /** @var array<int, DatabaseConnectionConfig> Original connection configuration */
    private array $previousConfigurations;

    /** @var array<int, mixed> Original database connections */
    private array $previousConnections;

    /** Give journal readers a schema name and keep startup cleanup away from a live connection. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $configurations = new ReflectionProperty(Database::class, 'configurations');
        $connections = new ReflectionProperty(Database::class, 'connections');
        $this->previousConfigurations = $configurations->getValue();
        $this->previousConnections = $connections->getValue();
        $configurations->setValue(null, [DatabaseConnectionDefaults::PRIMARY_INDEX => new DatabaseConnectionConfig(
            DatabaseConnectionDefaults::HOST,
            DatabaseConnectionDefaults::USER,
            DatabaseConnectionDefaults::PASSWORD,
            'archiver_unit',
            DatabaseConnectionDefaults::PORT,
            DatabaseConnectionDefaults::CHARSET,
            null,
            DatabaseConnectionPolicy::DEFAULT_RECONNECT_ATTEMPTS,
            DatabaseConnectionPolicy::DEFAULT_RECONNECT_DELAY_MS,
        )]);
        $connections->setValue(null, []);
    }

    /** Restores the database facade and the connection registry for the next test. */
    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        (new ReflectionProperty(Database::class, 'configurations'))->setValue(null, $this->previousConfigurations);
        (new ReflectionProperty(Database::class, 'connections'))->setValue(null, $this->previousConnections);
        parent::tearDown();
    }

    public function testTheFirstTickRunsBothRecoveryPassesOncePerStart(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturnCallback(static function () use ($agent): array {
            self::assertSame([self::TRANSFER_LIST, self::PORTION_SECONDS], end($agent->declarations));
            return [];
        });
        $batches->expects(self::exactly(2))->method('interruptedReturnMonths')->willReturnCallback(static function () use ($agent): array {
            self::assertSame([self::RETURN_SCAN, self::PORTION_SECONDS], end($agent->declarations));
            self::assertSame(self::CLEANUP_FAILURE, end($agent->errors));
            return [];
        });

        $agent->onTick();
        $agent->onStart();
        self::assertSame([], $agent->declarations);
        $agent->onTick();
        $agent->onTick();
        $pass = [
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS], // Sweep unpublished portions.
            [self::RETURN_SCAN, self::PORTION_SECONDS], // List returning batches.
        ];
        self::assertSame($pass, $agent->declarations);
        self::assertSame([self::CLEANUP_FAILURE], $agent->errors);

        $agent->onStart();
        $agent->onTick();
        self::assertSame([...$pass, ...$pass], $agent->declarations);
        self::assertSame([self::CLEANUP_FAILURE, self::CLEANUP_FAILURE], $agent->errors);
    }

    public function testListFailuresAreLoggedOnceAndDoNotPreventTheOtherPassOrRearmTheTick(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('interruptedMonths')->willThrowException(new DatabaseException('journal unavailable'));
        $batches->expects(self::once())->method('interruptedReturnMonths')
            ->willThrowException(new DatabaseException('returning batches unavailable'));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([
            'Cannot resume interrupted change log archives: journal unavailable',
            self::CLEANUP_FAILURE,
            'Cannot resume interrupted change log returns: returning batches unavailable',
        ], $agent->errors);
    }

    public function testTheFirstTickReportsTheFileFailureUnderTheAgent(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $message = 'Cannot finish change log archive for ' . self::MONTH . ': file is absent';
        $batches->expects(self::once())->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willThrowException(new FileReadException($message));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            ['archive change log ' . self::MONTH . ': write', self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([$message, self::CLEANUP_FAILURE], $agent->errors);
    }

    /** A non-file failure stops the pass and identifies the affected month. */
    public function testTheFirstTickNamesTheMonthWhenItsReadFails(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('interruptedMonths')->willReturn([self::MONTH]);
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willThrowException(new DatabaseException('batch unavailable'));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            'Cannot resume interrupted change log archives: Month ' . self::MONTH . ': batch unavailable',
            self::CLEANUP_FAILURE,
        ], $agent->errors);
    }

    public function testTransferMonthDeclaresTheWorkBeforeReadingTheBatch(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $failure = new DatabaseException('batch unavailable');
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback(static function () use ($agent, $failure): never {
                self::assertSame([['archive change log ' . self::MONTH . ': write', self::PORTION_SECONDS]], $agent->declarations);
                throw $failure;
            });

        try {
            $agent->transfer(self::MONTH);
            self::fail('The requested transfer should propagate the persistence failure');
        } catch (DatabaseException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testAnInterruptedReturnRefusalIsLoggedAndTheNextMonthIsAttempted(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $nextMonth = '2001-04';
        $batches->expects(self::once())->method('interruptedReturnMonths')->willReturn([self::MONTH, $nextMonth]);
        $batches->expects(self::exactly(2))->method('readForTransfer')->willReturnMap([
            [self::MONTH, $this->returningBatchWithoutManifest()],
            [$nextMonth, null],
        ]);

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([
            [self::TRANSFER_LIST, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            [self::RETURN_SCAN, self::PORTION_SECONDS],
            ['return change log ' . self::MONTH . ': verify', self::PORTION_SECONDS],
            ["return change log {$nextMonth}: verify", self::PORTION_SECONDS],
        ], $agent->declarations);
        self::assertSame([
            self::CLEANUP_FAILURE,
            'Cannot verify the published return manifest for ' . self::MONTH . ': Change log batch ' . self::MONTH
                . ' has no published return manifest',
            "Cannot resume change log return for {$nextMonth}: Month {$nextMonth} is not in the archive",
        ], $agent->errors);
    }

    public function testDirectReturnPreservesThePublicRefusalAndLogsItsCauseOnce(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback(function () use ($agent): ChangeLogBatch {
                self::assertSame([['return change log ' . self::MONTH . ': verify', self::PORTION_SECONDS]], $agent->declarations);
                return $this->returningBatchWithoutManifest();
            });

        try {
            $agent->restore(self::MONTH);
            self::fail('A returning month with missing manifest metadata should be refused');
        } catch (ValidationException $failure) {
            self::assertSame('Month ' . self::MONTH . ' could not finish returning to the database', $failure->getMessage());
            self::assertInstanceOf(DatabaseException::class, $failure->getPrevious());
        }

        self::assertSame([
            'Cannot verify the published return manifest for ' . self::MONTH . ': Change log batch ' . self::MONTH
                . ' has no published return manifest',
        ], $agent->errors);
    }

    public function testSendBackCallsTheBatchActionWithoutAWatchdogDeclaration(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $actions = $this->createMock(ChangeLogBatchActions::class);
        $actions->expects(self::once())->method('sendBack');
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->with('actions')->willReturn($actions);
        $this->mountBatches()->expects(self::once())->method('readForTransfer')->with(self::MONTH)->willReturn($batch);

        self::assertSame($batch, $agent->sendBack(self::MONTH));
        self::assertSame([], $agent->declarations);
        self::assertSame([], $agent->errors);
    }

    public function testAnUnknownCommandIsAnError(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::never())->method('queryPageItems');

        $agent->onSignalCommand(new CommandRequestDTO('cid', CliCommands::BACKUP_TEST_AGE), 'command', CliCommands::BACKUP_TEST_AGE);

        self::assertCount(1, $agent->replies);
        self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        self::assertSame(
            'Unknown command: ' . CliCommands::BACKUP_TEST_AGE,
            $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    public function testBatchesCommandRepliesWithSortedReportPayload(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('queryPageItems')
            ->with(self::callback(static fn (TableQueryDTO $query): bool => $query->limit === TableConstants::NO_LIMIT))
            ->willReturn([
                TableConstants::RESULT_KEY_ROWS => [
                    self::batch('2026-09', ChangeLogBatchState::Returned, true, 1),
                    self::batch('2026-08', ChangeLogBatchState::Archived, false, 1),
                ],
            ]);

        $agent->onSignalCommand(
            new CommandRequestDTO('cid', CliCommands::CHANGE_LOG_TEST_BATCHES),
            'command',
            CliCommands::CHANGE_LOG_TEST_BATCHES,
        );

        self::assertCount(1, $agent->replies);
        self::assertTrue($agent->replies[0]->isOk());
        self::assertSame([
            ChangeLogBatchReport::batches => [
                [
                    ChangeLogBatchReport::month => '2026-08',
                    ChangeLogBatchReport::state => ChangeLogBatchState::Archived->value,
                    ChangeLogBatchReport::protectedFromNight => false,
                    ChangeLogBatchReport::file => '2026-08.v1.jsonl.gz',
                ],
                [
                    ChangeLogBatchReport::month => '2026-09',
                    ChangeLogBatchReport::state => ChangeLogBatchState::Returned->value,
                    ChangeLogBatchReport::protectedFromNight => true,
                    ChangeLogBatchReport::file => '2026-09.v1.jsonl.gz',
                ],
            ],
        ], $agent->replies[0]->payload);
    }

    public function testBatchesCommandRepliesWithErrorWhenReadFails(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('queryPageItems')->willThrowException(new DatabaseException('batches unavailable'));

        $agent->onSignalCommand(
            new CommandRequestDTO('cid', CliCommands::CHANGE_LOG_TEST_BATCHES),
            'command',
            CliCommands::CHANGE_LOG_TEST_BATCHES,
        );

        self::assertCount(1, $agent->replies);
        self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        self::assertSame('batches unavailable', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
    }

    private static function batch(
        string $month,
        ChangeLogBatchState $state,
        bool $protectedFromNight,
        int $fileVersion,
    ): ChangeLogBatch {
        $entity = new EntityChangeLogBatch();
        $entity->month = $month;
        $entity->state = $state->value;
        $entity->protected_from_night = $protectedFromNight;
        $entity->entries = 0;
        $entity->database_bytes = 0;
        $entity->file_bytes = null;
        $entity->file_version = $fileVersion;
        $entity->file_sha256 = null;
        $entity->open_receipts = '[]';

        return new ChangeLogBatch(ObjectChangeLogBatch::fromEntity($entity));
    }

    /** @return ChangeLogBatches&MockObject Double mounted at the normal View entrance */
    private function mountBatches(): ChangeLogBatches&MockObject
    {
        $batches = $this->createMock(ChangeLogBatches::class);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::changeLogBatches)->willReturn($batches);
        Hilos::$db = $db;

        return $batches;
    }

    private function returningBatchWithoutManifest(): ChangeLogBatch
    {
        $batch = $this->createMock(ChangeLogBatch::class);
        $batch->method('__get')->willReturnMap([
            ['state', ChangeLogBatchState::Returning->value],
            ['fileVersion', 1],
            ['fileSha256', hash(ContentHash::ALGORITHM, 'published archive')],
            ['returnManifestSha256', null],
        ]);
        return $batch;
    }
}

final class RecordingChangeLogArchiverAgent extends AbstractHilosChangeLogArchiverAgent
{
    /** @var list<array{string, float}> Watchdog declarations in call order */
    public array $declarations = [];

    /** @var list<string> Diagnostics emitted by the archive owner */
    public array $errors = [];

    /** @var list<CommandReplyDTO> Replies the command handler sent */
    public array $replies = [];

    /** Observe the declaration the real long operation sends before running its work. */
    public function __construct()
    {
        $this->bindLongOperation(function (string $what, float $seconds): void {
            $this->declarations[] = [$what, $seconds];
        });
    }

    /**
     * @param string $month Past UTC month
     * @return ?ChangeLogBatch Result returned through the real transfer entry point
     */
    public function transfer(string $month): ?ChangeLogBatch
    {
        return $this->transferMonth($month);
    }

    public function restore(string $month): ChangeLogBatch
    {
        return $this->returnMonth($month);
    }

    public function sendBack(string $month): ChangeLogBatch
    {
        return $this->sendMonthBack($month);
    }

    /** @param CommandReplyDTO $reply Reply the handler built */
    public function replyToCommand(CommandReplyDTO $reply): void
    {
        $this->replies[] = $reply;
    }

    /** @param string $message Error reported under the agent */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}
