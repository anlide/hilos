<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use JsonException;
use PHPUnit\Framework\Assert;
use stdClass;

/**
 * One named case of a wire contract sample: a frame and the side that sends it. The format, the
 * refusals and the proofs are described on {@see WireContract}.
 *
 * {@see assertSent()} is the check "sends exactly this": the sent text is decoded and compared with
 * the frame of the case as a whole — the same keys, values and JSON types, none missing and none extra.
 * Key order does not count, `{}` is not `[]`, and numbers compare by value (`1` is `1.0`). At a pointer
 * the case marks in `any`, only the key and the JSON type of the example are compared. Every difference
 * is printed on its own line: the pointer inside the frame, what the sample expects, what was sent.
 */
final class WireContractCase
{
    /** @var array<string, mixed> Frame of the case for reading expected values; `{}` and `[]` both read as an array here */
    public readonly array $frame;

    /**
     * @param string $file Sample file the case was read from
     * @param string $name Case name
     * @param WireContractSide $from Sending side
     * @param stdClass $sample Frame as decoded from the sample, objects kept apart from arrays
     * @param array<string, string> $any `any` kind by JSON Pointer inside the frame
     */
    public function __construct(
        private readonly string $file,
        public readonly string $name,
        public readonly WireContractSide $from,
        private readonly stdClass $sample,
        private readonly array $any,
    ) {
        $this->frame = json_decode($this->json(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return string Frame text of the case, to feed the receiving side's own entry
     */
    public function json(): string
    {
        return json_encode($this->sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Fail unless the sent text is exactly the frame of the case, `any` pointers checked for key and type.
     *
     * @param string $json Frame text as the sending side's real code handed it to the socket
     */
    public function assertSent(string $json): void
    {
        $place = "Wire contract {$this->file}, case \"{$this->name}\"";
        try {
            $sent = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            Assert::fail("{$place}: the sent text is not JSON ({$error->getMessage()}): {$json}");
        }
        $differences = $this->differences($this->sample, $sent, '');
        Assert::assertSame([], $differences, "{$place}: the sent frame differs from the sample\n" . implode("\n", $differences));
    }

    /**
     * @param mixed $expected Value of the sample at the pointer
     * @param mixed $sent Value of the sent frame at the pointer
     * @param string $pointer JSON Pointer of both values inside the frame
     * @return list<string> One line per difference: pointer, expected, sent
     */
    private function differences(mixed $expected, mixed $sent, string $pointer): array
    {
        $at = $pointer === '' ? '(frame)' : $pointer;
        if (isset($this->any[$pointer])) {
            return self::jsonType($expected) === self::jsonType($sent) ? [] : [
                "{$at}: expected any {$this->any[$pointer]} as a " . self::jsonType($expected) . ', got ' . self::show($sent),
            ];
        }
        if ($expected instanceof stdClass && $sent instanceof stdClass) {
            return $this->memberDifferences(get_object_vars($expected), get_object_vars($sent), $pointer);
        }
        if (is_array($expected) && is_array($sent) && count($expected) === count($sent)) {
            $lines = [];
            foreach ($expected as $index => $item) {
                $lines = [...$lines, ...$this->differences($item, $sent[$index], "{$pointer}/{$index}")];
            }

            return $lines;
        }
        $same = self::jsonType($expected) === self::jsonType($sent)
            && (is_int($expected) || is_float($expected) ? $expected == $sent : $expected === $sent);

        return $same ? [] : ["{$at}: expected " . self::show($expected) . ', got ' . self::show($sent)];
    }

    /**
     * @param array<int|string, mixed> $expected Members of the sample object
     * @param array<int|string, mixed> $sent Members of the sent object
     * @param string $pointer JSON Pointer of the object inside the frame
     * @return list<string> One line per difference: pointer, expected, sent
     */
    private function memberDifferences(array $expected, array $sent, string $pointer): array
    {
        $lines = [];
        foreach ($expected as $key => $value) {
            $path = self::member($pointer, $key);
            $lines = array_key_exists($key, $sent)
                ? [...$lines, ...$this->differences($value, $sent[$key], $path)]
                : [...$lines, "{$path}: expected " . self::show($value) . ', got no key'];
        }
        foreach (array_diff_key($sent, $expected) as $key => $value) {
            $lines[] = self::member($pointer, $key) . ': expected no key, got ' . self::show($value);
        }

        return $lines;
    }

    /**
     * @param string $pointer JSON Pointer of an object inside the frame
     * @param int|string $key Member of that object
     * @return string JSON Pointer of the member, `~` and `/` escaped as RFC 6901 asks
     */
    private static function member(string $pointer, int|string $key): string
    {
        return $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
    }

    /**
     * @param mixed $value Decoded JSON value
     * @return string JSON type name; an integer and a float are both a number
     */
    private static function jsonType(mixed $value): string
    {
        return match (true) {
            $value instanceof stdClass => 'object',
            is_array($value) => 'array',
            is_string($value) => 'string',
            is_int($value), is_float($value) => 'number',
            is_bool($value) => 'boolean',
            default => 'null',
        };
    }

    /**
     * @param mixed $value Decoded JSON value
     * @return string The value as compact JSON, `{}` kept apart from `[]`
     */
    private static function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
