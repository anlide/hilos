<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Files\Upload\UploadMemoryInput;
use Hilos\Files\Upload\UploadMemoryPool;
use Hilos\Files\Upload\UploadMemoryPoolSink;
use Hilos\Files\Upload\UploadMemoryReceipt;
use Hilos\Hilos;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Transport\SocketWriteRetention;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\Exception\InvalidFrameException;
use Hilos\Socket\WebSocket\Exception\ReservedOpcodeException;
use Hilos\Socket\WebSocket\Liveness\WebSocketLiveness;
use Hilos\Socket\WebSocket\Liveness\WebSocketLivenessConfig;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** Inbound admission and graceful refusal on an isolated WebSocket client. */
final class WebSocketClientInboundLimitTest extends TestCase
{
    private const string CLOSE_FRAME = "\x88\x02\x03\xf1";
    private const string ACTION = 'test_action';

    private ?SignalRouter $previousRouter;
    private ?AnalyticsCollector $previousCollector;

    /**
     * @return iterable<string, array{string}> Short frame headers that announce nine payload bytes
     */
    public static function overLimitHeaders(): iterable
    {
        yield 'text before the mask arrives' => ["\x81\x89"];
        yield 'ordinary binary' => ["\x82\x09"];
    }

    /** @return iterable<string, array{?string}> Tracked and fire-and-forget actions */
    public static function actionCorrelationCases(): iterable
    {
        yield 'tracked' => ['depth-check'];
        yield 'untracked' => [null];
    }

    /** @return iterable<string, array{string, class-string}> Frames that cannot receive an action refusal */
    public static function invalidJsonFrames(): iterable
    {
        $nested = str_repeat('[', 98) . 'null' . str_repeat(']', 98);
        yield 'malformed JSON' => ['{"type":', InvalidFrameException::class];
        yield 'malformed after the depth boundary' => [
            '{"type":"action","action":"' . self::ACTION . '","data":' . $nested,
            InvalidFrameException::class,
        ];
        yield 'non-action' => ['{"type":"page_subscribe","page":"test","params":' . $nested . '}', InvalidFrameException::class];
        yield 'empty action name' => ['{"type":"action","action":"","data":' . $nested . '}', InvalidFrameException::class];
        yield 'unknown action name' => [
            '{"type":"action","action":"unknown","data":' . $nested . '}',
            AgentUnknownActionException::class,
        ];
    }

