<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogAgent;
use Hilos\Core\CLI\Commands\ChangeLogTestAgeCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\ChangeLogAgeCommandData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the CLI half of test:change-log:age.
 *
 * What is worth pinning is the seam before the round-trip: which payload the operator's
 * arguments turn into, and that a broken ok reply is not printed as an aging. The agent's
 * rewrite is not this command's. The wire name is test-only by its prefix, and the change
 * log agent declares it.
 *
 * Runs under a non-production APP_ENV so the {@see TestOnlyCommand} guard admits the body.
 */
final class ChangeLogTestAgeCommandTest extends TestCase
{
    private const string USAGE = "Usage: test:change-log:age <receiptId> [<receiptId> ...] --months-ago=<N> [--split]\n";

    /** @var int 2026-09-15T12:00:00.000Z */
    private const int SAMPLE_CREATED_AT_MS = 1789473600000;

    /** @var int 2026-09-15T12:00:00.123Z */
    private const int SAMPLE_CREATED_AT_WITH_MS = 1789473600123;

    private ?EnvAccessor $previousEnv = null;

    /** @var string|false APP_ENV the suite runs under, put back so this file does not decide what the next one reads */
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
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly(CliCommands::CHANGE_LOG_TEST_AGE));
    }

    public function testTheAgentDeclaresTheWireName(): void
    {
        self::assertSame(
            [CliCommands::CHANGE_LOG_TEST_AGE => ChangeLogAgeCommandData::class],
            AbstractHilosChangeLogAgent::AGENT_COMMANDS,
        );
    }

    /** @return array<string, array{list<string>, array<string, mixed>}> */
    public static function invalidParses(): array
    {
        return [
            'no receipt ids' => [[], ['months-ago' => '2']],
            'zero id' => [['0'], ['months-ago' => '2']],
            'negative id' => [['-3'], ['months-ago' => '2']],
            'word id' => [['abc'], ['months-ago' => '2']],
            'later bad id' => [['7', '0'], ['months-ago' => '2']],
            'missing months' => [['7'], []],
            'zero months' => [['7'], ['months-ago' => '0']],
            'negative months' => [['7'], ['months-ago' => '-1']],
            'word months' => [['7'], ['months-ago' => 'two']],
            'bare months flag' => [['7'], ['months-ago' => true]],
        ];
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidParses')]
    public function testAParseErrorPrintsUsageAndDoesNotSend(array $args, array $options): void
    {
        $command = new ChangeLogTestAgeCommandSpy();

        $this->expectOutputString(self::USAGE);
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute($options, $args));
        self::assertNull($command->sentCommand);
    }

    public function testARepeatedIdIsSentOnceAndSplitTravelsAsTrue(): void
    {
        $command = new ChangeLogTestAgeCommandSpy();
        $command->reply = self::agedReply([7, 9], '2026-09', '2026-09', self::SAMPLE_CREATED_AT_MS, 2);

        $this->expectOutputString(
            "Aged receipt 7 into 2026-09 at 2026-09-15T12:00:00.000Z; its 2 entries into 2026-09\n"
            . "Aged receipt 9 into 2026-09 at 2026-09-15T12:00:00.000Z; its 2 entries into 2026-09\n",
        );
        self::assertSame(ExitCode::SUCCESS, $command->execute(
            ['months-ago' => '2', 'split' => true],
            ['7', '9', '7'],
        ));
        self::assertSame(CliCommands::CHANGE_LOG_TEST_AGE, $command->sentCommand);
        self::assertSame([
            ChangeLogAgeCommandData::receiptIds => [7, 9],
            ChangeLogAgeCommandData::monthsAgo => 2,
            ChangeLogAgeCommandData::split => true,
        ], $command->sentPayload);
    }

    public function testOmittingSplitSendsFalse(): void
    {
        $command = new ChangeLogTestAgeCommandSpy();
        $command->reply = self::agedReply([7], '2026-09', '2026-09', self::SAMPLE_CREATED_AT_MS, 2);

        $this->expectOutputString(
            "Aged receipt 7 into 2026-09 at 2026-09-15T12:00:00.000Z; its 2 entries into 2026-09\n",
        );
        self::assertSame(ExitCode::SUCCESS, $command->execute(['months-ago' => '2'], ['7']));
        self::assertSame([
            ChangeLogAgeCommandData::receiptIds => [7],
            ChangeLogAgeCommandData::monthsAgo => 2,
            ChangeLogAgeCommandData::split => false,
        ], $command->sentPayload);
    }

    public function testReceiptsPrintInRequestOrderFromTheReplyMonths(): void
    {
        $command = new ChangeLogTestAgeCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', [
            ChangeLogAgeCommandData::month => '2026-09',
            ChangeLogAgeCommandData::changesMonth => '2026-08',
            ChangeLogAgeCommandData::receipts => [
                [
                    ChangeLogAgeCommandData::id => 11,
                    ChangeLogAgeCommandData::createdAt => self::SAMPLE_CREATED_AT_WITH_MS,
                    ChangeLogAgeCommandData::entries => 4,
                ],
                [
                    ChangeLogAgeCommandData::id => 7,
                    ChangeLogAgeCommandData::createdAt => self::SAMPLE_CREATED_AT_MS,
                    ChangeLogAgeCommandData::entries => 2,
                ],
            ],
        ]);

        $this->expectOutputString(
            "Aged receipt 7 into 2026-09 at 2026-09-15T12:00:00.000Z; its 2 entries into 2026-08\n"
            . "Aged receipt 11 into 2026-09 at 2026-09-15T12:00:00.123Z; its 4 entries into 2026-08\n",
        );
        self::assertSame(ExitCode::SUCCESS, $command->execute(
            ['months-ago' => '2'],
            ['7', '11'],
        ));
    }

    public function testAnOkReplyWithoutTheExpectedFieldsIsAFailure(): void
    {
        $command = new ChangeLogTestAgeCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', []);

        $this->expectOutputString("Command failed: the reply is missing a field\n");
        self::assertSame(ExitCode::ERROR, $command->execute(['months-ago' => '2'], ['7']));
    }

    public function testTheRequestRoundTripsThroughFromArray(): void
    {
        $payload = (new ChangeLogAgeCommandData([7, 9], 3, false))->toArray();

        self::assertSame($payload, ChangeLogAgeCommandData::fromArray($payload)->toArray());
        self::assertSame([7, 9], ChangeLogAgeCommandData::fromArray($payload)->receiptIds);
    }

    /** @return array<string, array{list<mixed>, int}> */
    public static function refusedRequests(): array
    {
        return [
            'empty list' => [[], 1],
            'zero id' => [[0], 1],
            'negative id' => [[-1], 1],
            'non-integer id' => [[7, '8'], 1],
            'repeated id' => [[7, 7], 1],
            'months below one' => [[7], 0],
            'negative months' => [[7], -3],
        ];
    }

    /**
     * @param list<mixed> $receiptIds
     */
    #[DataProvider('refusedRequests')]
    public function testTheRequestRefusesABadListOrMonths(array $receiptIds, int $monthsAgo): void
    {
        $this->expectException(InvalidFormatException::class);

        new ChangeLogAgeCommandData($receiptIds, $monthsAgo, false);
    }

    public function testFromArrayRefusesANonBooleanSplit(): void
    {
        $this->expectException(InvalidFormatException::class);

        ChangeLogAgeCommandData::fromArray([
            ChangeLogAgeCommandData::receiptIds => [7],
            ChangeLogAgeCommandData::monthsAgo => 1,
            ChangeLogAgeCommandData::split => 'yes',
        ]);
    }

    /**
     * @param list<int> $receiptIds
     */
    private static function agedReply(
        array $receiptIds,
        string $month,
        string $changesMonth,
        int $createdAtMs,
        int $entries,
    ): CommandReplyDTO {
        $receipts = [];
        foreach ($receiptIds as $receiptId) {
            $receipts[] = [
                ChangeLogAgeCommandData::id => $receiptId,
                ChangeLogAgeCommandData::createdAt => $createdAtMs,
                ChangeLogAgeCommandData::entries => $entries,
            ];
        }

        return CommandReplyDTO::ok('cid', [
            ChangeLogAgeCommandData::month => $month,
            ChangeLogAgeCommandData::changesMonth => $changesMonth,
            ChangeLogAgeCommandData::receipts => $receipts,
        ]);
    }
}

/**
 * The command with its one outward call stood in: what it would have put on the wire is captured
 * instead, and a canned reply comes back.
 */
final class ChangeLogTestAgeCommandSpy extends ChangeLogTestAgeCommand
{
    /** @var ?string Wire name the command sent, or null when it refused before sending */
    public ?string $sentCommand = null;

    /** @var ?array<string, mixed> Payload the command sent, or null when it refused before sending */
    public ?array $sentPayload = null;

    /** @var ?CommandReplyDTO Reply handed back to the command; an empty ok reply by default */
    public ?CommandReplyDTO $reply = null;

    /**
     * Captures the round-trip instead of opening a socket.
     *
     * @param string $command Command-channel wire name
     * @param array<string, mixed> $payload Request payload
     * @param ?float $waitSeconds Wait budget (ignored)
     * @return CommandChannelResult Canned reply
     */
    protected function sendCommand(
        string $command,
        array $payload,
        ?float $waitSeconds = null,
    ): CommandChannelResult {
        $this->sentCommand = $command;
        $this->sentPayload = $payload;

        return CommandChannelResult::replied(
            $this->reply ?? CommandReplyDTO::ok('cid', []),
            '127.0.0.1:8094',
        );
    }
}
