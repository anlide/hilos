<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsVisitExpectedAction;
use Hilos\Core\Analytics\DTO\AnalyticsBrowserEntryCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Utils\Helpers\JsonHelper;
use PHPUnit\Framework\TestCase;
use Socket;

/**
 * Tests the command socket refusing a request that names nothing (HIL-547).
 *
 * This boundary is the one place that can turn a malformed line into an ANSWER: the
 * tick guard behind it (HIL-569) keeps a broken line from taking the master down,
 * but all it can do for the sender is close the connection, and a CLI that gets a
 * closed socket learns nothing about what it sent.
 *
 * Since HIL-562 the refusal arrives in two shapes and the answer has to be the same
 * for both: CommandRequestDTO::fromArray() refuses a line that omits a field, while
 * a line carrying the field empty hydrates and is refused by the check that follows.
 * Since HIL-569 there is a third: a line that does not decode at all, which the
 * reader now refuses as a format failure and which therefore reaches the same answer
 * instead of leaving the read path.
 */
final class CommandClientMalformedRequestTest extends TestCase
{
    /** @var ?EnvAccessor Previous env accessor to restore after the test */
    private ?EnvAccessor $previousEnv = null;

    /** @var list<Socket> Sockets kept alive for the client under test */
    private array $sockets = [];

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            @socket_close($socket);
        }
        $this->sockets = [];

        Hilos::$env = $this->previousEnv;
        putenv('SOCKET_READ_BUFFER_SIZE');

        parent::tearDown();
    }

    public function testRequestWithoutACommandIsAnsweredWithAnError(): void
    {
        $client = $this->client();

        $client->feed([CommandConstants::FIELD_CORRELATION_ID => 'corr-1']);

        $this->assertSame(CommandConstants::STATUS_ERROR, $client->lastReply()[CommandConstants::FIELD_STATUS] ?? null);
        $this->assertSame('corr-1', $client->lastReply()[CommandConstants::FIELD_CORRELATION_ID] ?? null);
    }

    public function testRequestWithoutACorrelationIdIsAnsweredWithAnError(): void
    {
        $client = $this->client();

        $client->feed([CommandConstants::FIELD_COMMAND => CommandConstants::COMMAND_PING]);

        $this->assertSame(CommandConstants::STATUS_ERROR, $client->lastReply()[CommandConstants::FIELD_STATUS] ?? null);
    }

    public function testRequestNamingItsFieldsEmptyIsAnsweredWithAnError(): void
    {
        $client = $this->client();

        $client->feed([
            CommandConstants::FIELD_CORRELATION_ID => 'corr-3',
            CommandConstants::FIELD_COMMAND => '',
            CommandConstants::FIELD_PAYLOAD => [],
        ]);

        $this->assertSame(CommandConstants::STATUS_ERROR, $client->lastReply()[CommandConstants::FIELD_STATUS] ?? null);
        $this->assertSame('corr-3', $client->lastReply()[CommandConstants::FIELD_CORRELATION_ID] ?? null);
    }

    public function testRequestWithoutItsArgumentMapIsAnsweredRatherThanThrown(): void
    {
        $client = $this->client();

        $client->feed([
            CommandConstants::FIELD_CORRELATION_ID => 'corr-4',
            CommandConstants::FIELD_COMMAND => CommandConstants::COMMAND_PING,
        ]);

        $this->assertSame(CommandConstants::STATUS_ERROR, $client->lastReply()[CommandConstants::FIELD_STATUS] ?? null);
        $this->assertSame('corr-4', $client->lastReply()[CommandConstants::FIELD_CORRELATION_ID] ?? null);
    }

    public function testALineThatDoesNotDecodeIsAnsweredRatherThanThrown(): void
    {
        $client = $this->client();

        $client->feedRaw('{"a":}');

        $this->assertSame(CommandConstants::STATUS_ERROR, $client->lastReply()[CommandConstants::FIELD_STATUS] ?? null);
    }

    /**
     * The minus of answering a line too broken to say who sent it: the reply carries
     * no correlation id, and the CLI matches it to its request only because
     * AsyncCommandClient reads the first line that arrives.
     */
    public function testTheAnswerToAnUndecodableLineCarriesNoCorrelationId(): void
    {
        $client = $this->client();

        $client->feedRaw('{"a":}');

        $this->assertSame('', $client->lastReply()[CommandConstants::FIELD_CORRELATION_ID] ?? null);
    }

    public function testAWellFormedPingStillAnswersOk(): void
    {
        $client = $this->client();

        $client->feed([
            CommandConstants::FIELD_CORRELATION_ID => 'corr-2',
            CommandConstants::FIELD_COMMAND => CommandConstants::COMMAND_PING,
            CommandConstants::FIELD_PAYLOAD => [],
        ]);

        $this->assertSame(CommandConstants::STATUS_OK, $client->lastReply()[CommandConstants::FIELD_STATUS] ?? null);
        $this->assertSame('corr-2', $client->lastReply()[CommandConstants::FIELD_CORRELATION_ID] ?? null);
    }

    public function testBrowserEntryKeysEncodedAsAnObjectAreRefusedBeforeRouting(): void
    {
        $appEnvKey = EnvConstants::APP_ENV->name;
        $previousAppEnv = getenv($appEnvKey);
        $previousRouter = Hilos::$sr;
        putenv($appEnvKey . '=' . AppEnv::TEST->value);
        Hilos::$sr = new SignalRouter();
        try {
            $client = $this->client();
            $entryKeys = ['0123456789abcdef0123456789abcdef'];
            $payload = new AnalyticsBrowserEntryCommandData($entryKeys, 'news.example', null, null, null, null, null)->toArray();
            $client->feed(new CommandRequestDTO(
                'object-keys',
                CliCommands::ANALYTICS_TEST_BROWSER_ENTRY,
                [AnalyticsCommandConstants::FIELD_ENTRY_KEYS => (object) $entryKeys] + $payload,
            )->toArray());

            self::assertSame([
                CommandConstants::FIELD_CORRELATION_ID => 'object-keys',
                CommandConstants::FIELD_STATUS => CommandConstants::STATUS_ERROR,
                CommandConstants::FIELD_PAYLOAD => [
                    CommandConstants::FIELD_MESSAGE => 'Analytics browser entry keys must be a JSON array',
                ],
            ], $client->lastReply());
            self::assertSame(1, $client->replyCount());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $client->feed(new CommandRequestDTO('list-keys', CliCommands::ANALYTICS_TEST_BROWSER_ENTRY, $payload)->toArray());

            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($signal);
            self::assertSame(SignalTypeConstants::COMMAND_REQUEST, $signal->signalType->getType());
            self::assertSame(CliCommands::ANALYTICS_TEST_BROWSER_ENTRY, $signal->signalName->getName());
            self::assertInstanceOf(CommandRequestDTO::class, $signal->data);
            self::assertSame('list-keys', $signal->data->correlationId);
            self::assertSame($payload, $signal->data->payload);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame(1, $client->replyCount());
        } finally {
            Hilos::$sr = $previousRouter;
            putenv($previousAppEnv === false ? $appEnvKey : $appEnvKey . '=' . $previousAppEnv);
        }
    }

    public function testVisitProbeActionsEncodedAsAnObjectAreRefusedBeforeRouting(): void
    {
        $appEnvKey = EnvConstants::APP_ENV->name;
        $previousAppEnv = getenv($appEnvKey);
        $previousRouter = Hilos::$sr;
        putenv($appEnvKey . '=' . AppEnv::TEST->value);
        Hilos::$sr = new SignalRouter();
        try {
            $client = $this->client();
            $entryKey = '0123456789abcdef0123456789abcdef';
            $actionName = 'Save_Item';
            $payload = new AnalyticsVisitCommandData(
                0,
                [new AnalyticsVisitExpectedAction($entryKey, $actionName, 1)],
            )->toArray();
            $client->feed(new CommandRequestDTO(
                'object-actions',
                AnalyticsCommandConstants::TEST_VISIT,
                [AnalyticsCommandConstants::FIELD_ACTIONS => (object) $payload[AnalyticsCommandConstants::FIELD_ACTIONS]] + $payload,
            )->toArray());

            $reply = $client->lastReply();
            self::assertSame([
                CommandConstants::FIELD_CORRELATION_ID => 'object-actions',
                CommandConstants::FIELD_STATUS => CommandConstants::STATUS_ERROR,
                CommandConstants::FIELD_PAYLOAD => [
                    CommandConstants::FIELD_MESSAGE => 'Analytics visit probe actions must be a JSON array',
                ],
            ], $reply);
            $errorMessage = $reply[CommandConstants::FIELD_PAYLOAD][CommandConstants::FIELD_MESSAGE];
            self::assertStringNotContainsString($entryKey, $errorMessage);
            self::assertStringNotContainsString($actionName, $errorMessage);
            self::assertSame(1, $client->replyCount());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $client->feed(new CommandRequestDTO('list-actions', AnalyticsCommandConstants::TEST_VISIT, $payload)->toArray());

            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($signal);
            self::assertSame(SignalTypeConstants::COMMAND_REQUEST, $signal->signalType->getType());
            self::assertSame(AnalyticsCommandConstants::TEST_VISIT, $signal->signalName->getName());
            self::assertInstanceOf(CommandRequestDTO::class, $signal->data);
            self::assertSame('list-actions', $signal->data->correlationId);
            self::assertSame($payload, $signal->data->payload);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame(1, $client->replyCount());
        } finally {
            Hilos::$sr = $previousRouter;
            putenv($previousAppEnv === false ? $appEnvKey : $appEnvKey . '=' . $previousAppEnv);
        }
    }

    /**
     * Builds a command client over a socket pair the test owns.
     *
     * @return CommandClientMalformedRequestTestClient Client under test
     */
    private function client(): CommandClientMalformedRequestTestClient
    {
        $pair = [];
        socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
        $this->sockets[] = $pair[0];
        $this->sockets[] = $pair[1];

        return new CommandClientMalformedRequestTestClient($pair[0], new CommandServer('127.0.0.1', 0));
    }
}

