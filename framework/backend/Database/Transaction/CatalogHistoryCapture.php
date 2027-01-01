<?php

declare(strict_types=1);

namespace Hilos\Database\Transaction;

use Closure;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Item\I18nCatalogUpdate;
use Hilos\Database\Object\Item\Object_;

/** The two possible afterCommit entries of one history operation, identified at their ORM source. */
final class CatalogHistoryCapture
{
    private SourceChange|DbSyncSignalDataInterface|null $marked = null;
    private ?string $id = null;
    private bool $sourceMarked = false;
    private bool $syncMarked = false;

    /** @var list<Closure> Original announcements in enqueue order */
    private array $announcements = [];

    /**
     * @param I18nCatalogUpdate $history Exact object of the pending mutation
     * @param bool $creating Whether the operation adds membership
     */
    public function __construct(private readonly I18nCatalogUpdate $history, private readonly bool $creating)
    {
    }

    /**
     * @param Object_ $object Object that produced the fact
     * @param SourceChange|DbSyncSignalDataInterface $fact Exact payload before the bus or router takes it
     * @param bool $creating Whether the ORM is inserting the row
     */
    public function mark(Object_ $object, SourceChange|DbSyncSignalDataInterface $fact, bool $creating): void
    {
        if ($object !== $this->history || $creating !== $this->creating) {
            return;
        }
        if ($fact instanceof SourceChange) {
            if ($this->sourceMarked) {
                return;
            }
            $this->sourceMarked = true;
            $id = $fact->sourceId;
        } else {
            if ($this->syncMarked) {
                return;
            }
            $this->syncMarked = true;
            $id = $fact->idString;
        }
        $this->id ??= $id;
        if ($id === $this->id) {
            $this->marked = $fact;
        }
    }

    /**
     * Consume the mark before a mirror can publish anything of its own.
     *
     * @param SourceChange|DbSyncSignalDataInterface $fact Incoming payload
     * @return ?self Capture for this exact instance only
     */
    public function claim(SourceChange|DbSyncSignalDataInterface $fact): ?self
    {
        if ($this->marked !== $fact) {
            return null;
        }
        $this->marked = null;
        return $this;
    }

    /**
     * @param Closure $announce The same closure queued on the ordinary commit path
     */
    public function retain(Closure $announce): void
    {
        $frame = new ExecutionFrame(
            ExecutionContext::currentAgentId(),
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
        );
        $this->announcements[] = static fn () => ExecutionContext::run($frame, $announce);
    }

    /**
     * @param int $historyId Key bound to the successful witness
     * @throws DatabaseException When the announced row differs from the witnessed one
     */
    public function confirm(int $historyId): void
    {
        $this->marked = null;
        if ($this->id !== null && $this->id !== (string)$historyId) {
            throw new DatabaseException('Catalog history announcement does not match the stored row.');
        }
    }

    /** @return list<Closure> Announcements detached before any subscriber runs */
    public function takeAnnouncements(): array
    {
        $announcements = $this->announcements;
        $this->announcements = [];
        return $announcements;
    }
}
