<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpOperationErrorMask;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\McpServiceOperations;
use Hilos\Mcp\Protocol\McpHttpHeader;
use Hilos\Mcp\Protocol\McpInitializedNotification;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcError;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpRpcReply;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Protocol\McpServerInfo;
use Hilos\Mcp\Protocol\McpToolCall;
use Hilos\Mcp\Protocol\McpToolList;
use Hilos\Mcp\Protocol\McpToolReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use stdClass;
use Throwable;

/**
 * The Site MCP server: answers POST {@see SiteMcpHttp::PATH}.
 *
 * Every message is judged on its own: the server neither remembers a negotiated version nor checks
 * that initialize came first. Between two messages it keeps only the operation calls that wait for
 * their executors ({@see McpPendingOperations}). Both revisions answer tools/list and tools/call.
 * The 2026-07-28 revision also answers server/discover. The 2025-11-25 revision answers initialize,
 * notifications/initialized and ping.
 *
 * A recognized tool call is reported to analytics once, when its answer is ready or the server
 * stops ({@see McpCallObservation}).
 *
 * A project turns the server on by registering a concrete subclass, together with an
 * {@see AbstractSiteMcpAgentDaemon}, under {@see HilosAgentType::HILOS_SITE_MCP}.
 */
abstract class AbstractSiteMcpAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_SITE_MCP;

    /** The way back from the agents that execute the operations. */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_SITE_MCP_REPLY => McpOperationReplySignalData::class,
    ];

    /** The MCP address with the headers the protocol checks against the body. */
    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_POST => [
            SiteMcpHttp::PATH => [McpHttpHeader::PROTOCOL_VERSION, McpHttpHeader::METHOD, McpHttpHeader::NAME],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_POST => [SiteMcpHttp::PATH],
    ];

    /** How long a client may keep the discovery answer: one hour. */
    private const int DISCOVER_TTL_MS = 3_600_000;

    /** Most calls one tick ends for having waited too long; the next tick goes on with the rest. */
    private const int EXPIRED_CALLS_PER_TICK = 100;

    /** Calls that wait for their executors, created on first use */
    private ?McpPendingOperations $pendingOperations = null;

    /**
     * Takes one Site MCP message as a guest. Client-supplied data never establishes a caller.
     *
     * @param HttpRequestDTO $data Parked POST with the raw body and the selected headers
     * @param string $source Signal source
     * @param string $name Signal name, the method and the path
     * @throws InvalidArgumentException When the reply cannot be named after the request
     * @throws InvalidFormatException Never: each operation reply is filled for its status
     * @throws LogicException When the framework's own version is unknown or the answer cannot be encoded
     */
    public function onSignalHttpRequest(HttpRequestDTO $data, string $source, string $name): void
    {
        $this->handleMcpHttpRequest($data, McpCaller::guest(McpAddress::SITE));
    }

    /**
     * Takes the end of a call from the agent that executed it.
     *
     * A reply that ends no waiting call, or comes from anyone but the executor of that call, is only
     * noted in the journal.
     *
     * @param AgentSignalData $data Wrapped reply
     * @param string $sender Agent that sent it
     * @param string $name Signal name
     * @throws InvalidAgentSignalPayloadException When the signal carries anything but a reply
     * @throws AgentUnknownSignalException When the server does not take this signal
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_SITE_MCP_REPLY:
                $reply = $data->data;
                if (!$reply instanceof McpOperationReplySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, McpOperationReplySignalData::class, $reply);
                }
                $call = $this->pendingOperations()->find($reply->correlationId);
                if ($call === null) {
                    $this->logAgentWarning("MCP operation #{$reply->correlationId} is not waiting, so a reply from {$sender} was dropped");

                    return;
                }
                if ($call->operation !== $reply->operation || $call->expectedSender !== $sender) {
                    $this->logAgentWarning("MCP operation #{$reply->correlationId} still waits: a reply from {$sender} is not its own");

                    return;
                }
                $this->finish($call, $reply);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Ends the calls that have waited too long, oldest first and a bounded portion at a time.
     *
     * The operation itself is not stopped: it may still run, or have run already.
     *
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    public function onTick(): void
    {
        $nowMs = $this->monotonicTimeMs();
        for ($ended = 0; $ended < self::EXPIRED_CALLS_PER_TICK; $ended++) {
            $call = $this->pendingOperations()->firstExpired($nowMs);
            if ($call === null) {
                return;
            }
            $this->finish($call, McpOperationReplySignalData::unknown($call->correlationId, $call->operation));
        }
    }

    /**
     * Forgets the calls that still wait: their clients get no answer and run into their own timeouts.
     *
     * Analytics gets an error for each of them.
     */
    public function onStop(): void
    {
        foreach ($this->pendingOperations?->observations() ?? [] as $observation) {
            $observation->finish(AnalyticsMcpOutcome::ERROR, $this->monotonicTimeMs());
        }
        $this->pendingOperations = null;
    }

    /**
     * Handles the parked POST for a caller established by the server.
     *
     * @param HttpRequestDTO $http Parked POST with the original body and selected headers
     * @param McpCaller $caller Trusted caller at the Site address
     * @throws InvalidArgumentException When the caller is not at Site or the reply cannot be named after the request
     * @throws InvalidFormatException Never: each operation reply is filled for its status
     * @throws LogicException When the framework's own version is unknown or the answer cannot be encoded
     */
    final protected function handleMcpHttpRequest(HttpRequestDTO $http, McpCaller $caller): void
    {
        $receivedAtMs = $this->monotonicTimeMs();
        if ($caller->address !== McpAddress::SITE) {
            throw new InvalidArgumentException('A Site MCP request needs a caller at the Site address.');
        }

        try {
            $rpc = McpRpcRequest::fromHttp($http);
            if ($rpc instanceof McpInitializedNotification) {
                $reply = McpRpcReply::notification($http, $rpc);
            } elseif ($rpc->method === McpRpcMethod::TOOLS_CALL) {
                $tool = McpToolCall::fromParams($rpc->params, $rpc->id);
                $this->callTool($http, $rpc, $caller, $tool, McpCallContext::fromRequest($rpc, $receivedAtMs));

                return;
            } elseif ($rpc->method === McpRpcMethod::TOOLS_LIST) {
                $reply = $this->toolList($http, McpToolList::fromRpc($rpc), $caller);
            } else {
                $reply = McpRpcReply::success($http, $rpc->id, self::result($rpc));
            }
        } catch (McpRpcRefusedException $refusal) {
            $reply = McpRpcReply::refusal($http, $refusal);
        }

        $this->replyToHttpRequest($reply);
    }

    /**
     * Hands one operation call to the agent that executes it and answers the client when the call ends.
     *
     * The call is admitted here first and sent once, never again. While the server runs, the client gets
     * its answer even when the call fails: a refusal, an operation that certainly did not start, or one
     * whose end is unknown. The caller of this method adds no answer of its own.
     *
     * @param HttpRequestDTO $request Parked request to answer
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpCaller $caller Caller established by the server, at the site address
     * @param string $operation Exact name of the operation, not of a service one
     * @param array<array-key, mixed>|stdClass $arguments Internal PHP map or a JSON object with its nested types intact
     * @param ?McpLevel $runLevel Level of the runner, or null when the operation was called by its own name
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallContext $context When and from which client the call came
     * @param ?McpOperationCatalog $httpCatalog Catalog already opened for a public call, or null for the internal entry
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    final protected function dispatchMcpOperation(
        HttpRequestDTO $request,
        string|int $rpcId,
        McpCaller $caller,
        string $operation,
        array|stdClass $arguments,
        ?McpLevel $runLevel,
        McpOperationReplyFormatter $formatter,
        McpCallContext $context,
        ?McpOperationCatalog $httpCatalog = null,
    ): void {
        $catalog = $httpCatalog ?? $this->callCatalog($request, $rpcId, $caller, $operation, $formatter, $context, $runLevel !== null);
        if ($catalog === null) {
            return;
        }
        $observation = McpCallObservation::begin($context, $caller, self::reportedOperation($catalog, $operation, $runLevel !== null));

        $correlationId = $request->correlationId;
        try {
            $admitted = $runLevel === null
                ? McpAdmittedCall::direct($catalog, $caller, $operation, $arguments, restrictSiteGuest: $httpCatalog !== null)
                : McpAdmittedCall::run($catalog, $caller, $runLevel, $operation, $arguments, restrictSiteGuest: $httpCatalog !== null);
            $message = new McpOperationRequestSignalData(
                $correlationId,
                $admitted->operation->name,
                $caller->address,
                $caller->userId,
                $runLevel,
                json_encode($admitted->arguments, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            );
        } catch (Throwable $failure) {
            $this->answerAdmissionFailure($request, $rpcId, $operation, $formatter, $observation, $failure);

            return;
        }
        if ($admitted->operation->isService()) {
            $this->answerNotSent($request, $rpcId, $operation, $formatter, $observation, 'a service operation has no executor');

            return;
        }

        $call = $this->pendingOperations()->register(
            $request,
            $rpcId,
            $admitted->operation,
            $formatter,
            $observation,
            $this->monotonicTimeMs(),
        );
        try {
            $sendId = $this->sendToAgent(HilosSignalConstants::HILOS_MCP_OPERATION, $message);
        } catch (Throwable $failure) {
            // Nothing proves that the signal stayed out of the queue, so the call may still run.
            $this->logAgentError("MCP operation #{$correlationId} failed while it was being sent: " . $failure::class);
            $this->finish($call, McpOperationReplySignalData::unknown($correlationId, $operation));

            return;
        }
        $this->pendingOperations()->bindSend($call, $sendId);
    }

    /**
     * Answers a recognized tool call that needs no executor: the search, or a refusal before anything is sent.
     *
     * The call ends here in the same ways as a sent one. A refusal the work throws reaches the client with
     * its outcome. After any other failure the end is unknown, because the work had already begun. The
     * caller of this method adds no answer of its own.
     *
     * @param HttpRequestDTO $request Parked request to answer
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpCaller $caller Caller established by the server, at the site address
     * @param string $tool Exact name of the called tool, not of the target of a runner
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallContext $context When and from which client the call came
     * @param Closure(McpOperationCatalog): string $work Returns the result as one JSON value
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    final protected function answerMcpCallLocally(
        HttpRequestDTO $request,
        string|int $rpcId,
        McpCaller $caller,
        string $tool,
        McpOperationReplyFormatter $formatter,
        McpCallContext $context,
        Closure $work,
    ): void {
        $catalog = $this->callCatalog($request, $rpcId, $caller, $tool, $formatter, $context);
        if ($catalog === null) {
            return;
        }
        $observation = McpCallObservation::begin($context, $caller, self::reportedOperation($catalog, $tool, false));
        $this->answerLocalWork($request, $rpcId, $tool, $formatter, $observation, static fn (): string => $work($catalog));
    }

    /**
     * Ends the call whose send failed; the usual journal line is written for every failed send.
     *
     * A successful delivery ends nothing, because only the executor's reply tells how the operation went.
     *
     * @param SentSignalOutcome $outcome Failed delivery of a signal this server sent
     */
    protected function onSentSignalFailed(SentSignalOutcome $outcome): void
    {
        parent::onSentSignalFailed($outcome);
        if ($outcome->signalName !== HilosSignalConstants::HILOS_MCP_OPERATION) {
            return;
        }
        $call = $this->pendingOperations()->findBySend($outcome->sendId);
        if ($call === null) {
            return;
        }

        try {
            $this->finish($call, self::provesNotDelivered($outcome)
                ? McpOperationReplySignalData::notDelivered($call->correlationId, $call->operation)
                : McpOperationReplySignalData::unknown($call->correlationId, $call->operation));
        } catch (HilosException $failure) {
            $this->logAgentError("MCP operation #{$call->correlationId} ended, but its client cannot be answered: " . $failure::class);
        }
    }

    /** @return int Monotonic milliseconds, overridable for tests that move the clock */
    protected function monotonicTimeMs(): int
    {
        return intdiv(hrtime(true), TimeConstants::NS_PER_MILLISECOND);
    }

    /**
     * Builds the list with this request's rights and revision.
     *
     * @throws LogicException When even the error answer cannot be encoded
     */
    private function toolList(HttpRequestDTO $http, McpToolList $list, McpCaller $caller): HttpReplyDTO
    {
        try {
            return $list->reply($http, McpToolCatalog::listTools(Hilos::mcpOperations(), $caller));
        } catch (Throwable $failure) {
            $this->logAgentError("MCP tool list #{$http->correlationId} could not be built: " . $failure::class);

            return $list->internalError($http);
        }
    }

    /**
     * Resolves the external name before admitting a local service or handing off its subject operation.
     *
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each operation reply is filled for its status
     * @throws LogicException When the error answer cannot be encoded
     */
    private function callTool(
        HttpRequestDTO $http,
        McpRpcRequest $rpc,
        McpCaller $caller,
        McpToolCall $tool,
        McpCallContext $context,
    ): void {
        $formatter = McpToolReply::forRequest($rpc, $tool->name === McpServiceOperations::FIND_OPERATION);
        $catalog = $this->callCatalog($http, $rpc->id, $caller, $tool->name, $formatter, $context);
        if ($catalog === null) {
            return;
        }
        $external = $catalog->find($tool->name);
        if ($external === null || !$external->isOfferedAt($caller->address)) {
            $reply = McpRpcReply::refusal(
                $http,
                new McpRpcRefusedException(McpRpcError::INVALID_PARAMS, 'The requested tool was not found.', $rpc->id),
            );
            McpCallObservation::begin($context, $caller, null)->finish(AnalyticsMcpOutcome::NOT_FOUND, $this->monotonicTimeMs());
            $this->replyToHttpRequest($reply);

            return;
        }
        if (!$external->isService()) {
            $this->dispatchMcpOperation($http, $rpc->id, $caller, $tool->name, $tool->arguments, null, $formatter, $context, $catalog);

            return;
        }

        try {
            $admitted = McpAdmittedCall::direct($catalog, $caller, $tool->name, $tool->arguments);
        } catch (Throwable $failure) {
            $target = $tool->arguments->operation ?? null;
            $reported = $external->isRunner()
                ? (is_string($target) ? self::reportedOperation($catalog, $target, true) : null)
                : $external;
            $this->answerAdmissionFailure(
                $http,
                $rpc->id,
                $tool->name,
                $formatter,
                McpCallObservation::begin($context, $caller, $reported),
                $failure,
            );

            return;
        }
        if ($external->isRunner()) {
            $this->dispatchMcpOperation(
                $http,
                $rpc->id,
                $caller,
                $admitted->arguments['operation'],
                $tool->arguments->params ?? new stdClass(),
                $external->level,
                $formatter,
                $context,
                $catalog,
            );

            return;
        }

        $this->answerLocalWork(
            $http,
            $rpc->id,
            $tool->name,
            $formatter,
            McpCallObservation::begin($context, $caller, $external),
            static fn (): string => json_encode(
                McpToolCatalog::findOperations($catalog, $caller, $admitted->arguments['query']),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            ),
        );
    }

    /**
     * Ends local work as a success, a work refusal, or an unknown outcome after a technical failure.
     *
     * @param Closure(): string $work Returns one JSON value
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    private function answerLocalWork(
        HttpRequestDTO $http,
        string|int $rpcId,
        string $tool,
        McpOperationReplyFormatter $formatter,
        McpCallObservation $observation,
        Closure $work,
    ): void {
        $correlationId = $http->correlationId;
        try {
            $reply = McpOperationErrorMask::run(
                $correlationId,
                static function () use ($correlationId, $tool, $work): McpOperationReplySignalData {
                    try {
                        return McpOperationReplySignalData::ok($correlationId, $tool, $work());
                    } catch (McpCallRefusedException $refusal) {
                        return McpOperationReplySignalData::refused($correlationId, $tool, $refusal);
                    }
                },
            );
        } catch (Throwable $failure) {
            $this->logAgentError("MCP operation #{$correlationId} failed after it started: " . $failure::class);
            $reply = McpOperationReplySignalData::unknown($correlationId, $tool);
        }

        $this->answer($http->originNodeId, $rpcId, $formatter, $observation, $reply);
    }

    /**
     * @param SentSignalOutcome $outcome Failed delivery of an operation call
     * @return bool Whether the executor certainly never saw the call
     */
    private static function provesNotDelivered(SentSignalOutcome $outcome): bool
    {
        return match ($outcome->outcome) {
            DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired => true,
            DeliveryOutcome::Refused => match ($outcome->refusal?->reason) {
                DeliveryRefusalReason::NoAgent,
                DeliveryRefusalReason::AgentStopped,
                DeliveryRefusalReason::StartRefused,
                DeliveryRefusalReason::HoldFull,
                DeliveryRefusalReason::Busy,
                DeliveryRefusalReason::TooLarge => true,
                default => false,
            },
            DeliveryOutcome::Unknown, DeliveryOutcome::Done => false,
        };
    }

    /**
     * A runner is never named, because its call is about the target; a service operation is no target.
     *
     * @param McpOperationCatalog $catalog Operations of the installation
     * @param string $name Name the client asked for
     * @param bool $isRun Whether a runner was given that name as its target
     * @return ?McpOperationDefinition Declared operation the call is about, or null when there is none
     */
    private static function reportedOperation(McpOperationCatalog $catalog, string $name, bool $isRun): ?McpOperationDefinition
    {
        $operation = $catalog->find($name);
        if ($isRun ? $operation?->isService() : $operation?->isRunner()) {
            return null;
        }

        return $operation;
    }

    /**
     * Each method here belongs to one revision; in the other one it is unknown.
     *
     * @param McpRpcRequest $request Request that passed the protocol checks
     * @return array<string, mixed>|stdClass Result of its method
     * @throws McpRpcRefusedException When its revision has no such method on this server
     * @throws LogicException When the framework's own version is unknown
     */
    private static function result(McpRpcRequest $request): array|stdClass
    {
        return match ([$request->protocolVersion, $request->method]) {
            [McpProtocolVersion::REVISION_2026_07_28, McpRpcMethod::SERVER_DISCOVER] => self::discovery(),
            [McpProtocolVersion::REVISION_2025_11_25, McpRpcMethod::INITIALIZE] => self::initialization(),
            [McpProtocolVersion::REVISION_2025_11_25, McpRpcMethod::PING] => new stdClass(),
            default => throw new McpRpcRefusedException(
                McpRpcError::METHOD_NOT_FOUND,
                'The server does not support this method.',
                $request->id,
            ),
        };
    }

    /**
     * @return array<string, mixed> Result of server/discover
     * @throws LogicException When the framework's own version is unknown
     */
    private static function discovery(): array
    {
        return McpRpcReply::COMPLETE_RESULT + [
            'supportedVersions' => McpProtocolVersion::supported(),
            'capabilities' => self::capabilities(),
            'ttlMs' => self::DISCOVER_TTL_MS,
            'cacheScope' => 'public',
            '_meta' => [McpMetaKey::SERVER_INFO => McpServerInfo::describe()],
        ];
    }

    /**
     * Selects the same version whatever the client proposed; a client that cannot use it leaves.
     *
     * @return array<string, mixed> Result of initialize
     * @throws LogicException When the framework's own version is unknown
     */
    private static function initialization(): array
    {
        return [
            'protocolVersion' => McpProtocolVersion::REVISION_2025_11_25,
            'capabilities' => self::capabilities(),
            'serverInfo' => McpServerInfo::describe(),
        ];
    }

    /** @return array{tools: stdClass} Tool capability shared by both revisions */
    private static function capabilities(): array
    {
        return ['tools' => new stdClass()];
    }

    /** @return McpPendingOperations Calls that wait for their executors */
    private function pendingOperations(): McpPendingOperations
    {
        return $this->pendingOperations ??= new McpPendingOperations();
    }

    /**
     * Opens the catalog for a recognized call or ends the call when it cannot proceed.
     *
     * @param HttpRequestDTO $request Parked request to answer
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpCaller $caller Caller established by the server
     * @param string $operation Name the client asked for
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallContext $context When and from which client the call came
     * @param bool $isRun Whether an internal runner was given that name as its target
     * @return ?McpOperationCatalog Null when the call goes no further: dropped, or answered already
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    private function callCatalog(
        HttpRequestDTO $request,
        string|int $rpcId,
        McpCaller $caller,
        string $operation,
        McpOperationReplyFormatter $formatter,
        McpCallContext $context,
        bool $isRun = false,
    ): ?McpOperationCatalog {
        if ($this->pendingOperations()->find($request->correlationId) !== null) {
            // The one answer under this id belongs to the call that already waits.
            $this->logAgentWarning("MCP operation #{$request->correlationId} is already waiting, so the repeated request was dropped");

            return null;
        }

        try {
            $catalog = Hilos::mcpOperations();
        } catch (Throwable $failure) {
            $observation = McpCallObservation::begin($context, $caller, null);
            $this->answerNotSent($request, $rpcId, $operation, $formatter, $observation, $failure::class);

            return null;
        }
        if ($caller->address !== McpAddress::SITE) {
            $observation = McpCallObservation::begin($context, $caller, self::reportedOperation($catalog, $operation, $isRun));
            $this->answerNotSent($request, $rpcId, $operation, $formatter, $observation, 'its caller did not come through the site');

            return null;
        }

        return $catalog;
    }

    /**
     * Ends the wait of a call, then answers its client.
     *
     * Past the time limit the end is unknown, whatever arrived at last.
     *
     * @param McpPendingOperation $call Waiting call
     * @param McpOperationReplySignalData $reply How it ended
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    private function finish(McpPendingOperation $call, McpOperationReplySignalData $reply): void
    {
        $this->pendingOperations()->release($call);
        if ($call->expiresAtMs <= $this->monotonicTimeMs()) {
            $this->logAgentWarning("MCP operation #{$call->correlationId} did not end in time");
            $reply = McpOperationReplySignalData::unknown($call->correlationId, $call->operation);
        }

        $this->answer($call->originNodeId, $call->rpcId, $call->formatter, $call->observation, $reply);
    }

    /**
     * Answers a call that failed before it was sent.
     *
     * A refusal of admission keeps its outcome, diagnostics and the id type the client sent.
     * Any other failure is answered as not delivered, and the journal names only its class.
     *
     * @param HttpRequestDTO $request Parked request to answer
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param string $operation Name the client asked for, not of a runner's target
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallObservation $observation Observation of the call
     * @param Throwable $failure Failure of admission or of packing the request
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: each reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    private function answerAdmissionFailure(
        HttpRequestDTO $request,
        string|int $rpcId,
        string $operation,
        McpOperationReplyFormatter $formatter,
        McpCallObservation $observation,
        Throwable $failure,
    ): void {
        if ($failure instanceof McpCallRefusedException) {
            $this->answer(
                $request->originNodeId,
                $rpcId,
                $formatter,
                $observation,
                McpOperationReplySignalData::refused($request->correlationId, $operation, $failure),
                $failure,
            );

            return;
        }

        $this->answerNotSent($request, $rpcId, $operation, $formatter, $observation, $failure::class);
    }

    /**
     * @param HttpRequestDTO $request Request whose call was not sent
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param string $operation Operation it asked for
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallObservation $observation Observation of the call
     * @param string $reason Why the call was not sent, without anything the client wrote
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws InvalidFormatException Never: the reply is filled for its status
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    private function answerNotSent(
        HttpRequestDTO $request,
        string|int $rpcId,
        string $operation,
        McpOperationReplyFormatter $formatter,
        McpCallObservation $observation,
        string $reason,
    ): void {
        $this->logAgentError("MCP operation #{$request->correlationId} was not sent: {$reason}");
        $this->answer(
            $request->originNodeId,
            $rpcId,
            $formatter,
            $observation,
            McpOperationReplySignalData::notDelivered($request->correlationId, $operation),
        );
    }

    /**
     * Reports the call and answers the client. A formatting failure gives a public unknown outcome or an empty internal HTTP 500.
     *
     * The report is sent even when the answer cannot be built at all, and then it is an error.
     *
     * @param ?string $originNodeId Node that holds the connection, or null off a cluster
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpOperationReplyFormatter $formatter Writer of the answer
     * @param McpCallObservation $observation Observation of the call
     * @param McpOperationReplySignalData $reply How the call ended
     * @param ?McpCallRefusedException $admissionRefusal Refusal caught at local admission, when available
     * @throws InvalidArgumentException When the answer cannot be named after the request
     * @throws LogicException When the public fallback answer cannot be encoded
     */
    private function answer(
        ?string $originNodeId,
        string|int $rpcId,
        McpOperationReplyFormatter $formatter,
        McpCallObservation $observation,
        McpOperationReplySignalData $reply,
        ?McpCallRefusedException $admissionRefusal = null,
    ): void {
        $outcome = AnalyticsMcpOutcome::ERROR;
        try {
            ['status' => $status, 'headers' => $headers, 'body' => $body] = McpOperationErrorMask::run(
                $reply->correlationId,
                static fn (): array => $admissionRefusal !== null && $formatter instanceof McpToolReply
                    ? $formatter->formatAdmissionRefusal($rpcId, $admissionRefusal)
                    : $formatter->format($rpcId, $reply),
            );
            $answer = new HttpReplyDTO($reply->correlationId, $originNodeId, $status, $headers, $body);
            $outcome = McpCallObservation::outcomeOf($reply);
        } catch (Throwable $failure) {
            $this->logAgentError("MCP operation #{$reply->correlationId} ended, but its answer was not written: " . $failure::class);
            if ($formatter instanceof McpToolReply) {
                ['status' => $status, 'headers' => $headers, 'body' => $body] = McpToolReply::unknown($rpcId);
                $answer = new HttpReplyDTO($reply->correlationId, $originNodeId, $status, $headers, $body);
            } else {
                $answer = new HttpReplyDTO(
                    $reply->correlationId,
                    $originNodeId,
                    HttpConstants::HTTP_INTERNAL_ERROR,
                    [HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE],
                    '',
                );
            }
        } finally {
            $observation->finish($outcome, $this->monotonicTimeMs());
        }

        $this->replyToHttpRequest($answer);
    }
}
