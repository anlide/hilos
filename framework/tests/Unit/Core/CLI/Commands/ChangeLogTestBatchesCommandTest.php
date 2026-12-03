<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\CLI\Commands\ChangeLogTestBatchesCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Item\ChangeLogBatch as ViewChangeLogBatch;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the CLI half of test:change-log:batches and its shared report shape.
 *
 * Runs under a non-production APP_ENV so the {@see TestOnlyCommand} guard admits the body.
 */
final class ChangeLogTestBatchesCommandTest extends TestCase
{
    private const string USAGE = "Usage: test:change-log:batches\n";

    private ?EnvAccessor $previousEnv = null;

    /** @var string|false APP_ENV the suite runs under, restored on tearDown */
    private string|false $previousAppEnv = false;

    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv !== null) {
            Hilos::$env = $this->previousEnv;
        }
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    public function testTheNameIsTestOnly(): void
    {
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly(CliCommands::CHANGE_LOG_TEST_BATCHES));
    }

    public function testTheArchiverDeclaresTheWireName(): void
    {
        self::assertSame(
            [
                CliCommands::CHANGE_LOG_TEST_BATCHES,
                CliCommands::CHANGE_LOG_TEST_FORGET => ChangeLogForgetCommandData::class,
            ],
            AbstractHilosChangeLogArchiverAgent::AGENT_COMMANDS,
        );
    }

    public function testAnArgumentPrintsUsageAndDoesNotSend(): void
    {
        $command = new ChangeLogTestBatchesCommandSpy();

        $this->expectOutputString(self::USAGE);
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], ['2026-08']));
        self::assertNull($command->sentCommand);
    }

    public function testOkReplyPrintsOneJsonLineAndSendsEmptyPayload(): void
    {
        $command = new ChangeLogTestBatchesCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', [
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
            ChangeLogBatchReport::liveMonths => ['2026-07', '2026-09'],
        ]);

        $this->expectOutputString(
            '{"batches":[{"month":"2026-08","state":"archived","protectedFromNight":false,"file":"2026-08.v1.jsonl.gz"},'
            . '{"month":"2026-09","state":"returned","protectedFromNight":true,"file":"2026-09.v1.jsonl.gz"}],'
            . '"liveMonths":["2026-07","2026-09"]}'
            . "\n",
        );
        self::assertSame(ExitCode::SUCCESS, $command->execute([], []));
        self::assertSame(CliCommands::CHANGE_LOG_TEST_BATCHES, $command->sentCommand);
        self::assertSame([], $command->sentPayload);
    }

    public function testEmptyReportPrintsBothJsonLists(): void
    {
        $command = new ChangeLogTestBatchesCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', [ChangeLogBatchReport::batches => [], ChangeLogBatchReport::liveMonths => []]);

        $this->expectOutputString("{\"batches\":[],\"liveMonths\":[]}\n");
        self::assertSame(ExitCode::SUCCESS, $command->execute([], []));
        self::assertSame(CliCommands::CHANGE_LOG_TEST_BATCHES, $command->sentCommand);
        self::assertSame([], $command->sentPayload);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidOkPayloads(): array
    {
        return [
            'missing batches' => [[ChangeLogBatchReport::liveMonths => []]],
            'non-array batches' => [[ChangeLogBatchReport::batches => 'none', ChangeLogBatchReport::liveMonths => []]],
            'associative batches' => [[ChangeLogBatchReport::batches => ['2026-08' => []], ChangeLogBatchReport::liveMonths => []]],
            'missing live months' => [[ChangeLogBatchReport::batches => []]],
            'non-array live months' => [[ChangeLogBatchReport::batches => [], ChangeLogBatchReport::liveMonths => '2026-08']],
            'associative live months' => [[ChangeLogBatchReport::batches => [], ChangeLogBatchReport::liveMonths => [1 => '2026-08']]],
            'non-string live month' => [[ChangeLogBatchReport::batches => [], ChangeLogBatchReport::liveMonths => ['2026-08', 9]]],
            'unencodable payload' => [[ChangeLogBatchReport::batches => [NAN], ChangeLogBatchReport::liveMonths => []]],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('invalidOkPayloads')]
    public function testAnOkReplyWithAnInvalidReportIsAFailure(array $payload): void
    {
        $command = new ChangeLogTestBatchesCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', $payload);

        $this->expectOutputString("Command failed: the reply is missing a field\n");
        self::assertSame(ExitCode::ERROR, $command->execute([], []));
    }

    public function testARefusalReturnsErrorAndWritesToStandardError(): void
    {
        $command = new ChangeLogTestBatchesCommandSpy();
        $command->reply = CommandReplyDTO::error('cid', 'No agent in this installation answers test:change-log:batches');

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], []));
        self::assertSame(
            'Refused: No agent in this installation answers test:change-log:batches',
            $command->stderr,
        );
    }

    public function testAChannelFailureReturnsErrorAndWritesToStandardError(): void
    {
        $command = new ChangeLogTestBatchesCommandSpy();
        $command->result = CommandChannelResult::timedOut('127.0.0.1:8094');

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], []));
        self::assertStringContainsString('The daemon did not answer test:change-log:batches within', $command->stderr);
    }

    public function testReportPayloadSortsMonthsAndFormatsActiveFileNames(): void
    {
        self::assertSame(['batches' => [], 'liveMonths' => []], ChangeLogBatchReport::payload([], []));

        $payload = ChangeLogBatchReport::payload([
            self::batch('2026-03', ChangeLogBatchState::Returned, true, 2),
            self::batch('2026-01', ChangeLogBatchState::Archived, false, 1),
            self::batch('2026-04', ChangeLogBatchState::Returning, false, 0),
            self::batch('2026-02', ChangeLogBatchState::Transferring, false, 1),
        ], ['2026-02', '2026-03', '2026-05']);

        self::assertSame([
            'batches' => [
                [
                    'month' => '2026-01',
                    'state' => 'archived',
                    'protectedFromNight' => false,
                    'file' => '2026-01.v1.jsonl.gz',
                ],
                [
                    'month' => '2026-02',
                    'state' => 'transferring',
                    'protectedFromNight' => false,
                    'file' => '2026-02.v1.jsonl.gz',
                ],
                [
                    'month' => '2026-03',
                    'state' => 'returned',
                    'protectedFromNight' => true,
                    'file' => '2026-03.v2.jsonl.gz',
                ],
                [
                    'month' => '2026-04',
                    'state' => 'returning',
                    'protectedFromNight' => false,
                    'file' => null,
                ],
            ],
            'liveMonths' => ['2026-02', '2026-03', '2026-05'],
        ], $payload);
    }

    private static function batch(
        string $month,
        ChangeLogBatchState $state,
        bool $protectedFromNight,
        int $fileVersion,
    ): ViewChangeLogBatch {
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

        return new ViewChangeLogBatch(ObjectChangeLogBatch::fromEntity($entity));
    }
}

