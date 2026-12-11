<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\Constants\HttpConstants;
use Hilos\Utils\Helpers\HttpHeaderHelper;
use Random\RandomException;

/**
 * ExternalModelRoutes - the external model the stand pretends to be (HIL-263).
 *
 * The house's second interlocutor, after {@see ModelRoutes}: the daemon asks, the answer goes back
 * to the calling code and no person reads it, so there is no mail domain and nothing is forwarded
 * to Mailpit. A spec dictates the answer through the test half before the product asks, and then
 * checks what the product did with it.
 *
 * Three entrances, not one, because the stand must tell apart what the product tells apart. Two
 * speak Chat Completions - what framework/backend/LLM/External/Chat/AsyncOpenAIChatProvider calls -
 * one standing for OpenAI itself and one for a separately configured compatible service: the
 * protocol is the same, and a scenario still has to see which of the two a profile reached. The
 * third speaks Claude Messages. Each entrance lives under a base of its own, and the product reaches
 * it by the path its client appends to that base: `/chat/completions` after `.../v1`, and
 * `/v1/messages` after the bare `.../claude`.
 *
 * The call is keyed by a SUBSTRING of its text, for the reason {@see ModelRoutes} gives: no field of
 * the call carries a value the spec knows in advance, while the conversation the product sends
 * carries verbatim the string the spec put into it. The text is every text part of the conversation
 * joined - the system prompt of Messages included - so a key in any message is found.
 *
 * A dictation is either the text of an answer, with its token counts and stop reason, or a provider
 * error with its status. The error is a handle of the resident and not only the house's status
 * lever: a lever answers in the house's own envelope, while a client reads the provider's error
 * envelope - its type, its code - and only the resident that speaks the protocol can write that.
 * Answers and errors of one key share one queue, so "first a 429, then the answer" is two dictations
 * made in that order. A call nobody dictated for is refused with a 503, never answered with a
 * permissive default.
 *
 * Every call whose text names a key is observed before the levers and the checks: the entrance and
 * its protocol, the model asked for, a fingerprint of the credential and hashes of the images. Neither
 * the text nor the value of the credential is kept - the spec knows the one, and must not learn the
 * other.
 *
 * What it deliberately does not emulate: streaming, which is refused as an invalid request; tools;
 * the catalog of models; and any operation besides the one completion each protocol has. The
 * product's clients use none of them, and a modeled one would invite someone to rely on it. How an
 * answer leaves - a status, a delay, a cut, a hold - is the house's levers, and they work on the
 * three entrances without anything of their own (HIL-922).
 */
final class ExternalModelRoutes implements GatewayResident
{
    /** Channel name, which is also the prefix every route of this resident lives under. */
    public const string CHANNEL = 'external-model';

    /** Entrance standing for OpenAI: Chat Completions under its own base. */
    private const string PATH_OPENAI = '/external-model/openai/v1/chat/completions';

    /** Entrance standing for a separately configured OpenAI-compatible service. */
    private const string PATH_COMPATIBLE = '/external-model/compatible/v1/chat/completions';

    /** Entrance standing for Claude: Messages under its own base. */
    private const string PATH_CLAUDE = '/external-model/claude/v1/messages';

    /** Every entrance, whose behaviors and releases a cleanup removes. */
    private const array PROVIDER_PATHS = [self::PATH_OPENAI, self::PATH_COMPATIBLE, self::PATH_CLAUDE];

    /** Route a spec dictates an answer at. */
    private const string PATH_TEST_ANSWER = '/external-model/test/answer';

    /** Route a spec dictates a provider error at. */
    private const string PATH_TEST_ERROR = '/external-model/test/error';

    /** Scoped observation and cleanup routes, owned by the spec's correlation key. */
    private const string PATH_TEST_REQUESTS = '/external-model/test/requests';
    private const string PATH_TEST_FORGET = '/external-model/test/forget';

    /** Destinations an observation names, one per entrance. */
    private const string DESTINATION_OPENAI = 'openai';
    private const string DESTINATION_COMPATIBLE = 'compatible';
    private const string DESTINATION_CLAUDE = 'claude';

    /** Protocols an entrance speaks. */
    private const string PROTOCOL_CHAT_COMPLETIONS = 'chat-completions';
    private const string PROTOCOL_MESSAGES = 'messages';

    /** Header carrying the credential of Chat Completions as a bearer. */
    private const string HEADER_AUTHORIZATION = 'Authorization';

    /** Header carrying the credential of Messages. */
    private const string HEADER_API_KEY = 'x-api-key';

    /** Header naming the Messages version, which the protocol requires. */
    private const string HEADER_ANTHROPIC_VERSION = 'anthropic-version';

