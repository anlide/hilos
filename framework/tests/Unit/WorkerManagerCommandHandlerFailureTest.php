<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use ErrorException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\Worker\WorkerTickUnit;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Utils\Logger;
use Hilos\Utils\WorkerTickFailureLog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What an operator hears when the command handler they invoked threw (HIL-730).
 *
 * The worker caught {@see AgentException}, wrote the reason to the agent log and returned. The
 * request stayed parked in the master until the terminal gave up on it, so a handler that
 * failed loudly in the journal was indistinguishable from a daemon that was not running.
 *
 * The sibling catch one line above — a payload the command's DTO refused — already answered
 * with the exception's own text, and that precedent is the whole shape of the fix: the command
 * port is closed, and the installation owner is the only reader behind it.
 */
final class WorkerManagerCommandHandlerFailureTest extends TestCase
{
    private const string CORRELATION_ID = 'corr-730-worker';

    private const string ATTEMPT = 'attempt.origin';

    private const string COMMAND = 'protected-mode:open';

    private const string POST_PATH = '/_test/import';

    private const string POST_BODY = 'Example import contents';

    private const array POST_HEADERS = ['x-import-label' => 'Example import label'];

    protected function tearDown(): void
    {
        Hilos::$sr = null;

        parent::tearDown();
    }

    public function testAHandlerThatThrewIsAnsweredWithItsOwnReason(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();

        $this->handleCommand($manager);

        $reply = $this->queuedReply();
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        $this->assertSame(
            'protected-mode:open failed: the freeze file is held by another node',
            $reply->payload[CommandConstants::FIELD_MESSAGE] ?? null,
        );
    }

