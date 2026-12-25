<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliverySiteAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The Site MCP server hands a call to its executor and returns the end of it to the client that asked.
 *
 * The client's request, the executor's reply and the outcome of the send reach the server the way its
 * worker hands them over; what the server sends is read from the signal queue. Its clock stands still
 * until a test moves it.
 */
final class SiteMcpDeliveryTest extends TestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const int PERSON_ID = 7;
    private const int SENT_AT_MS = 5_000;
    private const string QUOTE_AGENT = 'agent/fixture_quote_agent';

    private const string NOT_DELIVERED = '{"status":"not_delivered","outcome":null,"errors":[],"value":null}';
    private const string UNKNOWN = '{"status":"unknown","outcome":null,"errors":[],"value":null}';
    private const string PRICE = '{"status":"ok","outcome":null,"errors":[],"value":{"price":12.0}}';

    private McpDeliverySiteAgent $server;

    private McpRightsBrowser $rights;

    private string $logDirectory;

    /** @var class-string<Hilos> */
    private string $previousApp;

    private ?SignalRouter $previousRouter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousRouter = Hilos::$sr;
        $this->bind(McpDeliveryFixtureHilos::class);
        Hilos::$sr = new SignalRouter();
        $this->logDirectory = sys_get_temp_dir() . '/hilos-mcp-site-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/worker.log');
        $this->server = new McpDeliverySiteAgent();
        $this->server->nowMs = self::SENT_AT_MS;
        $this->server->resetSentSignals(1);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);
        Hilos::resetBrowser();
        Hilos::$sr = $this->previousRouter;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        parent::tearDown();
    }

    /** @return iterable<string, array{?McpCaller, SiteMcpFixtureRequest, McpOperationRequestSignalData}> Caller, request and what is sent */
    public static function callsThatAreSent(): iterable
    {
        yield 'run by a person' => [
            McpCaller::person(McpAddress::SITE, self::PERSON_ID),
            self::tool('run_change', ['operation' => McpDeliveryFixtureHilos::NOTE_CHANGE, 'arguments' => ['id' => 3, 'text' => 'New']]),
            new McpOperationRequestSignalData(
                self::FIRST,
                McpDeliveryFixtureHilos::NOTE_CHANGE,
                McpAddress::SITE,
                self::PERSON_ID,
                McpLevel::CHANGE,
                '{"id":3,"text":"New"}',
            ),
        ];
        yield 'called directly by a guest' => [
            null,
            self::quote(1),
            new McpOperationRequestSignalData(self::FIRST, McpDeliveryFixtureHilos::QUOTE, McpAddress::SITE, null, null, '{"amount":12.5}'),
        ];
    }

    /**
     * @param ?McpCaller $caller Who asks, or null for a guest
     * @param SiteMcpFixtureRequest $request Request of the client
     * @param McpOperationRequestSignalData $sent Whole message for the executor
     */
    #[DataProvider('callsThatAreSent')]
    public function testTheExecutorGetsTheCallerTheRunnerAndTheArguments(
        ?McpCaller $caller,
        SiteMcpFixtureRequest $request,
        McpOperationRequestSignalData $sent,
    ): void {
        $this->server->caller = $caller;

        $this->ask($request, self::FIRST);

        self::assertEquals($sent, self::onlySend($this->queued())->data->data);
        self::assertSame([], $this->journal());
    }

    /**
     * @return iterable<string, array{
     *     SiteMcpFixtureRequest,
     *     string,
     *     2?: list<string>,
     *     3?: ?McpCaller,
     *     4?: ?DatabaseException,
     *     5?: class-string<McpDeliveryFixtureHilos>
     * }> Request, result for the client, journal, caller, failure of the lookup of rights and project
     */
    public static function callsThatAreNotSent(): iterable
    {
        yield 'arguments do not match' => [
            self::tool(McpDeliveryFixtureHilos::QUOTE, ['amount' => 'twelve']),
            '{"status":"refused","outcome":"invalid_parameters","errors":["Parameter \"amount\" must be of type number."],"value":null}',
        ];
        yield 'guest runs an operation for people' => [
            self::tool('run_change', ['operation' => McpDeliveryFixtureHilos::NOTE_CHANGE, 'arguments' => ['id' => 3, 'text' => 'New']]),
            '{"status":"refused","outcome":"sign_in_required","errors":["Operation \"fixture_note_change\" requires sign-in."],"value":null}',
        ];
        yield 'rights cannot be read' => [
            self::tool('run_change', ['operation' => McpDeliveryFixtureHilos::NOTE_CHANGE, 'arguments' => ['id' => 3, 'text' => 'New']]),
            self::NOT_DELIVERED,
            ['MCP operation #' . self::FIRST . ' was not sent: ' . DatabaseException::class],
            McpCaller::person(McpAddress::SITE, self::PERSON_ID),
            new DatabaseException('connection text'),
        ];
        $quote = self::quote(1);
        yield 'number beyond the range of a float' => [
            $quote->withBody(str_replace('12.5', '1e400', $quote->body)),
            self::NOT_DELIVERED,
            ['MCP operation #' . self::FIRST . ' was not sent: JsonException'],
        ];
        yield 'caller of the admin address' => [
            $quote,
            self::NOT_DELIVERED,
            ['MCP operation #' . self::FIRST . ' was not sent: its caller did not come through the site'],
            McpCaller::guest(McpAddress::ADMIN),
        ];
        yield 'service operation' => [
            self::tool('find_operation', []),
            self::NOT_DELIVERED,
            ['MCP operation #' . self::FIRST . ' was not sent: a service operation has no executor'],
            null,
            null,
            McpDeliveryServiceHilos::class,
        ];
    }

    /**
     * @param SiteMcpFixtureRequest $request Request of the client
     * @param string $result Result it gets
     * @param list<string> $journal What the journal says
     * @param ?McpCaller $caller Who asks, or null for a guest
     * @param ?DatabaseException $failure Failure of the lookup of rights, or null while it answers
     * @param class-string<McpDeliveryFixtureHilos> $project Project of the server
     */
    #[DataProvider('callsThatAreNotSent')]
    public function testACallThatCannotBeHandedOutIsAnsweredAtOnce(
        SiteMcpFixtureRequest $request,
        string $result,
        array $journal = [],
        ?McpCaller $caller = null,
        ?DatabaseException $failure = null,
        string $project = McpDeliveryFixtureHilos::class,
    ): void {
        $this->bind($project);
        $this->rights->failure = $failure;
        $this->server->caller = $caller;

        $this->ask($request, self::FIRST, 'node-2');

        $this->assertAnswered(self::FIRST, $result, node: 'node-2');
        self::assertSame($journal, $this->journal());
        $this->server->caller = null;
        $this->askQuote(self::FIRST);
    }

    /** @return iterable<string, array{string|int, string|int}> JSON-RPC ids of the first and the second client */
    public static function clientIds(): iterable
    {
        yield 'two clients with one id' => [7, 7];
        yield 'number and text' => [7, '7'];
    }

    #[DataProvider('clientIds')]
    public function testEachReplyReturnsToItsOwnClientInAnyOrder(string|int $firstId, string|int $secondId): void
    {
        $this->askQuote(self::FIRST, $firstId);
        $this->askQuote(self::SECOND, $secondId, 'node-2');

        $this->reply(McpOperationReplySignalData::ok(self::SECOND, McpDeliveryFixtureHilos::QUOTE, '"second"'));
        $this->assertAnswered(self::SECOND, '{"status":"ok","outcome":null,"errors":[],"value":"second"}', $secondId, 'node-2');

        $this->reply(McpOperationReplySignalData::ok(self::FIRST, McpDeliveryFixtureHilos::QUOTE, '"first"'));
        $this->assertAnswered(self::FIRST, '{"status":"ok","outcome":null,"errors":[],"value":"first"}', $firstId);
        self::assertSame([], $this->journal());
    }

    public function testARepeatedRequestUnderAWaitingIdIsDropped(): void
    {
        $this->askQuote(self::FIRST, 1);

        $this->ask(self::quote(2), self::FIRST);
        $this->ask(self::tool(McpDeliveryFixtureHilos::QUOTE, ['amount' => 'twelve'], 3), self::FIRST);

        self::assertSame([], $this->queued());
        self::assertSame(
            array_fill(0, 2, '[WARNING] MCP operation #' . self::FIRST . ' is already waiting, so the repeated request was dropped'),
            $this->journal(),
        );
        $this->replyWithPrice(self::FIRST);
        $this->assertAnswered(self::FIRST, self::PRICE, 1);
    }

    /** @return iterable<string, array{string, string}> Operation named by the reply and its sender */
    public static function foreignReplies(): iterable
    {
        yield 'another agent' => [McpDeliveryFixtureHilos::QUOTE, 'agent/fixture_note_agent'];
        yield 'one instance of the executor type' => [McpDeliveryFixtureHilos::QUOTE, self::QUOTE_AGENT . '#1'];
        yield 'sender that is no agent' => [McpDeliveryFixtureHilos::QUOTE, 'worker/fixture_quote_agent'];
        yield 'another operation' => [McpDeliveryFixtureHilos::NOTE_CHANGE, self::QUOTE_AGENT];
    }

    #[DataProvider('foreignReplies')]
    public function testAForeignReplyLeavesTheCallWaiting(string $operation, string $sender): void
    {
        $this->askQuote(self::FIRST);

        $this->reply(McpOperationReplySignalData::ok(self::FIRST, $operation, '"foreign"'), $sender);

        self::assertSame([], $this->queued());
        self::assertSame(['[WARNING] MCP operation #' . self::FIRST . " still waits: a reply from {$sender} is not its own"], $this->journal());
        $this->replyWithPrice(self::FIRST);
        $this->assertAnswered(self::FIRST, self::PRICE);
    }

    public function testASignalTheServerDoesNotTakeIsRefused(): void
    {
        $this->expectException(AgentUnknownSignalException::class);

        $this->server->onSignalAgent(new AgentSignalData(new SignalData([])), self::QUOTE_AGENT, HilosSignalConstants::HILOS_MCP_OPERATION);
    }

    public function testACallEndsOnceAndASuccessfulDeliveryIsNotItsEnd(): void
    {
        $sendId = $this->askQuote(self::FIRST);
        $this->deliver($sendId, DeliveryOutcome::Done);
        self::assertSame([], $this->queued());

        $this->replyWithPrice(self::FIRST);
        $this->assertAnswered(self::FIRST, self::PRICE);

        $this->askQuote(self::SECOND);
        $this->deliver($sendId, DeliveryOutcome::Done);
        self::assertSame([], $this->journal());
        $this->replyWithPrice(self::FIRST);
        self::assertSame([], $this->queued());
        self::assertSame(
            ['[WARNING] MCP operation #' . self::FIRST . ' is not waiting, so a reply from ' . self::QUOTE_AGENT . ' was dropped'],
            $this->journal(),
        );

        $this->replyWithPrice(self::SECOND);
        $this->assertAnswered(self::SECOND, self::PRICE);
    }

    public function testAnEndedCallFreesItsIdAndTheNumberOfItsSend(): void
    {
        $sendId = $this->askQuote(self::FIRST, 1);
        $this->replyWithPrice(self::FIRST);
        $this->assertAnswered(self::FIRST, self::PRICE, 1);

        $this->askQuote(self::FIRST, 2);
        $this->deliver($sendId, DeliveryOutcome::Unknown);
        self::assertSame([], $this->queued());
        $this->replyWithPrice(self::FIRST);
        $this->assertAnswered(self::FIRST, self::PRICE, 2);
    }

    /** @return iterable<string, array{DeliveryOutcome, ?DeliveryRefusal, string}> Outcome, its reason and the result for the client */
    public static function failedDeliveries(): iterable
    {
        yield 'not delivered' => [DeliveryOutcome::NotDelivered, null, self::NOT_DELIVERED];
        yield 'expired' => [DeliveryOutcome::Expired, null, self::NOT_DELIVERED];
        yield 'unknown' => [DeliveryOutcome::Unknown, null, self::UNKNOWN];

        $beforeTheExecutor = ['no_agent', 'agent_stopped', 'start_refused', 'hold_full', 'busy', 'too_large'];
        foreach (DeliveryRefusalReason::cases() as $reason) {
            yield "refused: {$reason->value}" => [
                DeliveryOutcome::Refused,
                new DeliveryRefusal($reason, $reason === DeliveryRefusalReason::Busy ? 60_000 : null),
                in_array($reason->value, $beforeTheExecutor, true) ? self::NOT_DELIVERED : self::UNKNOWN,
            ];
        }
    }

    #[DataProvider('failedDeliveries')]
    public function testAFailedDeliveryEndsItsOwnCallOnce(DeliveryOutcome $outcome, ?DeliveryRefusal $refusal, string $result): void
    {
        $sendId = $this->askQuote(self::FIRST);
        $this->askQuote(self::SECOND);

        $this->deliver($sendId, $outcome, $refusal, 'another_signal');
        $this->deliver($sendId + 100, $outcome, $refusal);
        self::assertSame([], $this->queued());

        $this->deliver($sendId, $outcome, $refusal);
        $this->assertAnswered(self::FIRST, $result);

        $this->deliver($sendId, $outcome, $refusal);
        $this->reply(McpOperationReplySignalData::ok(self::FIRST, McpDeliveryFixtureHilos::QUOTE, '"late"'));
        self::assertSame([], $this->queued());
        $usual = static fn (string $signalName): string => '[WARNING] '
            . new SentSignalOutcome($sendId, $signalName, null, $outcome, $refusal)->describe();
        self::assertSame(
            [
                $usual('another_signal'),
                ...array_fill(0, 3, $usual(HilosSignalConstants::HILOS_MCP_OPERATION)),
                '[WARNING] MCP operation #' . self::FIRST . ' is not waiting, so a reply from ' . self::QUOTE_AGENT . ' was dropped',
            ],
            $this->journal(),
        );

        $this->replyWithPrice(self::SECOND);
        $this->assertAnswered(self::SECOND, self::PRICE);
    }

    public function testAFailedDeliveryOfACallWithoutAnAddressIsOnlyJournaled(): void
    {
        $sendId = $this->askQuote('');

        $this->deliver($sendId, DeliveryOutcome::NotDelivered);

        self::assertSame([], $this->queued());
        self::assertSame(
            [
                '[WARNING] Signal hilos_mcp_operation: not_delivered',
                'MCP operation # ended, but its client cannot be answered: ' . InvalidArgumentException::class,
            ],
            $this->journal(),
        );
    }

    public function testACallThatWaitedTooLongEndsAsUnknown(): void
    {
        $this->askQuote(self::FIRST);
        $this->server->nowMs = self::SENT_AT_MS + 10_000;
        $this->askQuote(self::SECOND);

        $this->server->nowMs = self::SENT_AT_MS + 29_999;
        $this->server->onTick();
        self::assertSame([], $this->queued());
        self::assertSame([], $this->journal());

        $this->server->nowMs = self::SENT_AT_MS + 30_000;
        $this->server->onTick();
        $this->assertAnswered(self::FIRST, self::UNKNOWN);
        self::assertSame(['[WARNING] MCP operation #' . self::FIRST . ' did not end in time'], $this->journal());

        $this->server->nowMs = self::SENT_AT_MS + 40_000;
        $this->replyWithPrice(self::SECOND);
        $this->assertAnswered(self::SECOND, self::UNKNOWN);
        self::assertSame('[WARNING] MCP operation #' . self::SECOND . ' did not end in time', array_last($this->journal()));
        $this->server->onTick();
        self::assertSame([], $this->queued());
    }

    public function testOneTickEndsABoundedPortionOldestFirst(): void
    {
        $ids = array_map(static fn (int $number): string => sprintf('%032x', $number), range(1, 101));
        foreach ($ids as $correlationId) {
            $this->askQuote($correlationId);
        }
        $this->server->nowMs = self::SENT_AT_MS + 30_000;

        $this->server->onTick();
        self::assertSame(array_slice($ids, 0, 100), array_map(self::answeredId(...), $this->queued()));
        $this->server->onTick();
        self::assertSame([$ids[100]], array_map(self::answeredId(...), $this->queued()));
    }

    public function testAStoppedServerForgetsTheCallsItWaitedFor(): void
    {
        $sendId = $this->askQuote(self::FIRST);

        $this->server->onStop();
        $this->replyWithPrice(self::FIRST);
        $this->server->nowMs = self::SENT_AT_MS + 30_000;
        $this->server->onTick();
        self::assertSame([], $this->queued());

        $this->askQuote(self::FIRST);
        $this->deliver($sendId, DeliveryOutcome::NotDelivered);
        self::assertSame([], $this->queued());
        $this->replyWithPrice(self::FIRST);
        $this->assertAnswered(self::FIRST, self::PRICE);
    }

    public function testAnAnswerThatCannotBeWrittenIsAnEmptyServerError(): void
    {
        $this->askQuote(self::FIRST, node: 'node-2');

        $this->reply(McpOperationReplySignalData::ok(self::FIRST, McpDeliveryFixtureHilos::QUOTE, '{"price":'));

        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertEquals(new HttpReplyDTO(self::FIRST, 'node-2', 500, ['Cache-Control' => 'no-store'], ''), $queued[0]->data);
        self::assertSame(['MCP operation #' . self::FIRST . ' ended, but its answer was not written: JsonException'], $this->journal());
    }

    public function testAFailureWhileSendingLeavesTheEndUnknownAndNothingWaiting(): void
    {
        $router = Hilos::$sr;
        Hilos::$sr = new class extends SignalRouter {
            /**
             * @param SignalSourceInterface $signalSource Sender
             * @param SignalTypeInterface $signalType Type
             * @param SignalNameInterface $signalName Name
             * @param SignalDataInterface $signalData Data
             */
            public function queueSignal(
                SignalSourceInterface $signalSource,
                SignalTypeInterface $signalType,
                SignalNameInterface $signalName,
                SignalDataInterface $signalData,
            ): void {
                parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
                if ($signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
                    throw new LogicException('queue text');
                }
            }
        };

        $this->ask(self::quote(1), self::FIRST);

        self::assertSame(HilosSignalConstants::HILOS_MCP_OPERATION, Hilos::$sr->getNextQueuedSignal()?->signalName->getName());
        $this->assertAnswered(self::FIRST, self::UNKNOWN);
        self::assertSame(['MCP operation #' . self::FIRST . ' failed while it was being sent: ' . LogicException::class], $this->journal());
        Hilos::$sr = $router;
        $this->askQuote(self::FIRST);
    }

    /** @param class-string<Hilos> $project Project of the server, with a lookup of rights that knows no administrators */
    private function bind(string $project): void
    {
        $this->rights = new McpRightsBrowser([]);
        $project::initBrowser($this->rights);
    }

    /**
     * @param string $name Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @param string|int $id Its JSON-RPC id
     */
    private static function tool(string $name, array $arguments, string|int $id = 1): SiteMcpFixtureRequest
    {
        return SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, ['name' => $name, 'arguments' => $arguments], $id);
    }

    /** @param string|int $id JSON-RPC id of a guest who asks for a price */
    private static function quote(string|int $id): SiteMcpFixtureRequest
    {
        return self::tool(McpDeliveryFixtureHilos::QUOTE, ['amount' => 12.5], $id);
    }

    /**
     * @param SiteMcpFixtureRequest $request Request of a client
     * @param string $correlationId Id its connection is parked under
     * @param ?string $node Node that holds the connection, or null off a cluster
     */
    private function ask(SiteMcpFixtureRequest $request, string $correlationId, ?string $node = null): void
    {
        $this->server->onSignalHttpRequest(
            $request->parked($correlationId, $node),
            SignalSource::DAEMON,
            HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH,
        );
    }

    /**
     * Asks for a price and checks that the call went to its executor and the client got no answer yet.
     *
     * @param string $correlationId Id the connection is parked under
     * @param string|int $id JSON-RPC id of the client
     * @param ?string $node Node that holds the connection, or null off a cluster
     * @return int Number of the send
     */
    private function askQuote(string $correlationId, string|int $id = 1, ?string $node = null): int
    {
        $this->ask(self::quote($id), $correlationId, $node);
        $send = self::onlySend($this->queued());
        self::assertInstanceOf(McpOperationRequestSignalData::class, $send->data->data);
        self::assertSame($correlationId, $send->data->data->correlationId);

        return $send->localSend->sendId;
    }

    /**
     * @param McpOperationReplySignalData $reply Reply the worker hands to the server
     * @param string $sender Agent that sent it
     */
    private function reply(McpOperationReplySignalData $reply, string $sender = self::QUOTE_AGENT): void
    {
        $this->server->onSignalAgent(new AgentSignalData($reply), $sender, HilosSignalConstants::HILOS_SITE_MCP_REPLY);
    }

    /** @param string $correlationId Id of the call its executor answers with a price */
    private function replyWithPrice(string $correlationId): void
    {
        $this->reply(McpOperationReplySignalData::ok($correlationId, McpDeliveryFixtureHilos::QUOTE, '{"price":12.0}'));
    }

    /**
     * @param int $sendId Number of the send that ended
     * @param DeliveryOutcome $outcome How it ended
     * @param ?DeliveryRefusal $refusal Reason of a refusal
     * @param string $signalName Signal it carried
     */
    private function deliver(
        int $sendId,
        DeliveryOutcome $outcome,
        ?DeliveryRefusal $refusal = null,
        string $signalName = HilosSignalConstants::HILOS_MCP_OPERATION,
    ): void {
        self::assertTrue($this->server->handleSentSignalOutcome(new SentSignalOutcome($sendId, $signalName, null, $outcome, $refusal)));
    }

    /** @return list<SignalDTO> Everything the server queued since the last look */
    private function queued(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    /** @param list<SignalDTO> $queued Queue that must hold one operation call and nothing else */
    private static function onlySend(array $queued): SignalDTO
    {
        self::assertCount(1, $queued);
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $queued[0]->signalType->getType());
        self::assertSame(HilosSignalConstants::HILOS_MCP_OPERATION, $queued[0]->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $queued[0]->data);

        return $queued[0];
    }

    /** @param SignalDTO $signal Answer to a client */
    private static function answeredId(SignalDTO $signal): string
    {
        self::assertSame(SignalTypeConstants::HTTP_REPLY, $signal->signalType->getType());

        return $signal->data->correlationId;
    }

    /**
     * @param string $correlationId Id of the request the only queued signal answers
     * @param string $result Result in it
     * @param string|int $id JSON-RPC id of the client
     * @param ?string $node Node that holds the connection, or null off a cluster
     */
    private function assertAnswered(string $correlationId, string $result, string|int $id = 1, ?string $node = null): void
    {
        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertSame($correlationId, self::answeredId($queued[0]));
        self::assertEquals(
            new HttpReplyDTO(
                $correlationId,
                $node,
                HttpConstants::HTTP_OK,
                [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
                '{"jsonrpc":"2.0","id":' . json_encode($id, JSON_THROW_ON_ERROR) . ',"result":' . $result . '}',
            ),
            $queued[0]->data,
        );
    }

    /** @return list<string> Warnings of the server, then its errors, all without their moments */
    private function journal(): array
    {
        $lines = [];
        foreach (['.log', '.error.log'] as $ending) {
            $file = $this->logDirectory . "/agent-{$this->server->getId()}{$ending}";
            if (is_file($file)) {
                $lines = [...$lines, ...file($file, FILE_IGNORE_NEW_LINES)];
            }
        }
        $messages = array_map(static fn (string $line): string => explode('] ', $line, 2)[1], $lines);

        return array_values(array_filter($messages, static fn (string $message): bool => !str_starts_with($message, '[INFO] ')));
    }
}

/** The delivery project with the search service of Hilos. */
final class McpDeliveryServiceHilos extends McpDeliveryFixtureHilos
{
    /** @return list<array<string, mixed>> Service declaration */
    protected static function frameworkMcpOperations(): array
    {
        return [
            [McpOperationKey::AGENT_TYPE => McpDeliveryFixtureQuoteAgent::AGENT_TYPE]
                + McpTestOperations::service('find_operation', McpLevel::READ),
        ];
    }
}
