<?php

declare(strict_types=1);

namespace Hilos\Socket;

use Closure;
use Generator;
use Hilos\Constants\SocketConstants;
use Hilos\Socket\Exception\Base\MessageTooLongException;

/** Structural JSON and LF positions on one input stream, preserved across incomplete reads and parser yields. */
final class JsonFrameCursor
{
    /** A JSON escape can represent one code unit with this many bytes. */
    private const int ESCAPED_CODE_UNIT_BYTES = 6;

    public private(set) int $consumed = 0;
    public private(set) bool $scanDeferred = false;
    private int $scan = 0;
    private ?int $start = null;
    private ?int $end = null;
    private ?bool $delimiterPresent = null;
    private int $depth = 0;
    private bool $inString = false;
    private bool $escaped = false;
    private ?int $quoteAt = null;
    private bool $quoteEscaped = false;
    private bool $quotedMemberValue = false;
    /** @var list<array{string, int, int}> Original ranges of the bounded candidate token */
    private array $quoteRanges = [];
    private int $quotePrefixBytes = 0;
    /** @var ?Generator<int, int> Work pending after the framing scan found a closing quote */
    private ?Generator $markerWork = null;
    private bool $memberGap = false;
    private bool $memberColon = false;
    private int $maxMarkerWidth;
    private ?string $matchedValue = null;
    private bool $memberSeen = false;
    private bool $retainedPrefix = false;

    /**
     * @param ?string $member Outer string member whose value a consumer needs before taking a frame
     * @param ?string $value Exact value to mark during the existing framing scan
     * @param ?Closure(int): (?int) $reserveMarkedScan Reserves the next scan portion after the marker is recognized
     * @param ?string $secondValue Another exact marker using the same physical scan allowance
     * @param ?Closure(int): void $refundMarkedScan Returns a reservation's unvisited tail at the end of the frame
     * @param bool $reserveFromStart Whether a mixed stream must pay before the type is known
     * @param list<string> $additionalValues Other exact values using the same physical allowance
     * @param bool $retainUnmarked Whether the reader retains original ranges before it knows the frame's type
     * @param ?Closure(int): (?int) $reserveMarkedOperation Reserves an indivisible marker operation
     */
    public function __construct(
        private readonly ?string $member = null,
        private readonly ?string $value = null,
        private readonly ?Closure $reserveMarkedScan = null,
        private readonly ?string $secondValue = null,
        private readonly ?Closure $refundMarkedScan = null,
        private readonly bool $reserveFromStart = false,
        private readonly array $additionalValues = [],
        private readonly bool $retainUnmarked = false,
        private readonly ?Closure $reserveMarkedOperation = null,
    ) {
        $width = 0;
        foreach ([$member, $value, $secondValue, ...$additionalValues] as $expected) {
            if ($expected !== null) {
                $width = max($width, strlen($expected));
            }
        }
        $this->maxMarkerWidth = self::ESCAPED_CODE_UNIT_BYTES * $width + 2;
    }

