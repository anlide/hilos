<?php

declare(strict_types=1);

namespace Hilos\Log\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\Log\LogAggregatorAgent;
use Hilos\Log\LogBatchSummary;
use Hilos\Log\LogKeySummary;
use Hilos\Log\LogRecentEntry;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogStoreAgent;
use Hilos\Log\LogWorkerSummary;
use Hilos\Log\NodeLogIndex;

/**
 * {@see LogStoreAgent} on one node → the cluster-wide {@see LogAggregatorAgent}: this is my whole
 * store (HIL-755).
 *
 * Sampling and rotation moments stay in epoch seconds internally; toArray/fromArray convert them to/from epoch milliseconds.
 *
 * The wire form of a {@see NodeLogIndex}, and the only thing that crosses between the node that
 * owns a log directory and the one agent that holds the cluster's picture of them all. It carries
 * the index WHOLE and never a difference: a lost frame, a restarted aggregator and an aggregator
 * moved to another node are then all repaired by the next ordinary frame, with no protocol for
 * asking anybody to send everything again.
 *
 * The three kinds of row it carries - batches, keys and worker streams - are laid out by the
 * private helpers below rather than by `toArray()` methods on
 * {@see LogBatchSummary}, {@see LogKeySummary} and {@see LogWorkerSummary}: those are the log's
 * internal read value-objects, and a wire shape hung on them would make every reader of the index
 * a reader of this signal's contract.
 *
 * Every payload key is named after the field it carries, so the wire reads the same as the objects
 * on both ends. {@see self::streamClass} is the one exception, and not by choice: `class` cannot
 * be a class-constant name in PHP.
 *
 * Five of the keys are not measurements at all. A batch carries {@see self::takenAt}, the
 * operator's own confirmation that it has been carried off, and {@see self::carrying}, which says
 * the batch has left the log root but has not reached the archive yet (HIL-870); the index carries
 * {@see self::logDirectory}, the absolute root the node measured (HIL-483),
 * {@see self::takeoutUndoWindowSeconds}, how long that node protects a confirmed batch from its
 * pruner (HIL-759), and {@see self::dueBatchTimestamps}, the retention verdict that node reached
 * over its own archive (HIL-871). All five exist because nobody else can supply them: the
 * confirmation lives in a marker file on that machine, and a page worker holding the cluster
 * picture knows its own log root, its own window and its own settings and no other node's.
 *
 * Four of them are allowed to be absent, all because a node running the previous build says
 * nothing about them: {@see self::dueFromArray()} says why for the verdict, {@see self::carrying}
 * reads as "not being carried" when it is missing, and {@see self::recentFromArray()} reads a
 * missing tail of failures and a missing ring of warnings as empty ones.
 */
final class NodeLogIndexSignalData extends BaseDTO implements UnconfirmedSignalData
{
    /** Payload key: cluster node this index was measured on, absent in a single-node installation. */
    public const string nodeId = 'nodeId';

    /** Payload key: whether the log store could be read at all. */
    public const string available = 'available';

    /** Payload key: UTC epoch milliseconds of the walk this index was built from. */
    public const string sampledAt = 'sampledAt';

    /** Payload key: rotation batches, ascending by timestamp. */
    public const string batches = 'batches';

    /** Payload key: log keys across live and archive, ascending by key. */
    public const string keys = 'keys';

    /** Payload key: worker streams, ascending by key. */
    public const string workers = 'workers';

    /** Payload key: key → bytes written over the last day, null for a window that has not filled. */
    public const string growthBytesPerDay = 'growthBytesPerDay';

    /** Payload key: absolute log root of the reporting node, absent when its environment names none. */
    public const string logDirectory = 'logDirectory';

    /** Payload key: seconds a confirmed batch is protected from the pruner on the reporting node. */
    public const string takeoutUndoWindowSeconds = 'takeoutUndoWindowSeconds';

    /** Payload key: recommended batches in ascending UTC epoch milliseconds. */
    public const string dueBatchTimestamps = 'dueBatchTimestamps';

    /** Payload key: last failures written to the reporting node's live error streams, newest first. */
    public const string recentErrors = 'recentErrors';

    /** Payload key: last warnings the reporting node found in its live streams, newest first; absent from a node predating it. */
    public const string recentWarnings = 'recentWarnings';

