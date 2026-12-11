<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\StandGateway;

use Hilos\API\Router\HttpRouter;
use Hilos\StandGateway\Behavior;
use Hilos\StandGateway\ExternalModelRoutes;
use Hilos\StandGateway\GatewayRoutes;
use Hilos\StandGateway\StandGatewayHttpClient;
use Hilos\StandGateway\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Socket;

/**
 * The external model resident's three entrances and its test half, over its real HTTP parser and
 * socket pairs, without another process. What the product's clients make of these envelopes belongs
 * to the e2e scenarios; this fixture pins the envelopes, the refusals and the observations themselves.
 */
final class ExternalModelRoutesTest extends TestCase
{
    private const string OPENAI = '/external-model/openai/v1/chat/completions';
    private const string COMPATIBLE = '/external-model/compatible/v1/chat/completions';
    private const string CLAUDE = '/external-model/claude/v1/messages';

    private const string ANSWER = '/external-model/test/answer';
    private const string ERROR = '/external-model/test/error';
    private const string FORGET = '/external-model/test/forget';

    private const string OPENAI_SECRET = 'sk-stand-openai-secret';
    private const string CLAUDE_SECRET = 'sk-stand-claude-secret';

    /** @var list<Socket> Sockets closed after each case */
    private array $sockets = [];

    /** Loads the resident through the same source files its server uses. */
    public static function setUpBeforeClass(): void
    {
        foreach (['InvalidBehaviorException', 'Behavior', 'Store', 'GatewayResident', 'StandGatewayHttpClient', 'StandGatewayTlsServer',
            'GatewayRoutes', 'InvalidExternalModelAnswerException', 'ExternalModelRoutes'] as $class) {
            require_once dirname(__DIR__, 3) . '/docker/stand-gateway/src/' . $class . '.php';
        }
    }

    /** Isolates the resident's arrangements. */
    protected function setUp(): void
    {
        Store::reset();
    }

