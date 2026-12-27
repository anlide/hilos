<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\API\Router\HttpRouter;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryWorker;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureEnvironment;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Tests\Fixtures\Mcp\SiteMcpHttpFixtureAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use Socket;
use stdClass;

/** Both Site MCP exchanges from HTTP bytes through the real record owner and back inside one rollback scope. */
#[IntegrationTest]
final class SiteMcpToolsIntegrationTest extends McpWriteFixtureEnvironment
{
    private const string HOST = 'example.org';
    private const int PEER_READ_BYTES = 65536;

    /** @var list<Socket> Both ends of the connection */
    private array $sockets = [];

    private HttpServer $server;
    private HttpClient $client;
    private McpDeliveryWorker $worker;
    private SiteMcpHttpFixtureAgent $site;
    private bool $modern;
    private int|string $rpcId;

    /** @var list<array<string, mixed>> Facts received from the same collector throughout the case */
    private array $facts = [];

    /** @return iterable<string, array{bool, int|string}> Exchange and exact ID type on the wire */
    public static function revisions(): iterable
    {
        yield '2026-07-28' => [true, 0];
        yield '2025-11-25' => [false, '0'];
    }

    #[DataProvider('revisions')]
    public function testGuestListsSearchesAndReadsWithAndWithoutABrowserCookie(bool $modern, int|string $id): void
    {
        $before = $this->journaled();
        $this->withHttp($modern, $id, function () use ($before, $modern): void {
            $list = (array)$this->rpc($this->request(McpRpcMethod::TOOLS_LIST));
            self::assertSame(
                ['find_operation', 'run_read', 'run_change', 'run_delete', McpWriteFixtureHilos::COUNT],
                array_column($list['tools'], 'name'),
            );
            unset($list['tools']);
            self::assertSame($modern ? ['resultType' => 'complete', 'ttlMs' => 0, 'cacheScope' => 'private'] : [], $list);
            self::assertSame([], $this->facts);

            $find = $this->search('with one label', McpWriteFixtureHilos::FIND, 'read', direct: false);
            $expectedFacts = [self::fact('find_operation', McpLevel::READ)];
            self::assertSame($expectedFacts, $this->facts);
            $countOperation = $this->search('указанной меткой', McpWriteFixtureHilos::COUNT, 'read', direct: true);
            $expectedFacts[] = self::fact('find_operation', McpLevel::READ);
            self::assertSame($expectedFacts, $this->facts);

            $record = ['id' => $this->recordId, 'label' => self::INITIAL_LABEL];
            foreach ([false, true] as $cookie) {
                foreach ([[self::INITIAL_LABEL, 1, [$record]], ['Absent label', 0, []]] as [$label, $count, $rows]) {
                    $arguments = ['label' => $label];
                    $this->assertToolResult(
                        $this->tool('run_read', ['operation' => $find, 'params' => $arguments], $cookie),
                        ['value' => $rows],
                        delivered: true,
                    );
                    $expectedFacts[] = self::fact(McpWriteFixtureHilos::FIND, McpLevel::READ);
                    self::assertSame($expectedFacts, $this->facts);

                    foreach ([
                        $countOperation => $arguments,
                        'run_read' => ['operation' => $countOperation, 'params' => $arguments],
                    ] as $tool => $countArguments) {
                        $this->assertToolResult($this->tool($tool, $countArguments, $cookie), ['value' => $count], delivered: true);
                        $expectedFacts[] = self::fact(McpWriteFixtureHilos::COUNT, McpLevel::READ);
                        self::assertSame($expectedFacts, $this->facts);
                        $this->assertNothingWritten($before);
                    }
                }
            }

            self::assertSame(array_fill(0, 12, null), $this->agent->receiptIds);
            self::assertSame([$record], $this->storedRecord($this->recordId));
            $this->assertNothingWritten($before);
        });
    }

