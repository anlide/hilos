<?php

declare(strict_types=1);

namespace Hilos\Pages\Logs\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Log\LogLineReader;
use Hilos\Utils\Logger;

/**
 * DTO for the logs_read_lines action payload: which file, on which node, and which slice of it.
 *
 * The file is named STRUCTURALLY - a source, a batch stamp and a stream name - and never as a
 * path: the backend assembles the path under the log root, so a browser cannot name a place in
 * the file system at all. The reader's traversal guard stays as the second line, not the first.
 *
 * Read direction is not carried. The first page and the Earlier button read backwards from the
 * tail, and a read opened on an anchor ({@see self::anchorAtMs}, HIL-868) reads forward from the
 * entry it names: the anchor already says which way, and a direction field would be a second
 * opinion about it. An anchor starts a page and a cursor continues one, so a request carrying
 * both is refused rather than resolved by guesswork.
 *
 * A cursor into the live file travels with the label of the file it was measured in
 * ({@see self::fileId}, HIL-2566): a rotation puts a new file under the live name, and the old
 * offset means nothing in it. The label is the one the page that gave the cursor carried, opaque
 * to the browser; the reader compares it with what it opens and answers a stranger with an empty
 * page flagged as rotated. A batch file is final, so its offsets stay true even when a move to
 * another volume gives it a new inode, and the label is dropped there.
 */
final class LogsReadLinesActionDTO extends ActionPayloadDTO
{
    /** Source value: the live log file at the root of the log directory. */
    public const string SOURCE_LIVE = 'live';

    /** Source value: a file inside one rotated batch under the archive subdirectory. */
    public const string SOURCE_BATCH = 'batch';

    /** Payload key: id of the node owning the file, empty for this node. */
    public const string nodeId = 'nodeId';

    /** Payload key: which half of the store to read, {@see SOURCE_LIVE} or {@see SOURCE_BATCH}. */
    public const string source = 'source';

    /** Payload key: UTC epoch milliseconds of the rotated batch, required when the source is a batch. */
    public const string batchTimestamp = 'batchTimestamp';

    /** Payload key: file name of the stream inside the source, for example `worker-0.log`. */
    public const string stream = 'stream';

    /** Payload key: keep only lines of this level, a {@see Logger} `LEVEL_*` value. */
    public const string level = 'level';

    /** Payload key: keep only lines containing this text. */
    public const string substring = 'substring';

    /** Payload key: byte offset the previous page ended at, absent on the first page. */
    public const string cursor = 'cursor';

    /** Payload key: unix milliseconds of the entry to open the file on, absent for a read from the tail (HIL-868). */
    public const string anchorAtMs = 'anchorAtMs';

    /** Payload key: label `"<dev>:<ino>"` of the live file the cursor was measured in, absent without a cursor (HIL-2566). */
    public const string fileId = 'fileId';

    public const array SECRET_FIELDS = [];

    /**
     * @param string $nodeId Id of the node owning the file, empty for this node
     * @param string $source Which half of the store to read
     * @param ?int $batchTimestamp Internal epoch seconds of the rotated batch, or null for the live source
     * @param string $stream File name of the stream inside the source
     * @param ?string $level Level filter, or null for any level
     * @param ?string $substring Substring filter, or null for no substring filter
     * @param ?int $cursor Byte offset to continue from, or null for the first page
     * @param ?int $anchorAtMs Unix milliseconds of the entry to open the file on, or null for a read from the tail
     * @param ?string $fileId Label of the live file the cursor was measured in, or null without a cursor or for a batch
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $source,
        public readonly ?int $batchTimestamp,
        public readonly string $stream,
        public readonly ?string $level,
        public readonly ?string $substring,
        public readonly ?int $cursor,
        public readonly ?int $anchorAtMs = null,
        public readonly ?string $fileId = null,
    ) {
    }

    /**
     * @return string Action name constant
     */
    public function getAction(): string
    {
        return HilosSignalConstants::LOGS_READ_LINES;
    }