    /** Drops connections and arrangements even after a failure. */
    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Store::reset();
    }

    /** @return iterable<string, array{array<string, int>, ?array<string, int>, ?array<string, int>}> Counts, Chat usage, Messages usage */
    public static function dictatedCounts(): iterable
    {
        yield 'both counts' => [
            ['inputTokens' => 12, 'outputTokens' => 5],
            ['prompt_tokens' => 12, 'completion_tokens' => 5, 'total_tokens' => 17],
            ['input_tokens' => 12, 'output_tokens' => 5],
        ];
        yield 'zero counts' => [
            ['inputTokens' => 0, 'outputTokens' => 0],
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            ['input_tokens' => 0, 'output_tokens' => 0],
        ];
        yield 'no counts' => [[], null, null];
        yield 'output count only' => [['outputTokens' => 7], ['completion_tokens' => 7], ['output_tokens' => 7]];
        yield 'input count only' => [['inputTokens' => 3], ['prompt_tokens' => 3], ['input_tokens' => 3]];
    }

    /**
     * @param array<string, int> $counts Counts dictated with the answer
     * @param ?array<string, int> $chatUsage Usage the Chat Completions envelope carries, null when it carries none
     * @param ?array<string, int> $messagesUsage Usage the Messages envelope carries, null when it carries none
     */
    #[DataProvider('dictatedCounts')]
    public function testAnswerEnvelopesCarryOnlyTheDictatedCounts(array $counts, ?array $chatUsage, ?array $messagesUsage): void
    {
        $this->dictate(['key' => 'owned', 'response' => 'chat text'] + $counts);
        $completion = $this->call(self::OPENAI, $this->chatBody('owned'));
        $this->assertMatchesRegularExpression('/^chatcmpl-stand-[0-9a-f]{16}$/', $completion['id']);
        $this->assertIsInt($completion['created']);
        unset($completion['id'], $completion['created']);
        $expected = [
            'object' => 'chat.completion',
            'model' => 'gpt-stand',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'chat text'], 'finish_reason' => 'stop']],
        ];
        $this->assertSame($chatUsage === null ? $expected : $expected + ['usage' => $chatUsage], $completion);

        $this->dictate(['key' => 'owned', 'response' => 'claude text'] + $counts);
        $message = $this->call(self::CLAUDE, $this->messagesBody('owned'));
        $this->assertMatchesRegularExpression('/^msg_stand_[0-9a-f]{16}$/', $message['id']);
        unset($message['id']);
        $expected = [
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-stand',
            'content' => [['type' => 'text', 'text' => 'claude text']],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'stop_details' => null,
        ];
        $this->assertSame($messagesUsage === null ? $expected : $expected + ['usage' => $messagesUsage], $message);
    }

    public function testStopReasonIsCarriedAndARefusalHasItsDetails(): void
    {
        $this->dictate(['key' => 'owned', 'response' => '', 'stopReason' => 'length']);
        $completion = $this->call(self::COMPATIBLE, $this->chatBody('owned'));
        $this->assertSame('length', $completion['choices'][0]['finish_reason']);
        $this->assertSame('', $completion['choices'][0]['message']['content']);

        $this->dictate(['key' => 'owned', 'response' => 'cut short', 'stopReason' => 'max_tokens']);
        $message = $this->call(self::CLAUDE, $this->messagesBody('owned'));
        $this->assertSame('max_tokens', $message['stop_reason']);
        $this->assertNull($message['stop_details']);

        $this->dictate(['key' => 'owned', 'response' => 'declined', 'stopReason' => 'refusal']);
        $message = $this->call(self::CLAUDE, $this->messagesBody('owned'));
        $this->assertSame('refusal', $message['stop_reason']);
        $this->assertSame(['type' => 'refusal', 'category' => null, 'explanation' => null], $message['stop_details']);
    }

    /** @return iterable<string, array{int, array<string, mixed>, array<string, mixed>}> Status, Chat error, Messages error */
    public static function dictatedErrors(): iterable
    {
        yield '401' => [
            401,
            ['message' => 'Dictated by the stand', 'type' => 'invalid_request_error', 'param' => null, 'code' => 'invalid_api_key'],
            ['type' => 'authentication_error', 'message' => 'Dictated by the stand'],
        ];
        yield '429' => [
            429,
            ['message' => 'Dictated by the stand', 'type' => 'requests', 'param' => null, 'code' => 'rate_limit_exceeded'],
            ['type' => 'rate_limit_error', 'message' => 'Dictated by the stand'],
        ];
        yield '500' => [
            500,
            ['message' => 'Dictated by the stand', 'type' => 'server_error', 'param' => null, 'code' => null],
            ['type' => 'api_error', 'message' => 'Dictated by the stand'],
        ];
        yield '529' => [
            529,
            ['message' => 'Dictated by the stand', 'type' => 'server_error', 'param' => null, 'code' => null],
            ['type' => 'overloaded_error', 'message' => 'Dictated by the stand'],
        ];
        yield '422' => [
            422,
            ['message' => 'Dictated by the stand', 'type' => 'invalid_request_error', 'param' => null, 'code' => null],
            ['type' => 'invalid_request_error', 'message' => 'Dictated by the stand'],
        ];
    }

    /**
     * @param int $status Dictated status
     * @param array<string, mixed> $chatError Error the Chat Completions envelope carries
     * @param array<string, mixed> $messagesError Error the Messages envelope carries
     */
    #[DataProvider('dictatedErrors')]
    public function testDictatedErrorLeavesInTheEnvelopeOfEachProtocol(int $status, array $chatError, array $messagesError): void
    {
        $this->assertSame(['ok' => true], $this->request('POST', self::ERROR, ['key' => 'owned', 'status' => $status]));
        $this->assertSame(['error' => $chatError], $this->call(self::OPENAI, $this->chatBody('owned'), status: $status));

        $this->request('POST', self::ERROR, ['key' => 'owned', 'status' => $status]);
        $this->assertSame(['type' => 'error', 'error' => $messagesError], $this->call(self::CLAUDE, $this->messagesBody('owned'), status: $status));
    }

    public function testRefusedCallsSpendNoDictation(): void
    {
        $this->dictate(['key' => 'owned', 'response' => 'kept for chat']);
        $this->dictate(['key' => 'owned', 'response' => 'kept for claude']);

        $this->assertSame(
            ['type' => 'invalid_request_error', 'param' => null, 'code' => 'invalid_api_key'],
            array_diff_key($this->call(self::OPENAI, $this->chatBody('owned'), [], 401)['error'], ['message' => true]),
        );
        $this->call(self::OPENAI, $this->chatBody('owned'), ['Authorization' => 'Basic abc'], 401);
        $this->assertSame(
            ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'x-api-key header is required']],
            $this->call(self::CLAUDE, $this->messagesBody('owned'), ['anthropic-version' => '2023-06-01'], 401),
        );
        $this->assertSame(
            'invalid_request_error',
            $this->call(self::CLAUDE, $this->messagesBody('owned'), ['x-api-key' => self::CLAUDE_SECRET], 400)['error']['type'],
        );

        $noModel = $this->chatBody('owned');
        unset($noModel['model']);
        $this->assertSame('model', $this->call(self::OPENAI, $noModel, status: 400)['error']['param']);
        $this->assertSame('messages', $this->call(self::OPENAI, ['model' => 'gpt-stand', 'messages' => []], status: 400)['error']['param']);
        $this->assertSame('stream', $this->call(self::COMPATIBLE, $this->chatBody('owned') + ['stream' => true], status: 400)['error']['param']);

        $noMaxTokens = $this->messagesBody('owned');
        unset($noMaxTokens['max_tokens']);
        $this->assertSame('invalid_request_error', $this->call(self::CLAUDE, $noMaxTokens, status: 400)['error']['type']);
        $this->call(self::CLAUDE, ['max_tokens' => 0] + $this->messagesBody('owned'), status: 400);
        $noModel = $this->messagesBody('owned');
        unset($noModel['model']);
        $this->call(self::CLAUDE, $noModel, status: 400);
        $this->call(self::CLAUDE, $this->messagesBody('owned') + ['stream' => true], status: 400);

        $streamOff = $this->chatBody('owned') + ['stream' => false];
        $this->assertSame('kept for chat', $this->call(self::OPENAI, $streamOff)['choices'][0]['message']['content']);
        $this->assertSame('kept for claude', $this->call(self::CLAUDE, $this->messagesBody('owned'))['content'][0]['text']);
    }

    public function testErrorAndAnswerOfOneKeyShareOneQueue(): void
    {
        $this->request('POST', self::ERROR, ['key' => 'owned', 'status' => 429]);
        $this->dictate(['key' => 'owned', 'response' => 'after the retry']);

        $this->call(self::OPENAI, $this->chatBody('owned'), status: 429);
        $this->assertSame('after the retry', $this->call(self::OPENAI, $this->chatBody('owned'))['choices'][0]['message']['content']);
        $this->assertSame(
            ['ok' => false, 'error' => 'ANSWER_NOT_DICTATED'],
            $this->call(self::OPENAI, $this->chatBody('owned'), status: 503),
        );
    }

    public function testUndictatedCallIsRefusedWith503(): void
    {
        $this->dictate(['key' => 'owned', 'response' => 'not for this call']);

        $this->assertSame(
            ['ok' => false, 'error' => 'ANSWER_NOT_DICTATED'],
            $this->call(self::CLAUDE, $this->messagesBody('a conversation naming no key'), status: 503),
        );
        $this->assertSame([], $this->request('GET', '/external-model/test/requests?key=owned'));
    }

    public function testDictationAnswersAnyEntranceAndTheObservationNamesIt(): void
    {
        foreach (['first', 'second', 'third'] as $response) {
            $this->dictate(['key' => 'owned', 'response' => $response]);
        }

        $this->assertSame('first', $this->call(self::OPENAI, $this->chatBody('owned'))['choices'][0]['message']['content']);
        $compatible = ['model' => 'local-compatible', 'messages' => [
            ['role' => 'system', 'content' => [['type' => 'text', 'text' => 'Rules of the house']]],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'the key owned sits in a part']]],
        ]];
        $this->assertSame('second', $this->call(self::COMPATIBLE, $compatible)['choices'][0]['message']['content']);
        $claude = ['system' => [['type' => 'text', 'text' => 'owned is named only by the system prompt']]]
            + $this->messagesBody('nothing here');
        $this->assertSame('third', $this->call(self::CLAUDE, $claude)['content'][0]['text']);

        $this->assertSame(
            [
                [1, 'openai', 'chat-completions', 'gpt-stand'],
                [2, 'compatible', 'chat-completions', 'local-compatible'],
                [3, 'claude', 'messages', 'claude-stand'],
            ],
            array_map(
                static fn(array $seen): array => [$seen['ordinal'], $seen['destination'], $seen['protocol'], $seen['model']],
                $this->request('GET', '/external-model/test/requests?key=owned'),
            ),
        );
    }

    public function testCredentialIsObservedAsAFingerprintAndItsValueIsKeptNowhere(): void
    {
        $this->dictate(['key' => 'owned', 'response' => 'chat']);
        $this->dictate(['key' => 'owned', 'response' => 'claude']);
        $this->dictate(['key' => 'owned', 'response' => 'announces the key to the refused call']);

        $this->call(self::OPENAI, $this->chatBody('owned with private words'));
        $this->call(self::CLAUDE, $this->messagesBody('owned with private words'));
        $this->call(self::COMPATIBLE, ['model' => 7] + $this->chatBody('owned with private words'), [], 401);

        $seen = $this->request('GET', '/external-model/test/requests?key=owned');
        $this->assertSame(
            [
                ['ordinal' => 1, 'key' => 'owned', 'destination' => 'openai', 'protocol' => 'chat-completions', 'model' => 'gpt-stand',
                    'credential' => substr(hash('sha256', self::OPENAI_SECRET), 0, 8), 'imageHashes' => []],
                ['ordinal' => 2, 'key' => 'owned', 'destination' => 'claude', 'protocol' => 'messages', 'model' => 'claude-stand',
                    'credential' => substr(hash('sha256', self::CLAUDE_SECRET), 0, 8), 'imageHashes' => []],
                ['ordinal' => 3, 'key' => 'owned', 'destination' => 'compatible', 'protocol' => 'chat-completions', 'model' => null,
                    'credential' => null, 'imageHashes' => []],
            ],
            $seen,
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $seen[0]['credential']);

        $stored = (string)file_get_contents('/tmp/stand-gateway-state.json');
        foreach ([json_encode($seen, JSON_THROW_ON_ERROR), $stored] as $kept) {
            $this->assertStringNotContainsString(self::OPENAI_SECRET, $kept);
            $this->assertStringNotContainsString(self::CLAUDE_SECRET, $kept);
            $this->assertStringNotContainsString('private words', $kept);
        }
    }

    public function testImagesAreHashedFromADataUrlAndFromABase64Block(): void
    {
        $this->dictate(['key' => 'owned', 'response' => 'seen']);
        $this->dictate(['key' => 'owned', 'response' => 'seen']);

        $this->call(self::OPENAI, ['model' => 'gpt-stand', 'messages' => [['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => 'owned'],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode("\x89png-a\x00")]],
            ['type' => 'image_url', 'image_url' => ['url' => 'https://images.example/remote.png']],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode('png-b')]],
        ]]]]);
        $this->call(self::CLAUDE, ['model' => 'claude-stand', 'max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => [
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode('jpeg-c')]],
            ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://images.example/remote.jpg']],
            ['type' => 'text', 'text' => 'owned'],
        ]]]]);

        $this->assertSame(
            [[hash('sha256', "\x89png-a\x00"), hash('sha256', 'png-b')], [hash('sha256', 'jpeg-c')]],
            array_column($this->request('GET', '/external-model/test/requests?key=owned'), 'imageHashes'),
        );
    }

    public function testForgetIsScopedToTheKeyAndToThisResident(): void
    {
        $this->dictate(['key' => 'owned', 'response' => 'spent']);
        $this->call(self::OPENAI, $this->chatBody('owned'));
        $this->request('POST', self::ERROR, ['key' => 'owned', 'status' => 500]);
        $this->dictate(['key' => 'foreign', 'response' => 'kept']);
        foreach ([self::OPENAI, self::COMPATIBLE, self::CLAUDE] as $path) {
            Store::pushBehavior($path, 'owned', Behavior::fromFields(['status' => 502]));
            Store::pushRelease($path, 'owned');
        }
        Store::pushBehavior(self::CLAUDE, 'foreign', Behavior::fromFields(['status' => 501]));
        Store::pushAnswer('owned', 'local model answer');
        Store::observeModelRequest('owned', []);
        Store::pushBehavior('/model/api/generate', 'owned', Behavior::fromFields(['status' => 503]));

        $this->assertSame(['ok' => true], $this->request('POST', self::FORGET, ['key' => 'owned']));
        $this->assertSame(['ok' => true], $this->request('POST', self::FORGET, ['key' => 'owned']));

        $this->assertSame([], $this->request('GET', '/external-model/test/requests?key=owned'));
        $this->assertNull(Store::takeExternalAnswer('owned'));
        foreach ([self::OPENAI, self::COMPATIBLE, self::CLAUDE] as $path) {
            $this->assertNull(Store::takeBehavior($path, 'owned'));
            $this->assertFalse(Store::takeRelease($path, 'owned'));
        }
        $this->assertSame(['kind' => 'answer', 'response' => 'kept'], Store::takeExternalAnswer('foreign'));
        $this->assertSame(501, Store::takeBehavior(self::CLAUDE, 'foreign')?->status);
        $this->assertSame('local model answer', Store::takeAnswer('owned'));
        $this->assertCount(1, Store::modelRequests('owned'));
        $this->assertSame(503, Store::takeBehavior('/model/api/generate', 'owned')?->status);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> Route, body, refusal code */
    public static function refusedDictations(): iterable
    {
        yield 'answer: unknown field before a missing key' => [self::ANSWER, ['response' => 'r', 'text' => 'r'], 'FIELD_UNKNOWN'];
        yield 'answer: missing key before a missing response' => [self::ANSWER, ['inputTokens' => 1], 'KEY_REQUIRED'];
        yield 'answer: empty key' => [self::ANSWER, ['key' => '', 'response' => 'r'], 'KEY_REQUIRED'];
        yield 'answer: integer key' => [self::ANSWER, ['key' => 7, 'response' => 'r'], 'KEY_REQUIRED'];
        yield 'answer: missing response before a bad count' => [self::ANSWER, ['key' => 'k', 'inputTokens' => -1], 'RESPONSE_REQUIRED'];
        yield 'answer: response not a string' => [self::ANSWER, ['key' => 'k', 'response' => 5], 'RESPONSE_REQUIRED'];
        yield 'answer: negative count before a bad stop reason' => [
            self::ANSWER,
            ['key' => 'k', 'response' => 'r', 'inputTokens' => -1, 'stopReason' => ''],
            'COUNT_INVALID',
        ];
        yield 'answer: count as a string' => [self::ANSWER, ['key' => 'k', 'response' => 'r', 'outputTokens' => '5'], 'COUNT_INVALID'];
        yield 'answer: fractional count' => [self::ANSWER, ['key' => 'k', 'response' => 'r', 'outputTokens' => 1.5], 'COUNT_INVALID'];
        yield 'answer: null count' => [self::ANSWER, ['key' => 'k', 'response' => 'r', 'inputTokens' => null], 'COUNT_INVALID'];
        yield 'answer: empty stop reason' => [self::ANSWER, ['key' => 'k', 'response' => 'r', 'stopReason' => ''], 'STOP_REASON_INVALID'];
        yield 'answer: stop reason not a string' => [self::ANSWER, ['key' => 'k', 'response' => 'r', 'stopReason' => 1], 'STOP_REASON_INVALID'];
        yield 'error: unknown field before a missing key' => [self::ERROR, ['status' => 500, 'response' => 'r'], 'FIELD_UNKNOWN'];
        yield 'error: missing key before a missing status' => [self::ERROR, [], 'KEY_REQUIRED'];
        yield 'error: missing status' => [self::ERROR, ['key' => 'k'], 'STATUS_OUT_OF_RANGE'];
        yield 'error: success status' => [self::ERROR, ['key' => 'k', 'status' => 399], 'STATUS_OUT_OF_RANGE'];
        yield 'error: status past 599' => [self::ERROR, ['key' => 'k', 'status' => 600], 'STATUS_OUT_OF_RANGE'];
        yield 'error: status as a string' => [self::ERROR, ['key' => 'k', 'status' => '500'], 'STATUS_OUT_OF_RANGE'];
        yield 'forget: unknown field' => [self::FORGET, ['key' => 'k', 'other' => 'field'], 'FIELD_UNKNOWN'];
        yield 'forget: missing key' => [self::FORGET, [], 'KEY_REQUIRED'];
        yield 'forget: key not a string' => [self::FORGET, ['key' => ['k']], 'KEY_REQUIRED'];
    }

    /**
     * @param string $path Test route
     * @param array<string, mixed> $body Dictation with a mistake
     * @param string $error Refusal code the route answers with
     */
    #[DataProvider('refusedDictations')]
    public function testMistakenDictationIsRefusedWithItsCodeAndQueuesNothing(string $path, array $body, string $error): void
    {
        $this->assertSame(['ok' => false, 'error' => $error], $this->request('POST', $path, $body, status: 400));
        $this->assertNull(Store::takeExternalAnswer('k'));
    }

    public function testObservationRequiresOneKnownKey(): void
    {
        $this->assertSame(['ok' => false, 'error' => 'KEY_REQUIRED'], $this->request('GET', '/external-model/test/requests', status: 400));
        $this->assertSame(['ok' => false, 'error' => 'KEY_REQUIRED'], $this->request('GET', '/external-model/test/requests?key=', status: 400));
        $this->assertSame(
            ['ok' => false, 'error' => 'FIELD_UNKNOWN'],
            $this->request('GET', '/external-model/test/requests?key=k&other=field', status: 400),
        );
        $this->request('POST', '/external-model/test/requests', ['key' => 'k'], status: 404);
    }

    /**
     * @param array<string, mixed> $answer Answer dictation the route must accept
     */
    private function dictate(array $answer): void
    {
        $this->assertSame(['ok' => true], $this->request('POST', self::ANSWER, $answer));
    }

    /**
     * @param string $text Text of the one user message
     * @return array<string, mixed> Chat Completions body the product's client would send
     */
    private function chatBody(string $text): array
    {
        return ['model' => 'gpt-stand', 'messages' => [['role' => 'user', 'content' => $text]]];
    }

    /**
     * @param string $text Text of the one user message
     * @return array<string, mixed> Messages body a Claude client would send
     */
    private function messagesBody(string $text): array
    {
        return ['model' => 'claude-stand', 'max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => $text]]];
    }

    /**
     * Calls an entrance with the credential headers of its protocol, unless the case names its own.
     *
     * @param string $path Entrance path
     * @param array<string, mixed> $body JSON body
     * @param ?array<string, string> $headers Headers instead of the protocol's credentials, null for those
     * @param int $status Expected HTTP status
     * @return array Decoded JSON response
     */
    private function call(string $path, array $body, ?array $headers = null, int $status = 200): array
    {
        $headers ??= $path === self::CLAUDE
            ? ['x-api-key' => self::CLAUDE_SECRET, 'anthropic-version' => '2023-06-01']
            : ['Authorization' => 'Bearer ' . self::OPENAI_SECRET];

        return $this->request('POST', $path, $body, $headers, $status);
    }

    /**
     * @param string $method HTTP method
     * @param string $path Request path and optional query
     * @param array<string, mixed> $body JSON body
     * @param array<string, string> $headers Extra request headers
     * @param int $status Expected HTTP status
     * @return array Decoded JSON response
     */
    private function request(string $method, string $path, array $body = [], array $headers = [], int $status = 200): array
    {
        $response = $this->receive($this->send($method, $path, $body, $headers));
        $this->assertStringStartsWith('HTTP/1.1 ' . $status . ' ', $response);
        return json_decode(explode("\r\n\r\n", $response, 2)[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $method HTTP method
     * @param string $path Request path and optional query
     * @param array<string, mixed> $body JSON body
     * @param array<string, string> $headers Extra request headers
     * @return Socket Caller's socket the resident answered on
     */
    private function send(string $method, string $path, array $body, array $headers): Socket
    {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        $this->sockets = [...$this->sockets, ...$pair];
        $this->assertTrue(socket_set_nonblock($pair[0]));
        $client = new StandGatewayHttpClient($pair[0]);
        $router = new HttpRouter();
        $client->setRouter($router);
        new ExternalModelRoutes()->register(new GatewayRoutes($router, $client));
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        $head = '';
        foreach ($headers as $name => $value) {
            $head .= $name . ': ' . $value . "\r\n";
        }
        $request = $method . ' ' . $path . " HTTP/1.1\r\nHost: stand-gateway\r\nContent-Type: application/json\r\n" . $head
            . 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json;
        $this->assertSame(strlen($request), socket_write($pair[1], $request));
        $client->read();
        $client->write();
        return $pair[1];
    }

    /**
     * @param Socket $peer Caller's socket
     * @return string All bytes available without waiting
     */
    private function receive(Socket $peer): string
    {
        $response = '';
        while (true) {
            $read = [$peer];
            $write = $except = null;
            if (socket_select($read, $write, $except, 0) !== 1) {
                return $response;
            }
            $chunk = socket_read($peer, 65536);
            if ($chunk === '' || $chunk === false) {
                return $response;
            }
            $response .= $chunk;
        }
    }
}
