<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOutcome;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** The two messages between the Site MCP server and an executor: their fields and their way through the envelopes. */
final class McpOperationSignalsTest extends TestCase
{
    private const string CORRELATION_ID = '0123456789abcdef0123456789abcdef';

    /** Values a careless trip through JSON turns into other ones. */
    private const string EXACT_JSON = '{"amount":2.0,"copies":0,"express":false,"options":[],"note":null,"label":"0"}';

    /** @return iterable<string, array{McpOperationRequestSignalData|McpOperationReplySignalData, array<string, mixed>}> Message and its fields */
    public static function messages(): iterable
    {
        yield 'direct call of a guest' => [
            self::directCall(),
            [
                'correlationId' => self::CORRELATION_ID,
                'operation' => 'fixture_quote',
                'address' => 'site',
                'userId' => null,
                'runLevel' => null,
                'argumentsJson' => self::EXACT_JSON,
            ],
        ];
        yield 'call of a person through a runner' => [
            new McpOperationRequestSignalData(
                self::CORRELATION_ID,
                McpDeliveryFixtureHilos::NOTE_CHANGE,
                McpAddress::SITE,
                7,
                McpLevel::CHANGE,
                '{"id":1,"text":""}',
            ),
            [
                'correlationId' => self::CORRELATION_ID,
                'operation' => 'fixture_note_change',
                'address' => 'site',
                'userId' => 7,
                'runLevel' => 'change',
                'argumentsJson' => '{"id":1,"text":""}',
            ],
        ];
        yield 'result with exact values' => [
            McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, self::EXACT_JSON),
            self::replyFields('ok', resultJson: self::EXACT_JSON),
        ];
        yield 'result that is the JSON null' => [
            McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, 'null'),
            self::replyFields('ok', resultJson: 'null'),
        ];
        yield 'refusal with its diagnostics in order' => [
            McpOperationReplySignalData::refused(
                self::CORRELATION_ID,
                McpDeliveryFixtureHilos::QUOTE,
                new McpCallRefusedException(McpOutcome::INVALID_PARAMETERS, ['second name', 'first name', 'second name']),
            ),
            self::replyFields('refused', outcome: 'invalid_parameters', errors: ['second name', 'first name', 'second name']),
        ];
        yield 'call that was not delivered' => [
            McpOperationReplySignalData::notDelivered(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE),
            self::replyFields('not_delivered'),
        ];
        yield 'call with an unknown end' => [
            McpOperationReplySignalData::unknown(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE),
            self::replyFields('unknown'),
        ];
    }

    /**
     * @param McpOperationRequestSignalData|McpOperationReplySignalData $message Message to carry
     * @param array<string, mixed> $fields Its fields as every envelope carries them
     */
    #[DataProvider('messages')]
    public function testAMessageSurvivesTheSignalWorkerAndPeerEnvelopes(
        McpOperationRequestSignalData|McpOperationReplySignalData $message,
        array $fields,
    ): void {
        self::assertSame($fields, $message->toArray());

        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_MCP_OPERATION),
            new AgentSignalData($message),
        );
        $toWorker = WorkerDTO::factoryWorkerDTO(new DaemonAgentMessageDTO('receiving-agent', $signal)->toJson() . "\n");
        $toDaemon = WorkerDTO::factoryWorkerDTO(WorkerDaemonClient::encodeLine(new WorkerAgentMessageDTO('sending-agent', $signal, 1)));
        $peer = PeerDTO::fromWire(new PeerSignalDTO('sending-node', 'receiving-node', 'test_agent', null, $signal)->toJson());
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $toWorker);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $toDaemon);
        self::assertInstanceOf(PeerSignalDTO::class, $peer);

        foreach ([SignalDTO::fromArray($signal->toArray()), $toWorker->signal, $toDaemon->signal, $peer->signal] as $restored) {
            self::assertInstanceOf(AgentSignalData::class, $restored->data);
            self::assertInstanceOf($message::class, $restored->data->data);
            self::assertSame(get_object_vars($message), get_object_vars($restored->data->data));
        }
    }

    /** @return iterable<string, array{McpOperationRequestSignalData|McpOperationReplySignalData, string}> Message and one of its keys */
    public static function requiredKeys(): iterable
    {
        $reply = McpOperationReplySignalData::unknown(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE);
        foreach (['request' => self::directCall(), 'reply' => $reply] as $name => $message) {
            foreach (array_keys($message->toArray()) as $key) {
                yield "{$name} without {$key}" => [$message, $key];
            }
        }
    }

    /**
     * @param McpOperationRequestSignalData|McpOperationReplySignalData $message Complete message
     * @param string $key Key the sender left out
     */
    #[DataProvider('requiredKeys')]
    public function testAnAbsentKeyIsRefusedEvenWhereItMayHoldNull(
        McpOperationRequestSignalData|McpOperationReplySignalData $message,
        string $key,
    ): void {
        $fields = $message->toArray();
        unset($fields[$key]);

        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessageMatches("/ under key {$key}\\z/");

        $message::fromArray($fields);
    }

    /**
     * @return iterable<string, array{McpOperationRequestSignalData|McpOperationReplySignalData, array<string, mixed>}>
     *     Message and fields it cannot hold
     */
    public static function unacceptableFields(): iterable
    {
        yield 'call from the admin address' => [self::directCall(), ['address' => 'admin']];
        yield 'call from an unknown address' => [self::directCall(), ['address' => 'shop']];
        yield 'person id as text' => [self::directCall(), ['userId' => '7']];
        yield 'unknown run level' => [self::directCall(), ['runLevel' => 'write']];
        yield 'arguments that were already decoded' => [self::directCall(), ['argumentsJson' => ['amount' => 2.0]]];

        $ok = McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, '1');
        yield 'success without a result' => [$ok, ['resultJson' => null]];
        yield 'success with an outcome' => [$ok, ['outcome' => 'not_found']];
        yield 'success with diagnostics' => [$ok, ['errors' => ['Not found.']]];
        yield 'unknown status' => [$ok, ['status' => 'done']];

        $refused = McpOperationReplySignalData::refused(
            self::CORRELATION_ID,
            McpDeliveryFixtureHilos::QUOTE,
            new McpCallRefusedException(McpOutcome::NOT_FOUND, ['Not found.']),
        );
        yield 'refusal with a result' => [$refused, ['resultJson' => 'null']];
        yield 'refusal without an outcome' => [$refused, ['outcome' => null]];
        yield 'refusal without diagnostics' => [$refused, ['errors' => []]];
        yield 'refusal with an unknown outcome' => [$refused, ['outcome' => 'busy']];
        yield 'diagnostics that are not a list of texts' => [$refused, ['errors' => [404]]];

        $empties = [
            McpOperationReplySignalData::notDelivered(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE),
            McpOperationReplySignalData::unknown(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE),
        ];
        foreach ($empties as $empty) {
            yield "{$empty->status->value} with a result" => [$empty, ['resultJson' => '1']];
            yield "{$empty->status->value} with an outcome" => [$empty, ['outcome' => 'not_found']];
            yield "{$empty->status->value} with diagnostics" => [$empty, ['errors' => ['Not found.']]];
        }
    }

    /**
     * @param McpOperationRequestSignalData|McpOperationReplySignalData $message Message that is restored as it is
     * @param array<string, mixed> $fields Fields that contradict the rest or hold a foreign value
     */
    #[DataProvider('unacceptableFields')]
    public function testFieldsThatContradictTheMessageAreRefused(
        McpOperationRequestSignalData|McpOperationReplySignalData $message,
        array $fields,
    ): void {
        self::assertEquals($message, $message::fromArray($message->toArray()));

        $this->expectException(InvalidFormatException::class);

        $message::fromArray($fields + $message->toArray());
    }

    public function testTheTextInsideAMessageIsLeftToItsReader(): void
    {
        $call = McpOperationRequestSignalData::fromArray(['argumentsJson' => '{"amount":'] + self::directCall()->toArray());
        $reply = McpOperationReplySignalData::fromArray(self::replyFields('ok', resultJson: '{"price":'));

        self::assertSame('{"amount":', $call->argumentsJson);
        self::assertSame('{"price":', $reply->resultJson);
    }

    public function testOnlyTheCallHandsAnOpenReceiptOver(): void
    {
        $scopes = new ReflectionProperty(JournalReceiptScope::class, 'ids');
        $previous = $scopes->getValue();
        $scopes->setValue(null, [['id' => 41, 'handovers' => 0, 'receipt' => null]]);
        try {
            self::assertSame(41, self::queuedReceipt(HilosSignalConstants::HILOS_MCP_OPERATION, self::directCall()));
            self::assertNull(self::queuedReceipt(
                HilosSignalConstants::HILOS_SITE_MCP_REPLY,
                McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, '1'),
            ));
            self::assertSame(1, $scopes->getValue()[0]['handovers']);
        } finally {
            $scopes->setValue(null, $previous);
        }
    }

    private static function directCall(): McpOperationRequestSignalData
    {
        return new McpOperationRequestSignalData(
            self::CORRELATION_ID,
            McpDeliveryFixtureHilos::QUOTE,
            McpAddress::SITE,
            null,
            null,
            self::EXACT_JSON,
        );
    }

    /**
     * @param string $status Status on the wire
     * @param ?string $resultJson Result on the wire
     * @param ?string $outcome Outcome on the wire
     * @param list<string> $errors Diagnostics on the wire
     * @return array<string, mixed> Every field of a reply to the direct call
     */
    private static function replyFields(string $status, ?string $resultJson = null, ?string $outcome = null, array $errors = []): array
    {
        return [
            'correlationId' => self::CORRELATION_ID,
            'operation' => 'fixture_quote',
            'status' => $status,
            'resultJson' => $resultJson,
            'outcome' => $outcome,
            'errors' => $errors,
        ];
    }

    /**
     * @param string $signalName Name the message is sent under
     * @param SignalDataInterface $message Message to queue
     * @return ?int Receipt the queued message carries
     */
    private static function queuedReceipt(string $signalName, SignalDataInterface $message): ?int
    {
        $router = new SignalRouter();
        $router->queueSignal(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($signalName),
            new AgentSignalData($message),
        );
        $queued = $router->getNextQueuedSignal()?->data;
        self::assertInstanceOf(AgentSignalData::class, $queued);
        self::assertEquals($message, $queued->data);

        return $queued->receiptId;
    }
}
