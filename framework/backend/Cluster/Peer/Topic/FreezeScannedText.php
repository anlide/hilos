<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\Snapshot\RtWork;

/** Original wire string and the nonblank verdict recorded as its fragments were read. */
final readonly class FreezeScannedText
{
    /**
     * @param string $value Fully decoded original string
     * @param bool $hasText Whether it has a character outside the trim set
     */
    public function __construct(public string $value, public bool $hasText)
    {
    }

    /**
     * @param string|self $value Local string or prepared wire text
     * @return ?string Original string if nonblank
     */
    public static function nonBlank(string|self $value): ?string
    {
        if ($value instanceof self) {
            return $value->hasText ? $value->value : null;
        }

        return trim($value) !== '' ? $value : null;
    }

    /**
     * @param string $left First exact identity
     * @param string $right Second exact identity
     * @return Generator<int, int, mixed, bool> Work before touching each fragment, then whether the values match
     */
    public static function equal(string $left, string $right): Generator
    {
        $length = strlen($left);
        if ($length !== strlen($right)) {
            yield 0;
            return false;
        }
        $size = FreezePayloadRetirement::BYTES_PER_STEP;
        for ($offset = 0; $offset < $length; $offset += $size) {
            $bytes = min($size, $length - $offset);
            yield $bytes;
            $part = substr($right, $offset, $bytes);
            yield $bytes;
            if (substr_compare($left, $part, $offset, $bytes) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param RtRowReader $reader Immutable text
     * @return Generator<int, RtWork, int, string> Original bytes assembled in paid fragments
     * @throws InvalidFormatException When the value is not text
     */
    public static function readRow(RtRowReader $reader): Generator
    {
        $cursor = $reader->text();
        $text = '';
        while (($part = yield from $cursor->advance()) !== null) {
            $length = strlen($part);
            for ($offset = 0; $offset < $length; $offset += $bytes) {
                $bytes = yield new RtWork($length - $offset);
                $text .= $bytes === $length ? $part : substr($part, $offset, $bytes);
            }
        }

        return $text;
    }

    /**
     * @param RtRowReader $installed Immutable text from the local RT row
     * @param string $expected Already decoded identity
     * @return Generator<int, RtWork, int, bool> Bounded exact comparison of the two sources
     * @throws InvalidFormatException When the row leaf is not text
     */
    public static function matchesRow(RtRowReader $installed, string $expected): Generator
    {
        $cursor = $installed->text();
        $expectedLength = strlen($expected);
        $offset = 0;
        while (($part = yield from $cursor->advance()) !== null) {
            $length = strlen($part);
            if ($length > $expectedLength - $offset) {
                return false;
            }
            for ($compared = 0; $compared < $length; $compared += $bytes, $offset += $bytes) {
                $bytes = yield new RtWork($length - $compared);
                $slice = substr($expected, $offset, $bytes);
                $granted = yield new RtWork($bytes);
                if ($granted === $bytes) {
                    if (substr_compare($part, $slice, $compared, $bytes) !== 0) {
                        return false;
                    }
                    continue;
                }

                // A divisible RT allowance can run out inside the comparison.
                for ($checked = 0; $checked < $bytes; ++$checked) {
                    if ($granted === 0) {
                        $granted = yield new RtWork($bytes - $checked);
                    }
                    if ($part[$compared + $checked] !== $slice[$checked]) {
                        return false;
                    }
                    --$granted;
                }
            }
        }

        return $offset === $expectedLength;
    }

    /**
     * @param string $left First byte string in display order
     * @param string $right Second byte string in display order
     * @return Generator<int, int, mixed, int> Same order as strcmp with paid prefix visits
     */
    public static function order(string $left, string $right): Generator
    {
        $length = min(strlen($left), strlen($right));
        $size = intdiv(FreezePayloadRetirement::BYTES_PER_STEP, 2);
        for ($offset = 0; $offset < $length; $offset += $size) {
            $bytes = min($size, $length - $offset);
            yield $bytes * 2;
            $order = strcmp(substr($left, $offset, $bytes), substr($right, $offset, $bytes));
            if ($order !== 0) {
                return $order;
            }
        }
        return strlen($left) <=> strlen($right);
    }
}