    /**
     * The reply is addressed by correlation id and named by it too, which is how the master
     * finds the connection still holding the request.
     */
    public function testTheReplyIsNamedAndAddressedByTheCorrelationId(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();

        $this->handleCommand($manager);

        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
        $this->assertSame(self::CORRELATION_ID, $signal->signalName->getName());
        $this->assertInstanceOf(CommandReplyDTO::class, $signal->data);
        $this->assertSame(self::CORRELATION_ID, $signal->data->correlationId);
        $this->assertSame(self::ATTEMPT, $signal->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
        $this->assertArrayNotHasKey(SignalDTO::COMMAND_ATTEMPT_ID, $signal->data->toArray());
    }

    /**
     * A handler that answered for itself must not be answered for a second time, or the
     * terminal reads whichever reply the master delivers first.
     */
    public function testAHandlerThatAnsweredForItselfIsNotAnsweredAgain(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();
        WorkerManagerCommandFailureTestAgent::$throwOnCommand = false;

        $this->handleCommand($manager);

        $reply = $this->queuedReply();
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testDelegatedResultsRetainTheirOwnAttemptOnBothReturnPaths(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();
        $attempts = [];
        foreach (['via-owner', 'direct'] as $label) {
            $request = new CommandRequestDTO('same', 'delegate', ['path' => $label]);
            $this->deliver($manager, new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
                new SignalName('delegate'), $request, [SignalDTO::COMMAND_ATTEMPT_ID => $label . '.origin']));
            $send = Hilos::$sr->getNextQueuedSignal();
            $attempts[$label] = $this->acrossPeer($send);
            $ordinary = Hilos::$sr->getNextQueuedSignal();
            self::assertArrayNotHasKey(SignalDTO::COMMAND_ATTEMPT_ID, $ordinary->meta);
            self::assertSame($send->localSend->sendId + 1, $ordinary->localSend->sendId);
        }

        foreach (['direct', 'via-owner'] as $path) {
            $this->deliver($manager, $attempts[$path], 'delegate-agent');
            $signal = Hilos::$sr->getNextQueuedSignal();
            if ($path === 'via-owner') {
                $this->deliver($manager, $this->acrossPeer($signal));
                $signal = Hilos::$sr->getNextQueuedSignal();
            }
            $reply = WorkerAgentMessageDTO::fromJson(new WorkerAgentMessageDTO(null, $signal)->toJson())->signal;
            self::assertSame(SignalTypeConstants::COMMAND_REPLY, $reply->signalType->getType());
            self::assertSame('same', $reply->data->correlationId);
            self::assertSame(['path' => $path], $reply->data->payload);
            self::assertSame($path . '.origin', $reply->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
        }
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param SignalDTO $signal Numbered worker send being handed to the other node
     * @return SignalDTO Decoded peer envelope
     */
    private function acrossPeer(SignalDTO $signal): SignalDTO
    {
        $worker = WorkerAgentMessageDTO::fromJson(new WorkerAgentMessageDTO(null, $signal, $signal->localSend->sendId)->toJson());
        self::assertSame($signal->localSend->sendId, $worker->sendId);
        $frame = new PeerSignalDTO('one', 'two', 'delegate-agent', null, $worker->signal);
        return PeerSignalDTO::fromArray($frame->toArray())->signal;
    }

    /**
     * A browser parked on an agent's address has no server-side window to fall back on, so a
     * handler that threw is answered by the worker with 500 rather than left to the browser's
     * own timeout.
     */
    public function testAnHttpHandlerThatThrewIsAnsweredWith500(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();

        $this->handleHttpRequest($manager);

        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame(SignalTypeConstants::HTTP_REPLY, $signal->signalType->getType());
        $this->assertSame(self::CORRELATION_ID, $signal->signalName->getName());
        $this->assertInstanceOf(HttpReplyDTO::class, $signal->data);
        $this->assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $signal->data->status);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * An agent that declares an address and never overrides the handler answers 500 too: the
     * default refuses rather than leaving the browser parked.
     */
    public function testAnAgentThatDoesNotAnswerItsOwnAddressRefusesWith500(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();
        WorkerManagerCommandFailureTestAgent::$httpUsesDefault = true;

        $this->handleHttpRequest($manager);

        $reply = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(HttpReplyDTO::class, $reply);
        $this->assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $reply->status);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testPostAgentFailureReturns500AndLogsTheAddressNumberAndClass(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();
        $log = $this->handleLoggedPost($manager);

        self::assertSame(self::POST_BODY, $manager->agent->receivedPost?->body);
        self::assertSame(self::POST_HEADERS, $manager->agent->receivedPost?->headers);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::HTTP_REPLY, $signal?->signalType->getType());
        self::assertSame(self::CORRELATION_ID, $signal->signalName->getName());
        self::assertInstanceOf(HttpReplyDTO::class, $signal->data);
        self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $signal->data->status);
        self::assertSame('{"error":"Internal Server Error"}', $signal->data->body);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertNull($manager->containedFailure);
        self::assertStringContainsString(
            'HTTP handler failed: POST ' . self::POST_PATH . ' #' . self::CORRELATION_ID . ' (' . AgentException::class . ')',
            $log,
        );
        $this->assertPostValuesAbsent($log);
    }

    public function testUnexpectedPostFailureReachesContainmentWithoutASecondReply(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();
        $manager->agent->replyBeforePostFailure = true;
        $log = $this->handleLoggedPost($manager);

        self::assertSame(self::POST_BODY, $manager->agent->receivedPost?->body);
        self::assertSame(self::POST_HEADERS, $manager->agent->receivedPost?->headers);
        $reply = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(HttpReplyDTO::class, $reply);
        self::assertSame(HttpConstants::HTTP_OK, $reply->status);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $diagnostic = 'HTTP handler failed: POST ' . self::POST_PATH . ' #' . self::CORRELATION_ID . ' (' . RuntimeException::class . ')';
        self::assertSame($diagnostic, $manager->containedFailure?->failure->getMessage());
        self::assertStringContainsString('contained a failure in', $log);
        self::assertStringContainsString($diagnostic, $log);
        $this->assertPostValuesAbsent($log);
    }

    public function testPostPhpWarningUsesTheWorkerErrorHandlerWithASafeMessage(): void
    {
        $manager = new WorkerManagerCommandFailureTestManager();
        $manager->agent->warnOnPost = true;
        $normalHandler = [$manager, 'errorHandler'];
        $reporting = error_reporting();
        error_reporting($reporting | E_USER_WARNING);
        set_error_handler($normalHandler);

        try {
            $log = $this->handleLoggedPost($manager);
            $restoredHandler = set_error_handler($normalHandler);
            restore_error_handler();
            self::assertSame($normalHandler, $restoredHandler);
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }

        $diagnostic = 'HTTP handler failed: POST ' . self::POST_PATH . ' #' . self::CORRELATION_ID . ' (' . ErrorException::class . ')';
        self::assertMatchesRegularExpression(
            '/WARNING in WorkerManagerCommandHandlerFailureTest\.php:\d+ - ' . preg_quote($diagnostic, '/') . '\n/',
            $log,
        );
        self::assertStringNotContainsString(WorkerManagerCommandFailureTestAgent::POST_WARNING, $log);
        self::assertTrue($manager->isExiting());
        self::assertSame(WorkerTickUnit::DAEMON_MESSAGE, $manager->containedFailure?->unit);
        self::assertSame($diagnostic, $manager->containedFailure->failure->getMessage());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->assertPostValuesAbsent($log);
    }

    /**
     * Restores a parked request from IPC and gives it the worker's regular containment.
     *
     * @param WorkerManager $manager Manager under test
     * @return string Worker and agent journal lines produced by the delivery
     */
    private function handleLoggedPost(WorkerManager $manager): string
    {
        $logDirectory = tempnam(sys_get_temp_dir(), 'hilos-worker-post-');
        self::assertNotFalse($logDirectory);
        unlink($logDirectory);
        mkdir($logDirectory);
        Logger::setLogFile($logDirectory . '/worker.log');
        WorkerTickFailureLog::reset();

        try {
            $request = new HttpRequestDTO(
                self::CORRELATION_ID,
                HttpConstants::METHOD_POST,
                self::POST_PATH,
                [],
                null,
                null,
                self::POST_BODY,
                self::POST_HEADERS,
            );
            $signal = new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::HTTP_REQUEST),
                new SignalName("{$request->method} {$request->path}"),
                $request,
            );
            $frame = new DaemonAgentMessageDTO(WorkerManagerCommandFailureTestManager::AGENT_ID, $signal);
            $handle = Closure::bind(
                static function (WorkerManager $manager, DaemonAgentMessageDTO $message): void {
                    $manager->handleReleasedFrame($message);
                },
                null,
                WorkerManager::class,
            );
            $handle($manager, DaemonAgentMessageDTO::fromJson($frame->toJson()));
            $log = '';
            foreach (glob($logDirectory . '/*') as $file) {
                $log .= file_get_contents($file);
            }
            return $log;
        } finally {
            Logger::resetLogFile();
            WorkerTickFailureLog::reset();
            foreach (glob($logDirectory . '/*') as $file) {
                unlink($file);
            }
            rmdir($logDirectory);
        }
    }

    private function assertPostValuesAbsent(string $log): void
    {
        foreach ([self::POST_BODY, ...array_values(self::POST_HEADERS)] as $value) {
            self::assertStringNotContainsString($value, $log);
            self::assertStringNotContainsString(base64_encode($value), $log);
        }
    }

    /**
     * Delivers one parked HTTP request to the manager under test, the way the master does.
     *
     * @param WorkerManager $manager Manager under test
     */
    private function handleHttpRequest(WorkerManager $manager): void
    {
        $this->deliver($manager, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::HTTP_REQUEST),
            new SignalName(HttpConstants::METHOD_GET . ' /_test/file'),
            new HttpRequestDTO(self::CORRELATION_ID, HttpConstants::METHOD_GET, '/_test/file', [], null, null),
        ));
    }

    /**
     * Delivers one command request to the manager under test, the way the master does.
     *
     * @param WorkerManager $manager Manager under test
     */
    private function handleCommand(WorkerManager $manager): void
    {
        $this->deliver($manager, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::COMMAND_REQUEST),
            new SignalName(self::COMMAND),
            new CommandRequestDTO(self::CORRELATION_ID, self::COMMAND),
            [SignalDTO::COMMAND_ATTEMPT_ID => self::ATTEMPT],
        ));
    }

    /**
     * Hands one signal to the fixture agent the way the master's message reaches a worker.
     *
     * @param WorkerManager $manager Manager under test
     * @param SignalDTO $signal Signal to deliver
     * @param string $agentId Actual receiver of this hop
     */
    private function deliver(WorkerManager $manager, SignalDTO $signal, string $agentId = WorkerManagerCommandFailureTestManager::AGENT_ID): void
    {
        $handle = Closure::bind(
            static function (WorkerManager $manager, SignalDTO $signal, string $agentId): void {
                $numbered = $signal->isAgentSend();
                $frame = new DaemonAgentMessageDTO($agentId, $signal, deliveryId: $numbered ? 1 : null, deadlineAtMs: $numbered ? PHP_INT_MAX : null);
                $manager->handleAgentMessage(DaemonAgentMessageDTO::fromJson($frame->toJson()));
            },
            null,
            WorkerManager::class,
        );

        $handle($manager, $signal, $agentId);
    }

    /**
     * Takes the reply the worker queued for the master to carry back.
     *
     * @return ?CommandReplyDTO Queued reply, or null when the worker queued none
     */
    private function queuedReply(): ?CommandReplyDTO
    {
        $data = Hilos::$sr->getNextQueuedSignal()?->data;

        return $data instanceof CommandReplyDTO ? $data : null;
    }
}