    /**
     * @param string $buffer Current contiguous input
     * @param int $queuedBytes Later unread chunks on the same stream
     * @param int $maxUnreadBytes Maximum unread bytes allowed for this socket frame
     * @return bool Whether a full JSON value and its LF are present
     * @throws MessageTooLongException When unread bytes or JSON depth exceed the framing limit
     */
    public function complete(string $buffer, int $queuedBytes, int $maxUnreadBytes): bool
    {
        $length = strlen($buffer);
        if ($length - $this->consumed + $queuedBytes > $maxUnreadBytes) {
            throw new MessageTooLongException();
        }
        $this->scanDeferred = false;
        if (!$this->advanceMarker()) {
            return false;
        }
        $paidThrough = $this->scan;
        while ($this->end === null && $this->scan < $length) {
            $through = $length;
            if ($this->scanNeedsReservation() && $this->reserveMarkedScan !== null) {
                if ($this->scan === $paidThrough) {
                    $granted = ($this->reserveMarkedScan)($length - $this->scan);
                    if ($granted === null) {
                        $this->scanDeferred = true;
                        return false;
                    }
                    $paidThrough += $granted;
                }
                $through = $paidThrough;
            }
            if ($this->escaped) {
                ++$this->scan;
                $this->escaped = false;
                continue;
            }
            if ($this->memberGap) {
                $this->scan += strspn($buffer, " \t\r\n", $this->scan, $through - $this->scan);
                if ($this->scan === $through) {
                    continue;
                }
                $position = $this->scan++;
                $char = $buffer[$position];
                if (!$this->memberColon && $char === ':') {
                    $this->memberColon = true;
                    continue;
                }
                $this->quotedMemberValue = $this->memberColon && $char === '"';
                $this->memberGap = false;
                $this->memberColon = false;
                if (!str_contains('{}[]"\\', $char)) {
                    continue;
                }
            } else {
                $this->scan += strcspn($buffer, '{}[]"\\', $this->scan, $through - $this->scan);
                if ($this->scan === $through) {
                    continue;
                }
                $position = $this->scan++;
                $char = $buffer[$position];
            }
            if ($char === '\\') {
                $this->escaped = true;
                $this->quoteEscaped = true;
            } elseif ($char === '"') {
                if ($this->member !== null && $this->depth === 1 && !$this->retainedPrefix) {
                    if (!$this->inString) {
                        $this->quoteAt = $position;
                        $this->quoteEscaped = false;
                    } elseif ($this->quoteAt !== null) {
                        $this->markerWork = $this->trackMember($buffer, $position);
                    }
                }
                $this->inString = !$this->inString;
                $wasMetered = $this->scanNeedsReservation();
                $hasMarkerWork = $this->markerWork?->valid();
                if ($hasMarkerWork || ($wasMetered && !$this->scanNeedsReservation())) {
                    if ($paidThrough > $this->scan) {
                        ($this->refundMarkedScan)?->__invoke($paidThrough - $this->scan);
                    }
                    $paidThrough = $this->scan;
                    if (!$this->advanceMarker()) {
                        return false;
                    }
                }
                $this->markerWork = null;
            } elseif (!$this->inString) {
                if ($char === '{' || $char === '[') {
                    $this->start ??= $position;
                    if (++$this->depth > SocketConstants::MAX_JSON_DEPTH) {
                        throw new MessageTooLongException();
                    }
                } elseif (--$this->depth === 0 && $this->start !== null) {
                    $this->end = $this->scan;
                }
            }
        }
        if ($this->end !== null && $this->end < $length && $this->delimiterPresent === null) {
            if ($this->scanNeedsReservation() && $this->reserveMarkedScan !== null) {
                if ($paidThrough > $this->scan) {
                    --$paidThrough;
                } elseif (($this->reserveMarkedScan)(1) === null) {
                    $this->scanDeferred = true;
                    return false;
                }
            }
            $this->delimiterPresent = $buffer[$this->end] === "\n";
        }
        if ($paidThrough > $this->scan) {
            ($this->refundMarkedScan)?->__invoke($paidThrough - $this->scan);
        }
        return $this->delimiterPresent === true;
    }

    /**
     * @param string $buffer Contiguous input, including a partial marked frame if one is parked
     * @return ?int Bytes of the marked frame currently in the buffer
     */
    public function markedBytes(string $buffer): ?int
    {
        return $this->matchedValue !== null ? ($this->end ?? strlen($buffer)) - $this->start : null;
    }

    /** @return ?string Exact type detected during the framing scan */
    public function markedType(): ?string
    {
        return $this->matchedValue;
    }

    /** @return array{int, int} Start and length of the complete frame within the current buffer */
    public function completedRange(): array
    {
        return [$this->start, $this->end - $this->start];
    }

    /**
     * @param string $buffer Input containing the complete frame
     * @return string Original frame bytes, excluding leading junk and LF
     */
    public function take(string $buffer): string
    {
        $message = substr($buffer, $this->start, $this->end - $this->start);
        $this->skip();
        return $message;
    }

    /** Advances beyond a complete frame after a reader has already consumed its slices. */
    public function skip(): void
    {
        $this->consumed = $this->end + 1;
        $this->scan = $this->consumed;
        $this->start = null;
        $this->end = null;
        $this->delimiterPresent = null;
        $this->quoteAt = null;
        $this->quotedMemberValue = false;
        $this->discardMarker();
        $this->memberGap = false;
        $this->memberColon = false;
        $this->matchedValue = null;
        $this->memberSeen = false;
        $this->retainedPrefix = false;
    }

    /** Drops the marker's borrowed ranges before the input owner retires the original fragments. */
    public function discardMarker(): void
    {
        $this->markerWork = null;
        $this->quoteRanges = [];
        $this->quotePrefixBytes = 0;
    }

