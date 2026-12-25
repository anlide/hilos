<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Exception\InvalidStateException;
use Hilos\Core\Exception\UnsupportedOperationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\SocketException;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Page analytics follows raw connection frames before the master's signal queue is drained. */
final class WebSocketClientPageAnalyticsTest extends TestCase
{
    private const int FINAL_TEXT_FRAME = 0x81;
    private const int MAX_SHORT_PAYLOAD_BYTES = 125;
    private const string OPENING_KEY = '0123456789abcdef0123456789abcdef';

    private ?SignalRouter $previousSignalRouter = null;
    private ?EnvAccessor $previousEnv = null;
    private ?AnalyticsCollector $previousCollector = null;

    /** @return iterable<string, array{string, int}> Actions at their custom limits */
    public static function actionsAtCustomLimits(): iterable
    {
        yield 'custom limit' => ['large_action', 96];
        yield 'largest declared limit' => ['largest_action', 100];
    }

    /**
     * @return iterable<string, array{string, int, ?string}> Actions within the text ceiling but above their limits
     */
    public static function oversizedActions(): iterable
    {
        yield 'default limit' => ['probe_action', 96, 'size-check'];
        yield 'custom limit' => ['large_action', 97, null];
    }

    /** @return iterable<string, array{string}> Frame headers that exceed the limit for their opcode */
    public static function headersAboveCeilings(): iterable
    {
        yield 'text above largest action limit' => ["\x81\x65"];
        yield 'binary above default limit' => ["\x82\x51"];
    }

    /** @return iterable<string, array{array<string, mixed>}> Fields of a subscribe that name no usable opening */
    public static function framesWithoutAUsableOpening(): iterable
    {
        yield 'a client that sends no pair' => [[]];
        yield 'a key without a kind' => [['pageOpeningKey' => self::OPENING_KEY]];
        yield 'a kind without a key' => [['pageViewKind' => 'repeat']];
        yield 'a key of another length' => [['pageOpeningKey' => 'abc', 'pageViewKind' => 'repeat']];
        yield 'an unknown kind' => [['pageOpeningKey' => self::OPENING_KEY, 'pageViewKind' => 'reopen']];
        yield 'values of other types' => [['pageOpeningKey' => 7, 'pageViewKind' => ['repeat']]];
    }

    /** Installs the collector before the handshake opens its connection. */
    protected function setUp(): void
    {
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousEnv = Hilos::$env;
        $this->previousCollector = Hilos::$ac;
        Hilos::$sr = new SignalRouter();
        Hilos::$env = new EnvAccessor();
        Hilos::$ac = new AnalyticsCollector();
    }

