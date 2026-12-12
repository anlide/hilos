<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\Exception\Base\MessageTooLongException;
use Hilos\Socket\JsonFrameCursor;
use Hilos\Socket\SocketException;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Byte framing shared by command, peer and both worker links (HIL-1527). */
final class AbstractSocketJsonFramingTest extends TestCase
{
    /**
     * @param string $input Incoming bytes
     * @param ?string $message Expected framed bytes, without the delimiter
     * @param string $tail Exact bytes left for the next call
     */
    #[DataProvider('framingCases')]
    public function testExtractsExactBytesAndPreservesTheTail(string $input, ?string $message, string $tail): void
    {
        $socket = new AbstractSocketJsonFramingTestProbe();
        $buffer = $input;

        $this->assertSame($message, $socket->extract($buffer));
        $this->assertSame($tail, $buffer);
        $this->assertFalse($socket->markedForClose);
    }

    /**
     * @return iterable<string, array{string, ?string, string}> Independent wire fixtures and expected frames
     */
    public static function framingCases(): iterable
    {
        yield 'empty' => ['', null, ''];
        yield 'ordinary-span' => ['ordinary bytes', null, 'ordinary bytes'];
        yield 'empty-object' => ["{}\nnext", '{}', 'next'];
        yield 'empty-array' => ["[]\n", '[]', ''];
        yield 'prefix' => [" \t\r\n{}\nnext", '{}', 'next'];
        $nested = '{"a":[{},[1,{"b":[]}]],"c":true}';
        yield 'nested-arrays-and-objects' => [$nested . "\n[]\n", $nested, "[]\n"];
        $strings = <<<'JSON'
{"brackets":"{}[]","quote":"a\"b","slash":"a\/b","backslash":"a\\b","newline":"\n","tab":"\t","unicode":"\u0001"}
JSON;
        yield 'structural-bytes-and-escaped-ordinary-bytes' => [$strings . "\ntail", $strings, 'tail'];
        $backslashes = <<<'JSON'
["\\","\\\\","\"","\\\"","\\\\\""]
JSON;
        yield 'odd-and-even-backslashes' => [$backslashes . "\n", $backslashes, ''];
        yield 'raw-newline-in-string-is-not-validation' => ["[\"a\nb\"]\n", "[\"a\nb\"]", ''];
        yield 'mismatched-bracket-is-not-validation' => ["[}\n", '[}', ''];
        yield 'escaped-ordinary-byte-outside-string' => ["\\x{}\ntail", '{}', 'tail'];
        yield 'escaped-opening-bracket-outside-string' => ["\\{}\n", null, "\\{}\n"];
        foreach (['{}', '{} ', "{}\r\n", "{}{}\n", '{"a":[]', '["unterminated', '["escape' . '\\'] as $input) {
            yield 'incomplete-' . bin2hex($input) => [$input, null, $input];
        }
    }

    /** Every two-part split waits for the delimiter and leaves the exact following bytes. */
    public function testEverySplitThroughEscapingWaitsForTheRestOfTheFrame(): void
    {
        $message = <<<'JSON'
{"a":["\n","\t","\u0001","\\","\\\"","{}[]","\/"],"b":{"c":1}}
JSON;
        $wire = $message . "\n";
        for ($split = 0; $split < strlen($wire); $split++) {
            $socket = new AbstractSocketJsonFramingTestProbe();
            $buffer = substr($wire, 0, $split);
            $this->assertNull($socket->extract($buffer), 'Split ' . $split);
            $this->assertSame(substr($wire, 0, $split), $buffer);
            $buffer .= substr($wire, $split) . 'next';
            $this->assertSame($message, $socket->extract($buffer));
            $this->assertSame('next', $buffer);
            $this->assertFalse($socket->markedForClose);
        }
    }

    public function testSplitTypeReservesEachOriginalRangeAndTheAssembledToken(): void
    {
        $type = PeerProtectedModeNodeReportDTO::MESSAGE_TYPE;
        $split = intdiv(strlen($type), 2);
        $first = '{"type":"' . substr($type, 0, $split);
        $last = substr($type, $split) . '"}' . "\n";
        $maxUnreadBytes = strlen($first) + strlen($last);
        $prefixBytes = $split + 1;
        $suffixBytes = strlen($type) - $split + 1;
        $width = $prefixBytes + $suffixBytes;
        $budget = new RtWorkBudget();
        $operations = [];
        $cursor = new JsonFrameCursor(
            member: PeerDTO::TYPE,
            value: $type,
            reserveMarkedScan: static function (int $bytes) use (&$budget): ?int {
                return $budget->take($bytes);
            },
            refundMarkedScan: static function (int $bytes) use (&$budget): void {
                $budget->refundUnusedBytes($bytes);
            },
            reserveFromStart: true,
            reserveMarkedOperation: static function (int $bytes) use (&$budget, &$operations): ?int {
                $granted = $budget->takeExact($bytes);
                if ($granted !== null) {
                    $operations[] = $granted;
                }
                return $granted;
            },
        );
        self::assertFalse($cursor->complete($first, strlen($last), $maxUnreadBytes));
        self::assertSame([0, strlen($first)], $cursor->retainMarkedPrefix($first));
        self::assertSame([strlen(PeerDTO::TYPE)], $operations);
        $operations = [];

        $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, $suffixBytes + $prefixBytes - 1);
        self::assertFalse($cursor->complete($last, strlen($first), $maxUnreadBytes));
        self::assertTrue($cursor->scanDeferred);
        self::assertSame($suffixBytes, $budget->usedBytes());
        self::assertSame([], $operations);