    /**
     * Keeps framing state when a reader retains the scanned range and switches to its next chunk.
     * The next chunk can begin with the LF of a value that ended at the previous chunk's boundary.
     *
     * @param string $buffer Original contiguous buffer at the scanned boundary
     * @return ?array{int, int} Original offset and length to retain, or null until the scanned range reaches the boundary
     */
    public function retainMarkedPrefix(string $buffer): ?array
    {
        $length = strlen($buffer);
        if ((!$this->retainUnmarked && $this->matchedValue === null && !$this->reserveFromStart) || $this->scan !== $length) {
            return null;
        }
        $range = $this->start === null ? null : [$this->start, $length - $this->start];
        if ($this->matchedValue !== null || $this->memberSeen) {
            $this->quoteAt = null;
            $this->memberGap = false;
            $this->retainedPrefix = $range !== null;
        } elseif ($this->quoteAt !== null) {
            $width = $length - $this->quoteAt;
            if ($this->quotePrefixBytes + $width < $this->maxMarkerWidth) {
                $this->quoteRanges[] = [$buffer, $this->quoteAt, $width];
                $this->quotePrefixBytes += $width;
                $this->quoteAt = 0;
            } else {
                $this->quoteRanges = [];
                $this->quotePrefixBytes = 0;
                $this->quoteAt = null;
                $this->quotedMemberValue = false;
            }
        }
        $this->consumed = 0;
        $this->start = $range === null ? null : 0;
        $this->scan = 0;
        $this->end = $this->end === null ? null : 0;
        return $range;
    }

    /** @param string $buffer Remove the consumed prefix once before accepting more bytes */
    public function compact(string &$buffer): void
    {
        if ($this->consumed === 0) {
            return;
        }
        $buffer = substr($buffer, $this->consumed);
        $this->scan -= $this->consumed;
        if ($this->start !== null) {
            $this->start -= $this->consumed;
        }
        if ($this->end !== null) {
            $this->end -= $this->consumed;
        }
        if ($this->quoteAt !== null) {
            $this->quoteAt -= $this->consumed;
        }
        $this->consumed = 0;
    }

    /** @return bool Whether a mixed or marked frame still has to pay for scanning */
    public function scanNeedsReservation(): bool
    {
        return $this->matchedValue !== null || ($this->reserveFromStart && !$this->memberSeen);
    }

    /** @return bool Whether the bounded marker work has finished */
    private function advanceMarker(): bool
    {
        while ($this->markerWork?->valid()) {
            if ($this->scanNeedsReservation() && $this->reserveMarkedOperation !== null
                && ($this->reserveMarkedOperation)($this->markerWork->current()) === null) {
                $this->scanDeferred = true;
                return false;
            }
            $this->markerWork->next();
        }
        $this->markerWork = null;

        return true;
    }

    /**
     * @param string $buffer Original fragment ending the candidate token
     * @param int $position Closing quote of a top-level string
     * @return Generator<int, int> Exact extraction, assembly, decoding and comparison costs
     */
    private function trackMember(string $buffer, int $position): Generator
    {
        $length = $position - $this->quoteAt + 1;
        $width = $length + $this->quotePrefixBytes;
        $expectedValues = $this->quotedMemberValue ? [$this->value, $this->secondValue, ...$this->additionalValues] : [$this->member];
        $matching = null;
        $matched = null;
        foreach ($expectedValues as $expected) {
            if ($expected === null) {
                continue;
            }
            $expectedBytes = strlen($expected);
            if (!$this->quoteEscaped && $this->quoteRanges === []) {
                if ($length === $expectedBytes + 2) {
                    yield $expectedBytes;
                    if (substr_compare($buffer, $expected, $this->quoteAt + 1, $expectedBytes) === 0) {
                        $matched = $expected;
                        break;
                    }
                }
                continue;
            }
            if ($width > self::ESCAPED_CODE_UNIT_BYTES * $expectedBytes + 2) {
                continue;
            }
            if ($matching === null) {
                $parts = [];
                foreach ($this->quoteRanges as [$chunk, $start, $size]) {
                    yield $size;
                    $parts[] = substr($chunk, $start, $size);
                }
                yield $length;
                $token = substr($buffer, $this->quoteAt, $length);
                if ($parts !== []) {
                    $parts[] = $token;
                    yield $width;
                    $token = implode($parts);
                }
                yield $width;
                $decoded = json_decode($token);
                if (!is_string($decoded)) {
                    break;
                }
                $matching = $decoded;
            }
            if (strlen($matching) === $expectedBytes) {
                yield $expectedBytes;
                if ($matching === $expected) {
                    $matched = $expected;
                    break;
                }
            }
        }
        if ($this->quotedMemberValue) {
            $this->matchedValue = $matched;
            $this->memberSeen = true;
            $this->quotedMemberValue = false;
        } else {
            $this->memberGap = $matched !== null;
        }
        $this->quoteAt = null;
        $this->quoteRanges = [];
        $this->quotePrefixBytes = 0;
    }
}
