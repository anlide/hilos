<?php

declare(strict_types=1);

namespace Hilos\Socket\Http;

use Hilos\Constants\HttpConstants;

/** Tracks the byte and line limits of one HTTP request head, including a WebSocket upgrade. */
final class RequestHeadScanner
{
    private const string CARRIAGE_RETURN = "\r";
    private const string LINE_FEED = "\n";

    /** Byte offset immediately after the terminating blank line, once accepted. */
    public private(set) ?int $endOffset = null;

    /** The head exceeded a byte, line or field count limit. */
    public private(set) bool $tooLarge = false;

    private int $scannedBytes = 0;
    private int $completedLines = 0;
    private int $lineBytes = 0;
    private bool $pendingCarriageReturn = false;

    /**
     * Resume scanning the current head. After a successful scan the caller can append incoming bytes to its buffer.
     * A completed or refused head needs no further scanning.
     *
     * @param string $buffer Buffered input starting at the same request line
     * @param string $incoming New bytes that follow the buffer and are still held by the reader
     */
    public function scan(string $buffer, string $incoming = ''): void
    {
        if ($this->endOffset !== null || $this->tooLarge) {
            return;
        }

        $this->scanBytes($buffer, $this->scannedBytes);
        if ($this->endOffset === null && !$this->tooLarge) {
            $this->scanBytes($incoming, 0);
        }
    }

    /**
     * @param string $bytes One input segment
     * @param int $offset Start of the unscanned bytes within the segment
     */
    private function scanBytes(string $bytes, int $offset): void
    {
        $length = strlen($bytes);
        for (; $offset < $length; ++$offset) {
            if (++$this->scannedBytes > HttpConstants::MAX_REQUEST_HEAD_BYTES) {
                $this->tooLarge = true;
                return;
            }

            $byte = $bytes[$offset];
            if ($this->pendingCarriageReturn) {
                $this->pendingCarriageReturn = false;
                if ($byte === self::LINE_FEED) {
                    if ($this->lineBytes === 0 && $this->completedLines > 0) {
                        $this->endOffset = $this->scannedBytes;
                        return;
                    }
                    ++$this->completedLines;
                    $this->lineBytes = 0;
                    continue;
                }
                ++$this->lineBytes;
            }

            if ($byte === self::CARRIAGE_RETURN) {
                $this->pendingCarriageReturn = true;
            } else {
                ++$this->lineBytes;
            }

            // Completed lines include the request line. A new field counts as soon as it has content.
            if ($this->lineBytes > HttpConstants::MAX_REQUEST_HEAD_LINE_BYTES
                || ($this->lineBytes > 0 && $this->completedLines > HttpConstants::MAX_REQUEST_HEADER_FIELDS)
            ) {
                $this->tooLarge = true;
                return;
            }
        }
    }
}