/**
 * The command with its outward socket and stderr calls stood in for unit testing.
 */
final class ChangeLogTestBatchesCommandSpy extends ChangeLogTestBatchesCommand
{
    /** @var ?string Wire name the command sent, or null when it refused before sending */
    public ?string $sentCommand = null;

    /** @var ?array<string, mixed> Payload the command sent, or null when it refused before sending */
    public ?array $sentPayload = null;

    /** @var ?CommandReplyDTO Reply handed back when $result is not explicitly set */
    public ?CommandReplyDTO $reply = null;

    /** @var ?CommandChannelResult Explicit channel result, used to simulate transport failures */
    public ?CommandChannelResult $result = null;

    /** @var string Captured standard error line */
    public string $stderr = '';

    /**
     * Captures the round-trip instead of opening a socket.
     *
     * @param string $command Command-channel wire name
     * @param array<string, mixed> $payload Request payload
     * @param ?float $waitSeconds Wait budget (ignored)
     * @return CommandChannelResult Canned result
     */
    protected function sendCommand(
        string $command,
        array $payload,
        ?float $waitSeconds = null,
    ): CommandChannelResult {
        $this->sentCommand = $command;
        $this->sentPayload = $payload;

        if ($this->result !== null) {
            return $this->result;
        }

        return CommandChannelResult::replied(
            $this->reply ?? CommandReplyDTO::ok('cid', []),
            '127.0.0.1:8094',
        );
    }

    /**
     * Captures shared stderr output instead of writing to STDERR.
     *
     * @param string $text Shared printer output
     * @return int Refusal exit code
     */
    protected function printToStandardError(string $text): int
    {
        $this->stderr = $text;

        return ExitCode::ERROR;
    }
}