    /** The 98 levels include the inbound root and exclude brackets inside strings. */
    public function testActionAtJsonDepthBoundaryIsQueued(): void
    {
        $client = $this->actionClient();
        $data = self::nestedActionData(97);
        $client->acceptJson(json_encode([
            SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::ACTION,
            SignalPayloadConstants::FIELD_ACTION => self::ACTION,
            SignalPayloadConstants::FIELD_DATA => $data,
        ], JSON_THROW_ON_ERROR));

        $action = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($action);
        self::assertSame(SignalTypeConstants::ACTION, $action->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $action->data);
        self::assertSame($data, $action->data->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @param ?string $requestId Optional correlation on the refused action */
    #[DataProvider('actionCorrelationCases')]
    public function testActionAboveJsonDepthBoundaryIsRefusedBeforeAdmission(?string $requestId): void
    {
        $client = $this->actionClient();
        Hilos::$ac = new AnalyticsCollector();
        Hilos::$ac->openWsConnection($client->acceptKey, null);
        Hilos::$ac->flush();
        self::assertNotNull(Hilos::$sr->getNextQueuedSignal());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $client->acceptJson(json_encode([
            SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::ACTION,
            SignalPayloadConstants::FIELD_ACTION => self::ACTION,
            SignalPayloadConstants::FIELD_DATA => self::nestedActionData(98),
            ...($requestId === null ? [] : [SignalPayloadConstants::FIELD_REQUEST_ID => $requestId]),
        ], JSON_THROW_ON_ERROR));

        $reply = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($reply);
        self::assertSame(SignalTypeConstants::WS_USER, $reply->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
        self::assertSame($client->acceptKey, $reply->data->targetAcceptKey);
        self::assertInstanceOf(PageActionErrorSignalData::class, $reply->data->data);
        self::assertNull(new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($client));
        Hilos::$ac->flush();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $daemon = $this->getMockBuilder(DaemonManager::class)
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon'])
            ->disableOriginalConstructor()
            ->getMock();
        $frame = $daemon->prepareSignalFrame($reply);
        self::assertNotNull($frame);
        self::assertSame([
            'type' => SignalConstants::ACTION_ERROR,
            'data' => [
                'action' => self::ACTION,
                'reason' => 'The action data is nested too deeply.',
                ...($requestId === null ? [] : ['requestId' => $requestId]),
                'errorCode' => 'data_too_deep',
            ],
            'outcome' => 'fail',
            ...($requestId === null ? [] : ['requestId' => $requestId]),
        ], json_decode($frame->json, true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $payload Frame with an invalid payload or unaccepted action
     * @param class-string $exception Existing parsing or validation exception
     */
    #[DataProvider('invalidJsonFrames')]
    public function testInvalidFramesKeepTheirException(string $payload, string $exception): void
    {
        $this->expectException($exception);
        $this->actionClient()->acceptJson($payload);
    }

    public function testOverriddenLimitAcceptsTheExactTextByteBoundary(): void
    {
        $client = $this->client();
        $client->feed("\x81\x08éééé");
        $client->feed("\x01\x03abc\x80\x05defgh");

        self::assertSame(['éééé', 'abcdefgh'], $client->textMessages);
        self::assertSame('', $client->outboundBytes());
    }

    /**
     * @param string $header Metadata of a frame above the probe's limit
     */
    #[DataProvider('overLimitHeaders')]
    public function testOrdinaryMessageIsRefusedOnDeclaredLength(string $header): void
    {
        $client = $this->client();
        $client->feed($header);

        $this->assertMessageTooBig($client);
    }

    public function testTextContinuationCountsRetainedBytesAndClearsItsInput(): void
    {
        $client = $this->client();
        $client->feed("\x01\x04abcd");
        $client->feed("\x80\x05e");

        $this->assertMessageTooBig($client);
    }

    public function testControlFrameHasItsOwnByteBoundary(): void
    {
        $client = $this->client();
        $payload = str_repeat('p', 125);
        $client->feed("\x89\x7d" . $payload);

        self::assertSame("\x8a\x7d" . $payload, $client->outboundBytes());
    }

    public function testOverlongControlFrameFailsBeforeItsBodyArrives(): void
    {
        $client = $this->client();

        $this->expectException(InvalidFrameException::class);
        $client->feed("\x89\x7e" . pack('n', 126));
    }

    public function testReservedOpcodeFailsBeforeItsBodyArrives(): void
    {
        $client = $this->client();

        $this->expectException(ReservedOpcodeException::class);
        $client->feed("\x83\x04");
    }

    public function testBinaryWithSinkIsRefusedAsSoonAsItsPrefixIsOrdinary(): void
    {
        $client = $this->client();
        $sink = $this->createMock(UploadMemoryPoolSink::class);
        $sink->expects(self::never())->method('getUploadInput');
        $client->setUploadMemoryPoolSink($sink);
        $client->feed("\x82\x09");
        self::assertSame('', $client->outboundBytes());

        $client->feed("\x00");

        $this->assertMessageTooBig($client);
    }

    public function testOrdinaryBinaryContinuationIsRefusedWhenTheIdBecomesImpossible(): void
    {
        $client = $this->client();
        $sink = $this->createMock(UploadMemoryPoolSink::class);
        $sink->expects(self::never())->method('getUploadInput');
        $client->setUploadMemoryPoolSink($sink);
        $client->feed("\x02\x06\x09valid");
        $client->feed("\x80\x04a");
        self::assertSame('', $client->outboundBytes());

        $client->feed('!');

        $this->assertMessageTooBig($client);
    }

    public function testFinalBinaryFrameCanRuleOutAnIdByLength(): void
    {
        $client = $this->client();
        $sink = $this->createMock(UploadMemoryPoolSink::class);
        $sink->expects(self::never())->method('getUploadInput');
        $client->setUploadMemoryPoolSink($sink);
        $client->feed("\x02\x06\x09valid");
        $client->feed("\x80\x03");

        $this->assertMessageTooBig($client);
    }

    public function testGrantedSignedMessageCanExceedTheOrdinaryLimitAcrossFragments(): void
    {
        $client = $this->client();
        $pool = new UploadMemoryPool(5, 'test:boot');
        $sink = $this->createMock(UploadMemoryPoolSink::class);
        $this->bindUploadInput($client, $pool, $sink);
        $sink->expects(self::once())->method('onUploadFrameQueued')->willReturnCallback(
            static function (WebSocketFrameBinarySignalDTO $frame, UploadMemoryReceipt $receipt): void {
                self::assertSame("\x04fileabcde", $frame->payload);
                self::assertSame(5, $receipt->byteCount);
            },
        );

        $client->feed("\x02\x02\x04f");
        $mask = 'test';
        $client->feed("\x80\x88" . $mask . ('il' ^ $mask));
        self::assertSame('', $client->outboundBytes());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $client->feed('eabcde' ^ 'sttest');

        self::assertSame('', $client->outboundBytes());
        self::assertNotNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testRecognizedSignatureWithoutGrantStillUsesUploadAdmission(): void
    {
        $client = $this->client();
        $sink = $this->createStub(UploadMemoryPoolSink::class);
        $sink->method('getUploadInput')->willReturn(new UploadMemoryInput(new UploadMemoryPool(5, 'test:boot'), $client->acceptKey));
        $client->setUploadMemoryPoolSink($sink);
        $client->feed("\x82\x0a\x04fil");
        self::assertSame('', $client->outboundBytes());

        $this->expectException(InvalidFrameException::class);
        $client->feed('e');
    }

    public function testInvalidDecodedLengthReleasesOnlyRetainedUploadInput(): void
    {
        $client = $this->client();
        $pool = new UploadMemoryPool(5, 'test:boot');
        $sink = $this->createMock(UploadMemoryPoolSink::class);
        $input = $this->bindUploadInput($client, $pool, $sink);
        $sink->expects(self::once())->method('onUploadFrameQueued');
        $client->feed("\x82\x06\x04filea");
        $client->feed("\x02\x07\x04filebc");
        $input->cancel('file');
        self::assertSame(3, $pool->getUsedBytes());

        $client->feed("\x80\x7f" . pack('J', PHP_INT_MIN));

        $this->assertMessageTooBig($client);
        self::assertSame(1, $pool->getUsedBytes());
    }

    public function testCloseFollowsPartialWritesAndQueuedDeliveriesAndStopsReading(): void
    {
        $client = $this->client();
        $written = '';
        $transport = $this->createStub(SocketTransportInterface::class);
        $transport->method('read')->willReturnOnConsecutiveCalls("\x81\x01z", '');
        $transport->method('write')->willReturnCallback(static function (string $bytes) use (&$written): int {
            $portion = substr($bytes, 0, 3);
            $written .= $portion;

            return strlen($portion);
        });
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $transport);
        $client->sendFrame('first');
        $client->write();
        self::assertSame("\x81\x05f", $written);
        $client->sendFrame('second');

        $client->feed("\x81\x09");
        $client->read();
        $client->sendFrame('late text');
        $client->sendFrameBinary('late binary');
        $client->closeOnceWritten();
        self::assertFalse($client->shouldClose());
        self::assertSame([], $client->textMessages);
        self::assertSame('', $client->inputBytes());

        for ($turn = 0; $turn < 10 && !$client->shouldClose(); ++$turn) {
            $client->write();
        }

        self::assertTrue($client->shouldClose());
        self::assertSame("\x81\x05first\x81\x06second" . self::CLOSE_FRAME, $written);
    }

    public function testStoppingInputDuringReadLetsQueuedOutputFinish(): void
    {
        $client = $this->client();
        $client->onTextMessage = static function () use ($client): void {
            $client->stopReading();
            $client->closeOnceWritten();
        };
        $frame = $client::browserTextFrame('hello');
        $transport = $this->createMock(SocketTransportInterface::class);
        $transport->method('read')->willReturnOnConsecutiveCalls($frame . $frame, '');
        $transport->expects(self::once())->method('write')->with("\x81\x05ready")->willReturn(7);
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $transport);
        $client->sendFrame('ready');

        $client->read();

        self::assertSame(['hello'], $client->textMessages);
        self::assertFalse($client->shouldClose());
        $client->write();
        self::assertTrue($client->shouldClose());
    }

    public function testOutboundWriteBufferCapFromEnvKeepsExactLimitAndClosesOneByteAbove(): void
    {
        $previousEnv = Hilos::$env;
        $logFile = tempnam(sys_get_temp_dir(), 'hilos-ws-cap-');
        self::assertIsString($logFile);
        try {
            putenv(EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES->name . '=20');
            Hilos::$env = new EnvAccessor();
            Logger::setLogFile($logFile);

            $transport = $this->createStub(SocketTransportInterface::class);
            $transport->method('write')->willReturn(0);

            $exact = new InboundLimitTestClient(new stdClass(), $transport);
            $exact->establish();
            $exact->sendFrameBinary(str_repeat('a', 18));
            self::assertSame(20, strlen($exact->outboundBytes()));
            self::assertFalse($exact->shouldClose());
            self::assertTrue($exact->hasPendingWrite());
            self::assertStringNotContainsString('Outbound buffer exceeded', (string)file_get_contents($logFile));

            $over = new InboundLimitTestClient(new stdClass(), $transport);
            $over->establish();
            $over->sendFrameBinary(str_repeat('a', 19));
            self::assertTrue($over->shouldClose());
            self::assertFalse($over->hasPendingWrite());
            self::assertStringContainsString(
                'Outbound buffer exceeded 20 bytes; dropping the link to shed backpressure',
                (string)file_get_contents($logFile),
            );
        } finally {
            Logger::resetLogFile();
            if (is_file($logFile)) {
                unlink($logFile);
            }
            Hilos::$env = $previousEnv;
        }
    }

    public function testNewBrowserConnectionKeepsTheStartupWriteBufferAfterReload(): void
    {
        $previousEnv = Hilos::$env;
        $envFile = tempnam(sys_get_temp_dir(), 'hilos-ws-ceiling-');
        self::assertIsString($envFile);
        $key = EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES;

        try {
            file_put_contents($envFile, "{$key->name}=20\n");
            Hilos::$env = new EnvAccessor();
            Hilos::$env->load($envFile);
            Hilos::$env->prepareNodeMemoryCeilings();

            file_put_contents($envFile, "{$key->name}=40\n");
            Hilos::$env->reload();
            self::assertSame(40, Hilos::$env[$key]->int());

            $client = new InboundLimitTestClient(new stdClass(), $this->createStub(SocketTransportInterface::class));
            $client->establish();
            $client->sendFrameBinary(str_repeat('a', 19));
            self::assertTrue($client->shouldClose());
            self::assertFalse($client->hasPendingWrite());
        } finally {
            Hilos::$env = $previousEnv;
            unlink($envFile);
        }
    }

    public function testCloseFollowsCappedOutputWithARetainedPrefix(): void
    {
        $client = $this->client();
        new ReflectionProperty(AbstractClient::class, 'maxWriteBufferBytes')->setValue($client, 15);
        $transport = $this->createMockForIntersectionOfInterfaces([SocketTransportInterface::class, SocketWriteRetention::class]);
        $retained = "\x81\x05f";
        $transport->method('pendingWriteBytes')->willReturnOnConsecutiveCalls(strlen($retained), 0, 0);
        $transport->expects(self::exactly(3))->method('write')->willReturnCallback(static function (string $bytes) use ($retained): int {
            static $turn = 0;
            ++$turn;
            if ($turn === 1) {
                self::assertSame("\x81\x05first", $bytes);
                return 0;
            }
            if ($turn === 2) {
                self::assertSame("\x81\x05first\x81\x06second" . self::CLOSE_FRAME, $bytes);
                return strlen($retained);
            }

            self::assertSame("irst\x81\x06second" . self::CLOSE_FRAME, $bytes);
            return strlen($bytes);
        });
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $transport);

        $client->sendFrame('first');
        $client->write();
        $client->sendFrame('second');
        $client->feed("\x81\x09");
        $client->closeOnceWritten();

        $client->write();
        self::assertFalse($client->shouldClose());
        $client->write();
        self::assertTrue($client->shouldClose());
        self::assertFalse($client->hasPendingWrite());
    }

    public function testTerminalCloseKeepsTheApplicationCap(): void
    {
        $client = $this->client();
        $transport = $this->createMock(SocketTransportInterface::class);
        $transport->expects(self::never())->method('write');
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $transport);
        $client->sendFrame('first');
        $client->sendFrame('second');
        new ReflectionProperty(AbstractClient::class, 'maxWriteBufferBytes')->setValue($client, 14);

        $client->feed("\x81\x09");
        $client->write();

        self::assertTrue($client->shouldClose());
        self::assertFalse($client->hasPendingWrite());
    }

    public function testBlockedTerminalDrainUsesTheOriginalCloseDeadline(): void
    {
        $client = $this->client();
        $client->nowMs = intdiv(hrtime(true), TimeConstants::NS_PER_MILLISECOND);
        $previousEnv = Hilos::$env;
        try {
            Hilos::$env = new EnvAccessor();
            $config = WebSocketLivenessConfig::fromEnv();
        } finally {
            Hilos::$env = $previousEnv;
        }
        $closeAt = $client->nowMs + $config->closeTimeoutMs;
        $liveness = new WebSocketLiveness($config, $client->nowMs);
        new ReflectionProperty(WebSocketClient::class, 'liveness')->setValue($client, $liveness);
        new ReflectionProperty(AbstractClient::class, 'socket')->setValue($client, new stdClass());
        $transport = $this->createMock(SocketTransportInterface::class);
        $transport->method('read')->willReturnOnConsecutiveCalls('', "\x81\x01z", '', '');
        $transport->expects(self::exactly(2))->method('write')->with("\x81\x06queued" . self::CLOSE_FRAME)->willReturn(0);
        $transport->expects(self::once())->method('close');
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($client, $transport);

        $loop = new EventLoop();
        try {
            $client->attachEventLoop($loop, static function () use ($client): void {
                $client->read();
                $client->onTick();
                $client->write();
                if ($client->shouldClose()) {
                    $client->close();
                }
            });
            $timer = new ReflectionProperty(WebSocketClient::class, 'socketWorkTimer')->getValue($client);
            $client->sendFrame('queued');
            ++$client->nowMs;
            $client->feed("\x81\x09");
            $loop->tick();

            $deadline = (float) ($closeAt / TimeConstants::MS_PER_SECOND);
            self::assertSame($deadline, $timer->getDeadline());
            self::assertFalse($loop->hasReadyWork());

            $client->nowMs = $closeAt - 1;
            $client->read();
            $client->onTick();
            $client->write();
            self::assertFalse($client->shouldClose());
            self::assertSame([], $client->textMessages);
            self::assertSame($deadline, $timer->getDeadline());
            self::assertFalse($loop->hasReadyWork());

            $client->nowMs = $closeAt;
            $due = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($timer);
            $due();
            $loop->tick();
            self::assertTrue($client->shouldClose());
            self::assertNull($client->getSocket());
            self::assertNull($timer->getDeadline());
            self::assertFalse($client->hasPendingWrite());
        } finally {
            $client->close();
            $loop->close();
        }
    }

    /** Isolates the signal queue and analytics from the rest of the suite. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = null;
    }

    /** Restores the facades used by the rest of the suite. */
    protected function tearDown(): void
    {
        Hilos::$ac = $this->previousCollector;
        Hilos::$sr = $this->previousRouter;
        parent::tearDown();
    }

    /**
     * @param int $levels Container levels inside the action's data field
     * @return list<mixed> Nested arrays around a string with structural characters
     */
    private static function nestedActionData(int $levels): array
    {
        $data = ['{}[]'];
        for ($level = 1; $level < $levels; ++$level) {
            $data = [$data];
        }

        return $data;
    }

    /** @return WebSocketClientTestProbe Socketless client that accepts the test action */
    private function actionClient(): WebSocketClientTestProbe
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = 'action-depth-client';
        $client->acceptedActions = [self::ACTION];

        return $client;
    }

    /** @return InboundLimitTestClient Client ready to parse frames under an eight-byte limit */
    private function client(): InboundLimitTestClient
    {
        $client = InboundLimitTestClient::createSocketless();
        $client->establish();

        return $client;
    }

    /**
     * @param InboundLimitTestClient $client Connection whose grant is published
     * @param UploadMemoryPool $pool Ledger used by the connection
     * @param UploadMemoryPoolSink&MockObject $sink Test owner of the connection's admission
     * @return UploadMemoryInput Input with a published five-byte window
     */
    private function bindUploadInput(
        InboundLimitTestClient $client,
        UploadMemoryPool $pool,
        UploadMemoryPoolSink&MockObject $sink,
    ): UploadMemoryInput {
        $input = new UploadMemoryInput($pool, $client->acceptKey);
        $pool->request($client->acceptKey, 'file', 5);
        $held = $pool->reserveNext();
        self::assertNotNull($held);
        $grant = $pool->publish($held->id);
        self::assertNotNull($grant);
        $input->allow($grant);
        $sink->method('getUploadInput')->willReturn($input);
        $client->setUploadMemoryPoolSink($sink);

        return $input;
    }

    /** @param InboundLimitTestClient $client Connection with a rejected inbound message */
    private function assertMessageTooBig(InboundLimitTestClient $client): void
    {
        self::assertSame('', $client->inputBytes());
        self::assertSame('', new ReflectionProperty(WebSocketClient::class, 'fragmentedPayload')->getValue($client));
        self::assertSame([], $client->textMessages);
        self::assertSame(self::CLOSE_FRAME, $client->outboundBytes());
        self::assertFalse($client->shouldClose());
    }
}

/** Socketless probe with a project-specific byte limit and an observable text boundary. */
final class InboundLimitTestClient extends WebSocketClientTestProbe
{
    protected const int MAX_INBOUND_MESSAGE_BYTES = 8;

    /** @var list<string> Text payloads received at the application boundary */
    public array $textMessages = [];

    /** @var (Closure(): void)|null Application callback run on text delivery */
    public ?Closure $onTextMessage = null;

    /** Monotonic clock controlled by the test. */
    public int $nowMs = 0;

    /** Enters the post-handshake state without environment or socket setup. */
    public function establish(): void
    {
        $this->handshakeCompleted = true;
        $this->acceptKey = 'inbound-limit-test';
        $this->readBufferSize = 128;
    }

    /** @return int Current monotonic milliseconds of this connection */
    protected function deliveryNowMs(): int
    {
        return $this->nowMs;
    }

    /** @param string $payload Text message accepted by the transport parser */
    protected function onFrame(string $payload): void
    {
        $this->textMessages[] = $payload;
        ($this->onTextMessage)?->__invoke();
    }
}