/**
 * Command client that takes a request straight from the test instead of the socket.
 */
final class CommandClientMalformedRequestTestClient extends CommandClient
{
    /**
     * Hands one request to the read-buffer parser as the CLI would send it.
     *
     * @param array<string, mixed> $request Request payload
     */
    public function feed(array $request): void
    {
        $this->readBuffer .= json_encode($request) . "\n";
        $this->processReadBuffer();
    }

    /**
     * Hands one line to the read-buffer parser exactly as it arrived on the wire.
     *
     * The extractor takes a message by its brackets, so a line only reaches the
     * reader when its braces balance - `{"a":}` does, and does not decode.
     *
     * @param string $line Line the CLI sent, without its terminator
     */
    public function feedRaw(string $line): void
    {
        $this->readBuffer .= $line . "\n";
        $this->processReadBuffer();
    }

    /** @return int Number of reply lines queued for this connection */
    public function replyCount(): int
    {
        return substr_count($this->writeBuffer, "\n");
    }

    /**
     * Reads back the reply the parser queued for the CLI.
     *
     * @return array<string, mixed> Decoded reply, or an empty array when none was queued
     */
    public function lastReply(): array
    {
        $lines = array_filter(explode("\n", $this->writeBuffer), static fn(string $line): bool => $line !== '');
        $reply = JsonHelper::tryDecode((string) end($lines));

        return is_array($reply) ? $reply : [];
    }
}
