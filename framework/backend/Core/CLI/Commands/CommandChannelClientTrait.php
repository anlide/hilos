<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\API\AsyncCommandClient;
use Hilos\Cluster\ClusterLeaderCommands;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Constants\TimeConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Throwable;

/**
 * The {@see AsyncCommandClient} round-trip a CLI command uses to reach the running daemon.
 *
 * A trait rather than a base class because the two callers cannot share an ancestor: the
 * test-only family ({@see AbstractCommandChannelTestCommand}) must keep extending
 * {@see TestOnlyCommand} so it refuses on a production-like environment, while an operator
 * command like {@see BackupVerifyCommand} is a plain {@see CommandInterface} that must NOT
 * refuse there - reaching the daemon is the only thing they have in common.
 *
 * One wait budget serves every caller. Three commands used to carry their own copy of this
 * round-trip with a 2-second budget of their own; the budget a command waits for its daemon is
 * not something a command has an opinion about, and the copies proved it by disagreeing without
 * anyone having decided they should.
 *
 * That budget is no longer declared here either, for the same reason one step out: this trait is
 * the MIDDLE link of the production chain, and the agent inside it has to run out of patience
 * first or its reason never reaches anyone. {@see CommandChannelWindows} holds all three windows
 * together and derives the inner one from this one, so the order cannot drift.
 */
trait CommandChannelClientTrait
{
    /** @var string What a refusal is called when the daemon answered with one and worded no reason */
    private const string UNWORDED_REFUSAL = 'unknown error';

    private const int MAX_TCP_PORT = 65535;

    /**
     * Sends one command over the channel and waits for its reply.
     *
     * @param string $command Wire name of a master or agent command
     * @param array<string, mixed> $payload Request payload for the command owner
     * @param ?float $waitSeconds Wait budget, or the standard caller window when null
     * @return CommandChannelResult Reply, or why none arrived
     * @throws EnvException When daemon host/port env values are missing or invalid
     */
    protected function sendCommand(
        string $command,
        array $payload,
        ?float $waitSeconds = null,
    ): CommandChannelResult {
        $host = Hilos::$env[EnvConstants::HILOS_DAEMON_HOST]->string();
        $port = Hilos::$env[EnvConstants::COMMAND_PORT]->int();
        $strictWindow = $command === CliCommands::CLUSTER_JOIN || in_array($command, ClusterLeaderCommands::VOTE_COMMANDS, true);
        $leaderCommand = in_array($command, ClusterLeaderCommands::COMMANDS, true);
        if ($leaderCommand && !self::isCommandHost($host, checkDnsSize: $strictWindow)) {
            throw new EnvInvalidValueException('HILOS_DAEMON_HOST must contain a host name or IP address');
        }
        $checkPort = $leaderCommand || in_array($command, [
            CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST,
            CliCommands::ANALYTICS_TEST_SETTING_CHANGES,
        ], true);
        if ($checkPort && ($port <= 0 || $port > self::MAX_TCP_PORT)) {
            throw new EnvInvalidValueException('COMMAND_PORT is outside the TCP port range');
        }
        $address = "{$host}:{$port}";

        $client = $this->createCommandClient($host, $port);
        $request = new CommandRequestDTO(
            correlationId: RandomHelper::hex(8),
            command: $command,
            payload: $payload,
        );

        try {
            $client->startRequest($request);
            if ($leaderCommand) {
                $client->failOnReplyEof();
            }

            // Join and the vote commands have a strict monotonic window. Other callers keep their original wall-clock wait.
            $clock = $strictWindow ? $this->commandChannelSeconds(...) : static fn (): float => microtime(true);
            $deadline = $clock() + ($waitSeconds ?? CommandChannelWindows::CALLER_WAIT_SECONDS);
            while (!$client->hasResult()) {
                $now = $clock();
                if ($strictWindow ? $now >= $deadline : $now > $deadline) {
                    return CommandChannelResult::timedOut($address);
                }

                $client->tick();
                // Judge a reply within the strict window at the receive step, before another polling interval.
                if ($strictWindow && $client->hasResult()) {
                    break;
                }
                usleep(CommandConstants::POLL_INTERVAL_US);
            }
            if ($strictWindow && $clock() >= $deadline) {
                return CommandChannelResult::timedOut($address);
            }

            $reply = $client->consumeResult();
            if ($leaderCommand && $reply->correlationId !== $request->correlationId) {
                return CommandChannelResult::unmatchedReply($address);
            }

            return CommandChannelResult::replied($reply, $address);
        } catch (Throwable) {
            // Every way the socket can fail - refused, reset, unparseable - says the same thing to
            // the operator: the channel is not there. What it is NOT is a daemon that heard the
            // command and stayed silent, and that is the distinction the two texts exist for.
            return CommandChannelResult::unreachable($address);
        }
    }

    /**
     * @param string $host Daemon command host
     * @param int $port Daemon command port
     * @return AsyncCommandClient Client for one round-trip
     */
    protected function createCommandClient(string $host, int $port): AsyncCommandClient
    {
        return new AsyncCommandClient($host, $port);
    }

