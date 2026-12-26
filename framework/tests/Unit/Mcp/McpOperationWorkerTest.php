<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Closure;
use Error;
use ErrorException;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Process;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpOperationReplyStatus;
use Hilos\Mcp\McpOperationResult;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\McpOperationReplyFormatter;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureExecutor;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureNoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliverySiteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryWorker;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A worker executes the operation handed to its agent and answers the Site MCP server.
 *
 * Every call and every reply crosses the worker as the line the socket carries. No agent here serves
 * pages, so a reply that needed a page router would not come.
 */
final class McpOperationWorkerTest extends TestCase
{
    private const string CORRELATION_ID = '0123456789abcdef0123456789abcdef';
    private const string ORIGIN_NODE = 'node-2';
    private const int PERSON_ID = 7;
    private const int DELIVERY_ID = 11;

    /** Bound on the wait for a line of the other process, which normally takes well under a second */
    private const int PROCESS_ANSWER_SECONDS = 20;

    private string $logDirectory;

    private McpRightsBrowser $rights;

    /** @var list<Process> Processes to stop, whatever the test ended with */
    private array $processes = [];

    /** @var class-string<Hilos> */
    private string $previousApp;

    private ?HilosDbContext $previousDb = null;

    private ?RtContext $previousRuntime = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousDb = Hilos::$db;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$db = null;
        Hilos::$rt = null;
        $this->bind(McpDeliveryFixtureHilos::class);
        $this->logDirectory = sys_get_temp_dir() . '/hilos-mcp-worker-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/worker.log');
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->halt();
        }
        ExecutionContext::clear();
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);
        Hilos::resetBrowser();
        Hilos::$sr = null;
        Hilos::$rt = $this->previousRuntime;
        Hilos::$db = $this->previousDb;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        parent::tearDown();
    }

    public function testEachExecutorOfOneProcessRunsItsOwnCallOnceInItsOwnContext(): void
    {
        $worker = new McpDeliveryWorker(
            HilosAgentType::HILOS_SITE_MCP,
            McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
            McpDeliveryFixtureNoteAgent::AGENT_TYPE,
        );
        $quote = self::executor($worker, McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $note = self::executor($worker, McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $inContextOf = static fn (): McpOperationResult => new McpOperationResult(['price' => 12.0, 'agent' => ExecutionContext::currentAgentId()]);
        $quote->work = $inContextOf;
        $note->work = $inContextOf;

        $quoteCall = self::quoteCall();
        $noteCall = self::noteCall();
        [$quoteRequest, $noteRequest] = self::handOut($worker, $quoteCall, $noteCall);

        self::assertReply(
            McpOperationReplySignalData::ok($quoteCall->correlationId, $quoteCall->operation, '{"price":12.0,"agent":"fixture_quote_agent"}'),
            McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
            $worker->receive(McpDeliveryWorker::masterFrame($quoteRequest, self::DELIVERY_ID)),
        );
        self::assertSame([1, 0], [$quote->entries, $note->entries]);

        self::assertReply(
            McpOperationReplySignalData::ok($noteCall->correlationId, $noteCall->operation, '{"price":12.0,"agent":"fixture_note_agent"}'),
            McpDeliveryFixtureNoteAgent::AGENT_TYPE,
            $worker->receive(McpDeliveryWorker::masterFrame($noteRequest, self::DELIVERY_ID)),
        );
        self::assertSame([1, 1], [$quote->entries, $note->entries]);
        self::assertSame([self::PERSON_ID], $this->rights->askedUserIds);
    }

    /** What the second process is for is said at {@see McpDeliveryWorker::start()}. */
    public function testAnExecutorInAnotherProcessAnswersTheServerOfThisOne(): void
    {
        $server = new McpDeliveryWorker(HilosAgentType::HILOS_SITE_MCP);
        $executor = McpDeliveryWorker::start($this->logDirectory . '/executor.log', McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $this->processes[] = $executor;
        $pid = $executor->getPid();
        self::assertNotNull($pid);
        self::assertNotSame(getmypid(), $pid);

        $asked = $server->receive(self::clientCall(McpDeliveryFixtureHilos::QUOTE, [
            'amount' => 12.0,
            'copies' => 2,
            'express' => true,
            'options' => ['wrap' => 'paper'],
        ]));
        self::assertCount(1, $asked, 'the client waits for the executor');
        $answer = self::exchange($executor, McpDeliveryWorker::masterFrame($asked[0], self::DELIVERY_ID), lines: 2);

        $result = '{"executor":"fixture_quote_agent","pid":' . $pid . ',"operation":"fixture_quote",'
            . '"userId":null,"arguments":{"amount":12.0,"copies":2,"express":true,"options":{"wrap":"paper"}}}';
        self::assertReply(
            McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, $result),
            McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
            $answer,
        );

        $returned = $server->receive(McpDeliveryWorker::masterFrame($answer[0], self::DELIVERY_ID));
        self::assertCount(2, $returned);
        self::assertEquals(new WorkerAgentSignalOutcomeDTO(self::DELIVERY_ID, DeliveryOutcome::Done), WorkerDTO::factoryWorkerDTO($returned[1]));
        $toClient = WorkerDTO::factoryWorkerDTO($returned[0]);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $toClient);
        self::assertSame(SignalTypeConstants::HTTP_REPLY, $toClient->signal->signalType->getType());
        self::assertEquals(
            new HttpReplyDTO(
                self::CORRELATION_ID,
                self::ORIGIN_NODE,
                HttpConstants::HTTP_OK,
                [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
                '{"jsonrpc":"2.0","id":"7","result":{"status":"ok","outcome":null,"errors":[],"value":' . $result . '}}',
            ),
            $toClient->signal->data,
        );
    }

    /**
     * @return iterable<string, array{class-string<Hilos>, SignalSource, string, McpOperationRequestSignalData, string}>
     *     Project, sender, recipient, call and what the journal says about it
     */
    public static function misdeliveredCalls(): iterable
    {
        $site = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP);
        $quoteAgent = McpDeliveryFixtureQuoteAgent::AGENT_TYPE;

        yield 'sender that is another agent' => [
            McpDeliveryFixtureHilos::class, new SignalSource(SignalSource::AGENT, McpDeliveryFixtureNoteAgent::AGENT_TYPE), $quoteAgent,
            self::quoteCall(), 'came from agent/fixture_note_agent, not from the Site MCP server',
        ];
        yield 'sender that is not an agent' => [
            McpDeliveryFixtureHilos::class, new SignalSource(SignalSource::WORKER, HilosAgentType::HILOS_SITE_MCP), $quoteAgent,
            self::quoteCall(), 'came from worker/hilos_site_mcp, not from the Site MCP server',
        ];
        yield 'executor of another operation' => [
            McpDeliveryFixtureHilos::class, $site, McpDeliveryFixtureNoteAgent::AGENT_TYPE,
            self::quoteCall(), 'is not executed by this agent',
        ];
        yield 'operation nobody declares' => [
            McpDeliveryFixtureHilos::class, $site, $quoteAgent, self::call('fixture_unknown', '{}'), 'is not executed by this agent',
        ];
        yield 'operation of the admin address' => [
            McpWorkerAdminHilos::class, $site, $quoteAgent, self::call('fixture_audit', '{}'), 'is not executed by this agent',
        ];
        yield 'project whose declarations are broken' => [
            McpWorkerBrokenHilos::class, $site, $quoteAgent, self::quoteCall(), 'has no executor: the declarations are invalid',
        ];
    }

    /**
     * @param class-string<Hilos> $project Project bound in the worker
     * @param SignalSource $sender Sender named by the envelope
     * @param string $recipient Type of the agent the call was delivered to
     * @param McpOperationRequestSignalData $call Call in the envelope
     * @param string $reason What the journal says about the call
     */
    #[DataProvider('misdeliveredCalls')]
    public function testACallThatIsNotForThisAgentIsNeitherExecutedNorAnswered(
        string $project,
        SignalSource $sender,
        string $recipient,
        McpOperationRequestSignalData $call,
        string $reason,
    ): void {
        $this->bind($project);
        $worker = new McpDeliveryWorker(McpDeliveryFixtureQuoteAgent::AGENT_TYPE, McpDeliveryFixtureNoteAgent::AGENT_TYPE);

        $lines = $worker->receive(self::frame($recipient, $sender, $call));

        self::assertHandlerFailed($lines);
        self::assertSame(0, self::executor($worker, McpDeliveryFixtureQuoteAgent::AGENT_TYPE)->entries);
        self::assertSame(0, self::executor($worker, McpDeliveryFixtureNoteAgent::AGENT_TYPE)->entries);
        $log = $this->errorLog($recipient);
        self::assertNotNull($log);
        self::assertStringEndsWith('MCP operation was not taken: MCP operation #' . self::CORRELATION_ID . " {$reason}\n", $log);
    }

    public function testAnAgentThatCannotExecuteAndAnUnreadableCallAreNotAnswered(): void
    {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $site = new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP);
        self::assertHandlerFailed($worker->receive(self::frame(McpDeliveryFixtureQuoteAgent::AGENT_TYPE, $site, new SignalData([]))));

        $worker->place(new McpWorkerPlainAgent());
        self::assertHandlerFailed($worker->receive(self::frame(McpWorkerPlainAgent::AGENT_TYPE, $site, self::quoteCall())));
    }

    /**
     * @return iterable<string, array{
     *     McpOperationRequestSignalData,
     *     McpOperationReplyStatus,
     *     2?: ?McpOutcome,
     *     3?: list<string>,
     *     4?: ?string
     * }> Call, the status of its reply, the outcome and diagnostics of a refusal, and the failure in the journal
     */
    public static function callsThatDoNotRun(): iterable
    {
        yield 'guest calls an operation for people' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '{"id":3,"text":"New"}', runLevel: McpLevel::CHANGE),
            McpOperationReplyStatus::REFUSED, McpOutcome::SIGN_IN_REQUIRED, ['Operation "fixture_note_change" requires sign-in.'],
        ];
        yield 'operation of a runner is called by its own name' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '{"id":3,"text":"New"}', self::PERSON_ID),
            McpOperationReplyStatus::REFUSED, McpOutcome::WRONG_LEVEL,
            ['Operation "fixture_note_change" cannot be called directly. Run it at the change level.'],
        ];
        yield 'runner of another level' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '{"id":3,"text":"New"}', self::PERSON_ID, McpLevel::READ),
            McpOperationReplyStatus::REFUSED, McpOutcome::WRONG_LEVEL,
            ['Operation "fixture_note_change" has the change level and cannot run at the read level.'],
        ];
        yield 'arguments do not match' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '{"id":"3","note":"New"}', self::PERSON_ID, McpLevel::CHANGE),
            McpOperationReplyStatus::REFUSED, McpOutcome::INVALID_PARAMETERS,
            ['Parameter "id" must be of type integer.', 'Parameter "text" is required.', 'Parameter "note" is not declared.'],
        ];
        yield 'arguments are cut short' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '{"id":3', self::PERSON_ID, McpLevel::CHANGE),
            McpOperationReplyStatus::NOT_DELIVERED, null, [], 'Hilos\Core\Exception\InvalidJsonException',
        ];
        yield 'arguments are a single value' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '3', self::PERSON_ID, McpLevel::CHANGE),
            McpOperationReplyStatus::NOT_DELIVERED, null, [], 'Hilos\Core\Exception\NonArrayPayloadException',
        ];
    }

    /**
     * @param McpOperationRequestSignalData $call Call of the note operation
     * @param McpOperationReplyStatus $status Status of its reply
     * @param ?McpOutcome $outcome Outcome of a refusal
     * @param list<string> $errors Diagnostics of a refusal
     * @param ?string $failure Class of the failure in the journal, or null when nothing failed
     */
    #[DataProvider('callsThatDoNotRun')]
    public function testACallIsCheckedAgainBeforeItRuns(
        McpOperationRequestSignalData $call,
        McpOperationReplyStatus $status,
        ?McpOutcome $outcome = null,
        array $errors = [],
        ?string $failure = null,
    ): void {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureNoteAgent::AGENT_TYPE);

        $reply = self::assertAnswered(McpDeliveryFixtureNoteAgent::AGENT_TYPE, $worker->receive(self::fromServer($call)));

        self::assertSame([$status, $outcome, $errors], [$reply->status, $reply->outcome, $reply->errors]);
        self::assertSame(0, self::executor($worker, McpDeliveryFixtureNoteAgent::AGENT_TYPE)->entries);
        $this->assertJournal(McpDeliveryFixtureNoteAgent::AGENT_TYPE, $failure === null ? null : "did not run: {$failure}");
    }

    public function testTheSameFailureMeansNotDeliveredBeforeTheOperationStartsAndUnknownAfter(): void
    {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $note = self::executor($worker, McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $call = self::noteCall();

        $this->rights->failure = new DatabaseException('connection text');
        self::assertReply(
            McpOperationReplySignalData::notDelivered($call->correlationId, $call->operation),
            McpDeliveryFixtureNoteAgent::AGENT_TYPE,
            $worker->receive(self::fromServer($call)),
        );
        self::assertSame(0, $note->entries);
        $this->assertJournal(McpDeliveryFixtureNoteAgent::AGENT_TYPE, 'did not run: ' . DatabaseException::class);

        $this->rights->failure = null;
        $note->work = static fn (): McpOperationResult => throw new DatabaseException('connection text');
        self::assertReply(
            McpOperationReplySignalData::unknown($call->correlationId, $call->operation),
            McpDeliveryFixtureNoteAgent::AGENT_TYPE,
            $worker->receive(self::fromServer($call)),
        );
        self::assertSame(1, $note->entries);
        $this->assertJournal(McpDeliveryFixtureNoteAgent::AGENT_TYPE, 'failed after it started: ' . DatabaseException::class);
    }

    public function testAChangeWhoseReceiptCannotBeOpenedDoesNotRun(): void
    {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $note = self::executor($worker, McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $call = self::noteCall();

        // The journal is configured, and this process has no collection to write its receipt with.
        DatabaseFixtureScope::run(static function () use ($worker, $call): void {
            Database::configure(database: 'mcp_worker');
            Database::configure(index: ChangeLogDatabase::CONNECTION_INDEX, database: ChangeLogDatabase::configuredName());
            self::assertReply(
                McpOperationReplySignalData::notDelivered($call->correlationId, $call->operation),
                McpDeliveryFixtureNoteAgent::AGENT_TYPE,
                $worker->receive(self::fromServer($call)),
            );
        });
        self::assertSame(0, $note->entries);
        $this->assertJournal(McpDeliveryFixtureNoteAgent::AGENT_TYPE, 'did not run: ' . DatabaseException::class);

        $performed = self::assertAnswered(McpDeliveryFixtureNoteAgent::AGENT_TYPE, $worker->receive(self::fromServer($call)));
        self::assertSame(McpOperationReplyStatus::OK, $performed->status);
        self::assertSame(1, $note->entries);
    }

    /** @return iterable<string, array{Closure(): McpOperationResult, McpOperationReplyStatus, 2?: ?string}> Work, status and journaled failure */
    public static function endingsOfARunningOperation(): iterable
    {
        yield 'object that does not exist' => [
            static fn (): McpOperationResult => throw new McpCallRefusedException(McpOutcome::NOT_FOUND, ['The note was not found.']),
            McpOperationReplyStatus::REFUSED,
        ];
        yield 'empty selection' => [static fn (): McpOperationResult => new McpOperationResult([]), McpOperationReplyStatus::OK];
        yield 'refusal without a reason' => [
            static fn (): McpOperationResult => throw new McpCallRefusedException(McpOutcome::NOT_FOUND, []),
            McpOperationReplyStatus::UNKNOWN, 'Hilos\Core\Exception\InvalidFormatException',
        ];
        yield 'programming error' => [
            static fn (): McpOperationResult => throw new Error('note text'), McpOperationReplyStatus::UNKNOWN, 'Error',
        ];
        yield 'result that JSON cannot carry' => [
            static fn (): McpOperationResult => new McpOperationResult(['ratio' => NAN]), McpOperationReplyStatus::UNKNOWN, 'JsonException',
        ];
    }

    /**
     * @param Closure(): McpOperationResult $work Work of the operation
     * @param McpOperationReplyStatus $status Status of the reply
     * @param ?string $failure Class of the failure in the journal, or null when nothing failed
     */
    #[DataProvider('endingsOfARunningOperation')]
    public function testAnOperationThatStartedIsNeverReportedAsNotRun(Closure $work, McpOperationReplyStatus $status, ?string $failure = null): void
    {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $quote = self::executor($worker, McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $quote->work = $work;

        $reply = self::assertAnswered(McpDeliveryFixtureQuoteAgent::AGENT_TYPE, $worker->receive(self::fromServer(self::quoteCall())));

        self::assertSame($status, $reply->status);
        self::assertSame($status === McpOperationReplyStatus::REFUSED ? McpOutcome::NOT_FOUND : null, $reply->outcome);
        self::assertSame($status === McpOperationReplyStatus::REFUSED ? ['The note was not found.'] : [], $reply->errors);
        self::assertSame($status === McpOperationReplyStatus::OK ? '[]' : null, $reply->resultJson);
        self::assertSame(1, $quote->entries);
        $this->assertJournal(McpDeliveryFixtureQuoteAgent::AGENT_TYPE, $failure === null ? null : "failed after it started: {$failure}");
    }

    public function testAWarningOfAnExecutorIsJournaledWithoutTheClientsValue(): void
    {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $quote = self::executor($worker, McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $quote->work = static fn (McpAdmittedCall $call): McpOperationResult => new McpOperationResult(
            ['ribbon' => 1.5][$call->arguments['options']['wrap']],
        );
        $call = self::quoteCall();

        self::assertReply(
            McpOperationReplySignalData::unknown($call->correlationId, $call->operation),
            McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
            self::receiveUnderWorkerErrorHandler($worker, self::fromServer($call)),
        );
        self::assertSame(1, $quote->entries);
        $this->assertJournal(McpDeliveryFixtureQuoteAgent::AGENT_TYPE, 'failed after it started: ' . ErrorException::class);
        $this->assertOneWarningWithoutItsText('paper');
    }

    public function testAWarningBeforeTheOperationStartsMeansNotDeliveredAndIsJournaledWithoutItsText(): void
    {
        McpDeliveryFixtureHilos::initBrowser(new class extends BrowserContext {
            /**
             * @param int $userId Asked user
             * @return bool Never: the one known person is another one
             */
            public function isAdmin(int $userId): bool
            {
                return [1 => true][$userId];
            }
        });
        $worker = new McpDeliveryWorker(McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $call = self::noteCall();

        self::assertReply(
            McpOperationReplySignalData::notDelivered($call->correlationId, $call->operation),
            McpDeliveryFixtureNoteAgent::AGENT_TYPE,
            self::receiveUnderWorkerErrorHandler($worker, self::fromServer($call)),
        );
        self::assertSame(0, self::executor($worker, McpDeliveryFixtureNoteAgent::AGENT_TYPE)->entries);
        $this->assertJournal(McpDeliveryFixtureNoteAgent::AGENT_TYPE, 'did not run: ' . ErrorException::class);
        $this->assertOneWarningWithoutItsText('Undefined array key');
    }

    public function testAWarningOfTheFormatterIsJournaledWithoutTheClientsValue(): void
    {
        $worker = new McpDeliveryWorker(HilosAgentType::HILOS_SITE_MCP, McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $server = $worker->agent(HilosAgentType::HILOS_SITE_MCP);
        self::assertInstanceOf(McpDeliverySiteAgent::class, $server);
        $server->formatter = new class implements McpOperationReplyFormatter {
            /**
             * @param string|int $rpcId JSON-RPC id of the request
             * @param McpOperationReplySignalData $reply How the call ended
             * @return array{status: int, headers: array<string, string>, body: string} Never: the wrap has no title here
             */
            public function format(string|int $rpcId, McpOperationReplySignalData $reply): array
            {
                return ['status' => HttpConstants::HTTP_OK, 'headers' => [], 'body' => ['ribbon' => 'Ribbon'][json_decode($reply->resultJson)]];
            }
        };
        self::executor($worker, McpDeliveryFixtureQuoteAgent::AGENT_TYPE)->work = static fn (McpAdmittedCall $call): McpOperationResult =>
            new McpOperationResult($call->arguments['options']['wrap']);
        $asked = $worker->receive(self::clientCall(McpDeliveryFixtureHilos::QUOTE, ['amount' => 12.0, 'options' => ['wrap' => 'paper']]));
        self::assertCount(1, $asked);
        $answer = $worker->receive(McpDeliveryWorker::masterFrame($asked[0], self::DELIVERY_ID));

        $returned = self::receiveUnderWorkerErrorHandler($worker, McpDeliveryWorker::masterFrame($answer[0], self::DELIVERY_ID));

        self::assertCount(2, $returned);
        $toClient = WorkerDTO::factoryWorkerDTO($returned[0]);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $toClient);
        self::assertEquals(
            new HttpReplyDTO(self::CORRELATION_ID, self::ORIGIN_NODE, 500, ['Cache-Control' => 'no-store'], ''),
            $toClient->signal->data,
        );
        $this->assertJournal(HilosAgentType::HILOS_SITE_MCP, 'ended, but its answer was not written: ' . ErrorException::class);
        $this->assertOneWarningWithoutItsText('paper');
    }

    public function testAResultTooLargeToSendIsNotReplacedByAnotherReply(): void
    {
        $worker = new McpDeliveryWorker(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $quote = self::executor($worker, McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $quote->work = static fn (): McpOperationResult => new McpOperationResult(str_repeat('a', 4_194_304));

        $lines = $worker->receive(self::fromServer(self::quoteCall()));

        self::assertCount(1, $lines);
        self::assertEquals(new WorkerAgentSignalOutcomeDTO(self::DELIVERY_ID, DeliveryOutcome::Done), WorkerDTO::factoryWorkerDTO($lines[0]));
        self::assertSame([], $worker->flush());
        self::assertSame(1, $quote->entries);
        self::assertStringEndsWith(
            "Signal hilos_site_mcp_reply refused: too_large\n",
            file_get_contents($this->logDirectory . '/agent-' . McpDeliveryFixtureQuoteAgent::AGENT_TYPE . '.log'),
        );
    }

    /**
     * Binds a project and an administrator lookup that knows no administrators.
     *
     * @param class-string<Hilos> $project Project to serve
     */
    private function bind(string $project): void
    {
        $this->rights = new McpRightsBrowser([]);
        $project::initBrowser($this->rights);
    }

    /**
     * @param McpDeliveryWorker $worker Worker the agent runs in
     * @param string $agentType Type of the executor
     */
    private static function executor(McpDeliveryWorker $worker, string $agentType): McpDeliveryFixtureExecutor
    {
        $agent = $worker->agent($agentType);
        self::assertInstanceOf(McpDeliveryFixtureExecutor::class, $agent);

        return $agent;
    }

    /** The quote, called by a guest with one argument of every type but text. */
    private static function quoteCall(): McpOperationRequestSignalData
    {
        return self::call(McpDeliveryFixtureHilos::QUOTE, '{"amount":12.0,"copies":2,"express":true,"options":{"wrap":"paper"}}');
    }

    /** The change of a note, run by a person. */
    private static function noteCall(): McpOperationRequestSignalData
    {
        return self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, '{"id":3,"text":"New"}', self::PERSON_ID, McpLevel::CHANGE);
    }

    /**
     * @param string $operation Operation to call
     * @param string $argumentsJson Arguments as the server writes them
     * @param ?int $userId Person who calls, or null for a guest
     * @param ?McpLevel $runLevel Level of the runner, or null for a direct call
     */
    private static function call(
        string $operation,
        string $argumentsJson,
        ?int $userId = null,
        ?McpLevel $runLevel = null,
    ): McpOperationRequestSignalData {
        return new McpOperationRequestSignalData(self::CORRELATION_ID, $operation, McpAddress::SITE, $userId, $runLevel, $argumentsJson);
    }

    /**
     * @param McpDeliveryWorker $worker Worker the server runs in
     * @param McpOperationRequestSignalData ...$calls Calls the server sends
     * @return list<string> Line of each call, as the worker writes it to the master
     */
    private static function handOut(McpDeliveryWorker $worker, McpOperationRequestSignalData ...$calls): array
    {
        $server = $worker->agent(HilosAgentType::HILOS_SITE_MCP);
        self::assertInstanceOf(AbstractAgent::class, $server);
        foreach ($calls as $call) {
            $server->sendToAgent(HilosSignalConstants::HILOS_MCP_OPERATION, $call);
        }
        $lines = $worker->flush();
        self::assertCount(count($calls), $lines);

        return $lines;
    }

    /**
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @return string Line with which the master hands the client's request to the server's worker
     */
    private static function clientCall(string $tool, array $arguments): string
    {
        $request = SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, ['name' => $tool, 'arguments' => $arguments], id: '7');

        return WorkerDaemonClient::encodeLine(new DaemonAgentMessageDTO(HilosAgentType::HILOS_SITE_MCP, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::HTTP_REQUEST),
            new SignalName(HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH),
            $request->parked(self::CORRELATION_ID, self::ORIGIN_NODE),
        )));
    }

    /** @param McpOperationRequestSignalData $call Call the server handed to the declared executor */
    private static function fromServer(McpOperationRequestSignalData $call): string
    {
        return self::frame(
            Hilos::mcpOperations()->find($call->operation)->agentType,
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP),
            $call,
        );
    }

    /**
     * @param string $recipient Agent the master delivers to
     * @param SignalSource $sender Sender named by the envelope
     * @param SignalDataInterface $payload Payload of the operation signal
     */
    private static function frame(string $recipient, SignalSource $sender, SignalDataInterface $payload): string
    {
        return WorkerDaemonClient::encodeLine(new DaemonAgentMessageDTO($recipient, new SignalDTO(
            $sender,
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_MCP_OPERATION),
            new AgentSignalData($payload),
        ), deliveryId: self::DELIVERY_ID, deadlineAtMs: PHP_INT_MAX));
    }

    /**
     * @param Process $process Worker process
     * @param string $line Line for it
     * @param int $lines Lines it answers with
     * @return list<string> Those lines
     */
    private static function exchange(Process $process, string $line, int $lines): array
    {
        $process->sendInput($line);
        $output = '';
        while (substr_count($output, "\n") < $lines) {
            $pipe = $process->getPipe(1);
            if ($pipe === null) {
                self::fail("The worker process ended without an answer: {$output}{$process->getStdErr()}");
            }
            $read = [$pipe];
            $write = null;
            $except = null;
            self::assertSame(1, stream_select($read, $write, $except, self::PROCESS_ANSWER_SECONDS), 'The worker process is silent.');
            $process->tick();
            $output .= $process->getStdOut();
        }

        return array_map(static fn (string $answer): string => $answer . "\n", explode("\n", rtrim($output, "\n")));
    }

    /**
     * @param McpOperationReplySignalData $expected The only reply
     * @param string $executor Agent that sends it
     * @param list<string> $lines Everything the worker wrote for the call
     */
    private static function assertReply(McpOperationReplySignalData $expected, string $executor, array $lines): void
    {
        self::assertEquals($expected, self::assertAnswered($executor, $lines));
    }

    /**
     * @param string $executor Agent that sends the reply
     * @param list<string> $lines Everything the worker wrote for the call: one reply to the server and the delivery report
     */
    private static function assertAnswered(string $executor, array $lines): McpOperationReplySignalData
    {
        self::assertCount(2, $lines);
        self::assertEquals(new WorkerAgentSignalOutcomeDTO(self::DELIVERY_ID, DeliveryOutcome::Done), WorkerDTO::factoryWorkerDTO($lines[1]));

        $written = WorkerDTO::factoryWorkerDTO($lines[0]);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $written);
        self::assertSame("agent/{$executor}", SignalSource::describe($written->signal->signalSource));
        $delivered = WorkerDTO::factoryWorkerDTO(McpDeliveryWorker::masterFrame($lines[0], self::DELIVERY_ID));
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $delivered);
        self::assertSame(HilosAgentType::HILOS_SITE_MCP, $delivered->agentId);
        self::assertSame(HilosSignalConstants::HILOS_SITE_MCP_REPLY, $delivered->signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $delivered->signal->data);
        $reply = Hilos::$sr->createAgentSignalPayloadDTO(HilosSignalConstants::HILOS_SITE_MCP_REPLY, $delivered->signal->data)->data;
        self::assertInstanceOf(McpOperationReplySignalData::class, $reply);
        self::assertSame(self::CORRELATION_ID, $reply->correlationId);

        return $reply;
    }

    /**
     * Delivers a line while PHP warnings go to the worker's own handler, which the worker leaves in place.
     *
     * PHPUnit masks warnings in error_reporting(), and the worker's handler passes a masked one by.
     *
     * @param McpDeliveryWorker $worker Worker that receives the line
     * @param string $line Line written by the master
     * @return list<string> Lines the worker answered with
     */
    private static function receiveUnderWorkerErrorHandler(McpDeliveryWorker $worker, string $line): array
    {
        $handler = [$worker, 'errorHandler'];
        $reporting = error_reporting();
        error_reporting($reporting | E_WARNING);
        set_error_handler($handler);
        try {
            $lines = $worker->receive($line);
            self::assertSame($handler, get_error_handler());

            return $lines;
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }
    }

    /** @param list<string> $lines Everything the worker wrote for a call it did not take */
    private static function assertHandlerFailed(array $lines): void
    {
        self::assertCount(1, $lines);
        self::assertEquals(
            new WorkerAgentSignalOutcomeDTO(self::DELIVERY_ID, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
            WorkerDTO::factoryWorkerDTO($lines[0]),
        );
    }

    /**
     * @param string $agentType Agent that executed the call
     * @param ?string $ending How the last line ends after the number of the call, or null when nothing was written
     */
    private function assertJournal(string $agentType, ?string $ending): void
    {
        $log = $this->errorLog($agentType);
        if ($ending === null) {
            self::assertNull($log);

            return;
        }
        self::assertNotNull($log);
        self::assertStringEndsWith('] MCP operation #' . self::CORRELATION_ID . " {$ending}\n", $log);
    }

    /** @param string $text What PHP said in the warning and no journal of the worker may repeat */
    private function assertOneWarningWithoutItsText(string $text): void
    {
        $warning = 'MCP operation #' . self::CORRELATION_ID . ' raised a PHP error: ' . ErrorException::class;
        self::assertMatchesRegularExpression(
            "/^[^\n]*WARNING in McpOperationWorkerTest\\.php:\\d+ - {$warning}\\n$/D",
            file_get_contents($this->logDirectory . '/worker.log'),
        );
        foreach (glob($this->logDirectory . '/*') as $file) {
            self::assertStringNotContainsString($text, file_get_contents($file), basename($file));
        }
    }

    /** @return ?string Error journal of the agent, or null when it wrote none */
    private function errorLog(string $agentType): ?string
    {
        $file = $this->logDirectory . "/agent-{$agentType}.error.log";

        return is_file($file) ? file_get_contents($file) : null;
    }
}

/** The fixture project with one more operation of the quote's agent, offered to administrators. */
final class McpWorkerAdminHilos extends McpDeliveryFixtureHilos
{
    protected const array MCP_OPERATIONS = [
        ...parent::MCP_OPERATIONS,
        [
            McpOperationKey::NAME => 'fixture_audit',
            McpOperationKey::TITLE => 'Read the audit',
            McpOperationKey::DESCRIPTION => 'Read the list of quotes.',
            McpOperationKey::ADDRESS => McpAddress::ADMIN->value,
            McpOperationKey::ACCESS => McpAccess::ADMIN->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
        ],
    ];
}

/** The fixture project with a declaration that is not one. */
final class McpWorkerBrokenHilos extends McpDeliveryFixtureHilos
{
    protected const array MCP_OPERATIONS = [...parent::MCP_OPERATIONS, []];
}

/** Agent of the quote's type that lost the interface of an executor. */
final class McpWorkerPlainAgent extends AbstractAgent
{
    public const string AGENT_TYPE = McpDeliveryFixtureQuoteAgent::AGENT_TYPE;

    /** The fixture holds nothing to release. */
    public function onStop(): void
    {
    }
}
