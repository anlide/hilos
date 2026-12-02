<?php

declare(strict_types=1);

namespace Hilos\Database;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\Socket\Client\WorkerClient;

/**
 * ReHydrateRound - the barrier a database swap has to close before the node is opened again (HIL-436).
 *
 * The announcement of a swap used to be fire-and-forget: whoever replaced the database told
 * everybody to re-read and immediately moved on. This is the counter: the process that knows the
 * roster - the daemon for its workers, the leader for its nodes - opens a round over that roster,
 * collects one answer per participant and reports a single aggregated verdict.
 *
 * The shape mirrors {@see ClusterProtectedMode}'s quiesce round, with one difference that is the
 * whole reason this class exists separately: a quiesce round has no deadline, because a freeze that
 * never completes simply never opens anything, while a re-hydrate round guards the step *after* the
 * destructive work and therefore has to end - in a verdict the operator can read - even when a
 * participant goes quiet. Hence {@see expire()}.
 *
 * Pure state, no I/O: it is driven from {@see DaemonManager}'s existing loop and never touches a
 * socket, which is also what makes the whole barrier unit-testable without a stand.
 *
 * Two predicates rather than one, and they answer different questions:
 * - {@see isSettled()} - nobody is left to wait for, so the verdict can be sent;
 * - {@see isComplete()} - every participant answered, and answered positively.
 *
 * A negative answer settles the round without completing it, on purpose: a process that failed to
 * re-read holds caches of a database that no longer exists, and letting a verifier in to read those
 * would confirm a fiction. Fail-closed is the same choice the freeze entry already makes.
 *
 * The same worker channel or peer session can serve several rounds (HIL-694).
 * {@see ack()} checks the round number so an answer to a round that is over changes nothing.
 */
final class ReHydrateRound
{
    /** Reason recorded for a participant that answered, but could not re-read. */
    private const string REASON_READ_FAILED = 'read failed';

    /** Reason recorded for a participant that never answered before the deadline. */
    private const string REASON_TIMEOUT = 'timeout';

    /** Label of the master process itself, which re-reads its own collections like everybody else. */
    private const string PARTICIPANT_DAEMON = 'daemon';

    /** Prefix of a worker's label; the index behind it is what the operator sees in the logs. */
    private const string PARTICIPANT_WORKER_PREFIX = 'worker #';

    /** Number this round answers under, as its owner issued it; 0 until {@see start()} is called. */
    private int $round = 0;

    /**
     * @var array<string, WorkerClient|PeerNodeSession|bool> Pending labels and their exact local channel or peer session.
     * Boolean entries belong to labels opened without a transport.
     */
    private array $pending = [];

    /** @var array<string, true|string> Whether the session accepted its announcement, or the refusal to quote at the deadline */
    private array $peerDelivery = [];

    /** @var list<string> Human-readable problems, one per participant that failed or went quiet */
    private array $problems = [];

    /** Original absolute monotonic seconds (hrtime), after which pending participants are written off. */
    private float $deadline = 0.0;

    /**
     * @return string Label of the master process as a participant
     */
    public static function daemonParticipant(): string
    {
        return self::PARTICIPANT_DAEMON;
    }

    /**
     * @param int $workerIndex Index of the worker, as it registered itself
     * @return string Label of that worker as a participant
     */
    public static function workerParticipant(int $workerIndex): string
    {
        return self::PARTICIPANT_WORKER_PREFIX . $workerIndex;
    }

    /**
     * A node answers for itself under its own id: the operator reads these labels next to the
     * node names in the cluster roster, and inventing a second vocabulary for the same thing
     * would only make the two lists impossible to line up.
     *
     * @param string $nodeId Cluster node id
     * @return string Label of that node as a participant
     */
    public static function nodeParticipant(string $nodeId): string
    {
        return $nodeId;
    }

    /**
     * Opens the round over the roster fixed at announcement time.
     *
     * The roster is a snapshot. Later worker registrations confirm their own catalog separately.
     *
     * @param int $round Number this round answers under, issued by whoever owns the barrier
     * @param list<string> $participants Human-readable participant labels ('daemon', 'worker #2', 'node-b')
     * @param float $deadline Absolute monotonic seconds, on the process's hrtime scale
     */
    public function start(int $round, array $participants, float $deadline): void
    {
        $this->round = $round;
        $this->pending = array_fill_keys($participants, true);
        $this->peerDelivery = [];
        $this->problems = [];
        $this->deadline = $deadline;
    }

    /**
     * The master holds verdict polling while its captured roster is prepared in portions.
     *
     * @param string $participant One original participant, before any announcement is sent
     * @param WorkerClient|PeerNodeSession|null $owner Exact worker channel or peer session included under this label
     */
    public function includeParticipant(string $participant, WorkerClient|PeerNodeSession|null $owner = null): void
    {
        $this->pending[$participant] = $owner ?? false;
    }

    /**
     * @return int Number this round answers under, 0 before it was started
     */
    public function round(): int
    {
        return $this->round;
    }