    #[DataProvider('revisions')]
    public function testTrustedPersonChangesDirectlyThenChangesAndDeletesThroughRunners(bool $modern, int|string $id): void
    {
        $this->withHttp($modern, $id, function (): void {
            $person = McpCaller::person(McpAddress::SITE, self::USER_ID);
            $change = $this->search('Replace the label', McpWriteFixtureHilos::CHANGE, 'change', direct: true, caller: $person);
            $delete = $this->search('Delete one record', McpWriteFixtureHilos::DELETE, 'delete', direct: false, caller: $person);
            $searched = self::fact('find_operation', McpLevel::READ, userId: self::USER_ID);
            $expectedFacts = [$searched, $searched];
            self::assertSame($expectedFacts, $this->facts);

            $before = $this->journaled();
            self::assertCount(1, $before['receipts']);
            self::assertSame(['create'], array_column($before['entries'], 'mutation_type'));
            self::assertSame($before['receipts'][0]['id'], $before['entries'][0]['receipt_id']);
            $receipts = [];
            foreach ([
                [$change, $change, 'Direct change', McpLevel::CHANGE],
                ['run_change', $change, 'Runner change', McpLevel::CHANGE],
                ['run_delete', $delete, null, McpLevel::DELETE],
            ] as [$tool, $operation, $label, $level]) {
                $record = ['id' => $this->recordId];
                if ($label !== null) {
                    $record['label'] = $label;
                }
                $arguments = $tool === $operation ? $record : ['operation' => $operation, 'params' => $record];

                $this->assertToolResult($this->tool($tool, $arguments), ['value' => null], $person, delivered: true);

                self::assertSame($label === null ? [] : [$record], $this->storedRecord($this->recordId));
                $receipts[] = $this->assertWritten($before, $label === null ? 'delete' : 'update', self::USER_ID, $operation, "tool {$tool}");
                self::assertSame($receipts, $this->agent->receiptIds);
                $expectedFacts[] = self::fact($operation, $level, userId: self::USER_ID);
                self::assertSame($expectedFacts, $this->facts);
                $before = $this->journaled();
            }
        });
    }