    /**
     * Reads and validates one read request.
     *
     * Everything checked here is checked because the owner on the other node cannot check it
     * for the browser: it answers on a socket it does not hold, so a request that makes no
     * sense must fail here, correlated, rather than travel and come back as an empty page.
     *
     * @param array<string, mixed> $data Raw payload (may contain a FIELD_DATA wrapper)
     * @return static Instance
     * @throws InvalidFormatException When the source, the stream, the batch stamp, the level, the
     *     cursor or the anchor is absent where required, holds a value the reader cannot act on, or
     *     the cursor and the anchor arrive together; or when a live read's file label is empty, comes
     *     without a cursor, or a cursor into the live file comes without one
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            $inner = [];
        }

        $source = self::requireString($inner, self::source);
        if ($source !== self::SOURCE_LIVE && $source !== self::SOURCE_BATCH) {
            throw new InvalidFormatException("Unknown log source: {$source}");
        }

        $batchTimestamp = self::optionalInt($inner, self::batchTimestamp);
        if ($source === self::SOURCE_BATCH && $batchTimestamp === null) {
            throw new InvalidFormatException('A batch source names the batch it reads');
        }
        if ($batchTimestamp !== null && $batchTimestamp < 0) {
            throw new InvalidFormatException('Batch timestamp precedes the epoch');
        }

        if ($batchTimestamp !== null && $batchTimestamp % TimeConstants::MS_PER_SECOND !== 0) {
            throw new InvalidFormatException('Batch timestamp must name a whole second in epoch milliseconds');
        }

        $stream = trim(self::requireString($inner, self::stream));
        if ($stream === '') {
            throw new InvalidFormatException('A read names the stream it reads');
        }

        $level = self::optionalString($inner, self::level);
        if ($level !== null && !LogLineReader::isKnownLevel($level)) {
            throw new InvalidFormatException("Unknown log level: {$level}");
        }

        $cursor = self::optionalInt($inner, self::cursor);
        if ($cursor !== null && $cursor < 0) {
            throw new InvalidFormatException('Cursor precedes the start of the file');
        }

        $anchorAtMs = self::optionalInt($inner, self::anchorAtMs);
        if ($anchorAtMs !== null && $anchorAtMs < 0) {
            throw new InvalidFormatException('Anchor precedes the epoch');
        }
        if ($anchorAtMs !== null && $cursor !== null) {
            throw new InvalidFormatException('A read either continues a page from a cursor or opens one on an anchor, not both');
        }

        $fileId = self::optionalString($inner, self::fileId);
        if ($source === self::SOURCE_LIVE) {
            if ($fileId !== null && trim($fileId) === '') {
                throw new InvalidFormatException('A file id names a file');
            }
            if ($fileId !== null && $cursor === null) {
                throw new InvalidFormatException('A file id continues a page from a cursor');
            }
            if ($cursor !== null && $fileId === null) {
                throw new InvalidFormatException('A cursor into the live file travels with the file it was measured in');
            }
        }

        return new static(
            nodeId: self::requireString($inner, self::nodeId),
            source: $source,
            // The live source has no batch to name, and a stamp sent beside it would be a second
            // opinion about which file this is. It is dropped, not carried and ignored.
            batchTimestamp: $source === self::SOURCE_BATCH ? intdiv($batchTimestamp, TimeConstants::MS_PER_SECOND) : null,
            stream: $stream,
            level: $level,
            substring: self::optionalString($inner, self::substring),
            cursor: $cursor,
            anchorAtMs: $anchorAtMs,
            // A batch file is final, so its offsets hold whatever inode a move gives it, and a label
            // sent beside it would be a second opinion about which file this is. It is dropped, not
            // carried and ignored.
            fileId: $source === self::SOURCE_LIVE ? $fileId : null,
        );
    }

    /**
     * @return array<string, mixed> Data naming the file and the slice of it to read
     */
    public function toArray(): array
    {
        return [
            self::nodeId => $this->nodeId,
            self::source => $this->source,
            self::batchTimestamp => $this->batchTimestamp === null ? null : $this->batchTimestamp * TimeConstants::MS_PER_SECOND,
            self::stream => $this->stream,
            self::level => $this->level,
            self::substring => $this->substring,
            self::cursor => $this->cursor,
            self::anchorAtMs => $this->anchorAtMs,
            self::fileId => $this->fileId,
        ];
    }
}
