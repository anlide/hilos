<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ChangeLogTestForgetCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchForget;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeLogTestForgetCommandTest extends TestCase
{
    private const string MONTH = '2026-08';
    private const string ADDRESS = '127.0.0.1:8094';

    private ?EnvAccessor $previousEnv = null;
    private string|false $previousAppEnv = false;

    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = Hilos::$env;
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function wrongArgumentCounts(): iterable
    {
        yield 'no month' => [[]];
        yield 'two months' => [[self::MONTH, '2026-09']];
    }

    /** @param list<string> $args */
    #[DataProvider('wrongArgumentCounts')]
    public function testWrongArgumentCountPrintsUsageWithoutSending(array $args): void
    {
        $command = $this->createPartialMock(ChangeLogTestForgetCommand::class, ['sendCommand']);
        $command->expects(self::never())->method('sendCommand');

        $this->expectOutputString("Usage: test:change-log:forget <YYYY-MM>\n");
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], $args));
    }

    /** @return iterable<string, array{int, int, bool, string}> */
    public static function okCounts(): iterable
    {
        yield 'removed' => [4, 2, true, "Forgot 2026-08: 4 entries, 2 files, batch removed\n"];
        yield 'absent' => [0, 0, false, "Forgot 2026-08: 0 entries, 0 files, batch absent\n"];
    }

    #[DataProvider('okCounts')]
    public function testOkReplyPrintsTheCounts(int $entries, int $files, bool $batch, string $output): void
    {
        $command = $this->createPartialMock(ChangeLogTestForgetCommand::class, ['sendCommand']);
        $command->expects(self::once())->method('sendCommand')
            ->with(CliCommands::CHANGE_LOG_TEST_FORGET, ['month' => self::MONTH])
            ->willReturn(CommandChannelResult::replied(CommandReplyDTO::ok('cid', [
                'month' => self::MONTH,
                'entries' => $entries,
                'files' => $files,
                'batch' => $batch,
            ]), self::ADDRESS));

        $this->expectOutputString($output);
        self::assertSame(ExitCode::SUCCESS, $command->execute([], [self::MONTH]));
    }

    public function testRefusalUsesTheSharedStandardErrorPrinter(): void
    {
        $command = $this->createPartialMock(ChangeLogTestForgetCommand::class, ['sendCommand', 'printToStandardError']);
        $command->method('sendCommand')->willReturn(CommandChannelResult::replied(
            CommandReplyDTO::error('cid', 'No agent in this installation answers test:change-log:forget'),
            self::ADDRESS,
        ));
        $command->expects(self::once())->method('printToStandardError')
            ->with('Refused: No agent in this installation answers test:change-log:forget')
            ->willReturn(ExitCode::ERROR);

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::MONTH]));
    }

    public function testChannelFailureUsesTheSharedStandardErrorPrinter(): void
    {
        $command = $this->createPartialMock(ChangeLogTestForgetCommand::class, ['sendCommand', 'printToStandardError']);
        $command->method('sendCommand')->willReturn(CommandChannelResult::timedOut(self::ADDRESS));
        $command->expects(self::once())->method('printToStandardError')
            ->with(self::stringContains('The daemon did not answer test:change-log:forget within'))
            ->willReturn(ExitCode::ERROR);

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::MONTH]));
    }

    public function testTheRequestRoundTripsWithOnlyTheMonth(): void
    {
        $payload = new ChangeLogForgetCommandData(self::MONTH)->toArray();
        $roundTrip = ChangeLogForgetCommandData::fromArray($payload);

        self::assertSame(['month' => self::MONTH], $payload);
        self::assertSame(self::MONTH, $roundTrip->month);
        self::assertSame($payload, $roundTrip->toArray());
    }

    public function testTheForgetOperationRefusesOnProduction(): void
    {
        putenv('APP_ENV=' . AppEnv::PROD->value);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Change log forgetting is test-only');

        (new ChangeLogBatchForget())->forget(ChangeLogMonth::fromString(self::MONTH));
    }
}