    #[DataProvider('revisions')]
    public function testHttpDistinguishesAdmissionRefusalsFromAMissingRecordAtTheOwner(bool $modern, int|string $id): void
    {
        $before = $this->journaled();
        $this->withHttp($modern, $id, function () use ($before): void {
            $person = McpCaller::person(McpAddress::SITE, self::USER_ID);
            $change = $this->search('Replace the label', McpWriteFixtureHilos::CHANGE, 'change', direct: true, caller: $person);
            $expectedFacts = [self::fact('find_operation', McpLevel::READ, userId: self::USER_ID)];
            $original = ['id' => $this->recordId, 'label' => self::INITIAL_LABEL];
            $update = ['id' => $this->recordId, 'label' => 'Proposed label'];
            $run = ['operation' => $change, 'params' => $update];

            foreach ([false, true] as $cookie) {
                foreach ([$this->tool($change, $update, $cookie), $this->tool('run_change', $run, $cookie)] as $request) {
                    $this->assertToolResult(
                        $request,
                        ['outcome' => 'sign_in_required', 'errors' => ['Sign in to call this operation.']],
                        isError: true,
                    );
                    $expectedFacts[] = self::fact($change, McpLevel::CHANGE, AnalyticsMcpOutcome::SIGN_IN_REQUIRED);
                    self::assertSame($expectedFacts, $this->facts);
                }
            }

            $wrongLevel = ['outcome' => 'wrong_level', 'errors' => ['The operation cannot be called this way.']];
            $notFound = ['outcome' => 'not_found', 'errors' => ['The requested operation or object was not found.']];
            $wrongParameters = [
                'outcome' => 'invalid_parameters',
                'errors' => ['Parameter "id" must be of type integer.', 'Parameter "label" is required.', 'Parameter "lable" is not declared.'],
            ];
            foreach ([
                ['run_read', $run, $wrongLevel, $change, McpLevel::CHANGE, AnalyticsMcpOutcome::WRONG_LEVEL],
                ['run_change', ['operation' => 'run_change'], $wrongLevel, null, null, AnalyticsMcpOutcome::WRONG_LEVEL],
                [McpWriteFixtureHilos::DELETE, ['id' => $this->recordId], $wrongLevel, McpWriteFixtureHilos::DELETE,
                    McpLevel::DELETE, AnalyticsMcpOutcome::WRONG_LEVEL],
                ['run_read', ['operation' => McpWriteFixtureHilos::INSPECT], $notFound, null, null, AnalyticsMcpOutcome::NOT_FOUND],
                ['run_change', ['operation' => $change, 'params' => ['id' => (string)$this->recordId, 'lable' => $update['label']]],
                    $wrongParameters, $change, McpLevel::CHANGE, AnalyticsMcpOutcome::INVALID_PARAMETERS],
            ] as [$tool, $arguments, $content, $operation, $level, $outcome]) {
                $this->assertToolResult($this->tool($tool, $arguments), $content, $person, isError: true);
                $expectedFacts[] = self::fact($operation, $level, $outcome, self::USER_ID);
                self::assertSame($expectedFacts, $this->facts);
            }

            foreach (['fixture_record_rename', McpWriteFixtureHilos::INSPECT] as $name) {
                $error = $this->rpc($this->tool($name, ['id' => $this->recordId]), $person, HttpConstants::HTTP_BAD_REQUEST);
                self::assertSame(['code' => -32602, 'message' => 'The requested tool was not found.'], (array)$error);
                $expectedFacts[] = self::fact(null, null, AnalyticsMcpOutcome::NOT_FOUND, self::USER_ID);
                self::assertSame($expectedFacts, $this->facts);
            }

            $error = $this->rpc($this->tool($change, 'Proposed label'), $person, HttpConstants::HTTP_BAD_REQUEST);
            self::assertSame(['code' => -32602, 'message' => 'params.arguments must be an object.'], (array)$error);
            self::assertSame($expectedFacts, $this->facts);
            self::assertSame([], $this->agent->calls);
            self::assertSame([$original], $this->storedRecord($this->recordId));
            $this->assertNothingWritten($before);

            $missing = ['id' => $this->recordId + 1, 'label' => $update['label']];
            foreach ([$this->tool($change, $missing), $this->tool('run_change', ['operation' => $change, 'params' => $missing])] as $request) {
                $this->assertToolResult($request, $notFound, $person, delivered: true, isError: true);
                $expectedFacts[] = self::fact($change, McpLevel::CHANGE, AnalyticsMcpOutcome::NOT_FOUND, self::USER_ID);
                self::assertSame($expectedFacts, $this->facts);
                self::assertSame([$original], $this->storedRecord($this->recordId));
                $this->assertNothingWritten($before);
            }
            self::assertCount(2, $this->agent->calls);
            self::assertContainsOnlyInt($this->agent->receiptIds);
        });
    }

    #[DataProvider('revisions')]
    public function testFailureAfterAWriteReturnsUnknownAndDoesNotRunAgain(bool $modern, int|string $id): void
    {
        $before = $this->journaled();
        $this->withHttp($modern, $id, function () use ($before): void {
            $this->agent->afterWrite = static fn () => throw new DatabaseException('connection text');
            $record = ['id' => $this->recordId, 'label' => 'Saved before the failure'];
            $operation = McpWriteFixtureHilos::CHANGE;
            $person = McpCaller::person(McpAddress::SITE, self::USER_ID);

            $error = $this->rpc($this->tool($operation, $record), $person, HttpConstants::HTTP_INTERNAL_ERROR, delivered: true);
            self::assertSame(['code', 'message', 'data'], array_keys((array)$error));
            self::assertSame(-32603, $error->code);
            self::assertSame('The operation outcome is unknown. Repeating the call may repeat its effects.', $error->message);
            self::assertSame(['status' => 'unknown'], (array)$error->data);

            $this->site->nowMs += 60_000;
            $this->site->onTick();
            self::assertSame([], self::exchanged($this->worker->flush()));
            self::assertSame('', $this->readPeer());
            self::assertCount(1, $this->agent->calls);
            self::assertSame([$record], $this->storedRecord($this->recordId));
            $receiptId = $this->assertWritten($before, 'update', self::USER_ID, $operation, "tool {$operation}");
            self::assertSame([$receiptId], $this->agent->receiptIds);
            self::assertSame([self::fact($operation, McpLevel::CHANGE, AnalyticsMcpOutcome::ERROR, self::USER_ID)], $this->facts);
        });
    }