    /** A bearer credential and nothing after it; the value is the first group. */
    private const string BEARER_PATTERN = '/^Bearer\s+(\S+)$/';

    /** Request fields of a call. */
    private const string FIELD_MODEL = 'model';
    private const string FIELD_MESSAGES = 'messages';
    private const string FIELD_STREAM = 'stream';
    private const string FIELD_MAX_TOKENS = 'max_tokens';
    private const string FIELD_SYSTEM = 'system';
    private const string FIELD_CONTENT = 'content';
    private const string FIELD_TYPE = 'type';
    private const string FIELD_TEXT = 'text';
    private const string FIELD_IMAGE_URL = 'image_url';
    private const string FIELD_URL = 'url';
    private const string FIELD_SOURCE = 'source';
    private const string FIELD_DATA = 'data';

    /** Types of a content part: text in both protocols, an image in each its own way. */
    private const string PART_TEXT = 'text';
    private const string PART_IMAGE_URL = 'image_url';
    private const string PART_IMAGE = 'image';

    /** Source type of a Messages image block carrying its bytes inline. */
    private const string SOURCE_BASE64 = 'base64';

    /** Inline image of Chat Completions, `data:<mime>;base64,<b64>`; the encoded bytes are the first group. */
    private const string DATA_URL_PATTERN = '/^data:[^;,]+;base64,(.*)$/s';

    /** Joins the text parts of a call into the one text a key is looked for in. */
    private const string TEXT_SEPARATOR = "\n";

    /** Characters of the credential's sha256 an observation keeps, as `llm:ping` prints it. */
    private const int CREDENTIAL_FINGERPRINT_CHARS = 8;

    /** Dictation field carrying the string the dictation is keyed by. */
    private const string FIELD_KEY = 'key';

    /** Dictation fields of an answer, which are also the keys of the answer kept in the store. */
    private const string FIELD_RESPONSE = 'response';
    private const string FIELD_INPUT_TOKENS = 'inputTokens';
    private const string FIELD_OUTPUT_TOKENS = 'outputTokens';
    private const string FIELD_STOP_REASON = 'stopReason';

    /** Dictation field of an error, which is also the key of the error kept in the store. */
    private const string FIELD_STATUS = 'status';

    /** Key of a kept dictation naming its kind, and the two kinds. */
    private const string FIELD_KIND = 'kind';
    private const string KIND_ANSWER = 'answer';
    private const string KIND_ERROR = 'error';

    /** Every field an answer dictation may carry. */
    private const array ANSWER_FIELDS = [
        self::FIELD_KEY,
        self::FIELD_RESPONSE,
        self::FIELD_INPUT_TOKENS,
        self::FIELD_OUTPUT_TOKENS,
        self::FIELD_STOP_REASON,
    ];

    /** Token counts an answer may carry, each on its own. */
    private const array COUNT_FIELDS = [self::FIELD_INPUT_TOKENS, self::FIELD_OUTPUT_TOKENS];

    /** Every field an error dictation may carry. */
    private const array ERROR_FIELDS = [self::FIELD_KEY, self::FIELD_STATUS];

    /** Every field a scoped observation or cleanup may carry. */
    private const array SCOPED_FIELDS = [self::FIELD_KEY];

    /** Range of a dictated error status: a client or a server error. */
    private const int ERROR_STATUS_MIN = HttpConstants::HTTP_BAD_REQUEST;
    private const int ERROR_STATUS_MAX = 599;

    /** First status of a server error, which both protocols name apart from a client error. */
    private const int SERVER_ERROR_STATUS_MIN = HttpConstants::HTTP_INTERNAL_ERROR;

    /** Statuses a protocol names that the framework's table does not carry. */
    private const int STATUS_PAYMENT_REQUIRED = 402;
    private const int STATUS_TOO_MANY_REQUESTS = 429;
    private const int STATUS_OVERLOADED = 529;

    /** Refusal a call gets when no spec dictated its answer. */
    private const string ERROR_ANSWER_NOT_DICTATED = 'ANSWER_NOT_DICTATED';

    /** Message of an error envelope a spec dictated. */
    private const string DICTATED_ERROR_MESSAGE = 'Dictated by the stand';

    /** Why a call's fields were refused, by the field the refusal names. */
    private const array FIELD_REFUSALS = [
        self::FIELD_MODEL => 'model: a non-empty string is required',
        self::FIELD_MESSAGES => 'messages: a non-empty list is required',
        self::FIELD_STREAM => 'stream: streaming is not emulated by the stand',
        self::FIELD_MAX_TOKENS => 'max_tokens: an integer above zero is required',
    ];

    /** Bytes of randomness behind the id of an answer. */
    private const int ID_BYTES = 8;