    /** Payload key: free bytes on the filesystem holding the reporting node's log root, absent when not known. */
    public const string filesystemFreeBytes = 'filesystemFreeBytes';

    /** Payload key: whole size in bytes of that same filesystem, absent when not known. */
    public const string filesystemTotalBytes = 'filesystemTotalBytes';

    /** Payload key: share of the volume the reporting node keeps free, in percent. */
    public const string freeSpaceThresholdPercent = 'freeSpaceThresholdPercent';

    /** Batch row key: UTC epoch milliseconds of the rotation folder. */
    public const string timestamp = 'timestamp';

    /** Batch row key: number of `agent-*.log` files in the batch. */
    public const string agentFileCount = 'agentFileCount';

    /** Batch row key: summed size in bytes of the agent files. */
    public const string agentBytes = 'agentBytes';

    /** Batch row key: number of `worker-*.log` files in the batch, monopolistic ones apart. */
    public const string workerFileCount = 'workerFileCount';

    /** Batch row key: summed size in bytes of the worker files. */
    public const string workerBytes = 'workerBytes';

    /** Batch row key: number of `worker-monopolistic-*.log` files in the batch. */
    public const string workerMonopolisticFileCount = 'workerMonopolisticFileCount';

    /** Batch row key: summed size in bytes of the worker-monopolistic files. */
    public const string workerMonopolisticBytes = 'workerMonopolisticBytes';

    /** Batch row key: number of daemon files in the batch. */
    public const string daemonFileCount = 'daemonFileCount';

    /** Batch row key: summed size in bytes of the daemon files. */
    public const string daemonBytes = 'daemonBytes';

    /** Batch row key: UTC epoch milliseconds of takeout confirmation, absent while none has. */
    public const string takenAt = 'takenAt';

    /** Batch row key: whether the batch is still on its way from staging into the archive, absent when it is not. */
    public const string carrying = 'carrying';

    /** Key and worker row key: file basename, stable across batches. */
    public const string key = 'key';

    /**
     * Key row key: stream class, one of the {@see LogKeySummary} class values.
     *
     * Named `streamClass` where every other constant here is named after its field, because
     * `class` is reserved as a class-constant name in PHP. The wire key is still `class`.
     */
    public const string streamClass = 'class';

    /** Worker row key: whether the stream is a monopolistic worker. */
    public const string monopolistic = 'monopolistic';

    /** Key and worker row key: whether the key is present among the live files. */
    public const string live = 'live';

    /** Key and worker row key: ascending UTC epoch milliseconds of the batches the key occurs in. */
    public const string batchTimestamps = 'batchTimestamps';

    /** Key and worker row key: summed size in bytes across the live file and every batch. */
    public const string totalBytes = 'totalBytes';

    /** Recent entry row key: instant the line was written, UTC epoch milliseconds. */
    public const string atMs = 'atMs';

    /** Recent entry row key: basename of the live stream the line was read from. */
    public const string stream = 'stream';

    /** Recent entry row key: line text, already cut to the reporting node's limit. */
    public const string message = 'message';

    /** Recent entry row key: frames in the entry's stack trace, absent when the entry carries none. */
    public const string traceFrames = 'traceFrames';

