<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\View\Collection\ChangeLogBatches;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Hilos;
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

    /** @return ChangeLogBatches&MockObject Double mounted at the normal View entrance */
    private function mountBatches(): ChangeLogBatches&MockObject
    {
        $batches = $this->createMock(ChangeLogBatches::class);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::changeLogBatches)->willReturn($batches);
        Hilos::$db = $db;

        return $batches;
    }
}

final class RecordingChangeLogArchiverAgent extends AbstractHilosChangeLogArchiverAgent
{
    /** @var list<array{string, float}> Watchdog declarations in call order */
    public array $declarations = [];

    /** @var list<string> Diagnostics emitted by the archive owner */
    public array $errors = [];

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

    /** @param string $message Error reported under the agent */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}
