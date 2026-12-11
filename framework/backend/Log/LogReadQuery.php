<?php

declare(strict_types=1);

namespace Hilos\Log;

use Hilos\Utils\Logger;

/**
 * Immutable request describing one page to read from a single log file (HIL-384).
 *
 * Passed to {@see LogLineReader::read()}. {@see $anchor} picks which end to read from — {@see ANCHOR_HEAD}
 * walks forward from the start, {@see ANCHOR_TAIL} walks backward from the end (the live-tail default) —
 * and {@see $cursor} continues a previous page from the {@see LogLinePage::$nextCursor} it returned; null
 * means start at the anchor's natural end. Up to {@see $limit} lines that pass the optional
 * {@see $levelFilter} (a {@see Logger} `LEVEL_*` value) and {@see $substring} filter are returned.
 * {@see $inheritedLevel} carries the running level across a cut, so a live tail resuming mid-entry keeps
 * the stack trace of an ERROR classified as ERROR (HIL-389). Null asks the reader to find the level from
 * the error-stream name or the entry head at most one read step behind the cut, falling back to INFO
 * (HIL-1025). {@see $maxWindowBytes} caps a backward scan alone and means "read no further back than this":
 * a scan looking for a level a healthy stream rarely holds would otherwise read that stream whole on every
 * pass (HIL-868); null grows the window to the start of the file, as before. {@see $stillWritten} says
 * whether the file is still being written: then a trailing fragment without a newline is not a line yet, and a
 * backward read names where the last whole line ends ({@see LogLinePage::$endCursor}) — the position a
 * follower starts from (HIL-2564). {@see $fileId} names the file {@see $cursor} was measured in — the
 * {@see LogLinePage::$fileId} of the page that gave it: a rotation may have put another file under the same name
 * since, and a read that finds another file there answers {@see LogLinePage::replaced()} (HIL-2566). Internal read
 * value-object, not a signal payload.
 */
final class LogReadQuery
{
    /** Read forward from the start of the file (or from {@see $cursor}). */
    public const string ANCHOR_HEAD = 'head';

    /** Read backward from the end of the file (or from {@see $cursor}); the live-tail default. */
    public const string ANCHOR_TAIL = 'tail';

    /**
     * @param string $anchor Which end to read from: {@see ANCHOR_HEAD} or {@see ANCHOR_TAIL}
     * @param ?int $cursor Byte offset to continue from (a prior {@see LogLinePage::$nextCursor}), or null to start at the anchor's natural end
     * @param int $limit Maximum number of matched lines to return (clamped to at least 1 by the reader)
     * @param ?string $levelFilter Keep only lines of this level (a {@see Logger} `LEVEL_*` value), or null for any level
     * @param ?string $substring Keep only lines containing this text, or null/empty for no substring filter
     * @param ?string $inheritedLevel Entry level (a {@see Logger} `LEVEL_*` value) inherited from the page before this
     *     one, so a continuation opening this page keeps its entry's level; null asks the reader to detect the level
     *     from the stream or one read step behind the cut and then fall back to {@see Logger::LEVEL_INFO}
     * @param ?int $maxWindowBytes Furthest a backward scan reads back from where it starts, in bytes, or null to grow
     *     to the start of the file; ignored by a forward read
     * @param ?int $headEnd Exclusive byte position already measured for a forward read, or null to use the open file size
     * @param bool $stillWritten True when the file is still being written: a trailing fragment without a newline is not a
     *     line, and a backward read names where the last whole line ends ({@see LogLinePage::$endCursor}); false when the
     *     file is final, so a trailing fragment without a newline is its last line. A forward read
     *     ({@see ANCHOR_HEAD}) behaves as if this were true whatever it says: whether the trailing fragment of a
     *     forward read is final is decided by the held file, not by the query ({@see LogHeldFile::isFinal()},
     *     {@see LogLineReader::readHeld()}, HIL-2565)
     * @param ?string $fileId Label of the file {@see $cursor} was measured in (the {@see LogLinePage::$fileId} of the page
     *     that gave it), or null to read whatever file is under the name; a read finding another file there answers
     *     {@see LogLinePage::replaced()}
     */
    public function __construct(
        public readonly string $anchor,
        public readonly ?int $cursor = null,
        public readonly int $limit = 200,
        public readonly ?string $levelFilter = null,
        public readonly ?string $substring = null,
        public readonly ?string $inheritedLevel = null,
        public readonly ?int $maxWindowBytes = null,
        public readonly ?int $headEnd = null,
        public readonly bool $stillWritten = false,
        public readonly ?string $fileId = null,
    ) {
    }
}
