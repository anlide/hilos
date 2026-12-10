<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Constants\SocketConstants;
use Hilos\ProtectedMode\WorkerCirclePhoto;
use JsonException;

/** Reads the logical JSON document across transport parts, closing values in wire order. */
final class FreezeJsonReader
{
    private const int MAX_DEPTH = 32;
    private const int MAX_LITERAL_BYTES = 64;
    private const int UTF8_MAX_CHARACTER_BYTES = 4;
    private const int UTF8_CONTINUATION_MASK = 0xc0;
    private const int UTF8_CONTINUATION = 0x80;
    private const int UTF8_TWO_BYTE_PREFIX = 0xc0;
    private const int UTF8_THREE_BYTE_PREFIX = 0xe0;
    private const int UTF8_FOUR_BYTE_PREFIX = 0xf0;
    private const int UNICODE_ESCAPE_BYTES = 6;
    private const string WHITESPACE = " \t\r\n";
    private const string TRIM_BYTES = " \t\r\n\v\0";
    private const string SCALAR_DELIMITERS = ",]} \t\r\n";
    private const string STRING_DELIMITERS = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    /** @var list<FreezeJsonReaderContainer> A frame per currently open JSON container */
    private array $stack = [];
    /** @var FreezePayload|WorkerCirclePhoto|PeerProtectedModeNodeReportDTO|array<string, mixed>|null Root value once closed */
    private FreezePayload|WorkerCirclePhoto|PeerProtectedModeNodeReportDTO|array|null $value = null;
    private ?string $scalar = null;

    private bool $inString = false;
    private string $text = '';
    private bool $hasText = false;
    private bool $checkingIssuer = false;
    private bool $validIssuer = true;
    private string $escaped = '';
    private string $utf8Tail = '';

    /** @param FreezeJsonReaderContainer $root Empty reader for the expected root shape */
    public function __construct(private readonly FreezeJsonReaderContainer $root)
    {
    }