    /** Role an answer speaks in, the same in both protocols. */
    private const string ROLE_ASSISTANT = 'assistant';

    /** Chat Completions envelope of an answer. */
    private const string CHAT_ID_PREFIX = 'chatcmpl-stand-';
    private const string CHAT_OBJECT = 'chat.completion';
    private const string CHAT_FINISH_REASON_DEFAULT = 'stop';
    private const string CHAT_USAGE_PROMPT = 'prompt_tokens';
    private const string CHAT_USAGE_COMPLETION = 'completion_tokens';
    private const string CHAT_USAGE_TOTAL = 'total_tokens';

    /** Chat Completions error types and codes. */
    private const string CHAT_ERROR_INVALID_REQUEST = 'invalid_request_error';
    private const string CHAT_ERROR_RATE_LIMIT = 'requests';
    private const string CHAT_ERROR_SERVER = 'server_error';
    private const string CHAT_CODE_INVALID_API_KEY = 'invalid_api_key';
    private const string CHAT_CODE_RATE_LIMIT = 'rate_limit_exceeded';

    /** Chat Completions refusal of a call without a bearer credential. */
    private const string CHAT_REFUSAL_NO_KEY = 'You did not provide an API key in an Authorization header using Bearer auth';

    /** Messages envelope of an answer. */
    private const string MESSAGES_ID_PREFIX = 'msg_stand_';
    private const string MESSAGES_TYPE = 'message';
    private const string MESSAGES_STOP_REASON_DEFAULT = 'end_turn';
    private const string MESSAGES_STOP_REASON_REFUSAL = 'refusal';
    private const string MESSAGES_USAGE_INPUT = 'input_tokens';
    private const string MESSAGES_USAGE_OUTPUT = 'output_tokens';

    /** Messages error types. */
    private const string MESSAGES_ERROR_INVALID_REQUEST = 'invalid_request_error';
    private const string MESSAGES_ERROR_AUTHENTICATION = 'authentication_error';
    private const string MESSAGES_ERROR_API = 'api_error';

    /** Messages error type of each status the protocol names; another 5xx is api_error, another 4xx invalid_request_error. */
    private const array MESSAGES_ERROR_TYPES = [
        HttpConstants::HTTP_BAD_REQUEST => self::MESSAGES_ERROR_INVALID_REQUEST,
        HttpConstants::HTTP_UNAUTHORIZED => self::MESSAGES_ERROR_AUTHENTICATION,
        self::STATUS_PAYMENT_REQUIRED => 'billing_error',
        HttpConstants::HTTP_FORBIDDEN => 'permission_error',
        HttpConstants::HTTP_NOT_FOUND => 'not_found_error',
        HttpConstants::HTTP_PAYLOAD_TOO_LARGE => 'request_too_large',
        self::STATUS_TOO_MANY_REQUESTS => 'rate_limit_error',
        HttpConstants::HTTP_GATEWAY_TIMEOUT => 'timeout_error',
        self::STATUS_OVERLOADED => 'overloaded_error',
    ];

    /** Messages refusals of a call without a credential and without a version. */
    private const string MESSAGES_REFUSAL_NO_KEY = 'x-api-key header is required';
    private const string MESSAGES_REFUSAL_NO_VERSION = 'anthropic-version: header is required';