    /**
     * @param string $nodeId Node this index was measured on
     * @param bool $available Whether the log store could be read
     * @param int $sampledAt Epoch seconds of the walk this index was built from
     * @param list<LogBatchSummary> $batches Rotation batches, ascending by timestamp
     * @param list<LogKeySummary> $keys Log keys across live and archive, ascending by key
     * @param list<LogWorkerSummary> $workers Worker streams, ascending by key
     * @param array<string, ?int> $growthBytesPerDay Key → bytes written over the last day, null until the window fills
     * @param ?string $logDirectory Absolute log root of the reporting node, or null when its environment names none
     * @param int $takeoutUndoWindowSeconds Seconds a confirmed batch is protected from the pruner on the reporting node
     * @param list<int> $dueBatchTimestamps Epoch seconds of batches the reporting node's retention rule recommends carrying off, ascending
     * @param list<LogRecentEntry> $recentErrors Last failures written to the reporting node's live error streams, newest first
     * @param list<LogRecentEntry> $recentWarnings Last warnings the reporting node found in its live streams, newest first
     * @param ?int $filesystemFreeBytes Free bytes on the filesystem holding the log root, or null when not known
     * @param ?int $filesystemTotalBytes Whole size of that filesystem in bytes, or null when not known
     * @param ?int $freeSpaceThresholdPercent Share of the volume the node keeps free, or null when it did not say
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly bool $available,
        public readonly int $sampledAt,
        public readonly array $batches,
        public readonly array $keys,
        public readonly array $workers,
        public readonly array $growthBytesPerDay,
        public readonly ?string $logDirectory = null,
        public readonly int $takeoutUndoWindowSeconds = 0,
        public readonly array $dueBatchTimestamps = [],
        public readonly array $recentErrors = [],
        public readonly array $recentWarnings = [],
        public readonly ?int $filesystemFreeBytes = null,
        public readonly ?int $filesystemTotalBytes = null,
        public readonly ?int $freeSpaceThresholdPercent = null,
    ) {
    }

    /**
     * Wraps the index a node just measured for the trip to the aggregator.
     *
     * @param NodeLogIndex $index Index as the owner of the directory holds it
     * @return self Payload carrying that index whole
     */
    public static function fromIndex(NodeLogIndex $index): self
    {
        return new self(
            nodeId: $index->nodeId,
            available: $index->available,
            sampledAt: $index->sampledAt,
            batches: $index->batches,
            keys: $index->keys,
            workers: $index->workers,
            growthBytesPerDay: $index->growthBytesPerDay,
            logDirectory: $index->logDirectory,
            takeoutUndoWindowSeconds: $index->takeoutUndoWindowSeconds,
            dueBatchTimestamps: $index->dueBatchTimestamps,
            recentErrors: $index->recentErrors,
            recentWarnings: $index->recentWarnings,
            filesystemFreeBytes: $index->filesystemFreeBytes,
            filesystemTotalBytes: $index->filesystemTotalBytes,
            freeSpaceThresholdPercent: $index->freeSpaceThresholdPercent,
        );
    }

    /**
     * @return array<string, mixed> Index as it goes out to the aggregator
     */
    public function toArray(): array
    {
        return [
            self::nodeId => $this->nodeId,
            self::available => $this->available,
            self::sampledAt => $this->sampledAt * TimeConstants::MS_PER_SECOND,
            self::batches => array_map(
                static fn (LogBatchSummary $batch): array => self::batchToArray($batch),
                $this->batches,
            ),
            self::keys => array_map(
                static fn (LogKeySummary $key): array => self::keyToArray($key),
                $this->keys,
            ),
            self::workers => array_map(
                static fn (LogWorkerSummary $worker): array => self::workerToArray($worker),
                $this->workers,
            ),
            self::growthBytesPerDay => $this->growthBytesPerDay,
            self::logDirectory => $this->logDirectory,
            self::takeoutUndoWindowSeconds => $this->takeoutUndoWindowSeconds,
            self::dueBatchTimestamps => array_map(
                static fn (int $timestamp): int => $timestamp * TimeConstants::MS_PER_SECOND,
                $this->dueBatchTimestamps,
            ),
            self::recentErrors => array_map(
                static fn (LogRecentEntry $entry): array => self::recentToArray($entry),
                $this->recentErrors,
            ),
            self::recentWarnings => array_map(
                static fn (LogRecentEntry $entry): array => self::recentToArray($entry),
                $this->recentWarnings,
            ),
            self::filesystemFreeBytes => $this->filesystemFreeBytes,
            self::filesystemTotalBytes => $this->filesystemTotalBytes,
            self::freeSpaceThresholdPercent => $this->freeSpaceThresholdPercent,
        ];
    }

