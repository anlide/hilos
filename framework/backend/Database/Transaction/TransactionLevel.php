<?php

declare(strict_types=1);

namespace Hilos\Database\Transaction;

use Closure;
use Hilos\Runtime\Snapshot\RtVersionStore;
use Hilos\Runtime\Snapshot\RtVersionTransaction;

/**
 * One level of the transaction stack a database connection carries.
 *
 * The outermost level is the MySQL transaction itself and has no savepoint; every level
 * above it is a savepoint inside that transaction, named by its depth. A level holds the
 * announcements made while it was the innermost open one — the DB-sync and RT-sync frames to
 * the other processes and the reactions of this process to a changed row — until the
 * transaction they belong to commits: a committed nested level hands them to its parent,
 * a committed outermost level releases them, a rollback drops them.
 *
 * Beside them it keeps the journal of the same writes' memory: one step per change a write
 * door made to this process's memory, each knowing how to put back what it changed. The
 * journal lives the same life — a committed nested level hands it to its parent, a committed
 * outermost level throws it away — and a rollback runs it backwards, so the row cache and the
 * runtime go back with the database (HIL-1165).
 *
 * A level is pushed without SQL and opens its MySQL part only at the first query of the
 * connection — BEGIN for the outermost, SAVEPOINT for a nested one — so a transaction that
 * touched only the runtime never needs a connection at all.
 *
 * An opened level remembers the number of the connection's session its BEGIN or SAVEPOINT
 * stood on. The connection moves its own number whenever its session ends or is replaced, so a
 * level whose number no longer matches the connection's belongs to a session that is gone.
 *
 * A rollback marks the level as rolling back and leaves it on the stack until its journal has
 * run and its SQL is rolled back, so the level owns its connection through its own rollback:
 * once the transaction's BEGIN reached the server the connection is neither reopened nor replaced, a
 * rollback step neither starts nor ends a transaction on it, and the levels under it fall to a
 * lost link only after its whole journal. The stack's readers see the level under it as the
 * innermost one.
 *
 * A level whose commit failed is marked failed rather than removed: the caller's own
 * rollback closes it, and removing it early would hand that rollback to the parent level.
 */
final class TransactionLevel
{
    /** Name prefix of a savepoint; the depth of the level completes it. */
    public const string SAVEPOINT_PREFIX = 'hilos_tx_';

    /** @var list<Closure> Announcements waiting for the commit, in the order they were made */
    private array $held = [];

    /** @var list<Closure> Steps putting this process's memory back, in the order the writes were made */
    private array $undo = [];

    /** @var array<int, RtVersionTransaction> Prepared selectors by retained store identity, never a row/history list */
    private array $runtime = [];

    /** Number of the connection's session the level's BEGIN or SAVEPOINT stood on; null until it reaches the server */
    private ?int $session = null;

    private bool $failed = false;

    /** Whether the rollback of this level is running: its journal and its SQL are not finished, and it still stands on the stack */
    private bool $rollingBack = false;

    /**
     * @param bool $nestable Whether this level allows another level to start inside it
     * @param ?string $savepoint Savepoint this level stands on, or null for the outermost level
     * @param ?TestRollbackScope $testScope Owner of a synthetic test root; null on application levels
     * @param ?self $parent Previous level on this connection, never a foreign connection's level
     * @param bool $repeatableRead Whether this level requires repeatable-read isolation
     */
    public function __construct(
        public readonly bool $nestable,
        public readonly ?string $savepoint,
        public readonly ?TestRollbackScope $testScope = null,
        public readonly ?self $parent = null,
        public readonly bool $repeatableRead = false,
    ) {
    }

    /**
     * @param Closure $announce Announcement to make once the transaction commits
     */
    public function hold(Closure $announce): void
    {
        $this->held[] = $announce;
    }

    /**
     * Hands over the held announcements and keeps none of them.
     *
     * @return list<Closure> Announcements in the order they were held
     */
    public function takeHeld(): array
    {
        $held = $this->held;
        $this->held = [];

        return $held;
    }

    /**
     * Drops the held announcements: what they announced is not going to be committed.
     */
    public function dropHeld(): void
    {
        $this->held = [];
    }

    /**
     * @param Closure $undo Step putting back what a write changed in memory, should the level not commit
     */
    public function remember(Closure $undo): void
    {
        $this->undo[] = $undo;
    }

    /**
     * Hands over the memory journal and keeps none of it, so no step can run twice.
     *
     * @return list<Closure> Steps in the order they were remembered
     */
    public function takeUndo(): array
    {
        $undo = $this->undo;
        $this->undo = [];

        return $undo;
    }

    /**
     * @internal Resolves a prepared base only through this connection's ancestors.
     *
     * @param RtVersionStore $store Isolated Runtime selector
     * @return ?RtVersionTransaction Latest prepared prefix, or no Runtime work
     */
    public function runtimeParticipant(RtVersionStore $store): ?RtVersionTransaction
    {
        for ($level = $this; $level !== null; $level = $level->parent) {
            if (isset($level->runtime[spl_object_id($store)])) {
                return $level->runtime[spl_object_id($store)];
            }
        }

        return null;
    }

    /**
     * @internal Replaces only a fully prepared prefix; no subscriber runs here.
     *
     * @param RtVersionTransaction $participant Already admitted Runtime descriptor
     */
    public function prepareRuntime(RtVersionTransaction $participant): void
    {
        $this->runtime[spl_object_id($participant->store)] = $participant;
    }

    /**
     * @internal A savepoint commit extends its parent's prepared prefix without publishing.
     *
     * @param self $parent Parent level on the same connection
     */
    public function forwardRuntime(self $parent): void
    {
        foreach ($this->runtime as $participant) {
            $parent->prepareRuntime($participant);
        }
        $this->runtime = [];
    }

    /** @internal Installs prepared selectors after SQL commit and before every observer. */
    public function installRuntime(): void
    {
        foreach ($this->runtime as $participant) {
            $participant->install();
        }
        $this->runtime = [];
    }

    /** @internal All rollback paths close their own prepared roots before ordinary undo. */
    public function rollbackRuntime(): void
    {
        foreach ($this->runtime as $participant) {
            $participant->rollback();
        }
        $this->runtime = [];
    }

    /**
     * Marks the MySQL part of the level as open: BEGIN sent for the outermost, SAVEPOINT for a nested one.
     *
     * @param int $session Number of the connection's session the statement stood on
     */
    public function markOpened(int $session): void
    {
        $this->session = $session;
    }

    /**
     * @return bool Whether the MySQL part of the level is open
     */
    public function isOpened(): bool
    {
        return $this->session !== null;
    }

    /**
     * @return ?int Number of the connection's session the level opened on, or null before it reached the server
     */
    public function session(): ?int
    {
        return $this->session;
    }

    /**
     * Marks the level as one whose commit failed and whose database side is already rolled back.
     */
    public function markFailed(): void
    {
        $this->failed = true;
    }

    /**
     * @return bool Whether the commit of this level failed
     */
    public function isFailed(): bool
    {
        return $this->failed;
    }

    /**
     * Marks the level as one whose rollback has begun and is not finished.
     *
     * The level keeps its place on the stack, and with it the connection, until its journal has
     * run and its SQL is rolled back; the mark never comes off, the level leaves the stack instead.
     */
    public function markRollingBack(): void
    {
        $this->rollingBack = true;
    }

    /**
     * @return bool Whether the rollback of this level is running
     */
    public function isRollingBack(): bool
    {
        return $this->rollingBack;
    }
}
