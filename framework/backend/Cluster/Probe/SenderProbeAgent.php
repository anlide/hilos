<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use DateTimeImmutable;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\SentSignalDoneListener;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;

/** Sends confirmed cluster stand pings from this node and logs their terminal outcomes. */
final class SenderProbeAgent extends AbstractAgent implements SentSignalDoneListener
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_PROBE_SENDER;

    public const array AGENT_COMMANDS = [CliCommands::CLUSTER_TEST_SIGNAL_SEND];

    /** @var array<int, string> Correlation tokens for this instance's pending worker-local sends */
    private array $tokensBySendId = [];

    /** Pending tokens have the lifetime of this instance. */
    public function onStop(): void
    {
    }

    /**
     * Queues the ping and replies as soon as the send has a number.
     *
     * @param CommandRequestDTO $data Command request and ping fields
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws InvalidArgumentException When the ping or command reply cannot be named
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        $reply = match ($data->command) {
            CliCommands::CLUSTER_TEST_SIGNAL_SEND => $this->queuePing($data),
            default => CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"),
        };

        $this->replyToCommand($reply);
    }

    /** @param SentSignalOutcome $outcome Successfully completed ping */
    public function onSentSignalDone(SentSignalOutcome $outcome): void
    {
        $this->logOutcome($outcome);
    }

    /** @param SentSignalOutcome $outcome Ping with a terminal failure */
    protected function onSentSignalFailed(SentSignalOutcome $outcome): void
    {
        $this->logOutcome($outcome);
    }

    /**
     * @param CommandRequestDTO $request Ping command to accept or refuse
     * @return CommandReplyDTO The result of queuing the ping
     * @throws InvalidArgumentException When the ping cannot be named
     */
    private function queuePing(CommandRequestDTO $request): CommandReplyDTO
    {
        try {
            $ping = ProbePingSignalData::fromArray($request->payload);
        } catch (InvalidFormatException $exception) {
            return CommandReplyDTO::error($request->correlationId, $exception->getMessage());
        }

        $sendId = $this->sendToAgent(HilosSignalConstants::HILOS_PROBE_PING, $ping);
        $this->tokensBySendId[$sendId] = $ping->token;

        return CommandReplyDTO::ok($request->correlationId, [CommandConstants::FIELD_MESSAGE => "sent {$ping->token}"]);
    }

    /** @param SentSignalOutcome $outcome Terminal outcome that releases its correlation token */
    private function logOutcome(SentSignalOutcome $outcome): void
    {
        $endedAtUs = (new DateTimeImmutable())->format('Uu');
        $token = $this->tokensBySendId[$outcome->sendId] ?? "#{$outcome->sendId}";
        unset($this->tokensBySendId[$outcome->sendId]);

        $message = "Probe ping {$token} ended: {$outcome->outcome->value}";
        if ($outcome->refusal !== null) {
            $message .= " {$outcome->refusal->reason->value}";
        }

        $this->logAgentInfo("{$message} [epochUs={$endedAtUs}]");
    }
}
