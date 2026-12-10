<?php

declare(strict_types=1);

namespace Hilos\Socket;

use Hilos\Constants\SocketConstants;
use Hilos\Socket\Exception\Base\MessageTooLongException;

/** Structural JSON and LF positions on one input stream, preserved across incomplete reads and parser yields. */
final class JsonFrameCursor
{
    public private(set) int $consumed = 0;
    private int $scan = 0;
    private ?int $start = null;
    private ?int $end = null;
    private int $depth = 0;
    private bool $inString = false;
    private bool $escaped = false;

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
        while ($this->end === null && $this->scan < $length) {
            if ($this->escaped) {
                ++$this->scan;
                $this->escaped = false;
                continue;
            }
            $this->scan += strcspn($buffer, '{}[]"\\', $this->scan);
            if ($this->scan === $length) {
                break;
            }
            $position = $this->scan++;
            $char = $buffer[$position];
            if ($char === '\\') {
                $this->escaped = true;
            } elseif ($char === '"') {
                $this->inString = !$this->inString;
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
        return $this->end !== null && $this->end < $length && $buffer[$this->end] === "\n";
    }

    /**
     * @param string $buffer Input containing the complete frame
     * @return string Original frame bytes, excluding leading junk and LF
     */
    public function take(string $buffer): string
    {
        $message = substr($buffer, $this->start, $this->end - $this->start);
        $this->consumed = $this->end + 1;
        $this->scan = $this->consumed;
        $this->start = null;
        $this->end = null;
        return $message;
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
        $this->consumed = 0;
    }
}