    /**
     * Runs the HTTP scenario with a socket pair and a single collector inside the existing database scope.
     *
     * @param Closure(): void $scenario Tool calls and their assertions
     */
    private function withHttp(bool $modern, int|string $id, Closure $scenario): void
    {
        $originKey = EnvConstants::HILOS_ORIGINS->name;
        $previousOrigins = getenv($originKey);
        $previousCollector = Hilos::$ac;
        $previousRouter = Hilos::$sr;
        try {
            putenv($originKey . '=https://' . self::HOST);
            Hilos::$ac = new AnalyticsCollector(function (AnalyticsMcpCall $call): void {
                $this->facts[] = (array)$call;
            });

            $this->worker = new McpDeliveryWorker();
            $this->site = new SiteMcpHttpFixtureAgent();
            $this->worker->place($this->site);
            $this->worker->place($this->agent);

            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $this->sockets));
            self::assertTrue(socket_set_nonblock($this->sockets[0]));
            $this->server = new HttpServer('127.0.0.1', 0);
            $this->client = new HttpClient($this->sockets[0], server: $this->server);
            $this->client->setRouter(self::router());

            $this->openExchange($modern, $id);
            $scenario();
        } finally {
            Hilos::$sr = $previousRouter;
            Hilos::$ac = $previousCollector;
            putenv($previousOrigins === false ? $originKey : $originKey . '=' . $previousOrigins);
            foreach ($this->sockets as $socket) {
                socket_close($socket);
            }
        }
    }

    /** Runs discovery or negotiation before the tools of the chosen revision are used. */
    private function openExchange(bool $modern, int|string $id): void
    {
        $this->modern = $modern;
        $this->rpcId = $id;
        if ($modern) {
            $discovery = $this->rpc($this->request(McpRpcMethod::SERVER_DISCOVER));
            self::assertSame('complete', $discovery->resultType);
            self::assertSame(['2026-07-28', '2025-11-25'], $discovery->supportedVersions);
            $capabilities = $discovery->capabilities;
        } else {
            $initialized = $this->rpc(SiteMcpFixtureRequest::initialize(id: $id));
            self::assertSame('2025-11-25', $initialized->protocolVersion);
            $capabilities = $initialized->capabilities;
            self::assertSame('', $this->exchange(SiteMcpFixtureRequest::initialized(), HttpConstants::HTTP_ACCEPTED));
        }

        self::assertSame('{"tools":{}}', json_encode($capabilities, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->facts);
    }

    /** @param ?array<string, mixed> $params Parameters of this request */
    private function request(string $method, ?array $params = null): SiteMcpFixtureRequest
    {
        return $this->modern
            ? SiteMcpFixtureRequest::modern($method, $params ?? [], $this->rpcId, McpProtocolVersion::REVISION_2026_07_28)
            : SiteMcpFixtureRequest::negotiated($method, $params, $this->rpcId);
    }

    /** @param array<string, mixed>|string $arguments Named arguments, or the wrong type a client mistakenly sent */
    private function tool(string $name, array|string $arguments, bool $cookie = false): SiteMcpFixtureRequest
    {
        $request = $this->request(McpRpcMethod::TOOLS_CALL, ['name' => $name, 'arguments' => $arguments]);

        return $cookie
            ? $request->withHeader(HttpConstants::HEADER_COOKIE, SessionCookieName::resolve() . '=' . SessionToken::mint())
            : $request;
    }

    /** Checks a search result and returns the name the client actually found. */
    private function search(string $query, string $name, string $level, bool $direct, ?McpCaller $caller = null): string
    {
        $result = $this->rpc($this->tool('find_operation', ['query' => $query]), $caller);
        $content = $result->structuredContent;
        self::assertSame(['operations'], array_keys((array)$content));
        self::assertCount(1, $content->operations);
        $operation = $content->operations[0];
        self::assertSame($name, $operation->name);
        self::assertSame($level, $operation->level);
        self::assertSame($direct, $operation->direct);
        self::assertStringContainsString($query, $operation->description);
        $this->assertResultRepresentations($result, $content, false);

        return $operation->name;
    }

    /** @param array<string, mixed> $content Expected tool payload */
    private function assertToolResult(
        SiteMcpFixtureRequest $request,
        array $content,
        ?McpCaller $caller = null,
        bool $delivered = false,
        bool $isError = false,
    ): void {
        $this->assertResultRepresentations($this->rpc($request, $caller, delivered: $delivered), $content, $isError);
    }

    /** @param array<string, mixed>|stdClass $content Expected object carried in both representations */
    private function assertResultRepresentations(stdClass $result, array|stdClass $content, bool $isError): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        self::assertInstanceOf(stdClass::class, $result->structuredContent);
        self::assertSame(json_encode($content, $flags), json_encode($result->structuredContent, $flags));
        self::assertSame(
            [
                'content' => [['type' => 'text', 'text' => json_encode($content, $flags)]],
                'isError' => $isError,
            ] + ($this->modern ? ['resultType' => 'complete'] : []),
            array_diff_key(json_decode(json_encode($result, $flags), true, flags: JSON_THROW_ON_ERROR), ['structuredContent' => true]),
        );
    }

    /** Reads the result or error of one RPC and requires the original request ID, including its type. */
    private function rpc(
        SiteMcpFixtureRequest $request,
        ?McpCaller $caller = null,
        int $status = HttpConstants::HTTP_OK,
        bool $delivered = false,
    ): stdClass {
        $body = $this->exchange($request, $status, $caller, $delivered);
        $answer = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $part = $status === HttpConstants::HTTP_OK ? 'result' : 'error';
        self::assertSame(['jsonrpc', 'id', $part], array_keys((array)$answer));
        self::assertSame('2.0', $answer->jsonrpc);
        self::assertSame($this->rpcId, $answer->id);

        return $answer->{$part};
    }

    /** Runs a parked POST and requires either a local reply or the complete handoff to the executor. */
    private function exchange(
        SiteMcpFixtureRequest $request,
        int $status,
        ?McpCaller $caller = null,
        bool $delivered = false,
    ): string {
        $earlierFacts = $this->facts;
        $parked = $this->park($request);
        if ($caller === null) {
            $lines = $this->worker->receive(WorkerDaemonClient::encodeLine(new DaemonAgentMessageDTO($this->site->getId(), $parked)));
        } else {
            ExecutionContext::run(
                new ExecutionFrame(agentId: $this->site->getId()),
                fn () => $this->site->answerFor($parked->data, $caller),
            );
            $lines = $this->worker->flush();
        }
        if ($delivered) {
            $handoff = self::onlySignal($lines, SignalTypeConstants::AGENT_SIGNAL);
            self::assertSame(HilosSignalConstants::HILOS_MCP_OPERATION, $handoff->signalName->getName());
            self::assertSame($earlierFacts, $this->facts);
            self::assertSame('', $this->readPeer(), 'HTTP remains parked during the handoff');

            $returned = $this->worker->receive(McpDeliveryWorker::masterFrame(self::exchanged($lines)[0], 1));
            $reply = self::onlySignal($returned, SignalTypeConstants::AGENT_SIGNAL);
            self::assertSame(HilosSignalConstants::HILOS_SITE_MCP_REPLY, $reply->signalName->getName());
            self::assertSame($earlierFacts, $this->facts, 'The owner has returned and Site has yet to finish the call');
            $lines = $this->worker->receive(McpDeliveryWorker::masterFrame(self::exchanged($returned)[0], 2));
        }

        $signal = self::onlySignal($lines, SignalTypeConstants::HTTP_REPLY);
        self::assertInstanceOf(HttpReplyDTO::class, $signal->data);
        self::assertSame($parked->data->correlationId, $signal->data->correlationId);
        self::assertSame($parked->data->correlationId, $signal->signalName->getName());
        self::assertSame($parked->data->originNodeId, $signal->data->originNodeId);
        $this->server->deliver($signal->signalName->getName(), $signal->data);
        $this->client->write();
        self::assertNull($this->server->heldRequestSource($signal->data->correlationId));

        $bytes = $this->readPeer();
        self::assertStringStartsWith("HTTP/1.1 {$status} ", $bytes);
        [$headers, $body] = explode("\r\n\r\n", $bytes, 2);
        self::assertStringEndsWith("\r\nContent-Length: " . strlen($body), $headers);
        self::assertSame('', $this->readPeer(), 'The peer receives exactly one response');

        return $body;
    }

    /** Mounts the registered agent routes and then marks the MCP addresses, in the daemon's order. */
    private static function router(): HttpRouter
    {
        $router = new HttpRouter();
        foreach (McpWriteFixtureHilos::getHttpAgentRoutes() as $method => $paths) {
            foreach ($paths as $path => $agentType) {
                $router->addAgentRoute(
                    $method,
                    $path,
                    $agentType,
                    AgentHttpRouteRegistry::postHeaders(McpWriteFixtureHilos::AGENTS, $agentType, $path),
                );
            }
        }
        foreach (McpWriteFixtureHilos::getMcpHttpAgentRoutes() as $method => $paths) {
            foreach (array_keys($paths) as $path) {
                $router->markMcpRoute($method, $path);
            }
        }

        return $router;
    }

    /** Writes the client's original bytes and takes the HTTP request queued by routing the POST. */
    private function park(SiteMcpFixtureRequest $request): SignalDTO
    {
        $bytes = HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH . " HTTP/1.1\r\n";
        $headers = [HttpConstants::HEADER_HOST => self::HOST] + $request->headers
            + [HttpConstants::HEADER_CONTENT_LENGTH => (string)strlen($request->body)];
        foreach ($headers as $name => $value) {
            $bytes .= "{$name}: {$value}\r\n";
        }
        $bytes .= "\r\n" . $request->body;
        self::assertSame(strlen($bytes), socket_write($this->sockets[1], $bytes));
        $this->client->read();
        $this->client->write();
        self::assertSame('', $this->readPeer(), 'The router parks the request before the agent answers');

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $signal);
        self::assertSame(SignalTypeConstants::HTTP_REQUEST, $signal->signalType->getType());
        self::assertInstanceOf(HttpRequestDTO::class, $signal->data);
        self::assertSame($request->body, $signal->data->body);
        self::assertNull($signal->data->sessionToken);
        self::assertArrayNotHasKey(strtolower(HttpConstants::HEADER_COOKIE), $signal->data->headers);
        self::assertNotNull($this->server->heldRequestSource($signal->data->correlationId));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal;
    }

    /** Reads the bytes available to the peer without waiting for a timer or another process. */
    private function readPeer(): string
    {
        $read = [$this->sockets[1]];
        $write = null;
        $except = null;
        if (socket_select($read, $write, $except, 0) !== 1) {
            return '';
        }

        $bytes = socket_read($read[0], self::PEER_READ_BYTES);
        self::assertIsString($bytes);

        return $bytes;
    }

    /**
     * @param list<string> $lines Worker output, including delivery reports and source notifications
     * @return list<string> Lines carrying agent signals and HTTP replies
     */
    private static function exchanged(array $lines): array
    {
        $messages = [];
        foreach ($lines as $line) {
            $message = WorkerDTO::factoryWorkerDTO($line);
            if ($message instanceof WorkerAgentMessageDTO && in_array(
                $message->signal->signalType->getType(),
                [SignalTypeConstants::AGENT_SIGNAL, SignalTypeConstants::HTTP_REPLY],
                true,
            )) {
                $messages[] = $line;
            }
        }

        return $messages;
    }

    /** @param list<string> $lines Worker output */
    private static function onlySignal(array $lines, string $type): SignalDTO
    {
        $messages = self::exchanged($lines);
        self::assertCount(1, $messages);
        $message = WorkerDTO::factoryWorkerDTO($messages[0]);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $message);
        $signal = $message->signal;
        self::assertSame($type, $signal->signalType->getType());

        return $signal;
    }

    /** @return array<string, mixed> Expected collector fact, outside a visit and with the test clock held still */
    private static function fact(
        ?string $operation,
        ?McpLevel $level,
        AnalyticsMcpOutcome $outcome = AnalyticsMcpOutcome::OK,
        ?int $userId = null,
    ): array {
        return (array)new AnalyticsMcpCall($operation, $level, $outcome, 0, null, McpAddress::SITE, null, $userId);
    }
}
