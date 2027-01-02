<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsChangedSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Utils\Helpers\RandomHelper;
use Throwable;

/**
 * The one writer of raw analytics facts, wherever policy places it in the cluster (HIL-1155).
 *
 * Its worker receives the node register before start. Every online node is initially waiting;
 * later a ready notice or a changed online register row makes it waiting. It reads one whole file
 * from a waiting node, then visits the next node in id order. Files of one node stay in sequence;
 * there is no order between nodes. An offline or silent node keeps its files on disk while other
 * nodes proceed. A database failure pauses only that node, with its failed file ahead of later
 * files. Loading is blocking, so this agent has a monopolistic worker.
 * It carries the journal reader's omitted-line count across portions of one file, and the loader
 * writes that count and its own skips as loss rows in the file's transaction.
 *
 * It also keeps how far each node's journal is proven to be loaded (HIL-2845). Every known node has
 * a row and a key of the current exchange, drawn anew by every writer and for every node that comes
 * back (`RandomHelper::hex()`, the tolerant axis: the key only has to differ from the ones before it).
 * Reads and confirmations carry it, the journal reports under it, and a report under another key
 * moves nothing. A file that vanished without a receipt stops the proven moment of its node, not the
 * loading: later files go on, and the missing one is asked for again until its receipt is proven.
 *
 * See docs/agents/architecture/analytics.md, Across Nodes.
 */