    /** @return float Monotonic seconds for the command reply window */
    protected function commandChannelSeconds(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Words why a round-trip came back without a reply.
     *
     * The one place either sentence is written. Callers print the SUCCESS of their own command,
     * because that is theirs to word; a failure of the transport is the transport's, and the
     * twenty-five hand-copied versions of it were identical only by luck.
     *
     * Separate from the printing for a reason that is not tidiness: the sentence goes to stderr,
     * and no test suite here can read stderr - PHPUnit's output expectations see stdout only. A
     * text returned is a text a test can pin, which is what keeps a ticket about refusals from
     * quietly ending the one check that reads them.
     *
     * @param CommandChannelResult $result Failed round-trip; a result carrying a reply is not for this
     * @param string $command Command-channel wire name that went unanswered
     * @return string Sentence naming why no reply arrived, without its line break
     */
    protected function channelFailureText(CommandChannelResult $result, string $command): string
    {
        $seconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return match ($result->failure) {
            CommandChannelFailure::TIMEOUT => "The daemon did not answer {$command} within {$seconds}s",
            CommandChannelFailure::UNMATCHED_REPLY => "The daemon reply did not match the {$command} request",
            default => "Cannot reach the daemon command channel at {$result->address}",
        };
    }

    /**
     * Prints why a round-trip came back without a reply, and answers with the exit code for it.
     *
     * @param CommandChannelResult $result Failed round-trip; a result carrying a reply is not for this
     * @param string $command Command-channel wire name that went unanswered
     * @return int Exit code to return from the command
     */
    protected function printChannelFailure(CommandChannelResult $result, string $command): int
    {
        return $this->printToStandardError($this->channelFailureText($result, $command));
    }

    /**
     * Words a refusal the daemon answered with.
     *
     * The refusal is the daemon's to word and the command's only to relay, exactly as the
     * transport failure above is. Before this, thirty-five commands each read the message out of
     * the payload and named the event themselves, and they disagreed about it: twenty-seven said
     * "Command failed", eight said "Refused", for one and the same reply.
     *
     * A reply that carries no message is still a refusal, so it is worded rather than skipped -
     * the operator has to learn that the command did not happen even when nobody said why.
     *
     * @param CommandReplyDTO $reply Error reply from the daemon; an ok reply is not for this
     * @return string Sentence relaying the refusal, without its line break
     */
    protected function refusalText(CommandReplyDTO $reply): string
    {
        // The answering agent may word no message, and the reply is still a refusal
        $message = $reply->payload[CommandConstants::FIELD_MESSAGE] ?? self::UNWORDED_REFUSAL;

        return 'Refused: ' . (is_string($message) ? $message : self::UNWORDED_REFUSAL);
    }

    /**
     * Prints a refusal the daemon answered with, and answers with the exit code for it.
     *
     * @param CommandReplyDTO $reply Error reply from the daemon; an ok reply is not for this
     * @return int Exit code to return from the command
     */
    protected function printRefusal(CommandReplyDTO $reply): int
    {
        return $this->printToStandardError($this->refusalText($reply));
    }

    /**
     * Writes one sentence to stderr and answers with the exit code a failed command returns.
     *
     * Both failures of a command channel round-trip go to stderr, and neither is a result: the
     * whole point of the two streams is that a caller can read what a command produced without
     * reading what went wrong with it. The success stays where it is, on stdout, because that
     * one IS the result.
     *
     * Protected for the reason {@see sendCommand()} is: a command double stands in for the one
     * side of itself that reaches outside the process, and stderr is the other. Nothing here
     * chooses a stream - there is one behavior and one implementation of it.
     *
     * @param string $text Sentence to write, without its line break
     * @return int Exit code to return from the command
     */
    protected function printToStandardError(string $text): int
    {
        $this->writeToStandardError($text);

        return ExitCode::ERROR;
    }

    /**
     * Writes one sentence to stderr and says nothing about how the command ends.
     *
     * The half of {@see printToStandardError()} that only writes (HIL-849). A command can have
     * something to complain about and still succeed - a grant whose flag was written but whose
     * announcement did not reach every tab is exactly that - and it needs the complaint on
     * stderr without also being told it failed.
     *
     * Split rather than loosened: {@see printToStandardError()} keeps answering
     * {@see ExitCode::ERROR} and every one of its callers keeps behaving as it did, because the
     * two streams and the exit code answer different questions and only the callers know which
     * they are asking. This continues the wording-from-writing split HIL-730 began.
     *
     * @param string $text Sentence to write, without its line break
     */
    protected function writeToStandardError(string $text): void
    {
        fwrite(STDERR, $text . "\n");
    }

    /**
     * @param string $host Host supplied separately from the port
     * @param bool $checkDnsSize Whether to enforce DNS label and name size limits
     * @return bool Whether the value is a host name, IPv4 address, or bracketed IPv6 address with an optional zone
     */
    private static function isCommandHost(string $host, bool $checkDnsSize): bool
    {
        if (preg_match('/\A[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*\.?\z/u', $host) === 1) {
            // Without FILTER_FLAG_HOSTNAME the filter checks sizes while preserving local names.
            return !$checkDnsSize || filter_var($host, FILTER_VALIDATE_DOMAIN) !== false;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        } else {
            return false;
        }
        $parts = explode('%', $host, 2);

        return filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && (!isset($parts[1]) || preg_match('/\A[a-z0-9_.-]+\z/i', $parts[1]) === 1);
    }
}
