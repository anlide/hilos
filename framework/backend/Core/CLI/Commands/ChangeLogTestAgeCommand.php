<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Constants\TimeConstants;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\ChangeLogAgeCommandData;
use Hilos\Environment\Exception\EnvException;

/**
 * ChangeLogTestAgeCommand - age change-log receipts into an earlier month (test-only).
 *
 * The rewrite happens in the change-log agent and not here: the journal is the agent's to own.
 * This half parses the receipt ids, `--months-ago` and `--split`, sends them, and prints the
 * month the agent reports. Test-only ({@see AbstractCommandChannelTestCommand}).
 */
class ChangeLogTestAgeCommand extends AbstractCommandChannelTestCommand
{
    /** @var list<string> Option names this command reads, without the leading dashes */
    public const array OPTIONS = [
        self::OPTION_MONTHS_AGO,
        self::OPTION_SPLIT,
    ];

    private const string OPTION_MONTHS_AGO = 'months-ago';

    private const string OPTION_SPLIT = 'split';

    /**
     * Returns command name for CLI routing.
     *
     * @return string Command name (test:change-log:age)
     */
    public function getName(): string
    {
        return CliCommands::CHANGE_LOG_TEST_AGE;
    }

    /**
     * Returns short command description for help listing.
     *
     * @return string One-line description
     */
    public function getDescription(): string
    {
        return 'Age change-log receipts into an earlier month (test-only)';
    }