    /**
     * Registers the channel's three entrances and its test routes on one connection.
     *
     * An entrance is keyed by the announced key its text contains. A call whose text contains none
     * is keyed by the empty string, which the house's contract asks for and which no declaration
     * can carry, so nothing is found for it.
     *
     * @param GatewayRoutes $routes Routes of the connection being accepted
     */
    public function register(GatewayRoutes $routes): void
    {
        // Provider side: what the product's Chat Completions and Messages clients call.
        $this->entrance($routes, self::PATH_OPENAI, self::DESTINATION_OPENAI, self::PROTOCOL_CHAT_COMPLETIONS);
        $this->entrance($routes, self::PATH_COMPATIBLE, self::DESTINATION_COMPATIBLE, self::PROTOCOL_CHAT_COMPLETIONS);
        $this->entrance($routes, self::PATH_CLAUDE, self::DESTINATION_CLAUDE, self::PROTOCOL_MESSAGES);

        // Test side: what the model says or fails with next, which no spec can arrange any other way.
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_ANSWER, $this->testAnswer(...));
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_ERROR, $this->testError(...));
        $routes->test(HttpConstants::METHOD_GET, self::PATH_TEST_REQUESTS, $this->testRequests(...));
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_FORGET, $this->testForget(...));
    }

    /**
     * Observes a call that names a key, before the levers and the checks play out.
     *
     * @param string $path Entrance the call arrived at
     * @param string $destination Destination the entrance stands for
     * @param string $protocol Protocol the entrance speaks
     * @param array<string, mixed> $fields Request fields of the call
     * @param array<string, string> $headers Request headers of the call
     * @return string Announced key the call is keyed by, the empty string when its text names none
     */
    private static function observe(string $path, string $destination, string $protocol, array $fields, array $headers): string
    {
        $key = self::announcedKey($path, $protocol, $fields);
        if ($key !== null) {
            Store::observeExternalRequest(
                $key,
                $destination,
                $protocol,
                is_string($fields[self::FIELD_MODEL] ?? null) ? $fields[self::FIELD_MODEL] : null,
                self::credentialFingerprint($protocol, $headers),
                self::imageHashes($protocol, $fields),
            );
        }

        return $key ?? '';
    }

    /**
     * The key a call was dictated under, found in its text.
     *
     * @param string $path Entrance the call arrived at
     * @param string $protocol Protocol the entrance speaks
     * @param array<string, mixed> $fields Request fields of the call
     * @return ?string First announced key the text contains, null when it contains none
     */
    private static function announcedKey(string $path, string $protocol, array $fields): ?string
    {
        $texts = $protocol === self::PROTOCOL_MESSAGES ? self::contentTexts($fields[self::FIELD_SYSTEM] ?? null) : [];
        foreach (self::arraysIn($fields[self::FIELD_MESSAGES] ?? null) as $message) {
            $texts = [...$texts, ...self::contentTexts($message[self::FIELD_CONTENT] ?? null)];
        }

        return Store::externalKeyAnnouncedIn($path, implode(self::TEXT_SEPARATOR, $texts));
    }

    /**
     * The text of a content in either protocol: a string as it is, or the text of each `text` part.
     *
     * @param mixed $content Content of a message, or the Messages system prompt
     * @return list<string> Its texts in order, empty when it carries none
     */
    private static function contentTexts(mixed $content): array
    {
        if (is_string($content)) {
            return [$content];
        }

        $texts = [];
        foreach (self::arraysIn($content) as $part) {
            $text = $part[self::FIELD_TEXT] ?? null;
            if (($part[self::FIELD_TYPE] ?? null) === self::PART_TEXT && is_string($text)) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Hashes of the inline images of a call, in the order its messages carry them.
     *
     * Chat Completions carries an image as an `image_url` part with a `data:` URL, Messages as an
     * `image` block with a `base64` source. Any other source - a remote URL, a file id - and bytes
     * that do not decode are not hashed.
     *
     * @param string $protocol Protocol the entrance speaks
     * @param array<string, mixed> $fields Request fields of the call
     * @return list<string> Sha256 of each image's decoded bytes
     */
    private static function imageHashes(string $protocol, array $fields): array
    {
        $hashes = [];
        foreach (self::arraysIn($fields[self::FIELD_MESSAGES] ?? null) as $message) {
            foreach (self::arraysIn($message[self::FIELD_CONTENT] ?? null) as $part) {
                $encoded = $protocol === self::PROTOCOL_MESSAGES ? self::base64Block($part) : self::dataUrlPart($part);
                $bytes = $encoded === null ? false : base64_decode($encoded, true);
                if ($bytes !== false) {
                    $hashes[] = hash('sha256', $bytes);
                }
            }
        }

        return $hashes;
    }

    /**
     * @param array<mixed> $part Content part of a Chat Completions message
     * @return ?string Encoded bytes of an inline image, null when the part is not one
     */
    private static function dataUrlPart(array $part): ?string
    {
        $image = $part[self::FIELD_IMAGE_URL] ?? null;
        $url = is_array($image) ? $image[self::FIELD_URL] ?? null : null;
        if (($part[self::FIELD_TYPE] ?? null) !== self::PART_IMAGE_URL || !is_string($url)
            || preg_match(self::DATA_URL_PATTERN, $url, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * @param array<mixed> $part Content block of a Messages message
     * @return ?string Encoded bytes of an inline image, null when the block is not one
     */
    private static function base64Block(array $part): ?string
    {
        $source = $part[self::FIELD_SOURCE] ?? null;
        if (($part[self::FIELD_TYPE] ?? null) !== self::PART_IMAGE || !is_array($source)
            || ($source[self::FIELD_TYPE] ?? null) !== self::SOURCE_BASE64 || !is_string($source[self::FIELD_DATA] ?? null)) {
            return null;
        }

        return $source[self::FIELD_DATA];
    }

    /**
     * The members of a value that are arrays - messages of a call, or parts of a content.
     *
     * A call is read before its fields are checked, so anything may stand where a list is expected.
     *
     * @param mixed $value Value expected to be a list of objects
     * @return list<array<mixed>> Its array members in order, empty when it is not an array
     */
    private static function arraysIn(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /**
     * Fingerprint of the credential a call carried, as `llm:ping` prints the one it sends.
     *
     * @param string $protocol Protocol the entrance speaks
     * @param array<string, string> $headers Request headers of the call
     * @return ?string First characters of the credential's sha256, null when the call carried none
     */
    private static function credentialFingerprint(string $protocol, array $headers): ?string
    {
        $credential = $protocol === self::PROTOCOL_MESSAGES
            ? self::presentHeader($headers, self::HEADER_API_KEY)
            : self::bearer($headers);

        return $credential === null ? null : substr(hash('sha256', $credential), 0, self::CREDENTIAL_FINGERPRINT_CHARS);
    }

    /**
     * @param array<string, string> $headers Request headers of the call
     * @return ?string Bearer value of the Authorization header, null when the header carries none
     */
    private static function bearer(array $headers): ?string
    {
        $header = HttpHeaderHelper::get($headers, self::HEADER_AUTHORIZATION);
        if ($header === null || preg_match(self::BEARER_PATTERN, $header, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * @param array<string, string> $headers Request headers of the call
     * @param string $name Header name in any case
     * @return ?string Header value, null when the header is absent or empty
     */
    private static function presentHeader(array $headers, string $name): ?string
    {
        $value = HttpHeaderHelper::get($headers, $name);

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * The field a call of either protocol is refused for, before any dictation is spent.
     *
     * @param array<string, mixed> $fields Request fields of the call
     * @return ?string Field the refusal names, null when the fields both protocols share are acceptable
     */
    private static function refusedField(array $fields): ?string
    {
        $model = $fields[self::FIELD_MODEL] ?? null;
        if (!is_string($model) || $model === '') {
            return self::FIELD_MODEL;
        }

        $messages = $fields[self::FIELD_MESSAGES] ?? null;
        if (!is_array($messages) || $messages === [] || !array_is_list($messages)) {
            return self::FIELD_MESSAGES;
        }

        return ($fields[self::FIELD_STREAM] ?? null) === true ? self::FIELD_STREAM : null;
    }

    /**
     * Refuses a Chat Completions call the way the provider does: no bearer, then a field.
     *
     * @param array<string, mixed> $fields Request fields of the call
     * @param array<string, string> $headers Request headers of the call
     * @return ?array{status: int, headers: array<string, string>, body: string} Error envelope, null when the call is acceptable
     */
    private static function chatRefusal(array $fields, array $headers): ?array
    {
        if (self::bearer($headers) === null) {
            return self::chatError(
                HttpConstants::HTTP_UNAUTHORIZED,
                self::CHAT_REFUSAL_NO_KEY,
                self::CHAT_ERROR_INVALID_REQUEST,
                null,
                self::CHAT_CODE_INVALID_API_KEY,
            );
        }

        $field = self::refusedField($fields);

        return $field === null
            ? null
            : self::chatError(HttpConstants::HTTP_BAD_REQUEST, self::FIELD_REFUSALS[$field], self::CHAT_ERROR_INVALID_REQUEST, $field, null);
    }

    /**
     * Refuses a Messages call the way the provider does: no key, no version, then a field.
     *
     * @param array<string, mixed> $fields Request fields of the call
     * @param array<string, string> $headers Request headers of the call
     * @return ?array{status: int, headers: array<string, string>, body: string} Error envelope, null when the call is acceptable
     */
    private static function messagesRefusal(array $fields, array $headers): ?array
    {
        if (self::presentHeader($headers, self::HEADER_API_KEY) === null) {
            return self::messagesError(HttpConstants::HTTP_UNAUTHORIZED, self::MESSAGES_ERROR_AUTHENTICATION, self::MESSAGES_REFUSAL_NO_KEY);
        }
        if (self::presentHeader($headers, self::HEADER_ANTHROPIC_VERSION) === null) {
            return self::messagesError(HttpConstants::HTTP_BAD_REQUEST, self::MESSAGES_ERROR_INVALID_REQUEST, self::MESSAGES_REFUSAL_NO_VERSION);
        }

        $field = self::refusedField($fields);
        $maxTokens = $fields[self::FIELD_MAX_TOKENS] ?? null;
        if ($field === null && (!is_int($maxTokens) || $maxTokens <= 0)) {
            $field = self::FIELD_MAX_TOKENS;
        }

        return $field === null
            ? null
            : self::messagesError(HttpConstants::HTTP_BAD_REQUEST, self::MESSAGES_ERROR_INVALID_REQUEST, self::FIELD_REFUSALS[$field]);
    }

    /**
     * Chat Completions error envelope of a status a spec dictated.
     *
     * @param int $status Dictated status, 400 to 599
     * @return array{status: int, headers: array<string, string>, body: string} Error envelope with that status
     */
    private static function chatDictatedError(int $status): array
    {
        return match (true) {
            $status === HttpConstants::HTTP_UNAUTHORIZED => self::chatError(
                $status,
                self::DICTATED_ERROR_MESSAGE,
                self::CHAT_ERROR_INVALID_REQUEST,
                null,
                self::CHAT_CODE_INVALID_API_KEY,
            ),
            $status === self::STATUS_TOO_MANY_REQUESTS => self::chatError(
                $status,
                self::DICTATED_ERROR_MESSAGE,
                self::CHAT_ERROR_RATE_LIMIT,
                null,
                self::CHAT_CODE_RATE_LIMIT,
            ),
            $status >= self::SERVER_ERROR_STATUS_MIN => self::chatError($status, self::DICTATED_ERROR_MESSAGE, self::CHAT_ERROR_SERVER, null, null),
            default => self::chatError($status, self::DICTATED_ERROR_MESSAGE, self::CHAT_ERROR_INVALID_REQUEST, null, null),
        };
    }

    /**
     * Messages error envelope of a status a spec dictated.
     *
     * @param int $status Dictated status, 400 to 599
     * @return array{status: int, headers: array<string, string>, body: string} Error envelope with that status
     */
    private static function messagesDictatedError(int $status): array
    {
        $type = self::MESSAGES_ERROR_TYPES[$status]
            ?? ($status >= self::SERVER_ERROR_STATUS_MIN ? self::MESSAGES_ERROR_API : self::MESSAGES_ERROR_INVALID_REQUEST);

        return self::messagesError($status, $type, self::DICTATED_ERROR_MESSAGE);
    }

    /**
     * @param int $status HTTP status of the refusal
     * @param string $message Sentence the envelope carries
     * @param string $type Error type the client reads
     * @param ?string $param Request field the refusal names, null when it names none
     * @param ?string $code Error code the client reads, null when the type is enough
     * @return array{status: int, headers: array<string, string>, body: string} Chat Completions error envelope
     */
    private static function chatError(int $status, string $message, string $type, ?string $param, ?string $code): array
    {
        return StandGatewayTlsServer::json(
            ['error' => ['message' => $message, 'type' => $type, 'param' => $param, 'code' => $code]],
            $status,
        );
    }

    /**
     * @param int $status HTTP status of the refusal
     * @param string $type Error type the client reads
     * @param string $message Sentence the envelope carries
     * @return array{status: int, headers: array<string, string>, body: string} Messages error envelope
     */
    private static function messagesError(int $status, string $type, string $message): array
    {
        return StandGatewayTlsServer::json(['type' => 'error', 'error' => ['type' => $type, 'message' => $message]], $status);
    }

    /**
     * Chat Completions envelope of a dictated answer.
     *
     * @param string $model Model the call asked for, which the envelope carries back
     * @param array{response: string, inputTokens?: int, outputTokens?: int, stopReason?: string} $answer Dictated answer
     * @return array<string, mixed> Completion envelope
     * @throws RandomException When the platform CSPRNG cannot produce the id of the answer
     */
    private static function chatAnswer(string $model, array $answer): array
    {
        $usage = self::usage($answer, self::CHAT_USAGE_PROMPT, self::CHAT_USAGE_COMPLETION);
        if (isset($usage[self::CHAT_USAGE_PROMPT], $usage[self::CHAT_USAGE_COMPLETION])) {
            $usage[self::CHAT_USAGE_TOTAL] = $usage[self::CHAT_USAGE_PROMPT] + $usage[self::CHAT_USAGE_COMPLETION];
        }

        $completion = [
            'id' => self::CHAT_ID_PREFIX . bin2hex(random_bytes(self::ID_BYTES)),
            'object' => self::CHAT_OBJECT,
            'created' => time(),
            'model' => $model,
            'choices' => [[
                'index' => 0,
                'message' => ['role' => self::ROLE_ASSISTANT, 'content' => $answer[self::FIELD_RESPONSE]],
                'finish_reason' => $answer[self::FIELD_STOP_REASON] ?? self::CHAT_FINISH_REASON_DEFAULT,
            ]],
        ];

        return $usage === [] ? $completion : [...$completion, 'usage' => $usage];
    }

    /**
     * Messages envelope of a dictated answer.
     *
     * @param string $model Model the call asked for, which the envelope carries back
     * @param array{response: string, inputTokens?: int, outputTokens?: int, stopReason?: string} $answer Dictated answer
     * @return array<string, mixed> Message envelope
     * @throws RandomException When the platform CSPRNG cannot produce the id of the answer
     */
    private static function messagesAnswer(string $model, array $answer): array
    {
        $stopReason = $answer[self::FIELD_STOP_REASON] ?? self::MESSAGES_STOP_REASON_DEFAULT;
        $usage = self::usage($answer, self::MESSAGES_USAGE_INPUT, self::MESSAGES_USAGE_OUTPUT);

        $message = [
            'id' => self::MESSAGES_ID_PREFIX . bin2hex(random_bytes(self::ID_BYTES)),
            'type' => self::MESSAGES_TYPE,
            'role' => self::ROLE_ASSISTANT,
            'model' => $model,
            'content' => [[self::FIELD_TYPE => self::PART_TEXT, self::FIELD_TEXT => $answer[self::FIELD_RESPONSE]]],
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'stop_details' => $stopReason === self::MESSAGES_STOP_REASON_REFUSAL
                ? ['type' => self::MESSAGES_STOP_REASON_REFUSAL, 'category' => null, 'explanation' => null]
                : null,
        ];

        return $usage === [] ? $message : [...$message, 'usage' => $usage];
    }

    /**
     * The token counts a spec dictated, under the names of one protocol; a count not dictated has no key.
     *
     * @param array{inputTokens?: int, outputTokens?: int} $answer Dictated answer
     * @param string $inputName Name of the input count in the protocol's usage
     * @param string $outputName Name of the output count in the protocol's usage
     * @return array<string, int> Dictated counts, empty when none was dictated
     */
    private static function usage(array $answer, string $inputName, string $outputName): array
    {
        $usage = [];
        if (array_key_exists(self::FIELD_INPUT_TOKENS, $answer)) {
            $usage[$inputName] = $answer[self::FIELD_INPUT_TOKENS];
        }
        if (array_key_exists(self::FIELD_OUTPUT_TOKENS, $answer)) {
            $usage[$outputName] = $answer[self::FIELD_OUTPUT_TOKENS];
        }

        return $usage;
    }

    /**
     * The key of a scoped test request, after every field it carries is checked to be known.
     *
     * @param array<string, mixed> $fields Fields of a test request
     * @param list<string> $known Every field the request may carry
     * @return string Required correlation key
     * @throws InvalidExternalModelAnswerException When a field is unknown, or the key is missing, empty or mistyped
     */
    private static function testKey(array $fields, array $known): string
    {
        if (array_diff(array_keys($fields), $known) !== []) {
            throw new InvalidExternalModelAnswerException(InvalidExternalModelAnswerException::FIELD_UNKNOWN);
        }
        $key = $fields[self::FIELD_KEY] ?? null;
        if (!is_string($key) || $key === '') {
            throw new InvalidExternalModelAnswerException(InvalidExternalModelAnswerException::KEY_REQUIRED);
        }

        return $key;
    }

    /**
     * @param InvalidExternalModelAnswerException $refusal Refused test request
     * @return array{status: int, headers: array<string, string>, body: string} 400 naming the refusal code
     */
    private static function refused(InvalidExternalModelAnswerException $refusal): array
    {
        return StandGatewayTlsServer::json(['ok' => false, 'error' => $refusal->error], HttpConstants::HTTP_BAD_REQUEST);
    }

    /**
     * Registers one entrance: its handler, and the key-closure that also observes the call.
     *
     * @param GatewayRoutes $routes Routes of the connection being accepted
     * @param string $path Entrance path
     * @param string $destination Destination the entrance stands for
     * @param string $protocol Protocol the entrance speaks
     */
    private function entrance(GatewayRoutes $routes, string $path, string $destination, string $protocol): void
    {
        $routes->provider(
            HttpConstants::METHOD_POST,
            $path,
            fn(array $fields, array $headers): array => $this->answer($path, $protocol, $fields, $headers),
            static fn(array $fields, array $headers): string => self::observe($path, $destination, $protocol, $fields, $headers),
        );
    }

    /**
     * Answers one call with what was dictated next for its key, spending that dictation.
     *
     * The call is checked first, the way the provider checks it, and a refused call spends nothing.
     * The trap {@see ModelRoutes} describes holds here too: the house works the key out before it
     * takes the behavior declared for the call, and this handler works it out again after - a key
     * announced only by a behavior is gone by then, and the call gets the 503 with that behavior.
     *
     * @param string $path Entrance the call arrived at
     * @param string $protocol Protocol the entrance speaks
     * @param array<string, mixed> $fields Request fields
     * @param array<string, string> $headers Request headers
     * @return array<string, mixed> Protocol envelope of the answer or of the error, or a 503 when nothing was dictated
     * @throws RandomException When the platform CSPRNG cannot produce the id of an answer
     */
    private function answer(string $path, string $protocol, array $fields, array $headers): array
    {
        $messages = $protocol === self::PROTOCOL_MESSAGES;
        $refusal = $messages ? self::messagesRefusal($fields, $headers) : self::chatRefusal($fields, $headers);
        if ($refusal !== null) {
            return $refusal;
        }

        $key = self::announcedKey($path, $protocol, $fields);
        $dictation = $key === null ? null : Store::takeExternalAnswer($key);
        if ($dictation === null) {
            return StandGatewayTlsServer::json(
                ['ok' => false, 'error' => self::ERROR_ANSWER_NOT_DICTATED],
                HttpConstants::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        if ($dictation[self::FIELD_KIND] === self::KIND_ERROR) {
            return $messages
                ? self::messagesDictatedError($dictation[self::FIELD_STATUS])
                : self::chatDictatedError($dictation[self::FIELD_STATUS]);
        }

        return $messages
            ? self::messagesAnswer($fields[self::FIELD_MODEL], $dictation)
            : self::chatAnswer($fields[self::FIELD_MODEL], $dictation);
    }

    /**
     * Test route: dictate the answer the next call whose text carries a key gets, at any entrance.
     *
     * Checked in the order its contract lists - an unknown field, the key, the response, a count,
     * the stop reason - and a refusal is a 400 with the code, so the spec helper fails where the
     * dictation was made. An empty response is accepted: a model that answered with nothing is a
     * scenario of the product. A count or a stop reason left out stays out of the envelope.
     *
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement, or a 400 naming the refusal
     */
    private function testAnswer(array $fields): array
    {
        try {
            $key = self::testKey($fields, self::ANSWER_FIELDS);

            $response = $fields[self::FIELD_RESPONSE] ?? null;
            if (!is_string($response)) {
                throw new InvalidExternalModelAnswerException(InvalidExternalModelAnswerException::RESPONSE_REQUIRED);
            }
            $answer = [self::FIELD_KIND => self::KIND_ANSWER, self::FIELD_RESPONSE => $response];

            foreach (self::COUNT_FIELDS as $field) {
                if (!array_key_exists($field, $fields)) {
                    continue;
                }
                if (!is_int($fields[$field]) || $fields[$field] < 0) {
                    throw new InvalidExternalModelAnswerException(InvalidExternalModelAnswerException::COUNT_INVALID);
                }
                $answer[$field] = $fields[$field];
            }

            if (array_key_exists(self::FIELD_STOP_REASON, $fields)) {
                $stopReason = $fields[self::FIELD_STOP_REASON];
                if (!is_string($stopReason) || $stopReason === '') {
                    throw new InvalidExternalModelAnswerException(InvalidExternalModelAnswerException::STOP_REASON_INVALID);
                }
                $answer[self::FIELD_STOP_REASON] = $stopReason;
            }

            Store::pushExternalAnswer($key, $answer);
        } catch (InvalidExternalModelAnswerException $refusal) {
            return self::refused($refusal);
        }

        return ['ok' => true];
    }

    /**
     * Test route: dictate the provider error the next call whose text carries a key gets, at any entrance.
     *
     * Checked in the order its contract lists - an unknown field, the key, the status. The error
     * takes its place in the key's one queue, behind and ahead of answers as dictated.
     *
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement, or a 400 naming the refusal
     */
    private function testError(array $fields): array
    {
        try {
            $key = self::testKey($fields, self::ERROR_FIELDS);

            $status = $fields[self::FIELD_STATUS] ?? null;
            if (!is_int($status) || $status < self::ERROR_STATUS_MIN || $status > self::ERROR_STATUS_MAX) {
                throw new InvalidExternalModelAnswerException(InvalidExternalModelAnswerException::STATUS_OUT_OF_RANGE);
            }

            Store::pushExternalAnswer($key, [self::FIELD_KIND => self::KIND_ERROR, self::FIELD_STATUS => $status]);
        } catch (InvalidExternalModelAnswerException $refusal) {
            return self::refused($refusal);
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $fields Query fields; key identifies a test, never a credential
     * @return array Observation list or the resident's ordinary invalid-input response
     */
    private function testRequests(array $fields): array
    {
        try {
            return Store::externalRequests(self::testKey($fields, self::SCOPED_FIELDS));
        } catch (InvalidExternalModelAnswerException $refusal) {
            return self::refused($refusal);
        }
    }

    /**
     * @param array<string, mixed> $fields Cleanup request
     * @return array<string, mixed> Acknowledgement or invalid-input response
     */
    private function testForget(array $fields): array
    {
        try {
            Store::forgetExternal(self::PROVIDER_PATHS, self::testKey($fields, self::SCOPED_FIELDS));
        } catch (InvalidExternalModelAnswerException $refusal) {
            return self::refused($refusal);
        }

        return ['ok' => true];
    }
}