final class WorkerManagerCommandFailureTestManager extends WorkerManager
{
    public const string AGENT_ID = 'unit_command_failure_agent';

    public readonly WorkerManagerCommandFailureTestAgent $agent;

    public ?ContainedFailure $containedFailure = null;

    public function __construct()
    {
        parent::__construct(1);
        WorkerManagerCommandFailureTestAgent::$throwOnCommand = true;
        WorkerManagerCommandFailureTestAgent::$httpUsesDefault = false;
        $this->agent = new WorkerManagerCommandFailureTestAgent();
        $this->agentManager->addAgent(self::AGENT_ID, $this->agent);
        $this->agentManager->addAgent('delegate-agent', new WorkerManagerCommandFailureTestAgent());
    }

    /** @return bool Whether the worker was told to leave its loop */
    public function isExiting(): bool
    {
        return $this->shouldExit;
    }

    /** @param ContainedFailure $failure Failure received by the project hook */
    protected function onTickFailure(ContainedFailure $failure): void
    {
        $this->containedFailure = $failure;
    }

    /**
     * @return SignalRouter Command fixture with a typed payload for delegated work
     */
    protected function createSignalRouter(): SignalRouter
    {
        return new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return WorkerCommandTestHilos::class;
            }
        };
    }

    /**
     * @return AgentManager Manager the test fills by hand
     */
    protected function createAgentManager(): AgentManager
    {
        return new WorkerManagerCommandFailureTestAgentManager();
    }
}