        $charges = [$prefixBytes, $suffixBytes, $width, $width, strlen($type)];
        foreach ($charges as $index => $cost) {
            $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, $cost);
            self::assertFalse($cursor->complete($last, strlen($first), $maxUnreadBytes));
            self::assertTrue($cursor->scanDeferred);
            self::assertSame(1, $budget->usedSteps());
            self::assertSame($cost, $budget->usedBytes());
            self::assertSame(array_slice($charges, 0, $index + 1), $operations);
        }
        self::assertSame($type, $cursor->markedType());
        $budget = new RtWorkBudget();
        self::assertTrue($cursor->complete($last, strlen($first), $maxUnreadBytes));
        self::assertSame([0, strlen($last) - 1], $cursor->completedRange());
    }

    /** Messages are consumed in order; repeated reads leave an incomplete tail untouched. */
    public function testSeveralMessagesLeaveAnIncompleteTail(): void
    {
        $socket = new AbstractSocketJsonFramingTestProbe();
        $buffer = "{}\n[1,{\"a\":[]}]\n{\"tail\":\"\\";

        $this->assertSame('{}', $socket->extract($buffer));
        $this->assertSame('[1,{"a":[]}]', $socket->extract($buffer));
        $this->assertSame('{"tail":"\\', $buffer);
        $this->assertNull($socket->extract($buffer));
        $this->assertNull($socket->extract($buffer));
        $this->assertSame('{"tail":"\\', $buffer);
    }

    /**
     * @param string $open Opening structural byte
     * @param string $close Closing structural byte
     */
    #[DataProvider('bracketKinds')]
    public function testDepthLimitAcceptsItsBoundaryAndIgnoresBracketsInStrings(string $open, string $close): void
    {
        $socket = new AbstractSocketJsonFramingTestProbe();
        $message = str_repeat($open, SocketConstants::MAX_JSON_DEPTH)
            . '"' . str_repeat('{}[]', SocketConstants::MAX_JSON_DEPTH) . '"'
            . str_repeat($close, SocketConstants::MAX_JSON_DEPTH);
        $buffer = $message . "\ntail";

        $this->assertSame($message, $socket->extract($buffer));
        $this->assertSame('tail', $buffer);
        $this->assertFalse($socket->markedForClose);
    }

    /** A 98-level action fits the framer on either transport after both envelope levels are added. */
    public function testBrowserActionAtDepthBoundaryFitsWorkerAndPeerEnvelopes(): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = 'depth-client';
        $client->acceptedActions = ['test_action'];
        $data = ['leaf' => '{}[]'];
        for ($level = 2; $level < 98; ++$level) {
            $data = $level % 2 === 0 ? [$data] : ['child' => $data];
        }
        $previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        try {
            $client->acceptJson(json_encode([
                SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::ACTION,
                SignalPayloadConstants::FIELD_ACTION => 'test_action',
                SignalPayloadConstants::FIELD_REQUEST_ID => 'depth-check',
                SignalPayloadConstants::FIELD_DATA => $data,
            ], JSON_THROW_ON_ERROR));
            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($signal);
            self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        } finally {
            Hilos::$sr = $previousRouter;
        }

        $socket = new AbstractSocketJsonFramingTestProbe();
        $workerBuffer = new DaemonAgentMessageDTO('owner', $signal)->toJson() . "\n";
        $workerJson = $socket->extract($workerBuffer);
        self::assertNotNull($workerJson);
        self::assertSame('', $workerBuffer);
        $worker = WorkerDTO::factoryWorkerDTO($workerJson);
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $worker);

        $peerBuffer = new PeerSignalDTO('socket', 'remote', 'owner', null, $signal)->toJson() . "\n";
        $peerJson = $socket->extract($peerBuffer);
        self::assertNotNull($peerJson);
        self::assertSame('', $peerBuffer);
        $peer = PeerDTO::fromWire($peerJson);
        self::assertInstanceOf(PeerSignalDTO::class, $peer);
        self::assertFalse($socket->markedForClose);

        foreach ([$worker->signal, $peer->signal] as $restored) {
            self::assertSame(SignalTypeConstants::ACTION, $restored->signalType->getType());
            self::assertInstanceOf(WebSocketActionSignalDTO::class, $restored->data);
            self::assertSame('test_action', $restored->data->action);
            self::assertSame($client->acceptKey, $restored->data->acceptKey);
            self::assertSame('depth-check', $restored->data->requestId);
            self::assertSame($data, $restored->data->data);
        }
    }

    /**
     * @param string $open Opening structural byte
     * @param string $close Closing structural byte
     */
    #[DataProvider('bracketKinds')]
    public function testDepthOverflowMarksForCloseWithoutChangingTheBuffer(string $open, string $close): void
    {
        $socket = new AbstractSocketJsonFramingTestProbe();
        $input = str_repeat($open, SocketConstants::MAX_JSON_DEPTH + 1)
            . str_repeat($close, SocketConstants::MAX_JSON_DEPTH + 1) . "\n";
        $buffer = $input;

        try {
            $socket->extract($buffer);
            $this->fail('Nesting beyond the depth limit must raise');
        } catch (MessageTooLongException) {
            $this->assertTrue($socket->markedForClose);
            $this->assertSame($input, $buffer);
        }
    }

    public function testFrameByteCeilingFromEnvAcceptsExactLimitAndRefusesOneByteAbove(): void
    {
        $previousEnv = Hilos::$env;
        try {
            putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=16');
            Hilos::$env = new EnvAccessor();

            $socket = new AbstractSocketJsonFramingTestProbe();
            $exactPayload = '{"a":"1234567"}';
            $exactBuffer = $exactPayload . "\n";
            $this->assertSame(16, strlen($exactBuffer));
            $this->assertSame($exactPayload, $socket->extract($exactBuffer));
            $this->assertSame('', $exactBuffer);
            $this->assertFalse($socket->markedForClose);

            // Raising env afterward does not change the limit cached on this socket.
            putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=100');
            Hilos::$env = new EnvAccessor();

            $overInput = '{"a":"12345678"}' . "\n";
            $this->assertSame(17, strlen($overInput));
            $overBuffer = $overInput;
            try {
                $socket->extract($overBuffer);
                $this->fail('Frame exceeding SOCKET_JSON_FRAME_MAX_BYTES must raise');
            } catch (MessageTooLongException) {
                $this->assertTrue($socket->markedForClose);
                $this->assertSame($overInput, $overBuffer);
            }
        } finally {
            Hilos::$env = $previousEnv;
        }
    }

    public function testFirstFrameOnNewSocketUsesTheStartupByteCeilingAfterReload(): void
    {
        $previousEnv = Hilos::$env;
        $envFile = tempnam(sys_get_temp_dir(), 'hilos-json-ceiling-');
        self::assertIsString($envFile);
        $key = EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES;
        $cluster = EnvConstants::CLUSTER_ENABLED;
        $newLimit = SocketConstants::MAX_AGENT_SIGNAL_BYTES;
        $startupLimit = $newLimit + 1;

        try {
            file_put_contents($envFile, "{$key->name}={$startupLimit}\n{$cluster->name}=false\n");
            Hilos::$env = new EnvAccessor();
            Hilos::$env->load($envFile);
            Hilos::$env->prepareNodeMemoryCeilings();

            file_put_contents($envFile, "{$key->name}={$newLimit}\n{$cluster->name}=false\n");
            Hilos::$env->reload();
            self::assertSame($newLimit, Hilos::$env[$key]->int());

            $socket = new AbstractSocketJsonFramingTestProbe();
            $padding = $startupLimit - strlen('{"a":""}' . "\n");
            $payload = '{"a":"' . str_repeat('a', $padding) . '"}';
            $buffer = $payload . "\n";

            self::assertSame($payload, $socket->extract($buffer));
            self::assertSame('', $buffer);
            self::assertFalse($socket->markedForClose);
        } finally {
            Hilos::$env = $previousEnv;
            unlink($envFile);
        }
    }

    /**
     * @return iterable<string, array{string, string}> Object and array delimiters
     */
    public static function bracketKinds(): iterable
    {
        yield 'objects' => ['{', '}'];
        yield 'arrays' => ['[', ']'];
    }
}

/** Exposes only the inherited framer, without opening a socket or changing its limits. */
final class AbstractSocketJsonFramingTestProbe extends AbstractSocket
{
    public bool $markedForClose = false;

    /**
     * @param string $buffer Bytes remaining after extraction
     * @return ?string Complete JSON bytes or null while incomplete
     * @throws SocketException When the inherited size or depth guard refuses the input
     */
    public function extract(string &$buffer): ?string
    {
        return $this->extractCompleteJsonMessage($buffer);
    }

    /** Record the inherited guard's close request. */
    public function markShouldClose(): void
    {
        $this->markedForClose = true;
    }
}
