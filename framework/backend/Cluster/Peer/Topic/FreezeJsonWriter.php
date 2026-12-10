<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\Row\RtRowKind;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\Worker\WorkerCircleWork;
use JsonException;
use LogicException;

/** Encodes immutable freeze facts directly into one retained JSON part. */
final class FreezeJsonWriter
{
    /** A JSON character can expand to six bytes when escaped. */
    private const int STRING_SLICE_BYTES = 512;
    private const int ENCODE_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
    private const int UTF8_MAX_CHARACTER_BYTES = 4;
    private const int JSON_MAX_ESCAPE_BYTES = 6;
    private const int UTF8_CONTINUATION_MASK = 0xc0;
    private const int UTF8_CONTINUATION = 0x80;

    /** @var ?Generator<int, int> Byte charge before advancing each encoding step */
    private ?Generator $cursor = null;

    private string $part = '';

    /**
     * @param FreezePayload|FreezeJsonContainer|array<string, mixed> $payload Pinned freeze data or a prepared plain JSON container
     * @param int $partBytes Maximum raw bytes the recipient can take in a part
     * @param int $encodeFlags Existing format's JSON flags
     * @param bool $collectDocument Whether to account for copying into a retained contiguous document
     * @throws InvalidArgumentException When the part allowance cannot hold any bytes
     */
    public function __construct(
        private readonly FreezePayload|FreezeJsonContainer|array $payload,
        private readonly int $partBytes,
        private readonly int $encodeFlags = self::ENCODE_FLAGS,
        private readonly bool $collectDocument = false,
    ) {
        if ($partBytes < 1) {
            throw new InvalidArgumentException('A freeze JSON part requires positive byte capacity');
        }
    }

    /**
     * @param RtWorkBudget $budget This dispatch's remaining structural and byte allowance
     * @return ?string One full part, or the final shorter part, or null until more work can run
     * @throws InvalidArgumentException Never: every encoding request is nonnegative
     * @throws JsonException When a freeze value cannot be encoded
     */
    public function advance(RtWorkBudget $budget): ?string
    {
        $this->cursor ??= $this->writeValue($this->payload);
        if (strlen($this->part) < $this->partBytes && $this->cursor->valid()) {
            if ($budget->takeExact($this->cursor->current()) === null) {
                return null;
            }
            $this->cursor->next();
        }
        if ($this->part === '' || (strlen($this->part) < $this->partBytes && $this->cursor->valid())) {
            return null;
        }
        $length = strlen($this->part);
        $bytes = min($this->partBytes, $length);
        if ($budget->takeExact($length) === null) {
            return null;
        }
        $part = substr($this->part, 0, $bytes);
        $this->part = substr($this->part, $bytes);

        return $part;
    }

    /** @return bool Whether the last nonempty part has been taken */
    public function isFinished(): bool
    {
        return $this->cursor !== null && !$this->cursor->valid() && $this->part === '';
    }

    /** Breaks the suspended writer's reference to its cursor and its bounded buffer. */
    public function cancel(): void
    {
        $this->cursor = null;
        $this->part = '';
    }

    /**
     * @param Closure(string): void $accept Retains one prepared piece of the original JSON frame
     * @return Generator<int, int> Paid encoding and handoff, without joining the pieces
     * @throws JsonException When a freeze value cannot be encoded
     */
    public function collect(Closure $accept): Generator
    {
        $cursor = $this->writeValue($this->payload);
        while ($cursor->valid() || $this->part !== '') {
            if ($cursor->valid() && strlen($this->part) < $this->partBytes) {
                yield $cursor->current();
                $cursor->next();
                continue;
            }
            $length = strlen($this->part);
            $bytes = min($this->partBytes, $length);
            // Pay for both sides of the split and for the contiguous collector's additional append.
            yield $length + ($this->collectDocument ? $bytes : 0);
            $accept(substr($this->part, 0, $bytes));
            $this->part = substr($this->part, $bytes);
        }
    }