final class AnalyticsWriterAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS_WRITER;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::ANALYTICS_JOURNAL_PORTION => AnalyticsJournalPortionSignalData::class,
        HilosSignalConstants::ANALYTICS_JOURNAL_READY => AnalyticsJournalReadySignalData::class,
        HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS => AnalyticsJournalProgressSignalData::class,
    ];

    /** @var list<string> The node register is the authority for membership and connectivity. */
    public const array READS_RT = [HilosClusterNode::RT_COLLECTION];

    public const int READ_TIMEOUT_MS = 10000;
    public const int RETRY_MIN_MS = 5000;
    public const int RETRY_MAX_MS = 60000;

    /** Bytes of an exchange key, whose hex form {@see AnalyticsJournalCheckpoint::isWatchKey()} expects */
    private const int WATCH_KEY_BYTES = 16;

    private AnalyticsStore $store;

    private AnalyticsJournalLoader $loader;

    /** @var array<string, true> Nodes that may have ready files */
    private array $waitingNodes = [];

    /** @var array<string, array{bool, float}> Last online and lastSeen value observed for each node */
    private array $seenRows = [];

    /** @var ?string Node with an outstanding read, null when free */
    private ?string $readingNode = null;

    /** @var string File being read, or the oldest-ready sentinel before its first answer */
    private string $file = AnalyticsJournalReadSignalData::OLDEST_READY;

    /** @var list<string> Lines of the current file */
    private array $lines = [];

    /** @var int Oversized lines omitted across portions of the current file */
    private int $passedOver = 0;

    /** @var int Offset of the outstanding read */
    private int $offset = 0;

    /** @var int Moment the outstanding read was sent, in milliseconds */
    private int $askedAtMs = 0;

    /** @var ?string Key the outstanding read carried, null when it carried none */
    private ?string $readingKey = null;

    /** @var ?string Node at which the last file read began, for round-robin selection */
    private ?string $lastStartedNode = null;

    /** @var array<string, AnalyticsWriterNodePause> Database retry state, by node */
    private array $pauses = [];

    /** @var array<string, true> Nodes whose silence has already been logged */
    private array $silentNodes = [];

    /** @var array<string, string> Key of the current exchange by node, once it stands in the database */
    private array $watchKeys = [];

    /** @var array<string, true> Nodes waiting for a fresh key */
    private array $unkeyedNodes = [];

    /** @var bool Whether this writer took over the nodes an earlier one had stored */
    private bool $tookOver = false;

    /** @var array<string, AnalyticsWriterNodePause> Next look for the file each proven moment stands before, by node */
    private array $gapChecks = [];

    /** @var array<string, list<string>> Files that vanished while an earlier one was still missing, by node */
    private array $laterGaps = [];

    /** @var ?int Earliest moment to write progress again after a failure, null while it is written */
    private ?int $progressRetryAtMs = null;

    /** @var ?int Current pause of writing progress, null while it is written */
    private ?int $progressDelayMs = null;

    /**
     * Opens the loader and marks every online node as worth asking after this start.
     *
     * The first step gives every known node a fresh key; until then no report of progress is taken.
     */
    public function onStart(): void
    {
        $this->store = new AnalyticsStore();
        $this->loader = new AnalyticsJournalLoader($this->store);
        $this->refreshNodes();
    }

    /**
     * Reconciles membership and asks at most one node for a file or a portion.
     *
     * @throws InvalidArgumentException When a read cannot be named
     */
    public function onTick(): void
    {
        $this->step(self::nowMs());
    }

    /**
     * Drives one short scheduling step with a caller-supplied clock.
     *
     * @param int $nowMs Moment of this step, in milliseconds
     * @throws InvalidArgumentException When a read cannot be named
     */
    public function step(int $nowMs): void
    {
        $online = $this->refreshNodes();
        $this->openExchanges($nowMs);
        if ($this->readingNode !== null) {
            if (!isset($online[$this->readingNode])) {
                $this->releaseRead();
            } elseif ($nowMs - $this->askedAtMs >= self::READ_TIMEOUT_MS) {
                $node = $this->readingNode;
                $this->releaseRead();
                if (!isset($this->silentNodes[$node])) {
                    $this->silentNodes[$node] = true;
                    $this->logAgentWarning("Analytics writer: node {$node} does not answer, its files wait");
                }
            } else {
                return;
            }
        }

        $nodes = array_map(strval(...), array_keys($this->waitingNodes + $this->gapChecks));
        sort($nodes, SORT_STRING);
        $ordered = $this->lastStartedNode === null
            ? $nodes
            : [...array_filter($nodes, fn(string $node): bool => $node > $this->lastStartedNode),
                ...array_filter($nodes, fn(string $node): bool => $node <= $this->lastStartedNode)];
        foreach ($ordered as $node) {
            if (!isset($online[$node]) || (($this->pauses[$node]->atMs ?? 0) > $nowMs)) {
                continue;
            }

            $file = $this->pauses[$node]->file ?? $this->takeDueGapCheck($node, $nowMs)
                ?? (isset($this->waitingNodes[$node]) ? AnalyticsJournalReadSignalData::OLDEST_READY : null);
            if ($file !== null) {
                $this->ask($node, $file, 0, $nowMs);

                return;
            }
        }
    }

    /**
     * Nothing owned to release: a new writer reads an unfinished file again.
     */
    public function onStop(): void
    {
        // No-op.
    }

    /**
     * Takes the journal's answer, its notice of a ready file or its report of progress.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the signal has no owner here
     * @throws InvalidAgentSignalPayloadException When the payload does not match its declaration
     * @throws InvalidArgumentException When the next read or confirmation cannot be named
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::ANALYTICS_JOURNAL_PORTION:
                $payload = $data->data;
                if (!$payload instanceof AnalyticsJournalPortionSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsJournalPortionSignalData::class, $payload);
                }

                $this->applyPortion($payload, self::nowMs());

                return;

            case HilosSignalConstants::ANALYTICS_JOURNAL_READY:
                $payload = $data->data;
                if (!$payload instanceof AnalyticsJournalReadySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsJournalReadySignalData::class, $payload);
                }

                $this->applyReady($payload, self::nowMs());

                return;

            case HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS:
                $payload = $data->data;
                if (!$payload instanceof AnalyticsJournalProgressSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsJournalProgressSignalData::class, $payload);
                }

                $this->applyProgress($payload, self::nowMs());

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Makes the sender waiting; a restarted journal may have lost its outstanding read.
     *
     * @param AnalyticsJournalReadySignalData $ready Notice from the node
     * @param int $nowMs Moment it arrived, in milliseconds
     * @throws InvalidArgumentException When a repeated read cannot be named
     */
    public function applyReady(AnalyticsJournalReadySignalData $ready, int $nowMs): void
    {
        $node = $ready->nodeId;
        $this->waitingNodes[$node] = true;
        if ($this->readingNode === $node) {
            $this->ask($node, $this->file, $this->offset, $nowMs);
        }
    }

    /**
     * Accepts only the node, file and offset currently asked for.
     *
     * @param AnalyticsJournalPortionSignalData $portion Portion from a node
     * @param int $nowMs Moment it arrived, in milliseconds
     * @throws InvalidArgumentException When the next read or confirmation cannot be named
     */
    public function applyPortion(AnalyticsJournalPortionSignalData $portion, int $nowMs): void
    {
        $node = $portion->nodeId;
        if (
            $this->readingNode !== $node
            || $portion->offset !== $this->offset
            || ($this->file !== AnalyticsJournalReadSignalData::OLDEST_READY && $portion->file !== $this->file)
        ) {
            return;
        }

        if (isset($this->silentNodes[$node])) {
            unset($this->silentNodes[$node]);
            $this->logAgentInfo("Analytics writer: node {$node} answers again");
        }

        if ($portion->file === AnalyticsJournalPortionSignalData::NO_READY_FILE) {
            unset($this->waitingNodes[$node]);
            $this->releaseRead();

            return;
        }

        if ($portion->gone) {
            $this->releaseRead();
            $this->settleVanished($node, $portion->file, $nowMs);

            return;
        }

        $this->file = $portion->file;
        array_push($this->lines, ...$portion->lines);
        $this->passedOver += $portion->passedOver;
        if (!$portion->complete) {
            $this->ask($node, $this->file, $portion->nextOffset, $nowMs);

            return;
        }

        $this->load($node, $nowMs);
    }

    /**
     * Moves the proven moment of a node, if the report belongs to its current exchange.
     *
     * Nothing of a report is remembered: one that could not be stored is replaced by the next. A
     * report of another exchange makes the node waiting, and its next read names the current key;
     * the outstanding read, its deadline and a pause stay as they are.
     *
     * @param AnalyticsJournalProgressSignalData $progress Report of a node
     * @param int $nowMs Moment it arrived, in milliseconds
     */
    public function applyProgress(AnalyticsJournalProgressSignalData $progress, int $nowMs): void
    {
        $node = $progress->nodeId;
        if ($progress->watchKey !== ($this->watchKeys[$node] ?? null)) {
            $this->waitingNodes[$node] = true;

            return;
        }

        // A file the node is paused at may have vanished, and the database does not know it yet.
        if (isset($this->pauses[$node]) || ($this->progressRetryAtMs ?? 0) > $nowMs) {
            return;
        }

        try {
            $this->store->confirmProgress($node, $progress->watchKey, $progress->throughTs, $progress->quiet, $nowMs);
            if (!$this->store->isCurrentExchange($node, $progress->watchKey)) {
                $this->waitingNodes[$node] = true;
            }
        } catch (HilosException $failure) {
            $this->holdProgress($nowMs, $failure);

            return;
        }

        $this->resumeProgress();
    }

    /**
     * Loads one file, or pauses just its node after a database failure.
     *
     * @param string $node Node whose file was read
     * @param int $nowMs Moment of the load, in milliseconds
     * @throws InvalidArgumentException When the confirmation cannot be named
     */
    private function load(string $node, int $nowMs): void
    {
        $file = $this->file;
        $lines = $this->lines;
        $passedOver = $this->passedOver;
        $watchKey = $this->readingKey;
        $this->releaseRead();

        try {
            $outcome = $this->loader->load($node, $file, $lines, $passedOver);
        } catch (HilosException $failure) {
            $this->pauseNode($node, $file, $nowMs, "loading {$file} failed", $failure->getMessage());

            return;
        }

        if (isset($this->pauses[$node])) {
            $this->logAgentInfo("Analytics writer: node {$node} takes files again, {$file} loaded");
            unset($this->pauses[$node]);
        }

        try {
            $this->settleGap($node, $file, $nowMs);
        } catch (HilosException $failure) {
            // The receipt stands: the next look for this file finds it gone and proven.
            $this->logAgentError("Analytics writer: node {$node} still misses {$file}, which is loaded: " . $failure->getMessage());
        }

        if ($outcome->skippedCount() > 0) {
            $reasons = [];
            foreach ($outcome->skipped as $reason => $count) {
                $reasons[] = "{$reason} {$count}";
            }

            $this->logAgentWarning(
                "Analytics writer: {$file} loaded with {$outcome->skippedCount()} of {$outcome->recordCount} record(s) passed over: "
                . implode(', ', $reasons),
            );
        }

        $this->sendToAgent(
            HilosSignalConstants::ANALYTICS_JOURNAL_LOADED,
            new AnalyticsJournalLoadedSignalData(nodeId: $node, file: $file, watchKey: $watchKey),
        );

        if ($outcome->visitInputId !== null) {
            try {
                $this->sendToAgent(HilosSignalConstants::ANALYTICS_VISITS_CHANGED, new AnalyticsVisitsChangedSignalData($outcome->visitInputId));
            } catch (Throwable $failure) {
                // The receipt and marks are durable. The periodic pass also discovers this input.
                $this->logAgentError("Cannot announce visit input {$outcome->visitInputId}: {$failure->getMessage()}");
            }
        }
    }

    /**
     * Gives a fresh key to every node that waits for one, and at the start to every node stored before.
     *
     * A node without a key is still read: its journal gives its files and no report. A failure
     * leaves all of them waiting until the pause is over. A node that got its key is read again, for
     * only a read takes the key to its journal.
     *
     * @param int $nowMs Moment of the step, in milliseconds
     */
    private function openExchanges(int $nowMs): void
    {
        if (($this->tookOver && $this->unkeyedNodes === []) || ($this->progressRetryAtMs ?? 0) > $nowMs) {
            return;
        }

        $gapFiles = [];
        $watchKeys = [];
        try {
            foreach ($this->tookOver ? [] : AnalyticsJournalProgress::capture()->nodes as $known) {
                $this->unkeyedNodes[$known->nodeId] = true;
                if ($known->gapFile !== null) {
                    $gapFiles[$known->nodeId] = $known->gapFile;
                }
            }

            foreach (array_keys($this->unkeyedNodes) as $node) {
                $watchKeys[$node] = RandomHelper::hex(self::WATCH_KEY_BYTES);
            }

            if ($watchKeys !== []) {
                $this->store->openExchanges($watchKeys);
            }
        } catch (HilosException $failure) {
            $this->holdProgress($nowMs, $failure);

            return;
        }

        $this->resumeProgress();
        $this->tookOver = true;
        $this->unkeyedNodes = [];
        $this->watchKeys = $watchKeys + $this->watchKeys;
        $this->waitingNodes += array_fill_keys(array_keys($watchKeys), true);
        foreach ($gapFiles as $node => $file) {
            $this->gapChecks[$node] = new AnalyticsWriterNodePause($file, $nowMs, self::RETRY_MIN_MS);
        }
    }

    /**
     * Accounts for a file its node no longer has: loaded before it vanished, or missing.
     *
     * Until the answer stands in the database the node is paused at this file, and its later files wait.
     *
     * @param string $node Node whose file is gone
     * @param string $file Exact name of the file
     * @param int $nowMs Moment of the answer, in milliseconds
     */
    private function settleVanished(string $node, string $file, int $nowMs): void
    {
        try {
            if ($this->loader->isLoaded($node, $file)) {
                $this->settleGap($node, $file, $nowMs);
            } elseif (!$this->isMissing($node, $file)) {
                $gapFile = $this->gapChecks[$node]->file ?? $this->recordGap($node, $file, $nowMs);
                if ($gapFile === null) {
                    $this->pauseNode($node, $file, $nowMs, "cannot record that {$file} vanished", 'the exchange is not the current one');

                    return;
                }

                if ($gapFile !== $file) {
                    $this->laterGaps[$node][] = $file;
                }
                $this->logAgentWarning(
                    "Analytics writer: {$file} of node {$node} vanished without a receipt, its later files are loaded and its progress stands",
                );
            }
        } catch (HilosException $failure) {
            $this->pauseNode($node, $file, $nowMs, "checking {$file} failed", $failure->getMessage());

            return;
        }

        unset($this->pauses[$node]);
    }

    /**
     * @param string $node Node of the file
     * @param string $file Exact name of the file
     * @return bool Whether the file is already known to be missing
     */
    private function isMissing(string $node, string $file): bool
    {
        return ($this->gapChecks[$node]->file ?? null) === $file || in_array($file, $this->laterGaps[$node] ?? [], true);
    }

    /**
     * Stores the first missing file of a node and plans the next look for it.
     *
     * @param string $node Node whose file is gone
     * @param string $file Exact name of the file
     * @param int $nowMs Moment of the answer, in milliseconds
     * @return ?string File the proven moment stands before, or null when this writer holds no current exchange with the node
     * @throws HilosException When the database refuses it
     */
    private function recordGap(string $node, string $file, int $nowMs): ?string
    {
        $watchKey = $this->watchKeys[$node] ?? null;
        $gapFile = $watchKey === null ? null : $this->store->recordGap($node, $watchKey, $file);
        if ($gapFile !== null) {
            $this->gapChecks[$node] = new AnalyticsWriterNodePause($gapFile, $nowMs + self::RETRY_MIN_MS, self::RETRY_MIN_MS);
        }

        return $gapFile;
    }

    /**
     * Takes a file with a proven receipt off the missing ones; the next missing file of the node takes its place.
     *
     * The proven moment does not move here: the next report of the journal moves it. Without a key
     * the stored file stays, and the next look for it comes back here.
     *
     * @param string $node Node of the file
     * @param string $file File with a receipt, missing or not
     * @param int $nowMs Moment of the proof, in milliseconds
     * @throws HilosException When the database refuses it
     */
    private function settleGap(string $node, string $file, int $nowMs): void
    {
        $later = $this->laterGaps[$node] ?? [];
        if (($this->gapChecks[$node]->file ?? null) !== $file) {
            if (in_array($file, $later, true)) {
                $this->laterGaps[$node] = array_values(array_diff($later, [$file]));
            }

            return;
        }

        $watchKey = $this->watchKeys[$node] ?? null;
        if ($watchKey === null) {
            return;
        }

        $next = array_shift($later);
        $this->store->settleGap($node, $watchKey, $file, $next);
        $this->laterGaps[$node] = $later;
        unset($this->gapChecks[$node]);
        if ($next !== null) {
            $this->gapChecks[$node] = new AnalyticsWriterNodePause($next, $nowMs + self::RETRY_MIN_MS, self::RETRY_MIN_MS);
        }
        $this->logAgentInfo("Analytics writer: {$file} of node {$node} is accounted for");
    }

    /**
     * Takes the look for a missing file that is due and plans the next one, so a journal that stays silent about it is not asked in a row.
     *
     * @param string $node Node to look at
     * @param int $nowMs Moment of the step, in milliseconds
     * @return ?string Missing file to ask for now, or null when none is due
     */
    private function takeDueGapCheck(string $node, int $nowMs): ?string
    {
        $check = $this->gapChecks[$node] ?? null;
        if ($check === null || $check->atMs > $nowMs) {
            return null;
        }

        $delay = self::nextDelay($check->delayMs);
        $this->gapChecks[$node] = new AnalyticsWriterNodePause($check->file, $nowMs + $delay, $delay);

        return $check->file;
    }

    /**
     * Holds a node at one file after a failure, saying it once; the later files of the node wait behind it.
     *
     * @param string $node Node to hold
     * @param string $file File to ask for again
     * @param int $nowMs Moment of the failure, in milliseconds
     * @param string $problem What did not work
     * @param string $reason Why
     */
    private function pauseNode(string $node, string $file, int $nowMs, string $problem, string $reason): void
    {
        $previous = $this->pauses[$node] ?? null;
        if ($previous === null) {
            $this->logAgentError("Analytics writer: node {$node} {$problem}, it is retried later: {$reason}");
        }

        $delay = self::nextDelay($previous?->delayMs);
        $this->pauses[$node] = new AnalyticsWriterNodePause($file, $nowMs + $delay, $delay);
    }

    /**
     * Stops writing keys and progress for a while, saying the failure once; the files are loaded meanwhile.
     *
     * @param int $nowMs Moment of the failure, in milliseconds
     * @param HilosException $failure What the database answered
     */
    private function holdProgress(int $nowMs, HilosException $failure): void
    {
        if ($this->progressDelayMs === null) {
            $this->logAgentError('Analytics writer: the progress of the journals is not stored, it is retried later: ' . $failure->getMessage());
        }

        $this->progressDelayMs = self::nextDelay($this->progressDelayMs);
        $this->progressRetryAtMs = $nowMs + $this->progressDelayMs;
    }

    /**
     * Writes keys and progress without a pause again after a success.
     */
    private function resumeProgress(): void
    {
        if ($this->progressDelayMs !== null) {
            $this->logAgentInfo('Analytics writer: the progress of the journals is stored again');
        }

        $this->progressDelayMs = null;
        $this->progressRetryAtMs = null;
    }

    /**
     * Sends one read to the journal of the named node.
     *
     * @param string $node Node that owns the file
     * @param string $file Ready file, or the oldest-ready sentinel
     * @param int $offset Byte offset to read from
     * @param int $nowMs Moment of the ask, in milliseconds
     * @throws InvalidArgumentException When the read cannot be named
     */
    private function ask(string $node, string $file, int $offset, int $nowMs): void
    {
        $this->readingNode = $node;
        $this->file = $file;
        $this->offset = $offset;
        $this->askedAtMs = $nowMs;
        $this->readingKey = $this->watchKeys[$node] ?? null;
        if ($offset === 0) {
            $this->lastStartedNode = $node;
        }

        $this->sendToAgent(
            HilosSignalConstants::ANALYTICS_JOURNAL_READ,
            new AnalyticsJournalReadSignalData(
                nodeId: $node,
                file: $file,
                offset: $offset,
                watchKey: $this->readingKey,
            ),
        );
    }

    /**
     * Updates the waiting set from the node register and returns its online ids.
     *
     * A node met for the first time and one that came back from offline need a fresh key; until it
     * stands in the database the node has none.
     *
     * @return array<string, true> Nodes currently reachable from this worker's node
     */
    private function refreshNodes(): array
    {
        $online = [];
        $seen = [];
        foreach (Hilos::$rt?->hilosClusterNodes ?? [] as $row) {
            $node = $row->nodeId;
            $stamp = [$row->online, $row->lastSeen];
            $seen[$node] = $stamp;
            $cameBack = $row->online && ($this->seenRows[$node][0] ?? null) === false;
            if ($cameBack || !isset($this->watchKeys[$node])) {
                unset($this->watchKeys[$node]);
                $this->unkeyedNodes[$node] = true;
            }
            if ($row->online) {
                $online[$node] = true;
                if (($this->seenRows[$node] ?? null) !== $stamp) {
                    $this->waitingNodes[$node] = true;
                }
            }
        }

        $this->seenRows = $seen;

        return $online;
    }

    private function releaseRead(): void
    {
        $this->readingNode = null;
        $this->file = AnalyticsJournalReadSignalData::OLDEST_READY;
        $this->lines = [];
        $this->passedOver = 0;
        $this->offset = 0;
        $this->askedAtMs = 0;
        $this->readingKey = null;
    }

    /**
     * @param ?int $previousMs Pause before the last attempt, null after the first failure
     * @return int Pause before the next attempt, in milliseconds
     */
    private static function nextDelay(?int $previousMs): int
    {
        return $previousMs === null ? self::RETRY_MIN_MS : min(self::RETRY_MAX_MS, $previousMs * 2);
    }

    /**
     * @return int Current Unix time in milliseconds
     */
    private static function nowMs(): int
    {
        return (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
    }
}
