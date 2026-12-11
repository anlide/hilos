<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** A session's mark and the original shared JSON, kept together by its numbered position. */
final readonly class PeerMarkedPayload
{
    public int $bytes;

    /**
     * @param PeerPreparedPayload $body Shared publication body
     * @param string $after The session's exact original after field, including its trailing comma
     */
    public function __construct(public PeerPreparedPayload $body, public string $after)
    {
        $this->bytes = $body->bytes + strlen($after);
    }

    /**
     * @param string $prefix Opening brace and any reserved sequence / receipt fields
     * @return string Original peer wire line before its delimiter
     */
    public function line(string $prefix = '{'): string
    {
        return implode([$prefix, $this->after, ...$this->body->parts]);
    }

    /**
     * @param string $prefix Numbered fields from the physical writer
     * @param int $offset Bytes already staged from this frame
     * @param int $length Exact room for this portion of the line
     * @return string Original bytes from that range, including the LF when reached
     */
    public function wireSlice(string $prefix, int $offset, int $length): string
    {
        $slice = [];
        foreach ([$prefix, $this->after, ...$this->body->parts, "\n"] as $piece) {
            $size = strlen($piece);
            if ($offset >= $size) {
                $offset -= $size;
                continue;
            }
            $take = min($length, $size - $offset);
            $slice[] = $offset === 0 && $take === $size ? $piece : substr($piece, $offset, $take);
            $offset = 0;
            $length -= $take;
            if ($length === 0) {
                break;
            }
        }
        return implode($slice);
    }

    /**
     * @param string|self $payload Ordinary JSON or a shared body with a session mark
     * @return int Complete, unnumbered JSON byte count
     */
    public static function length(string|self $payload): int
    {
        return is_string($payload) ? strlen($payload) : $payload->bytes;
    }

    /**
     * @param string|self $payload Original storage at a numbered position
     * @return int Bytes owned by this position, excluding the separately retired body
     */
    public static function retainedLength(string|self $payload): int
    {
        return is_string($payload) ? strlen($payload) : strlen($payload->after);
    }
}