abstract class WorkerCommandTestHilos extends Hilos
{
    public static function getCommandDtoRoutes(): array
    {
        return ['delegate' => SignalData::class];
    }
}

final class WorkerManagerCommandFailureTestAgentManager extends AgentManager
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return AgentInterface Fixture agent
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new WorkerManagerCommandFailureTestAgent();
    }
}

/**
 * Fixture agent that owns the command and decides, per case, whether it fails or answers.
 */
final class WorkerManagerCommandFailureTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'unit_command_failure';

    public const string POST_WARNING = 'Import fixture warning';

    /** @var bool Whether the handler throws instead of answering, set by the case under test */
    public static bool $throwOnCommand = true;

    /** @var bool Whether the HTTP handler falls back to the default instead of throwing */
    public static bool $httpUsesDefault = false;

    public ?HttpRequestDTO $receivedPost = null;

    public bool $replyBeforePostFailure = false;

    public bool $warnOnPost = false;

    /**
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws AgentException When the case under test asks the handler to fail
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($name === 'delegate' && $data->parsedPayload instanceof SignalData) {
            $this->sendToAgent('lookup', $data, $data->commandAttemptId);
            $this->sendToAgent('independent', $data);
            return;
        }
        if (self::$throwOnCommand) {
            throw new AgentException('the freeze file is held by another node');
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId));
    }

    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        $request = $data->data;
        if ($name === 'lookup' && $request->payload['path'] === 'via-owner') {
            $this->sendToAgent('result', $request, $data->commandAttemptId);
            return;
        }
        $this->replyToCommand(CommandReplyDTO::ok($request->correlationId, $request->payload)->forAttempt($data->commandAttemptId));
    }

    /**
     * @param HttpRequestDTO $data Parked HTTP request
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws AgentException When the case under test asks the handler to fail
     * @throws InvalidArgumentException When the default cannot name its refusal
     */
    public function onSignalHttpRequest(HttpRequestDTO $data, string $source, string $name): void
    {
        if ($data->method === HttpConstants::METHOD_POST) {
            $this->receivedPost = $data;
            if ($this->warnOnPost) {
                trigger_error(self::POST_WARNING, E_USER_WARNING);
            }
            $message = 'Import failed for ' . $data->body . ' (' . implode(', ', $data->headers) . ')';
            if ($this->replyBeforePostFailure) {
                $this->replyToHttpRequest(HttpReplyDTO::response($data, HttpConstants::HTTP_OK, [], 'Import accepted'));
                throw new RuntimeException($message);
            }
            throw new AgentException($message);
        }

        if (self::$httpUsesDefault) {
            parent::onSignalHttpRequest($data, $source, $name);

            return;
        }

        throw new AgentException('the file row could not be read');
    }

    public function onStop(): void
    {
    }
}