    /** Restores the facades replaced by this case. */
    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        Hilos::$ac = $this->previousCollector;
        parent::tearDown();
    }

    /** A subscribe and action read together share the page session opened by the first frame. */
    public function testSubscribeAndActionInOneReadUseTheOpenedPageSession(): void
    {
        $probe = $this->handshakenProbe();
        $probe->feed(
            $this->textFrame('{"type":"page_subscribe","page":"main","params":{}}')
            . $this->textFrame('{"type":"action","action":"probe_action","data":{}}'),
        );

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
            AnalyticsJournalRecord::TYPE_USER_ACTION,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame('main', $records[1]['page']);
        $this->assertSame($probe->acceptKey, $records[1]['acceptKey']);
        $this->assertSame([], $records[1]['params']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $records[1]['key']);
        $this->assertSame('probe_action', $records[2]['action']);
        $this->assertSame($records[1]['key'], $records[2]['pageKey']);
    }

    /**
     * A later main subscription does not assign its page session to an earlier action.
     *
     * @throws InvalidStateException When the socketless probe cannot be created
     * @throws SocketException When the handshake or frame bytes are invalid
     * @throws AgentUnknownActionException When a frame names an unaccepted action
     * @throws UnsupportedOperationException When a frame reaches an unsupported signal branch
     */
    public function testActionBeforeFirstSubscribeKeepsNullPageKey(): void
    {
        $probe = $this->handshakenProbe();
        $probe->feed(
            $this->textFrame('{"type":"action","action":"probe_action","data":{}}')
            . $this->textFrame('{"type":"page_subscribe","page":"main","params":{}}'),
        );

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_USER_ACTION,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame('probe_action', $records[1]['action']);
        $this->assertSame($probe->acceptKey, $records[1]['acceptKey']);
        $this->assertNull($records[1]['pageKey']);
        $this->assertSame('main', $records[2]['page']);
        $this->assertSame($probe->acceptKey, $records[2]['acceptKey']);
    }

    /** A foreign unsubscribe leaves the action's page intact; its own unsubscribe clears it. */
    public function testOnlyTheOpenPageCanBeUnsubscribed(): void
    {
        $probe = $this->handshakenProbe();
        $probe->feed(
            $this->textFrame('{"type":"page_subscribe","page":"main","params":{}}')
            . $this->textFrame('{"type":"page_unsubscribe","page":"other"}')
            . $this->textFrame('{"type":"action","action":"probe_action","data":{}}')
            . $this->textFrame('{"type":"page_unsubscribe","page":"main"}')
            . $this->textFrame('{"type":"action","action":"probe_action","data":{}}'),
        );

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
            AnalyticsJournalRecord::TYPE_USER_ACTION,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE,
            AnalyticsJournalRecord::TYPE_USER_ACTION,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame('main', $records[1]['page']);
        $this->assertSame($records[1]['key'], $records[2]['pageKey']);
        $this->assertSame($records[1]['key'], $records[3]['key']);
        $this->assertNull($records[4]['pageKey']);
    }

    /** The pair names the view of the opening; the page itself, its number and its action stay the server's own. */
    public function testASubscribeCarriesOnTheOpeningItNamesUnderAPageKeyOfItsOwn(): void
    {
        $probe = $this->handshakenProbe();
        $probe->feed(
            $this->subscribeFrame(['pageOpeningKey' => self::OPENING_KEY, 'pageViewKind' => 'change'])
            . $this->textFrame('{"type":"action","action":"probe_action","data":{}}')
            . $this->textFrame('{"type":"page_update_subscription","page":"main","params":{"tab":"files"}}')
            . $this->subscribeFrame(['pageOpeningKey' => self::OPENING_KEY, 'pageViewKind' => 'repeat']),
        );

        [, $first, $action, $update, $close, $second] = $this->records();
        $view = static fn(array $record): array => [
            $record['t'], $record['params'], $record['pageOpeningKey'], $record['pageViewKind'], $record['viewNo'],
        ];
        $this->assertSame([AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN, ['room' => 'a'], self::OPENING_KEY, 'change', 0], $view($first));
        $this->assertSame([AnalyticsJournalRecord::TYPE_USER_ACTION, $first['key']], [$action['t'], $action['pageKey']]);
        $this->assertSame(
            [AnalyticsJournalRecord::TYPE_PAGE_SESSION_UPDATE, ['room' => 'a', 'tab' => 'files'], self::OPENING_KEY, 'change', 1],
            $view($update),
        );
        $this->assertSame([AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE, $first['key']], [$close['t'], $close['key']]);
        $this->assertSame([AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN, ['room' => 'a'], self::OPENING_KEY, 'repeat', 0], $view($second));
        $this->assertCount(3, array_unique([self::OPENING_KEY, $first['key'], $second['key']]));
    }

    /**
     * @param array<string, mixed> $fields Fields of the frame beside its page and parameters
     */
    #[DataProvider('framesWithoutAUsableOpening')]
    public function testASubscribeWithoutAUsableOpeningIsAnOrdinaryOpening(array $fields): void
    {
        $probe = $this->handshakenProbe();
        $handshake = $probe->outboundBytes();
        $probe->feed($this->subscribeFrame($fields));

        [, $opening] = $this->records();
        $this->assertSame(
            [AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN, $opening['key'], 'open', 0],
            [$opening['t'], $opening['pageOpeningKey'], $opening['pageViewKind'], $opening['viewNo']],
        );
        $this->assertSame($handshake, $probe->outboundBytes());
    }

    /**
     * The page is asked for in the same words whatever the pair says, and whether or not analytics runs.
     *
     * @param bool $analytics Whether the process collects analytics
     */
    #[TestWith([true], 'analytics on')]
    #[TestWith([false], 'analytics off')]
    public function testTheOpeningPairStaysOutOfTheSubscribeSignal(bool $analytics): void
    {
        if (!$analytics) {
            Hilos::$ac = null;
        }
        $probe = $this->handshakenProbe();
        self::assertSame(SignalTypeConstants::HANDSHAKE, Hilos::$sr->getNextQueuedSignal()?->signalType->getType());
        $probe->feed($this->subscribeFrame(['pageOpeningKey' => self::OPENING_KEY, 'pageViewKind' => 'repeat']));

        $subscribe = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($subscribe);
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $subscribe->signalType->getType());
        self::assertSame('main', $subscribe->signalName->getName());
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $subscribe->data);
        self::assertSame([
            'acceptKey' => $probe->acceptKey,
            'page' => 'main',
            'params' => ['room' => 'a'],
            'deliveryId' => $probe->acceptKey . ':1',
        ], $subscribe->data->toArray());
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    /** Finite numeric types and numeric-looking text reach the usual action queue and journal. */
    public function testRepresentableActionDataIsQueuedAndRecorded(): void
    {
        $probe = $this->handshakenProbe();
        $this->records();
        $probe->feed($this->textFrame(
            '{"type":"action","action":"probe_action","requestId":"req-2","data":{"items":[1,-1.0,1.25,"1e400"]}}',
        ));

        $action = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($action);
        self::assertSame(SignalTypeConstants::ACTION, $action->signalType->getType());
        self::assertSame('probe_action', $action->signalName->getName());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $action->data);
        self::assertSame($probe->acceptKey, $action->data->acceptKey);
        self::assertSame('req-2', $action->data->requestId);
        self::assertSame(['items' => [1, -1.0, 1.25, '1e400']], $action->data->data);
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
        self::assertSame([AnalyticsJournalRecord::TYPE_USER_ACTION], array_column($this->records(), AnalyticsJournalRecord::KEY_TYPE));
    }

    /**
     * @param string $action Action with its own limit
     * @param int $messageBytes Complete fragmented message size
     */
    #[DataProvider('actionsAtCustomLimits')]
    public function testFragmentedActionUsesItsCustomByteLimit(string $action, int $messageBytes): void
    {
        $probe = $this->actionLimitProbe();
        $payload = $this->actionPayload($action, $messageBytes);
        $probe->feed("\x01\x30" . substr($payload, 0, 48));
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
        $continuation = substr($payload, 48);
        $probe->feed("\x80" . chr(strlen($continuation)) . $continuation);

        $queued = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($queued);
        self::assertSame(SignalTypeConstants::ACTION, $queued->signalType->getType());
        self::assertSame($action, $queued->signalName->getName());
        self::assertSame([$action], $probe->validatedActions);
        self::assertSame([AnalyticsJournalRecord::TYPE_USER_ACTION], array_column($this->records(), AnalyticsJournalRecord::KEY_TYPE));
    }

    /**
     * @param string $action Action whose byte limit is exceeded
     * @param int $messageBytes Complete text message size
     * @param ?string $requestId Optional client correlation
     */
    #[DataProvider('oversizedActions')]
    public function testActionSizeRefusalIsPrivateAndLeavesTheConnectionOpen(string $action, int $messageBytes, ?string $requestId): void
    {
        $probe = $this->actionLimitProbe();
        $probe->feed($this->textFrame($this->actionPayload($action, $messageBytes, $requestId)));

        $reply = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($reply);
        self::assertSame(SignalTypeConstants::WS_USER, $reply->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
        self::assertSame($probe->acceptKey, $reply->data->targetAcceptKey);
        self::assertSame([], $probe->validatedActions);
        Hilos::$ac->flush();
        self::assertFalse(Hilos::$sr->hasQueuedSignals());

        $daemon = $this->getMockBuilder(DaemonManager::class)
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon'])
            ->disableOriginalConstructor()
            ->getMock();
        $frame = $daemon->prepareSignalFrame($reply);
        self::assertNotNull($frame);
        $expected = [
            'type' => SignalConstants::ACTION_ERROR,
            'data' => [
                'action' => $action,
                'reason' => 'The action is too large to accept.',
                ...($requestId !== null ? ['requestId' => $requestId] : []),
                'errorCode' => 'message_too_large',
            ],
            'outcome' => 'fail',
            ...($requestId !== null ? ['requestId' => $requestId] : []),
        ];
        self::assertSame($expected, json_decode($frame->json, true, flags: JSON_THROW_ON_ERROR));

        $probe->feed($this->textFrame($this->actionPayload('probe_action', 80)));
        $accepted = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($accepted);
        self::assertSame(SignalTypeConstants::ACTION, $accepted->signalType->getType());
        self::assertSame('probe_action', $accepted->signalName->getName());
        self::assertSame(['probe_action'], $probe->validatedActions);
        self::assertSame([AnalyticsJournalRecord::TYPE_USER_ACTION], array_column($this->records(), AnalyticsJournalRecord::KEY_TYPE));
    }

    /** @param string $header Data frame header that exceeds its opcode's byte limit */
    #[DataProvider('headersAboveCeilings')]
    public function testFrameHeaderMustFitTheCeilingForItsOpcode(string $header): void
    {
        $probe = $this->actionLimitProbe();
        $handshake = $probe->outboundBytes();
        $probe->feed($header);

        self::assertSame($handshake . "\x88\x02\x03\xf1", $probe->outboundBytes());
        self::assertSame('', $probe->inputBytes());
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    /** @return ActionMessageLimitTestClient Handshaken probe with an empty analytics journal */
    private function actionLimitProbe(): ActionMessageLimitTestClient
    {
        $probe = ActionMessageLimitTestClient::createSocketless();
        $this->handshakenProbe($probe);
        array_push($probe->acceptedActions, 'large_action', 'largest_action');
        $this->records();

        return $probe;
    }

    /**
     * @param string $action Accepted action name
     * @param int $messageBytes Complete text message size including JSON whitespace
     * @param ?string $requestId Optional client correlation
     * @return string Action message padded to the given byte boundary
     */
    private function actionPayload(string $action, int $messageBytes, ?string $requestId = null): string
    {
        return str_pad(json_encode([
            SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::ACTION,
            SignalPayloadConstants::FIELD_ACTION => $action,
            SignalPayloadConstants::FIELD_DATA => 'é',
            ...($requestId !== null ? [SignalPayloadConstants::FIELD_REQUEST_ID => $requestId] : []),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $messageBytes);
    }

    /**
     * @param ?WebSocketClientTestProbe $probe Optional probe with custom limits
     * @return WebSocketClientTestProbe Handshaken connection accepting the probe action
     * @throws InvalidStateException When the socketless probe cannot be created
     * @throws SocketException When the handshake bytes are invalid
     * @throws AgentUnknownActionException When a frame names an unaccepted action
     * @throws UnsupportedOperationException When a frame reaches an unsupported signal branch
     */
    private function handshakenProbe(?WebSocketClientTestProbe $probe = null): WebSocketClientTestProbe
    {
        $probe ??= WebSocketClientTestProbe::createSocketless();
        $probe->acceptedActions = ['probe_action'];
        $key = base64_encode('0123456789abcdef');
        $probe->feed(
            "GET /ws HTTP/1.1\r\n"
            . "Host: localhost:8092\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n",
        );
        $this->assertTrue($probe->handshakeDone());

        return $probe;
    }

    /**
     * @param string $payload JSON payload small enough for the short frame length
     * @return string Final, unmasked text frame for the socketless parser
     */
    private function textFrame(string $payload): string
    {
        $this->assertLessThanOrEqual(self::MAX_SHORT_PAYLOAD_BYTES, strlen($payload));

        return chr(self::FINAL_TEXT_FRAME) . chr(strlen($payload)) . $payload;
    }

    /**
     * @param array<string, mixed> $fields Fields of the frame beside its page and parameters
     * @return string Frame subscribing to the main page in room a
     */
    private function subscribeFrame(array $fields): string
    {
        return WebSocketClientTestProbe::browserTextFrame(json_encode([
            SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::PAGE_SUBSCRIBE,
            SignalPayloadConstants::FIELD_PAGE => 'main',
            SignalPayloadConstants::FIELD_PARAMS => ['room' => 'a'],
            ...$fields,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<string, mixed>> Journal records, excluding queued browser signals
     */
    private function records(): array
    {
        Hilos::$ac->flush();
        $records = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== HilosSignalConstants::ANALYTICS_JOURNAL_APPEND) {
                continue;
            }
            $this->assertInstanceOf(AgentSignalData::class, $signal->data);
            $batch = $signal->data->data;
            $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
            foreach ($batch->lines as $line) {
                $record = json_decode($line, true);
                $this->assertIsArray($record);
                $records[] = $record;
            }
        }

        return $records;
    }
}

/** Socketless project client with distinct limits for the default action and two opt-ins. */
final class ActionMessageLimitTestClient extends WebSocketClientTestProbe
{
    protected const int MAX_INBOUND_MESSAGE_BYTES = 80;
    protected const array INBOUND_ACTION_MESSAGE_BYTES = ['large_action' => 96, 'largest_action' => 100];

    /** @var list<string> Actions that reached the project data validator */
    public array $validatedActions = [];

    /**
     * @param string $actionName Action name accepted by the project
     * @param mixed $actionData Decoded action data
     */
    protected function validateInboundActionData(string $actionName, mixed $actionData): void
    {
        $this->validatedActions[] = $actionName;
    }
}