    /**
     * Reads a frame back from its wire form.
     *
     * A row that is not an object, and a row or a field the index has no meaning without, are
     * refused rather than filled in: an index that repaired itself here would put figures in the
     * cluster picture that no node ever measured. The due-batch field may be absent because a node
     * predating that key still reports an index worth drawing. The three free-space fields may be
     * absent from older nodes (HIL-869); a node that has them can also say nothing about a
     * filesystem that did not answer.
     *
     * @param array<string, mixed> $data Wire form of one node's index
     * @return static Restored payload
     * @throws InvalidFormatException When a row is not an object, or a field the index has no
     *     meaning without is absent or holds a value of the wrong type
     */
    public static function fromArray(array $data): static
    {
        $nodeId = self::requireString($data, self::nodeId);
        if ($nodeId === '') {
            throw new InvalidFormatException('Log index node id must not be empty');
        }

        $batches = [];
        foreach (self::rows($data, self::batches) as $row) {
            $batches[] = self::batchFromArray($row);
        }

        $keys = [];
        foreach (self::rows($data, self::keys) as $row) {
            $keys[] = self::keyFromArray($row);
        }

        $workers = [];
        foreach (self::rows($data, self::workers) as $row) {
            $workers[] = self::workerFromArray($row);
        }

        return new static(
            nodeId: $nodeId,
            available: self::requireBool($data, self::available),
            sampledAt: intdiv(self::requireInt($data, self::sampledAt), TimeConstants::MS_PER_SECOND),
            batches: $batches,
            keys: $keys,
            workers: $workers,
            growthBytesPerDay: self::growthFromArray($data),
            logDirectory: self::optionalString($data, self::logDirectory),
            takeoutUndoWindowSeconds: self::requireInt($data, self::takeoutUndoWindowSeconds),
            dueBatchTimestamps: self::dueFromArray($data),
            recentErrors: self::recentFromArray($data, self::recentErrors),
            recentWarnings: self::recentFromArray($data, self::recentWarnings),
            filesystemFreeBytes: self::optionalInt($data, self::filesystemFreeBytes),
            filesystemTotalBytes: self::optionalInt($data, self::filesystemTotalBytes),
            freeSpaceThresholdPercent: self::optionalInt($data, self::freeSpaceThresholdPercent),
        );
    }

    /**
     * Unwraps the payload back into the index the aggregator files under the node's slot.
     *
     * @return NodeLogIndex Index as the node measured it
     */
    public function toIndex(): NodeLogIndex
    {
        return new NodeLogIndex(
            nodeId: $this->nodeId,
            available: $this->available,
            sampledAt: $this->sampledAt,
            batches: $this->batches,
            keys: $this->keys,
            workers: $this->workers,
            growthBytesPerDay: $this->growthBytesPerDay,
            logDirectory: $this->logDirectory,
            takeoutUndoWindowSeconds: $this->takeoutUndoWindowSeconds,
            dueBatchTimestamps: $this->dueBatchTimestamps,
            recentErrors: $this->recentErrors,
            recentWarnings: $this->recentWarnings,
            filesystemFreeBytes: $this->filesystemFreeBytes,
            filesystemTotalBytes: $this->filesystemTotalBytes,
            // A node predating the key said nothing about its threshold, and the index carries the
            // framework's own share for it - the same value that node was running on.
            freeSpaceThresholdPercent: $this->freeSpaceThresholdPercent
                ?? LogSettingsCatalog::FREE_SPACE_THRESHOLD_FALLBACK_PERCENT,
        );
    }

