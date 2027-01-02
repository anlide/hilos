<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\Settings\Exception\SettingInvalidValueException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\FsException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;

/**
 * The journal agent of a node: the one owner of the node's analytics journal (HIL-1154).
 *
 * Registered per node ({@see AgentScope::NODE}) on a monopolistic worker: it writes files, which is
 * blocking work, and one process per node owns the subdirectory, so nothing is locked. Every
 * process of the node, the master too, hands it its events in batches
 * ({@see HilosSignalConstants::ANALYTICS_JOURNAL_APPEND}); it appends them to the open file and
 * leaves the rest to {@see AnalyticsJournalDirectory}: the sync once a second, the rotation, the
 * names. The writer reads ready files through it and confirms each one it loaded, which deletes
 * the file. Each rotation and a start that finds ready files also tells the writer that this node
 * has work; the writer's own register scan covers a notice lost during its move or restart.
 *
 * The node itself proves how far its journal is loaded (HIL-2845). Every ten seconds it cuts the
 * journal at its own time and names the files that hold what it had accepted by then
 * ({@see AnalyticsJournalCheckpoint}). An empty journal is reported at once, a queue once every
 * named file is confirmed and deleted ({@see HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS}).
 * Neither is reported while the ready files hold fewer bytes than the journal counted for them.
 * Nothing is cut while an operation that touches the journal fails or a loss is still open. The
 * report carries the key of the writer's last read; without a key there is no report, and the
 * journal asks for a read. Another key, a freeze and a stop drop the cut, and a confirmation under
 * another key deletes nothing.
 *
 * What came in is guaranteed to reach the database now or later - with the losses the owner
 * accepted and docs/agents/architecture/analytics.md lists: a machine crash costs up to a second,
 * a crash of this process costs the frames already in its socket, and a freeze costs the journal.
 * A batch that cannot be written - the disk, its rights - is lost, said once per change of outcome,
 * and the next batch tries again.
 *
 * The subdirectory is `<analytics_journal>/<APP_ENV>/<node>`: one environment cannot see another's
 * files where several mount the same data directory, and neither can a node another's.
 * The administrator sets one byte ceiling for all nodes; each node measures only its own files.
 * Losses are episodes by reason, saved beside the journal once a second and written as journal
 * records after a minute of quiet or at stop. A restore replaces discarded files with one ready
 * file carrying their event count and any open episodes.
 *
 * A start also finds the markers earlier launches of the master left ({@see AnalyticsWsRunMarker}).
 * One whose lock is free belongs to a launch that serves nobody any more, and its end is recorded
 * with the moment it was found, which is no earlier than the real one. Nothing else proves an end:
 * a restart of this agent, a torn file and a silent node all happen under a living master.
 */