    /**
     * Returns full help text with usage and examples.
     *
     * @return string Multi-line help text
     */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:change-log:age <receiptId> [<receiptId> ...] --months-ago=<N> [--split]

Description:
  Ask the running change-log agent to age the named receipts by N months, then
  print the month each receipt landed in and the month its entries moved into.
  Refuses on a production-like environment.

Arguments:
  <receiptId>       Receipt id, a positive integer; repeat for several receipts

Options:
  --months-ago=<N>  Whole months to move back (at least 1)
  --split           Forward the split flag to the agent

Usage:
  php cli.php test:change-log:age 7 --months-ago=2
  php cli.php test:change-log:age 7 11 --months-ago=2 --split
HELP;
    }

    /**
     * Sends the age request and prints one line per receipt from the agent's reply.
     *
     * Months are copied from the reply. A repeated receipt id is sent once, at its first
     * occurrence. A reply that is ok but cannot be printed is a broken channel answer.
     *
     * @param array<string, mixed> $options Parsed options (--months-ago, optional --split)
     * @param list<string> $args Positional args: one or more receipt ids
     * @return int Exit code (0 on success)
     * @throws CommandException When the command name is not registered as test-only
     * @throws InvalidFormatException When the parsed arguments cannot form a command payload
     */
    protected function run(array $options, array $args): int
    {
        $receiptIds = self::receiptIds($args);
        $monthsAgo = self::monthsAgo($options);
        if ($receiptIds === null || $monthsAgo === null) {
            echo "Usage: test:change-log:age <receiptId> [<receiptId> ...] --months-ago=<N> [--split]\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        $split = ($options[self::OPTION_SPLIT] ?? false) === true;

        try {
            $result = $this->sendCommand(
                CliCommands::CHANGE_LOG_TEST_AGE,
                new ChangeLogAgeCommandData($receiptIds, $monthsAgo, $split)->toArray(),
            );
        } catch (EnvException $e) {
            echo "Error: {$e->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CHANGE_LOG_TEST_AGE);
        }

        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        return self::printAgedReceipts($receiptIds, $result->reply->payload);
    }

    /**
     * @param list<string> $args Positional receipt ids, as typed
     * @return ?list<int> Positive ids, first occurrence kept, or null when the list is unusable
     */
    private static function receiptIds(array $args): ?array
    {
        if ($args === []) {
            return null;
        }

        $receiptIds = [];
        $seen = [];
        foreach ($args as $argument) {
            if (!is_string($argument) || !ctype_digit($argument)) {
                return null;
            }
            $receiptId = (int)$argument;
            if ($receiptId < 1) {
                return null;
            }
            if (array_key_exists($receiptId, $seen)) {
                continue;
            }
            $seen[$receiptId] = true;
            $receiptIds[] = $receiptId;
        }

        return $receiptIds;
    }

    /**
     * @param array<string, mixed> $options Parsed options
     * @return ?int Whole months, at least 1, or null when the option is absent or unusable
     */
    private static function monthsAgo(array $options): ?int
    {
        if (!array_key_exists(self::OPTION_MONTHS_AGO, $options)) {
            return null;
        }

        $monthsAgo = $options[self::OPTION_MONTHS_AGO];
        if (!is_string($monthsAgo) || !ctype_digit($monthsAgo)) {
            return null;
        }

        $months = (int)$monthsAgo;
        if ($months < 1) {
            return null;
        }

        return $months;
    }

    /**
     * Prints one success line per requested receipt, in request order.
     *
     * @param list<int> $receiptIds Receipt ids in request order
     * @param array<string, mixed> $payload Ok reply payload
     * @return int Exit code (0 when every requested receipt could be printed)
     */
    private static function printAgedReceipts(array $receiptIds, array $payload): int
    {
        $month = $payload[ChangeLogAgeCommandData::month] ?? null;
        $changesMonth = $payload[ChangeLogAgeCommandData::changesMonth] ?? null;
        $receipts = $payload[ChangeLogAgeCommandData::receipts] ?? null;
        if (!is_string($month) || !is_string($changesMonth) || !is_array($receipts)) {
            return self::missingReplyField();
        }

        /** @var array<int, array{int, int}> $byId */
        $byId = [];
        foreach ($receipts as $receipt) {
            if (!is_array($receipt)) {
                return self::missingReplyField();
            }
            $id = $receipt[ChangeLogAgeCommandData::id] ?? null;
            $createdAt = $receipt[ChangeLogAgeCommandData::createdAt] ?? null;
            $entries = $receipt[ChangeLogAgeCommandData::entries] ?? null;
            if (!is_int($id) || !is_int($createdAt) || !is_int($entries) || array_key_exists($id, $byId)) {
                return self::missingReplyField();
            }
            $byId[$id] = [$createdAt, $entries];
        }

        foreach ($receiptIds as $receiptId) {
            if (!array_key_exists($receiptId, $byId)) {
                return self::missingReplyField();
            }
        }
        if (count($byId) !== count($receiptIds)) {
            return self::missingReplyField();
        }

        foreach ($receiptIds as $receiptId) {
            [$createdAtMs, $entries] = $byId[$receiptId];
            $at = self::formatCreatedAt($createdAtMs);
            echo "Aged receipt {$receiptId} into {$month} at {$at}; its {$entries} entries into {$changesMonth}\n";
        }

        return ExitCode::SUCCESS;
    }

    /**
     * @return int Exit code for an ok reply that cannot be printed
     */
    private static function missingReplyField(): int
    {
        echo "Command failed: the reply is missing a field\n";

        return ExitCode::ERROR;
    }

    /**
     * @param int $createdAtMs Epoch milliseconds from the agent's reply
     * @return string UTC ISO-8601 with milliseconds
     */
    private static function formatCreatedAt(int $createdAtMs): string
    {
        // Division truncates toward zero, so a moment before 1970 borrows one second to keep its milliseconds positive.
        $seconds = intdiv($createdAtMs, TimeConstants::MS_PER_SECOND);
        $remainder = $createdAtMs % TimeConstants::MS_PER_SECOND;
        if ($remainder < 0) {
            $seconds--;
            $remainder += TimeConstants::MS_PER_SECOND;
        }

        return DateTimeImmutable::createFromTimestamp($seconds)
            ->setMicrosecond($remainder * TimeConstants::US_PER_MILLISECOND)
            ->setTimezone(new DateTimeZone(TimeConstants::UTC_TIME_ZONE))
            ->format(TimeConstants::ISO_UTC_MILLISECONDS_FORMAT);
    }
}