    /**
     * Reads one list of rows, refusing anything in it that is not an object.
     *
     * @param array<string, mixed> $data Wire form of one node's index
     * @param string $listKey Payload key holding the list
     * @return list<array<string, mixed>> Rows of that list
     * @throws InvalidFormatException When the list is absent or carries a row that is not an object
     */
    private static function rows(array $data, string $listKey): array
    {
        $rows = [];
        foreach (self::requireArray($data, $listKey) as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Node log index carries a row that is not an object under key ' . $listKey);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param LogBatchSummary $batch Batch to lay out
     * @return array<string, mixed> Batch row
     */
    private static function batchToArray(LogBatchSummary $batch): array
    {
        return [
            self::timestamp => $batch->timestamp * TimeConstants::MS_PER_SECOND,
            self::agentFileCount => $batch->agentFileCount,
            self::agentBytes => $batch->agentBytes,
            self::workerFileCount => $batch->workerFileCount,
            self::workerBytes => $batch->workerBytes,
            self::workerMonopolisticFileCount => $batch->workerMonopolisticFileCount,
            self::workerMonopolisticBytes => $batch->workerMonopolisticBytes,
            self::daemonFileCount => $batch->daemonFileCount,
            self::daemonBytes => $batch->daemonBytes,
            self::takenAt => $batch->takenAt === null ? null : $batch->takenAt * TimeConstants::MS_PER_SECOND,
            self::carrying => $batch->carrying,
        ];
    }

    /**
     * @param array<string, mixed> $row Batch row from the wire
     * @return LogBatchSummary Batch the row describes
     * @throws InvalidFormatException When a field is absent or holds a value of the wrong type
     */
    private static function batchFromArray(array $row): LogBatchSummary
    {
        $takenAt = self::optionalInt($row, self::takenAt);

        return new LogBatchSummary(
            timestamp: intdiv(self::requireInt($row, self::timestamp), TimeConstants::MS_PER_SECOND),
            agentFileCount: self::requireInt($row, self::agentFileCount),
            agentBytes: self::requireInt($row, self::agentBytes),
            workerFileCount: self::requireInt($row, self::workerFileCount),
            workerBytes: self::requireInt($row, self::workerBytes),
            workerMonopolisticFileCount: self::requireInt($row, self::workerMonopolisticFileCount),
            workerMonopolisticBytes: self::requireInt($row, self::workerMonopolisticBytes),
            daemonFileCount: self::requireInt($row, self::daemonFileCount),
            daemonBytes: self::requireInt($row, self::daemonBytes),
            takenAt: $takenAt === null ? null : intdiv($takenAt, TimeConstants::MS_PER_SECOND),
            // Optional, and for the same reason as the due verdict beside it: a node still running
            // the previous build sends a batch row without this key, and a batch nobody said was
            // being carried is a batch sitting in the archive.
            carrying: self::optionalBool($row, self::carrying) ?? false,
        );
    }

    /**
     * @param LogKeySummary $key Key to lay out
     * @return array<string, mixed> Key row
     */
    private static function keyToArray(LogKeySummary $key): array
    {
        return [
            self::key => $key->key,
            self::streamClass => $key->class,
            self::live => $key->live,
            self::batchTimestamps => array_map(
                static fn (int $timestamp): int => $timestamp * TimeConstants::MS_PER_SECOND,
                $key->batchTimestamps,
            ),
            self::totalBytes => $key->totalBytes,
        ];
    }

    /**
     * @param array<string, mixed> $row Key row from the wire
     * @return LogKeySummary Key the row describes
     * @throws InvalidFormatException When a field is absent or holds a value of the wrong type
     */
    private static function keyFromArray(array $row): LogKeySummary
    {
        return new LogKeySummary(
            key: self::requireString($row, self::key),
            class: self::requireString($row, self::streamClass),
            live: self::requireBool($row, self::live),
            batchTimestamps: self::timestampsFromArray($row),
            totalBytes: self::requireInt($row, self::totalBytes),
        );
    }

    /**
     * @param LogWorkerSummary $worker Worker stream to lay out
     * @return array<string, mixed> Worker row
     */
    private static function workerToArray(LogWorkerSummary $worker): array
    {
        return [
            self::key => $worker->key,
            self::monopolistic => $worker->monopolistic,
            self::live => $worker->live,
            self::batchTimestamps => array_map(
                static fn (int $timestamp): int => $timestamp * TimeConstants::MS_PER_SECOND,
                $worker->batchTimestamps,
            ),
            self::totalBytes => $worker->totalBytes,
        ];
    }

    /**
     * @param array<string, mixed> $row Worker row from the wire
     * @return LogWorkerSummary Worker stream the row describes
     * @throws InvalidFormatException When a field is absent or holds a value of the wrong type
     */
    private static function workerFromArray(array $row): LogWorkerSummary
    {
        return new LogWorkerSummary(
            key: self::requireString($row, self::key),
            monopolistic: self::requireBool($row, self::monopolistic),
            live: self::requireBool($row, self::live),
            batchTimestamps: self::timestampsFromArray($row),
            totalBytes: self::requireInt($row, self::totalBytes),
        );
    }

    /**
     * Reads the batch timestamps a key or a worker row carries.
     *
     * @param array<string, mixed> $row Key or worker row from the wire
     * @return list<int> Batch epoch seconds, in the order the row lists them
     * @throws InvalidFormatException When the list is absent or carries something that is not a timestamp
     */
    private static function timestampsFromArray(array $row): array
    {
        $timestamps = [];
        foreach (self::requireArray($row, self::batchTimestamps) as $timestamp) {
            if (!is_int($timestamp)) {
                throw new InvalidFormatException('Node log index carries a batch timestamp that is not an integer');
            }

            $timestamps[] = intdiv($timestamp, TimeConstants::MS_PER_SECOND);
        }

        return $timestamps;
    }

    /**
     * Reads the retention verdict the reporting node arrived at (HIL-871).
     *
     * The one list here that is allowed to be absent, and the reason is a rolling upgrade: a node
     * still running the build before this key existed reports an index without it, and refusing
     * the frame over one unknown line would take that node's whole history off the screen. Absence
     * therefore reads as "recommends nothing", which is also what a node with a fresh archive
     * honestly answers.
     *
     * @param array<string, mixed> $data Wire form of one node's index
     * @return list<int> Epoch seconds of batches the reporting node recommends carrying off, in the order it lists them
     * @throws InvalidFormatException When the key holds something that is not a list of timestamps
     */
    private static function dueFromArray(array $data): array
    {
        $timestamps = [];
        foreach (self::optionalArray($data, self::dueBatchTimestamps) ?? [] as $timestamp) {
            if (!is_int($timestamp)) {
                throw new InvalidFormatException('Node log index carries a due batch timestamp that is not an integer');
            }

            $timestamps[] = intdiv($timestamp, TimeConstants::MS_PER_SECOND);
        }

        return $timestamps;
    }

    /**
     * @param LogRecentEntry $entry Entry of either feed to lay out
     * @return array<string, mixed> Recent entry row
     */
    private static function recentToArray(LogRecentEntry $entry): array
    {
        return [
            self::atMs => $entry->atMs,
            self::stream => $entry->stream,
            self::message => $entry->message,
            self::traceFrames => $entry->traceFrames,
        ];
    }

    /**
     * Reads one feed the reporting node keeps for the overview panel: the tail of failures (HIL-867)
     * or the ring of warnings (HIL-868).
     *
     * Absent reads as an empty feed, for the reason {@see self::dueFromArray()} gives about the
     * verdict beside it: a node still running the build before the key existed says nothing about
     * it, and refusing its frame over that would take its whole store off the cluster picture. The
     * rows themselves are strict once the key is there — a row is a measurement of a line that was
     * really written, and an entry repaired here would point an administrator at a file to open
     * over something nobody logged. Both feeds are read by this one method, since a second reading
     * of the same row would be a second answer to what a row is.
     *
     * @param array<string, mixed> $data Wire form of one node's index
     * @param string $listKey Payload key holding the feed, {@see self::recentErrors} or {@see self::recentWarnings}
     * @return list<LogRecentEntry> Entries in the order the node lists them
     * @throws InvalidFormatException When the key carries a row that is not an object, or a row
     *     with a field absent or of the wrong type
     */
    private static function recentFromArray(array $data, string $listKey): array
    {
        $entries = [];
        foreach (self::optionalArray($data, $listKey) ?? [] as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Node log index carries a recent entry that is not an object under key ' . $listKey);
            }

            $entries[] = new LogRecentEntry(
                atMs: self::requireInt($row, self::atMs),
                stream: self::requireString($row, self::stream),
                message: self::requireString($row, self::message),
                traceFrames: self::optionalInt($row, self::traceFrames),
            );
        }

        return $entries;
    }

    /**
     * Reads the day-growth map, keeping the null a window that has not filled yet reports.
     *
     * The null is the whole point of reading this by hand: it means "we do not know yet", where a
     * zero would claim the key was not written to at all.
     *
     * @param array<string, mixed> $data Wire form of one node's index
     * @return array<string, ?int> Key → bytes written over the last day, or null
     * @throws InvalidFormatException When the map is absent or carries a value that is neither a
     *     byte count nor null
     */
    private static function growthFromArray(array $data): array
    {
        $growth = [];
        foreach (self::requireArray($data, self::growthBytesPerDay) as $key => $bytes) {
            if ($bytes !== null && !is_int($bytes)) {
                throw new InvalidFormatException('Node log index carries a day growth that is neither an integer nor null');
            }

            $growth[(string)$key] = $bytes;
        }

        return $growth;
    }
}
