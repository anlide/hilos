<?php

declare(strict_types=1);

namespace Hilos\Log;

use Hilos\Utils\Logger;

/**
 * Immutable result of one {@see LogLineReader::read()} call (HIL-384).
 *
 * Carries the matched {@see LogLine} slice plus the cursor to fetch the adjacent page. A missing or
 * unreadable file, or a path rejected by the traversal guard, is part of the result rather than an
 * exception: {@see unavailable()} sets {@see $readable} false and returns no lines, mirroring the
 * unavailable state the store enumeration API ({@see LogStoreSnapshot}) uses. Internal read
 * value-object, not a signal payload.
 *
 * {@see $nextCursor} answers "is there another page" and is null at the end of the file, so a live tail
 * cannot follow it; {@see $endCursor} and {@see $endLevel} answer "where did this read stop, and what
 * level does the next line inherit". A readable forward read always fills the cursor; it fills the
 * level after consuming a complete line or when the query supplied one (HIL-389, HIL-1025). A backward read
 * fills the cursor only for a file still being written ({@see LogReadQuery::$stillWritten}) and from its end,
 * where it names the end of the last whole line, and never fills the level; a backward read of a final file or
 * from a cursor, and an unavailable file, leave both null, and so does a read of a file still being written
 * whose ceiling ({@see LogReadQuery::$maxWindowBytes}) stops short of the file's start with no line end in
 * reach (HIL-2564).
 *
 * {@see $fileId} is the label `"<dev>:<ino>"` of the file this read opened, taken from the same opening the lines
 * come from: every readable page carries it, so a cursor can travel with the file it was measured in
 * ({@see LogReadQuery::$fileId}). {@see $replaced} says the query named another file than the one now under the
 * name — a rotation put a new file there — so nothing was read: offsets measured in one file mean nothing in
 * another ({@see replaced()}, HIL-2566).
 */
final class LogLinePage
{
    /**
     * @param bool $readable Whether the requested file could be read
     * @param list<LogLine> $lines Matched lines in file (chronological) order, up to the query limit
     * @param ?int $nextCursor Byte offset to pass back as {@see LogReadQuery::$cursor} for the adjacent page, or null when none remain
     * @param bool $hasMore Whether an older matching line remains before this page, for a backward tail scan: it
     *     looks one match past the page to answer, so the flag is exact — unless {@see LogReadQuery::$maxWindowBytes}
     *     stopped the scan first, which cannot know and answers true with the window's boundary as the cursor. A
     *     forward read carries a weaker promise — it stopped on the limit with bytes still unread, which under a
     *     filter need not hold another match
     * @param ?int $endCursor Byte offset just past the last complete line this read consumed, or null when the
     *     read does not track one: a backward read of a final file or from a cursor, a read of a file still being
     *     written whose ceiling stops short of its start with no line end in reach, or an unavailable file
     * @param ?string $endLevel Running entry level (a {@see Logger} `LEVEL_*` value) at {@see $endCursor}, to be
     *     passed back as {@see LogReadQuery::$inheritedLevel}; null when {@see $endCursor} is null, the read went
     *     backward, or a forward read received no inherited level and consumed no complete line
     * @param ?string $fileId Label `"<dev>:<ino>"` of the file this read opened, or null for an unavailable file
     * @param bool $replaced Whether the query named another file than the one under the name, so nothing was read
     */
    public function __construct(
        public readonly bool $readable,
        public readonly array $lines,
        public readonly ?int $nextCursor,
        public readonly bool $hasMore,
        public readonly ?int $endCursor = null,
        public readonly ?string $endLevel = null,
        public readonly ?string $fileId = null,
        public readonly bool $replaced = false,
    ) {
    }

    /**
     * Empty page for a missing/unreadable file or a path outside the traversal guard.
     *
     * @return self Page with {@see $readable} false, no lines and neither cursor
     */
    public static function unavailable(): self
    {
        return new self(false, [], null, false, null, null);
    }

    /**
     * Empty page for a query whose cursor was measured in another file than the one now under the name.
     *
     * @param string $fileId Label of the file the read found under the name
     * @return self Readable page with no lines and neither cursor, carrying that label and {@see $replaced} true
     */
    public static function replaced(string $fileId): self
    {
        return new self(true, [], null, false, null, null, $fileId, true);
    }

    /**
     * The same page, labeled with the file it was read from.
     *
     * @param string $fileId Label `"<dev>:<ino>"` of the file the read opened
     * @return self Copy of this page carrying that label
     */
    public function withFileId(string $fileId): self
    {
        return new self(
            $this->readable,
            $this->lines,
            $this->nextCursor,
            $this->hasMore,
            $this->endCursor,
            $this->endLevel,
            $fileId,
            $this->replaced,
        );
    }
}