    /**
     * @param string $bytes The next transport part's raw JSON bytes
     * @return Generator<int, FreezeJsonScan|int, int> Work requested before consuming the next token or token fragment
     * @throws PeerTransportException When the structure or a closed value is malformed
     */
    public function feed(string $bytes): Generator
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            if ($this->inString) {
                $offset = yield from $this->readString($bytes, $offset);
                continue;
            }
            if ($this->scalar !== null) {
                [$span, $ends] = yield from self::scan($bytes, $offset, self::SCALAR_DELIMITERS, matching: false);
                if (strlen($this->scalar) + $span > self::MAX_LITERAL_BYTES) {
                    throw new PeerTransportException('Invalid freeze JSON number or literal');
                }
                if ($span > 0) {
                    yield $span;
                    $suffix = substr($bytes, $offset, $span);
                    yield $span;
                    $this->scalar .= $suffix;
                    $offset += $span;
                }
                if ($ends) {
                    yield strlen($this->scalar);
                    $value = self::decode($this->scalar);
                    $this->scalar = null;
                    yield from $this->attach($value);
                }
                continue;
            }
            yield 1;
            $byte = $bytes[$offset++];
            if (str_contains(self::WHITESPACE, $byte)) {
                if ($offset < $length) {
                    [$span] = yield from self::scan($bytes, $offset, self::WHITESPACE, matching: true);
                    $offset += $span;
                }
                continue;
            }
            yield from $this->interpret($byte);
        }
    }

    /**
     * @return FreezePayload|WorkerCirclePhoto|PeerProtectedModeNodeReportDTO|array<string, mixed> Completed document
     * @throws PeerTransportException When the publication ended inside a document
     */
    public function finish(): FreezePayload|WorkerCirclePhoto|PeerProtectedModeNodeReportDTO|array
    {
        if ($this->value === null || $this->stack !== [] || $this->scalar !== null || $this->inString) {
            throw new PeerTransportException('Incomplete freeze JSON document');
        }

        return $this->value;
    }

    /** @return Generator<int, int> Work to release a scalar held across parts */
    public function retireString(): Generator
    {
        $held = strlen($this->text) + strlen($this->escaped) + strlen($this->utf8Tail) + ($this->scalar === null ? 0 : strlen($this->scalar));
        yield from FreezePayloadRetirement::portions($held);
        $this->text = '';
        $this->escaped = '';
        $this->utf8Tail = '';
        $this->scalar = null;
    }

    /**
     * @param string $byte Next structural byte outside a string or other scalar
     * @return Generator<int, int> Paid work to index a closed member, if needed
     * @throws PeerTransportException When the document does not have the expected JSON structure
     */
    private function interpret(string $byte): Generator
    {
        $key = array_key_last($this->stack);
        if ($key === null) {
            if ($this->value !== null || $byte !== '{') {
                throw new PeerTransportException('Freeze JSON requires a single object');
            }
            $this->stack[] = $this->root;
            return;
        }

        $container = $this->stack[$key];
        switch ($byte) {
            case '{':
            case '[':
                $limit = $this->root->readsReassessment() ? SocketConstants::MAX_JSON_DEPTH : self::MAX_DEPTH;
                if (count($this->stack) === $limit) {
                    throw new PeerTransportException('Freeze JSON is nested too deeply');
                }
                $this->stack[] = $container->openValue($byte === '{');
                return;
            case '}':
            case ']':
                $value = $container->close($byte === '}');
                array_pop($this->stack);
                if ($this->stack === []) {
                    $this->value = $value;
                } else {
                    yield from $this->attach($value);
                    yield from $this->stack[array_key_last($this->stack)]->prepareChild($value);
                }
                return;
            case ':':
                $container->readColon();
                return;
            case ',':
                $container->readComma();
                return;
            case '"':
                $this->inString = true;
                $this->checkingIssuer = $container->isReadingIssuerKey();
                $this->validIssuer = true;
                return;
        }
        if (!str_contains('-0123456789tfn', $byte)) {
            throw new PeerTransportException('Invalid freeze JSON value');
        }
        $this->scalar = $byte;
    }

    /**
     * @param string $bytes The part in which the current string continues
     * @param int $offset First unread byte in this part
     * @return Generator<int, FreezeJsonScan|int, int, int> Work, then the next unread position
     * @throws PeerTransportException When a string carries invalid UTF-8 or an invalid escape
     */
    private function readString(string $bytes, int $offset): Generator
    {
        if ($this->escaped !== '') {
            yield 1;
            yield from $this->appendEscape($bytes[$offset]);

            return $offset + 1;
        }
        [$span] = yield from self::scan($bytes, $offset, self::STRING_DELIMITERS, matching: false);
        if ($span > 0) {
            yield $span;
            yield from $this->appendUtf8(substr($bytes, $offset, $span));

            return $offset + $span;
        }
        if ($this->utf8Tail !== '') {
            throw new PeerTransportException('Unfinished UTF-8 sequence in freeze JSON string');
        }
        $byte = $bytes[$offset];
        if ($byte === '"') {
            $this->inString = false;
            $text = $this->text;
            $hasText = $this->hasText;
            $container = $this->stack[array_key_last($this->stack)];
            yield from $container->prepareString($text, $hasText, $this->validIssuer && $text !== '');
            yield from $this->attach($text, $hasText);
            $this->text = '';
            $this->hasText = false;
        } elseif ($byte === '\\') {
            $this->escaped = $byte;
        } else {
            throw new PeerTransportException('Unescaped control byte in freeze JSON string');
        }

        return $offset + 1;
    }

    /**
     * @param string $bytes Current raw part
     * @param int $offset First byte still to scan
     * @param string $mask Whitespace or token delimiters
     * @param bool $matching Whether to continue while the mask matches
     * @return Generator<int, FreezeJsonScan, int, array{int, bool}> Length read and whether the scan found a delimiter
     */
    private static function scan(string $bytes, int $offset, string $mask, bool $matching): Generator
    {
        $scan = new FreezeJsonScan(strlen($bytes) - $offset);
        $granted = yield $scan;
        $span = $matching ? strspn($bytes, $mask, $offset, $granted) : strcspn($bytes, $mask, $offset, $granted);
        $done = $span < $granted;
        $scan->unusedBytes = $granted - $span - (int) $done;

        return [$span, $done];
    }

    /**
     * @param string $fragment Consecutive raw UTF-8 string bytes without control bytes or escapes
     * @return Generator<int, FreezeJsonScan|int, int> Work before touching each range
     * @throws PeerTransportException When a fragment carries invalid UTF-8
     */
    private function appendUtf8(string $fragment): Generator
    {
        if ($this->utf8Tail !== '') {
            yield strlen($this->utf8Tail) + strlen($fragment);
            $fragment = $this->utf8Tail . $fragment;
            $this->utf8Tail = '';
        }
        $length = strlen($fragment);
        $start = $length;
        do {
            yield 1;
            $lead = ord($fragment[--$start]);
        } while ($start > 0 && $length - $start < self::UTF8_MAX_CHARACTER_BYTES
            && ($lead & self::UTF8_CONTINUATION_MASK) === self::UTF8_CONTINUATION);
        $width = match (true) {
            $lead >= self::UTF8_FOUR_BYTE_PREFIX => self::UTF8_MAX_CHARACTER_BYTES,
            $lead >= self::UTF8_THREE_BYTE_PREFIX => 3,
            $lead >= self::UTF8_TWO_BYTE_PREFIX => 2,
            default => 1,
        };
        if ($length - $start < $width) {
            yield $length - $start;
            $this->utf8Tail = substr($fragment, $start);
            if ($start === 0) {
                return;
            }
            yield $start;
            $fragment = substr($fragment, 0, $start);
        }
        yield strlen($fragment);
        if (!mb_check_encoding($fragment, 'UTF-8')) {
            throw new PeerTransportException('Invalid UTF-8 in freeze JSON string');
        }
        yield from $this->appendText($fragment);
    }

    /**
     * @param string $byte Next byte of a JSON escape
     * @return Generator<int, FreezeJsonScan|int, int> Work before copying and decoding the escape
     * @throws PeerTransportException When the escape does not decode as a character
     */
    private function appendEscape(string $byte): Generator
    {
        yield strlen($byte);
        $this->escaped .= $byte;
        $length = strlen($this->escaped);
        if ($this->escaped[1] === 'u') {
            if ($length < self::UNICODE_ESCAPE_BYTES) {
                return;
            }
            if ($length < 2 * self::UNICODE_ESCAPE_BYTES) {
                yield self::UNICODE_ESCAPE_BYTES;
                $first = substr($this->escaped, 0, self::UNICODE_ESCAPE_BYTES);
                yield self::UNICODE_ESCAPE_BYTES;
                if (preg_match('/^\\\\u[dD][89aAbB][0-9a-fA-F]{2}$/D', $first) === 1) {
                    return;
                }
            }
        }
        yield $length + 2;
        $token = '"' . $this->escaped . '"';
        yield strlen($token);
        yield from $this->appendText(self::decode($token));
        $this->escaped = '';
    }

    /**
     * @param string $part Validated fragment from this scan or escape
     * @return Generator<int, FreezeJsonScan|int, int> Work before checking and appending the fragment
     */
    private function appendText(string $part): Generator
    {
        if (!$this->hasText) {
            $offset = 0;
            while ($offset < strlen($part) && !$this->hasText) {
                [$span, $this->hasText] = yield from self::scan($part, $offset, self::TRIM_BYTES, matching: true);
                $offset += $span;
            }
        }
        if ($this->checkingIssuer && $this->validIssuer) {
            yield strlen($part);
            $this->validIssuer = FreezeGeneration::isIssuer($part);
        }
        if ($this->text === '') {
            $this->text = $part;
        } else {
            yield strlen($part);
            $this->text .= $part;
        }
    }

    /**
     * @param mixed $value A complete scalar or nested value
     * @param ?bool $hasText Whether a complete string has any character outside PHP's trim set
     * @return Generator<int, int> Paid insertion into an issuer history when needed
     * @throws PeerTransportException When a value is out of place or has the wrong type
     */
    private function attach(mixed $value, ?bool $hasText = null): Generator
    {
        yield from $this->stack[array_key_last($this->stack)]->readValue($value, $hasText);
    }

    /**
     * @param string $token Bounded JSON literal, number or quoted escape
     * @return mixed The decoded token
     * @throws PeerTransportException When the bounded token is not JSON
     */
    private static function decode(string $token): mixed
    {
        try {
            return json_decode($token, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new PeerTransportException('Invalid token in freeze JSON', previous: $failure);
        }
    }
}
