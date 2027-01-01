<?php

declare(strict_types=1);

namespace Hilos\Database\Transaction;

use Closure;
use Hilos\Database\DatabaseException;
use Hilos\Runtime\Snapshot\RtVersionStore;
use Hilos\Runtime\Snapshot\RtVersionTransaction;
use Throwable;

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
 * A level remembers the session of its acknowledged BEGIN or SAVEPOINT. An uncertain BEGIN
 * also binds its level to that session before the connection is retired. A level whose number
 * no longer matches the connection's belongs to a session that is gone.
 *
 * A rollback marks the level as rolling back and leaves it on the stack until its journal has
 * run and its SQL is rolled back, so the level owns its connection through its own rollback:
 * once the transaction's BEGIN reached the server the connection is neither reopened nor replaced, a
 * rollback step neither starts nor ends a transaction on it, and the levels under it fall to a
 * lost link only after its whole journal. The stack's readers see the level under it as the
 * innermost one.
 *
 * A known commit failure leaves the failed level for the caller's rollback to close.
 * A lost physical commit reply for witnessed catalog writes hands their facts to the
 * waiting caller and closes the failed root after undo.
 */
final class TransactionLevel
{
    /** Name prefix of a savepoint; the depth of the level completes it. */
    public const string SAVEPOINT_PREFIX = 'hilos_tx_';

    /** @internal Active only between locking the tail and finishing this history pair. */
    public private(set) ?CatalogHistoryCapture $catalogCapture = null;

    /** @var list<Closure> Announcements waiting for the commit, in the order they were made */
    private array $held = [];

    /** @var list<Closure> Steps putting this process's memory back, in the order the writes were made */
    private array $undo = [];

    /** @var array<int, RtVersionTransaction> Prepared selectors by retained store identity, never a row/history list */
    private array $runtime = [];

    /** Number of the connection's session the level's BEGIN or SAVEPOINT stood on; null until it reaches the server */
    private ?int $session = null;

    /** Identity of the physical root's BEGIN, when the server exposed it at opening. */
    private ?string $beginEvent = null;

    /** @var list<CatalogHistoryWrite> Completed history mutations in statement order */
    private array $catalogWrites = [];

    private bool $writingCatalog = false;
    private bool $rollbackOnly = false;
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
     * @internal A mirror may call application code before the witness is stored.
     *
     * @param Closure(): mixed $mutation History and its witness
     * @return mixed Provisional result
     * @throws DatabaseException When another mutation is incomplete or the transaction must roll back
     * @throws Throwable Whatever the mutation raises
     */
    public function writeCatalogHistory(Closure $mutation): mixed
    {
        if ($this->writingCatalog || $this->rollbackOnly) {
            $this->requireRollback();
            throw new DatabaseException('The transaction cannot accept another catalog history write.');
        }
        $this->writingCatalog = true;
        try {
            return $mutation();
        } catch (Throwable $failure) {
            $this->requireRollback();
            throw $failure;
        } finally {
            $this->catalogCapture = null;
            $this->writingCatalog = false;
        }
    }

    /** @param CatalogHistoryWrite $write Operation assigned under the tail lock */
    public function captureCatalogWrite(CatalogHistoryWrite $write): void
    {
        $this->catalogCapture = $write->facts;
    }

    /** @internal A failed history pair invalidates the entire application transaction, even if caught. */
    public function requireRollback(): void
    {
        for ($level = $this; $level !== null && $level->testScope === null; $level = $level->parent) {
            $level->rollbackOnly = true;
        }
    }

    /** @return bool Whether a history mutation still owns the level */
    public function isWritingCatalog(): bool
    {
        return $this->writingCatalog;
    }

    /** @return bool Whether SQL and memory still need to be rolled back */
    public function isRollbackOnly(): bool
    {
        return $this->rollbackOnly;
    }

    /**
     * @internal Retains a pair only after both writes.
     *
     * @param CatalogHistoryWrite $write Actual mutation with its assigned keys
     */
    public function recordCatalogWrite(CatalogHistoryWrite $write): void
    {
        $this->catalogWrites[] = $write;
    }

    /** @return list<CatalogHistoryWrite> Ordered witnesses of this level and released children */
    public function catalogWrites(): array
    {
        return $this->catalogWrites;
    }

    /**
     * @param Closure $announce Announcement to make once the transaction commits
     */
    public function hold(Closure $announce): void
    {
        $this->held[] = $announce;
    }

    /**
     * Hands over the held announcements and keeps none of them. A savepoint has already
     * passed its witnesses to its parent by the time the parent takes these entries.
     *
     * @return list<Closure> Announcements in the order they were held
     */
    public function takeHeld(): array
    {
        $held = $this->held;
        $this->held = [];
        $this->catalogWrites = [];

        return $held;
    }

    /**
     * Drops the held announcements: what they announced is not going to be committed.
     */
    public function dropHeld(): void
    {
        $this->held = [];
        $this->catalogCapture = null;
        $this->catalogWrites = [];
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
     * Binds the level to the session of its confirmed BEGIN/SAVEPOINT or its disputed BEGIN.
     *
     * @param int $session Number of the connection's session that received or may have received the statement
     */
    public function markOpened(int $session): void
    {
        $this->session = $session;
    }

    /** @param ?string $event Identity observed immediately after the physical BEGIN */
    public function recordBeginEvent(?string $event): void
    {
        $this->beginEvent = $event;
    }

    /** @internal Event to match when checking whether the physical BEGIN still stands. */
    public function beginEvent(): ?string
    {
        return $this->beginEvent;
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
     * Marks the level as unable to commit and ends its rollback guard.
     */
    public function markFailed(): void
    {
        $this->failed = true;
        $this->rollingBack = false;
        $this->beginEvent = null;
    }

    /**
     * @return bool Whether this level has failed and remains for its caller to close
     */
    public function isFailed(): bool
    {
        return $this->failed;
    }

    /**
     * Marks the level as one whose rollback has begun and is not finished.
     *
     * The level keeps its place on the stack, and with it the connection, until its journal has
     * run and its SQL is rolled back. It then leaves the stack or stands as failed for the caller.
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