final class AnalyticsJournalAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS_JOURNAL;

    /**
     * A batch always goes to the sender's own node; the read and the confirmation name the node in
     * the payload, so a writer elsewhere reaches this one. This agent sends ready notices and its
     * progress to the one cluster writer; it takes neither (HIL-1155, HIL-2845).
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::ANALYTICS_JOURNAL_APPEND => AnalyticsJournalAppendSignalData::class,
        HilosSignalConstants::ANALYTICS_JOURNAL_READ => [
            AgentSignalConfigKey::NODE_FIELD => AnalyticsJournalReadSignalData::nodeId,
            AgentSignalConfigKey::DTO => AnalyticsJournalReadSignalData::class,
        ],
        HilosSignalConstants::ANALYTICS_JOURNAL_LOADED => [
            AgentSignalConfigKey::NODE_FIELD => AnalyticsJournalLoadedSignalData::nodeId,
            AgentSignalConfigKey::DTO => AnalyticsJournalLoadedSignalData::class,
        ],
    ];

    /**
     * The test-only rotation, answered by the journal agent of the node that took the command
     * (HIL-1858): it brings the rotation by age to now, so a test does not wait the period out.
     */
    public const array AGENT_COMMANDS = [
        CliCommands::ANALYTICS_TEST_ROTATE,
    ];

    private const string LINE_BREAK = "\n";

    private const string OPERATION_START = 'set up its directory';
    private const string OPERATION_WRITE = 'write';
    private const string OPERATION_SYNC = 'sync or rotate';
    private const string OPERATION_READ = 'read';
    private const string OPERATION_DELETE = 'delete a loaded file';
    private const string OPERATION_CEILING = 'read its ceiling';
    private const string OPERATION_STATE = 'keep its count of losses';
    private const string OPERATION_RUN_END = 'record the end of an earlier master launch';
    private const string OPERATION_CHECKPOINT = 'list the files of a checkpoint';

    /**
     * Failures that leave it unknown what the journal accepted or still holds. The ceiling is a
     * setting, and the marker of an earlier launch is not in the journal yet: neither is among them.
     */
    private const array CHECKPOINT_BLOCKERS = [
        self::OPERATION_WRITE => true,
        self::OPERATION_SYNC => true,
        self::OPERATION_READ => true,
        self::OPERATION_DELETE => true,
        self::OPERATION_STATE => true,
    ];

    private const int CEILING_CHECK_INTERVAL_MS = 5000;
    private const int LOSS_STATE_INTERVAL_MS = 1000;

    /** Longer than {@see AnalyticsWriterAgent::READ_TIMEOUT_MS}: the writer repeats a read it gave up on before it is called again. */
    private const int WRITER_SILENCE_MS = 15000;

    /** @var ?AnalyticsJournalDirectory The journal, null until the start resolved its subdirectory */
    private ?AnalyticsJournalDirectory $journal = null;

    /** @var bool Whether the subdirectory was set up; a failed start is tried again by the next batch or tick */
    private bool $started = false;

    /** @var string Effective node id of this node */
    private string $nodeId = HilosClusterNode::STANDALONE_NODE_ID;

    /** @var array<string, true> Operations whose failure was said and has not cleared since */
    private array $failingOperations = [];

    /** @var int Size in bytes past which new events are lost and counted, as last read from the setting */
    private int $ceilingBytes = AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES;

    /** @var int When the ceiling was last read, in milliseconds; 0 until the first read */
    private int $ceilingReadAtMs = 0;

    /** @var ?int Fixed ceiling a test opened the journal with, null when the setting is read */
    private ?int $ceilingOverride = null;

    /** @var AnalyticsJournalLosses Open loss episodes of this node by reason, written into the journal once quiet */
    private AnalyticsJournalLosses $losses;

    /** @var int When the count of losses was last saved, in milliseconds; 0 until the first save */
    private int $lossesSavedAtMs = 0;

    /** @var ?string Key of the writer's last read, null when it carried none or there was no read yet */
    private ?string $watchKey = null;

    /** @var ?AnalyticsJournalCheckpoint Cut waiting for its receipts, null when none is */
    private ?AnalyticsJournalCheckpoint $checkpoint = null;

    /** @var ?int Step of the last cut, in milliseconds; null when the next step may cut at once */
    private ?int $checkpointAtMs = null;

    /** @var bool Whether the writer was heard or called since the last step */
    private bool $exchanged = false;

    /** @var ?int Step that last found the writer heard or called, in milliseconds; null before the first */
    private ?int $exchangedAtMs = null;

    public function __construct()
    {
        $this->losses = new AnalyticsJournalLosses();
    }

    /**
     * Learns which node this is, resolves the subdirectory, and closes what a previous life left open.
     *
     * @throws EnvException When the cluster flag, a cluster value or APP_ENV cannot be read
     * @throws ClusterConfigurationException When cluster mode is on but the local node config is missing or invalid
     * @throws ClusterDisabledException When the cluster reports itself enabled but refuses its identity
     * @throws DirectoryNotFoundException When the project registers no analytics_journal directory
     * @throws InvalidTopologyException When analytics_journal is declared a cluster directory
     * @throws InvalidArgumentException When a ready notice cannot be named
     */
    public function onStart(): void
    {
        $path = AnalyticsJournalDirectory::currentNodePath();
        $nodeId = Hilos::$cluster?->localNodeId() ?? HilosClusterNode::STANDALONE_NODE_ID;
        $this->openJournal(
            new AnalyticsJournalDirectory($path, $nodeId),
            $nodeId,
        );
    }

    /**
     * Takes the journal of this node and sets its subdirectory up.
     *
     * {@see self::onStart()} resolves the subdirectory and comes here; a test hands a journal of its own.
     *
     * @param AnalyticsJournalDirectory $journal The node's journal
     * @param string $nodeId Effective node id of this node
     * @param ?int $ceilingBytes Test seam for a fixed ceiling; production reads the setting
     * @throws InvalidArgumentException When a ready notice cannot be named
     */
    public function openJournal(AnalyticsJournalDirectory $journal, string $nodeId, ?int $ceilingBytes = null): void
    {
        $this->journal = $journal;
        $this->nodeId = $nodeId;
        $this->started = false;
        $this->ceilingOverride = $ceilingBytes;
        $this->readCeiling(self::nowMs());
        $this->startJournal();
    }

    /**
     * Syncs and rotates the open file when due; a start that failed is tried again here.
     *
     * @throws InvalidArgumentException When a ready notice cannot be named
     */
    public function onTick(): void
    {
        $this->step(self::nowMs());
    }

    /**
     * Runs one step with a supplied clock: the maintenance of the journal, then its checkpoint.
     *
     * @param int $nowMs Moment of the step
     * @throws InvalidArgumentException When a ready notice or the progress cannot be named
     */
    public function step(int $nowMs): void
    {
        if ($nowMs - $this->ceilingReadAtMs >= self::CEILING_CHECK_INTERVAL_MS) {
            $this->readCeiling($nowMs);
        }

        if (!$this->ensureStarted()) {
            return;
        }

        try {
            if ($this->journal?->tick($nowMs) !== null) {
                $this->announceReady();
            }
            $this->clearFailure(self::OPERATION_SYNC);
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_SYNC, $failure);
        }

        $closed = $this->losses->closeQuiet($nowMs);
        if ($closed !== []) {
            try {
                $this->appendLossLines($closed, $nowMs);
                $this->clearFailure(self::OPERATION_WRITE);
                foreach ($closed as $count) {
                    if ($count->reason === AnalyticsLossReason::JOURNAL_FULL) {
                        $this->logAgentInfo("Analytics journal: ceiling loss episode closed with {$count->events} event(s)");
                    }
                }
            } catch (FsException $failure) {
                foreach ($closed as $count) {
                    $this->losses->add($count, $nowMs);
                }
                $this->reportFailure(self::OPERATION_WRITE, $failure);
            }
        }

        if ($this->losses->hasChanges() && $nowMs - $this->lossesSavedAtMs >= self::LOSS_STATE_INTERVAL_MS) {
            $this->saveLossState($nowMs);
        }

        if ($this->isFrozen()) {
            $this->forgetExchange();

            return;
        }

        $this->cutWhenDue($nowMs);
        $this->callSilentWriter($nowMs);
    }

    /**
     * Drops the checkpoint and closes open loss episodes and the file; under a freeze counts the discarded journal in a new ready file.
     *
     * The freeze comes before a restore, and the restored database would not know the journal
     * belongs to it: what was not loaded by then is counted as restore loss. This check belongs
     * here: the swap is invisible to an agent, and the re-read round also comes on a failed restore.
     *
     * @throws InvalidArgumentException When a ready notice cannot be named
     */
    public function onStop(): void
    {
        $this->forgetExchange();
        if ($this->journal === null || !$this->ensureStarted(false)) {
            return;
        }

        try {
            $nowMs = self::nowMs();
            if ($this->isFrozen()) {
                $discarded = $this->journal->discardAll();
                $closed = $this->losses->closeAll();
                if ($discarded->events > 0) {
                    array_unshift($closed, new AnalyticsLossCount(
                        AnalyticsLossReason::RESTORE,
                        $discarded->events,
                        $discarded->oldestOpenedTs ?? $nowMs,
                        $nowMs,
                    ));
                }
                if ($closed !== []) {
                    $this->appendLossLines($closed, $nowMs, false);
                    $this->journal->rotate($nowMs);
                }
                $this->journal->deleteLossState();
                $this->logAgentInfo(
                    "Analytics journal: the freeze stopped it, {$discarded->files} file(s) of this node thrown away, "
                    . "{$discarded->events} event(s) counted",
                );

                return;
            }

            $this->appendLossLines($this->losses->closeAll(), $nowMs, false);
            $this->journal->rotate($nowMs);
            $this->journal->deleteLossState();
        } catch (FsException $failure) {
            $this->logAgentError('Analytics journal: could not close the journal on the way out: ' . $failure->getMessage());
        }
    }

    /**
     * Takes a batch, answers a read, deletes a loaded file.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the agent is reached by a signal it does not own
     * @throws InvalidAgentSignalPayloadException When the payload is not the class the signal declares
     * @throws InvalidArgumentException When the answer to a read or the progress cannot be named
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::ANALYTICS_JOURNAL_APPEND:
                $payload = $data->data;
                if (!$payload instanceof AnalyticsJournalAppendSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsJournalAppendSignalData::class, $payload);
                }

                $this->append($payload);

                return;

            case HilosSignalConstants::ANALYTICS_JOURNAL_READ:
                $payload = $data->data;
                if (!$payload instanceof AnalyticsJournalReadSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsJournalReadSignalData::class, $payload);
                }

                $this->answerRead($payload);

                return;

            case HilosSignalConstants::ANALYTICS_JOURNAL_LOADED:
                $payload = $data->data;
                if (!$payload instanceof AnalyticsJournalLoadedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsJournalLoadedSignalData::class, $payload);
                }

                $this->deleteLoaded($payload);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Answers the test-only rotation on the command channel; a command this agent does not own is refused.
     *
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused; the routing is on $data->command)
     * @throws InvalidArgumentException When the reply or the ready notice cannot be named
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        switch ($data->command) {
            case CliCommands::ANALYTICS_TEST_ROTATE:
                $this->rotateNow($data->correlationId);

                return;

            default:
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
        }
    }

    /**
     * Appends the lines of a batch; an empty line or one holding a line break is dropped, since it would break the file.
     *
     * @param AnalyticsJournalAppendSignalData $batch Lines, event count and source losses
     */
    private function append(AnalyticsJournalAppendSignalData $batch): void
    {
        $nowMs = self::nowMs();
        foreach ($batch->losses as $loss) {
            $this->losses->add($loss, $nowMs);
        }

        $kept = array_values(array_filter(
            $batch->lines,
            static fn(string $line): bool => $line !== '' && !str_contains($line, self::LINE_BREAK),
        ));
        if ($kept === []) {
            return;
        }

        if (!$this->ensureStarted()) {
            $this->addLocalLoss(AnalyticsLossReason::JOURNAL_UNWRITABLE, $batch->events, $nowMs);
            return;
        }

        if ($this->journal->bytes() >= $this->ceilingBytes) {
            if ($this->addLocalLoss(AnalyticsLossReason::JOURNAL_FULL, $batch->events, $nowMs)) {
                $this->logAgentWarning("Analytics journal: at its ceiling of {$this->ceilingBytes} bytes, new events are lost and counted");
            }
            return;
        }

        try {
            if ($this->journal->append($kept, $batch->events, $nowMs) !== null) {
                $this->announceReady();
            }
            $this->clearFailure(self::OPERATION_WRITE);
        } catch (AnalyticsJournalRotationException $failure) {
            // The event lines are already in the open file and must not be counted as lost.
            $this->reportFailure(self::OPERATION_SYNC, $failure);
        } catch (FsException $failure) {
            $this->addLocalLoss(AnalyticsLossReason::JOURNAL_UNWRITABLE, $batch->events, $nowMs);
            $this->reportFailure(self::OPERATION_WRITE, $failure);
        }
    }

    /**
     * Answers the writer with the portion it asked for, or with the oldest ready file's first portion.
     *
     * A failure to read is said and answered with nothing: the writer asks again after its timeout.
     * The key of the read, or its absence, is the exchange from here on: another one drops the
     * checkpoint, and the next step cuts the journal anew.
     *
     * @param AnalyticsJournalReadSignalData $request What the writer asked
     * @throws InvalidArgumentException When the answer cannot be named
     */
    private function answerRead(AnalyticsJournalReadSignalData $request): void
    {
        if ($this->journal === null || !$this->ensureStarted()) {
            return;
        }

        $this->exchanged = true;
        if ($request->watchKey !== $this->watchKey) {
            $this->forgetExchange();
            $this->watchKey = $request->watchKey;
        }

        try {
            $file = $request->file === AnalyticsJournalReadSignalData::OLDEST_READY
                ? $this->journal->oldestReady()
                : $request->file;
            $portion = $file === null ? null : $this->journal->readPortion($file, $request->offset);
            $this->clearFailure(self::OPERATION_READ);
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_READ, $failure);

            return;
        }

        if ($portion !== null && $portion->passedOver > 0) {
            $this->logAgentWarning(
                "Analytics journal: passed over {$portion->passedOver} line(s) longer than "
                . AnalyticsJournalRecord::MAX_LINE_BYTES . " bytes in {$file}",
            );
        }

        $this->sendToAgent(HilosSignalConstants::ANALYTICS_JOURNAL_PORTION, new AnalyticsJournalPortionSignalData(
            nodeId: $this->nodeId,
            file: $file ?? AnalyticsJournalPortionSignalData::NO_READY_FILE,
            offset: $request->offset,
            nextOffset: $portion?->nextOffset ?? $request->offset,
            lines: $portion?->lines ?? [],
            complete: $portion?->complete ?? false,
            gone: $file !== null && $portion === null,
            passedOver: $portion?->passedOver ?? 0,
        ));
    }

    /**
     * Deletes a ready file the writer has in the database, and reports the checkpoint this settles.
     *
     * A second confirmation finds nothing to delete. One of another exchange is no word of the
     * current writer: the file stays and is read again. A confirmation without a key is taken
     * while the reads carry none.
     *
     * A receipt proves a file as it was read, and a file that vanished while open is begun anew
     * under its name by the next write. So the bytes of the journal must add up before the cut is
     * reported: when they do not, or the files cannot be listed, the cut is dropped without a report.
     *
     * @param AnalyticsJournalLoadedSignalData $receipt Confirmation of one file
     * @throws InvalidArgumentException When the progress cannot be named
     */
    private function deleteLoaded(AnalyticsJournalLoadedSignalData $receipt): void
    {
        if ($this->journal === null || !$this->ensureStarted() || $receipt->watchKey !== $this->watchKey) {
            return;
        }

        $this->exchanged = true;
        try {
            $deleted = $this->journal->delete($receipt->file);
            $this->clearFailure(self::OPERATION_DELETE);
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_DELETE, $failure);

            return;
        }

        if ($deleted === null || $this->checkpoint === null) {
            return;
        }

        $this->checkpoint->strikeOff($deleted);
        if (!$this->checkpoint->isSettled()) {
            return;
        }

        $settled = $this->checkpoint;
        $this->checkpoint = null;
        try {
            $this->journal->unconfirmedFiles();
            $this->clearFailure(self::OPERATION_CHECKPOINT);
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_CHECKPOINT, $failure);

            return;
        }

        $this->reportProgress($settled->watchKey, $settled->throughTs, false);
    }

    /**
     * Cuts the journal at this step when the last cut is settled and old enough, and nothing is left unknown.
     *
     * An unfinished cut is never replaced, so one set of names is the most this holds. A failed
     * listing is no empty journal: it is said and tried again a period later.
     *
     * @param int $nowMs Moment of the step, which becomes the moment of the cut
     * @throws InvalidArgumentException When the progress cannot be named
     */
    private function cutWhenDue(int $nowMs): void
    {
        if (
            $this->journal === null
            || $this->watchKey === null
            || $this->checkpoint !== null
            || ($this->checkpointAtMs !== null && $nowMs - $this->checkpointAtMs < AnalyticsJournalDirectory::ROTATE_AGE_MS)
            || !$this->losses->isEmpty()
            || array_intersect_key($this->failingOperations, self::CHECKPOINT_BLOCKERS) !== []
        ) {
            return;
        }

        $this->checkpointAtMs = $nowMs;
        try {
            $files = $this->journal->unconfirmedFiles();
            $this->clearFailure(self::OPERATION_CHECKPOINT);
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_CHECKPOINT, $failure);

            return;
        }

        if ($files === []) {
            $this->reportProgress($this->watchKey, $nowMs, true);

            return;
        }

        $this->checkpoint = new AnalyticsJournalCheckpoint($this->watchKey, $nowMs, $files);
    }

    /**
     * Calls the writer when this node needs it - for a key or for the receipts of a cut - and has not heard it for a while.
     *
     * A writer heard within the pause is left alone: a notice makes it ask for its current portion again.
     *
     * @param int $nowMs Moment of the step
     * @throws InvalidArgumentException When the notice cannot be named
     */
    private function callSilentWriter(int $nowMs): void
    {
        if (
            !$this->exchanged
            && ($this->watchKey === null || $this->checkpoint !== null)
            && ($this->exchangedAtMs === null || $nowMs - $this->exchangedAtMs >= self::WRITER_SILENCE_MS)
        ) {
            $this->announceReady();
        }

        if ($this->exchanged) {
            $this->exchangedAtMs = $nowMs;
            $this->exchanged = false;
        }
    }

    /**
     * Drops the key of the exchange and the cut taken under it; only the next read with a key starts reports again.
     */
    private function forgetExchange(): void
    {
        $this->watchKey = null;
        $this->checkpoint = null;
        $this->checkpointAtMs = null;
    }

    /**
     * @return bool Whether a freeze holds the database, which may be replaced under it
     */
    private function isFrozen(): bool
    {
        return Hilos::$rt?->hilosProtectedModeRuntime?->silencesUnstoppedWriters() === true;
    }

    /**
     * Rotates the open file now and tells the writer, as a rotation by age does; without an open file, nothing.
     *
     * The test-only door to the rotation the tick makes once the file is
     * {@see AnalyticsJournalDirectory::ROTATE_AGE_MS} old: the period stays what it is, the
     * moment comes to now. A failure is said the way the tick says it, and the caller is told.
     *
     * @param string $correlationId Correlation id of the command to answer
     * @throws InvalidArgumentException When the reply or the ready notice cannot be named
     */
    private function rotateNow(string $correlationId): void
    {
        if ($this->journal === null || !$this->ensureStarted()) {
            $this->replyToCommand(CommandReplyDTO::error($correlationId, 'Analytics journal is not writable on this node'));

            return;
        }

        try {
            $rotated = $this->journal->rotate(self::nowMs()) !== null;
            if ($rotated) {
                $this->announceReady();
                $this->clearFailure(self::OPERATION_SYNC);
            }
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_SYNC, $failure);
            $this->replyToCommand(CommandReplyDTO::error(
                $correlationId,
                'Analytics journal rotation failed: ' . $failure->getMessage(),
            ));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($correlationId, [AnalyticsCommandConstants::FIELD_ROTATED => $rotated]));
    }

    /**
     * Sets up the subdirectory unless that is done.
     *
     * @param bool $serving Whether the agent works on after this start; false on its way out
     * @return bool Whether the journal is ready to work
     */
    private function ensureStarted(bool $serving = true): bool
    {
        if (!$this->started) {
            $this->startJournal($serving);
        }

        return $this->started;
    }

    /**
     * Sets up the subdirectory, closes what a previous life left open and records the launches that ended.
     *
     * A start on the way out only makes the journal writable: it neither tells the writer about
     * ready files nor judges launch markers, which the next real start does.
     *
     * @param bool $serving Whether the agent works on after this start; false on its way out
     */
    private function startJournal(bool $serving = true): void
    {
        if ($this->journal === null) {
            return;
        }

        try {
            $closed = $this->journal->start();
            $saved = $this->journal->readLossState();
            if ($saved !== null) {
                $previous = AnalyticsJournalLosses::fromJson($saved)->closeAll();
                $this->appendLossLines($previous, self::nowMs(), false);
                $this->journal->deleteLossState();
            }
            // The listing belongs to the start: if it fails, the next tick must retry and
            // announce files that would otherwise remain unseen by an already running writer.
            $hasReady = $serving && $this->journal->oldestReady() !== null;
            $this->started = true;
            $this->clearFailure(self::OPERATION_START);
            if ($closed > 0) {
                $this->logAgentInfo("Analytics journal: closed {$closed} file(s) a previous life left open");
            }
            $endedRuns = $serving ? $this->recordEndedRuns() : 0;
            if ($endedRuns > 0) {
                $this->logAgentInfo("Analytics journal: recorded the end of {$endedRuns} earlier master launch(es)");
            }
            if ($hasReady || $endedRuns > 0) {
                $this->announceReady();
            }
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_START, $failure);
        }
    }

    /**
     * Records the end of every earlier launch of the master whose marker is free, each in a ready file of its own.
     *
     * Only the next start comes back to a marker left here: under a freeze, at the byte ceiling or
     * after a failure. None of these is a loss, because the marker still carries the evidence.
     *
     * @return int Launches whose end was recorded
     */
    private function recordEndedRuns(): int
    {
        if ($this->journal === null || $this->isFrozen()) {
            return 0;
        }

        $ended = 0;
        foreach ($this->journal->wsRunMarkers() as $marker) {
            if ($this->journal->bytes() >= $this->ceilingBytes) {
                break;
            }

            try {
                if (AnalyticsWsRunMarker::endIfFree($marker, $this->nodeId, $this->writeRunEnd(...)) !== null) {
                    $ended++;
                    $this->clearFailure(self::OPERATION_RUN_END);
                }
            } catch (FsException $failure) {
                $this->reportFailure(self::OPERATION_RUN_END, $failure);
            }
        }

        return $ended;
    }

    /**
     * Writes the end of a launch as one event and makes its file ready, which syncs it to the disk.
     *
     * @param string $runKey Key of the launch
     * @throws FsException When the record cannot be written, synced or made ready
     */
    private function writeRunEnd(string $runKey): void
    {
        $nowMs = self::nowMs();
        $this->journal?->append([(string)AnalyticsJournalRecord::encode(AnalyticsJournalRecord::wsRunEnd($runKey, $nowMs))], 1, $nowMs);
        $this->journal?->rotate($nowMs);
    }

    /**
     * Reads the cluster setting at most once per interval, retaining the last valid ceiling.
     *
     * @param int $nowMs Moment of the read
     */
    private function readCeiling(int $nowMs): void
    {
        $this->ceilingReadAtMs = $nowMs;
        if ($this->ceilingOverride !== null) {
            $this->ceilingBytes = $this->ceilingOverride;
            return;
        }

        try {
            $settings = Hilos::$setting;
            if ($settings === null || !isset($settings[AnalyticsSettingsCatalog::JOURNAL_MAX_BYTES])) {
                throw new SettingAccessorUnavailableException('Analytics journal ceiling setting is unavailable');
            }

            $ceiling = $settings[AnalyticsSettingsCatalog::JOURNAL_MAX_BYTES]->int();
            $refusal = AnalyticsJournalCeilingRule::validate($ceiling);
            if ($refusal !== null) {
                throw new SettingInvalidValueException($refusal);
            }

            $this->ceilingBytes = $ceiling;
            $this->clearFailure(self::OPERATION_CEILING);
        } catch (DatabaseException|SettingException $failure) {
            $this->reportFailure(self::OPERATION_CEILING, $failure);
        }
    }

    /**
     * @param AnalyticsLossReason $reason Why this node lost batch events
     * @param int $events Events in the batch
     * @param int $nowMs Moment the batch was lost
     * @return bool Whether this reason's episode just opened
     */
    private function addLocalLoss(AnalyticsLossReason $reason, int $events, int $nowMs): bool
    {
        return $this->losses->add(new AnalyticsLossCount($reason, $events, $nowMs, $nowMs), $nowMs);
    }

    /**
     * Appends closed counts outside the byte ceiling.
     *
     * @param list<AnalyticsLossCount> $closed Counts to write
     * @param int $nowMs Moment of the write
     * @param bool $announceReady Whether a size rotation should notify the writer
     * @throws FsException When the journal cannot be written
     */
    private function appendLossLines(array $closed, int $nowMs, bool $announceReady = true): void
    {
        if ($closed === [] || $this->journal === null) {
            return;
        }

        $lines = array_map(static fn(AnalyticsLossCount $count): string => $count->toLine(), $closed);
        if ($this->journal->append($lines, 0, $nowMs) !== null && $announceReady) {
            $this->announceReady();
        }
    }

    /**
     * Saves changed open episodes at most once per second.
     *
     * @param int $nowMs Moment of this attempt
     */
    private function saveLossState(int $nowMs): void
    {
        if ($this->journal === null) {
            return;
        }

        $this->lossesSavedAtMs = $nowMs;
        try {
            if ($this->losses->isEmpty()) {
                $this->journal->deleteLossState();
            } else {
                $this->journal->writeLossState($this->losses->toJson());
            }
            $this->losses->markSaved();
            $this->clearFailure(self::OPERATION_STATE);
        } catch (FsException $failure) {
            $this->reportFailure(self::OPERATION_STATE, $failure);
        }
    }

    /**
     * Tells the cluster writer that everything accepted by a moment of this node is in the database.
     *
     * @param string $watchKey Key of the exchange the cut was taken under
     * @param int $throughTs Moment of the cut
     * @param bool $quiet Whether the journal was empty at that moment
     * @throws InvalidArgumentException When the report cannot be named
     */
    private function reportProgress(string $watchKey, int $throughTs, bool $quiet): void
    {
        $this->sendToAgent(
            HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS,
            new AnalyticsJournalProgressSignalData($this->nodeId, $watchKey, $throughTs, $quiet),
        );
    }

    /**
     * Calls the cluster writer to read this node.
     *
     * @throws InvalidArgumentException When the notice cannot be named
     */
    private function announceReady(): void
    {
        $this->exchanged = true;
        $this->sendToAgent(
            HilosSignalConstants::ANALYTICS_JOURNAL_READY,
            new AnalyticsJournalReadySignalData($this->nodeId),
        );
    }

    /**
     * Says a failure once per change of outcome, not on every batch.
     *
     * @param string $operation What failed, one of the OPERATION_* words
     * @param HilosException $failure The failure
     */
    private function reportFailure(string $operation, HilosException $failure): void
    {
        if (isset($this->failingOperations[$operation])) {
            return;
        }

        $this->failingOperations[$operation] = true;
        $this->logAgentError("Analytics journal cannot {$operation}: " . $failure->getMessage());
    }

    /**
     * Forgets the failure of an operation that worked again, silently, so one that returns is said again.
     *
     * @param string $operation What worked, one of the OPERATION_* words
     */
    private function clearFailure(string $operation): void
    {
        unset($this->failingOperations[$operation]);
    }

    /**
     * @return int Current Unix time in milliseconds
     */
    private static function nowMs(): int
    {
        return (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND);
    }
}
