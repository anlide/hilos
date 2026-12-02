<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Collection\ChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class HilosChangeLogArchiverAgentTest extends TestCase
{
    private const string MONTH = '2001-03';
    private const string LIST = 'archive change log: list interrupted months';

    private ?HilosDbContext $previousDb;

    /** Saves the database facade before wiring the collection double. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
    }

    /** Restores the database facade for the next test. */
    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        parent::tearDown();
    }

    public function testTheFirstTickListsInterruptedMonthsOncePerStart(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::exactly(2))->method('interruptedMonths')->willReturnCallback(static function () use ($agent): array {
            self::assertSame([self::LIST, 120.0], end($agent->declarations));
            return [];
        });

        $agent->onTick();
        $agent->onStart();
        self::assertSame([], $agent->declarations);
        $agent->onTick();
        $agent->onTick();
        self::assertSame([[self::LIST, 120.0]], $agent->declarations);

        $agent->onStart();
        $agent->onTick();
        self::assertSame([[self::LIST, 120.0], [self::LIST, 120.0]], $agent->declarations);
        self::assertSame([], $agent->errors);
    }

    public function testAListFailureIsLoggedOnceAndDoesNotArmAnotherTick(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $batches->expects(self::once())->method('interruptedMonths')->willThrowException(new DatabaseException('journal unavailable'));

        $agent->onStart();
        $agent->onTick();
        $agent->onTick();

        self::assertSame([[self::LIST, 120.0]], $agent->declarations);
        self::assertSame(['Cannot resume interrupted change log archives: journal unavailable'], $agent->errors);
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

        self::assertSame([[self::LIST, 120.0], ['archive change log ' . self::MONTH . ': write', 120.0]], $agent->declarations);
        self::assertSame([$message], $agent->errors);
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

        self::assertSame(['Cannot resume interrupted change log archives: Month ' . self::MONTH . ': batch unavailable'], $agent->errors);
    }

    public function testTransferMonthDeclaresTheWorkBeforeReadingTheBatch(): void
    {
        $agent = new RecordingChangeLogArchiverAgent();
        $batches = $this->mountBatches();
        $failure = new DatabaseException('batch unavailable');
        $batches->expects(self::once())->method('readForTransfer')->with(self::MONTH)
            ->willReturnCallback(static function () use ($agent, $failure): never {
                self::assertSame([['archive change log ' . self::MONTH . ': write', 120.0]], $agent->declarations);
                throw $failure;
            });

        try {
            $agent->transfer(self::MONTH);
            self::fail('The requested transfer should propagate the persistence failure');
        } catch (DatabaseException $caught) {
            self::assertSame($failure, $caught);
        }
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

    /** @return ChangeLogBatches&MockObject Double mounted at the normal View entrance */
    private function mountBatches(): ChangeLogBatches&MockObject
    {
        $batches = $this->createMock(ChangeLogBatches::class);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::changeLogBatches)->willReturn($batches);
        Hilos::$db = $db;

        return $batches;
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