    /**
     * @param mixed $value A field of a freeze value
     * @return Generator<int, int> Work before appending each fragment
     * @throws JsonException When a freeze value cannot be encoded
     */
    private function writeValue(mixed $value): Generator
    {
        yield 0;
        if ($value instanceof FreezePayload) {
            yield from $this->writeContainer(FreezeWireFields::of($value), true);
        } elseif ($value instanceof FreezeJsonContainer) {
            yield from $this->writeContainer($value->entries, $value->object);
        } elseif ($value instanceof RtRowValues) {
            try {
                yield from $this->writeRtValue($value->reader());
            } catch (InvalidFormatException|LogicException $failure) {
                throw new JsonException($failure->getMessage(), previous: $failure);
            }
        } elseif (is_array($value)) {
            yield from $this->writeContainer($value, !array_is_list($value));
        } elseif (is_string($value)) {
            yield from $this->writeString($value);
        } else {
            $this->part .= json_encode($value, $this->encodeFlags);
        }
    }

    /**
     * @param RtRowReader $value Freeze-file field with scalars, text or a declared list
     * @return Generator<int, int> Paid visits from the original RT pages
     * @throws InvalidFormatException When an RT page cannot be read
     * @throws JsonException When the field cannot be encoded
     */
    private function writeRtValue(RtRowReader $value): Generator
    {
        if ($value->kind() === RtRowKind::Map) {
            $entries = $value->entries();
            $this->part .= '[';
            $first = true;
            while (($entry = yield from WorkerCircleWork::paidRtSteps($entries->advance())) !== null) {
                if (!$first) {
                    $this->part .= ',';
                }
                $first = false;
                yield from $this->writeValue($entry->value);
            }
            $this->part .= ']';
        } elseif ($value->kind() === RtRowKind::Text) {
            yield from $this->writeString(yield from WorkerCircleWork::paidRtSteps(FreezeScannedText::readRow($value)));
        } else {
            $this->part .= json_encode(yield from WorkerCircleWork::paidRtSteps($value->scalar()), $this->encodeFlags);
        }
    }

    /**
     * @param iterable<array-key, mixed> $entries Fields or list elements in wire order
     * @param bool $object Whether to write keys
     * @return Generator<int, int> Work before appending each fragment
     * @throws JsonException When a freeze value cannot be encoded
     */
    private function writeContainer(iterable $entries, bool $object): Generator
    {
        $this->part .= $object ? '{' : '[';
        $first = true;
        foreach ($entries as $key => $value) {
            yield 0;
            if (!$first) {
                $this->part .= ',';
            }
            $first = false;
            if ($object) {
                yield from $this->writeString((string)$key);
                $this->part .= ':';
            }
            yield from $this->writeValue($value);
        }
        $this->part .= $object ? '}' : ']';
    }

    /**
     * @param string $value Native UTF-8 field value
     * @return Generator<int, int> One request per bounded substring
     * @throws JsonException When a string slice cannot be encoded
     */
    private function writeString(string $value): Generator
    {
        $length = strlen($value);
        $sliceBytes = min(self::STRING_SLICE_BYTES, max(self::UTF8_MAX_CHARACTER_BYTES, intdiv($this->partBytes, self::JSON_MAX_ESCAPE_BYTES)));
        if ($length <= $sliceBytes) {
            yield $length * (1 + self::JSON_MAX_ESCAPE_BYTES) + 2;
            $encoded = json_encode($value, $this->encodeFlags);
            yield strlen($encoded);
            $this->part .= $encoded;
            return;
        }

        $offset = 0;
        while ($offset < $length) {
            $end = min($length, $offset + $sliceBytes);
            if ($end < $length) {
                // Leave a valid partial UTF-8 sequence to the next slice.
                while ($end > $offset + $sliceBytes - self::UTF8_MAX_CHARACTER_BYTES) {
                    yield 1;
                    if ((ord($value[$end]) & self::UTF8_CONTINUATION_MASK) !== self::UTF8_CONTINUATION) {
                        break;
                    }
                    --$end;
                }
            }
            $inputBytes = $end - $offset;
            // Extraction and encoder input are separate passes. The encoded width is only known afterward.
            yield $inputBytes * (2 + self::JSON_MAX_ESCAPE_BYTES) + 2;
            $encoded = json_encode(substr($value, $offset, $inputBytes), $this->encodeFlags);
            $start = (int) ($offset !== 0);
            $encodedBytes = strlen($encoded) - $start - (int) ($end !== $length);
            yield $encodedBytes * 2;
            $this->part .= substr($encoded, $start, $encodedBytes);
            $offset = $end;
        }
    }
}