    /** @return float Original absolute monotonic deadline; participant changes never renew it */
    public function deadline(): float
    {
        return $this->deadline;
    }

    /**
     * @param string $participant Original participant label
     * @return bool Whether this participant still owes an answer
     */
    public function isPending(string $participant): bool
    {
        return isset($this->pending[$participant]);
    }

    /**
     * @param string $participant Original worker label
     * @param WorkerClient $worker Transport reporting a reply or departure
     * @return bool Whether the transport owns this wait, or the round explicitly opened it by label alone
     */
    public function expectsWorker(string $participant, WorkerClient $worker): bool
    {
        $owner = $this->pending[$participant] ?? null;
        return $owner === $worker || $owner === true;
    }

    /**
     * @param PeerNodeSession $peer Session carrying a reply or whose request could not be sent
     * @return bool Whether that exact session still owes its node's answer
     */
    public function expectsPeer(PeerNodeSession $peer): bool
    {
        return ($this->pending[self::nodeParticipant($peer->nodeId)] ?? null) === $peer;
    }

    /**
     * @param PeerNodeSession $peer Session delivering its node's answer
     * @return bool Whether that exact session accepted the request and still owes an answer
     */
    public function acceptsPeerAnswer(PeerNodeSession $peer): bool
    {
        return $this->expectsPeer($peer) && ($this->peerDelivery[self::nodeParticipant($peer->nodeId)] ?? null) === true;
    }

    /**
     * @param PeerNodeSession $peer Session selected for the announcement
     * @param ?string $refusal Why the announcement could not be sent, null if queued
     */
    public function notePeerDelivery(PeerNodeSession $peer, ?string $refusal): void
    {
        if ($this->expectsPeer($peer)) {
            $this->peerDelivery[self::nodeParticipant($peer->nodeId)] = $refusal ?? true;
        }
    }

    /**
     * Records one participant's answer.
     *
     * An answer from somebody the round is not waiting for is ignored rather than recorded: a late
     * duplicate would otherwise re-open a settled round or add a second problem line for a
     * participant that was already written off by {@see expire()}.
     *
     * An answer carrying another round's number is refused before anything is read off it, and
     * that is the one case the caller is told about: the label it names does belong to this
     * round's roster - the same processes answer every round - so silence here would credit the
     * previous restore's answer to the current one (HIL-694). The refusal is not a failure to
     * report, which is why nothing is recorded as a problem; it is what the owner of the round
     * turns into its one log line.
     *
     * @param int $round Number the answering participant echoed back, 0 when the frame carried none
     * @param string $participant Participant label, as passed to {@see start()}
     * @param bool $ok Whether that participant re-read its collections successfully
     * @param ?string $error Failure text when it did not, null when there is none to quote
     * @return bool True when the answer belongs to this round, false when it belongs to another one
     */
    public function ack(int $round, string $participant, bool $ok, ?string $error): bool
    {
        if ($round !== $this->round) {
            return false;
        }

        if (!isset($this->pending[$participant])) {
            return true;
        }

        unset($this->pending[$participant], $this->peerDelivery[$participant]);

        if ($ok) {
            return true;
        }

        $reason = $error === null || $error === ''
            ? self::REASON_READ_FAILED
            : self::REASON_READ_FAILED . ': ' . $error;
        $this->problems[] = "{$participant}: {$reason}";

        return true;
    }

    /**
     * Takes a participant that disappeared off the count.
     *
     * A departed worker or a replaced peer process cannot answer. Its replacement checks
     * the installed catalog when it starts.
     *
     * @param string $participant Participant label, as passed to {@see start()}
     */
    public function drop(string $participant): void
    {
        unset($this->pending[$participant], $this->peerDelivery[$participant]);
    }

    /**
     * Writes off everyone still silent once the deadline has passed.
     *
     * Observed after a round fact or its native deadline, once announcement dispatch completes.
     * Afterwards the round is settled but not complete, which keeps the node closed.
     *
     * @param float $now Current absolute monotonic seconds, on the process's hrtime scale
     */
    public function expire(float $now): void
    {
        if ($this->pending === [] || $now < $this->deadline) {
            return;
        }

        foreach (array_keys($this->pending) as $participant) {
            $delivery = $this->peerDelivery[$participant] ?? null;
            $reason = is_string($delivery) ? self::REASON_TIMEOUT . ': ' . $delivery : self::REASON_TIMEOUT;
            $this->problems[] = $participant . ': ' . $reason;
        }
        $this->pending = [];
        $this->peerDelivery = [];
    }

    /**
     * @return bool True when no participant is left to wait for, however each of them ended
     */
    public function isSettled(): bool
    {
        return $this->pending === [];
    }

    /**
     * @return bool True when every participant answered and every answer was positive
     */
    public function isComplete(): bool
    {
        return $this->pending === [] && $this->problems === [];
    }

    /**
     * @return list<string> One line per participant that failed or went quiet, empty when complete
     */
    public function problems(): array
    {
        return $this->problems;
    }
}
