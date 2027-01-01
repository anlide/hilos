<?php

declare(strict_types=1);

namespace Hilos\Database\Transaction;

use Closure;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Object\Collection\I18nCatalogUpdates;
use Hilos\Database\Object\Item\I18nCatalogUpdate;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use Throwable;

/** Pending outcome of one physical transaction. The caller retains it while evidence is incomplete. */
final class CatalogHistoryCommit
{
    private ?bool $committed = null;
    private bool $reconciled = false;
    private ?self $barrier = null;

    /** @var list<Closure> Only the original history facts survive the lost response */
    private array $announcements = [];

    /** @var array<int, array<int, I18nCatalogUpdate>> Known objects by history key and object identity */
    private array $retainedObjects = [];

    /** @var array<int, array<int, array{I18nCatalogUpdates, I18nCatalogUpdate}>> Membership by history key and store identity */
    private array $retainedStores = [];

    /** @var array<int, array<int, array{DbCollection, ?DbItem}>> View addresses by history key and collection identity */
    private array $retainedViews = [];

    /**
     * Capture the writers' objects and views and the held pairs at the mounted mirror address.
     *
     * @internal Captured before undo on loss of the physical commit response.
     * @param non-empty-list<CatalogHistoryWrite> $writes Actual history writes in transaction order
     * @param Closure(int, list<Closure>): void $release Ordinary commit delivery and failure handling
     */
    public function __construct(public readonly array $writes, private readonly Closure $release)
    {
        foreach ($writes as $write) {
            $id = $write->historyId;
            if ($id === null) {
                continue;
            }
            array_push($this->announcements, ...$write->facts->takeAnnouncements());
            $this->retainedObjects[$id][spl_object_id($write->history)] = $write->history;
            $view = $write->view?->getCollection();
            $store = $view?->getObjectCollection();
            if (!$store instanceof I18nCatalogUpdates) {
                continue;
            }

            $held = $store->heldObject($id);
            if ($held !== null) {
                $this->retainedObjects[$id][spl_object_id($held)] = $held;
            }
            // The wrapper returned for an insertion takes precedence over a later cache entry.
            $inserted = $write->kind === CatalogHistoryWrite::OPEN || $write->kind === CatalogHistoryWrite::BUILT_IN ? $write->view : null;
            $this->retainPair($id, $store, $view, $inserted !== null ? $write->history : ($held ?? $write->history), $inserted);
        }

        if ($this->retainedObjects === []) {
            return;
        }
        $view = Hilos::$db?->getDbItemCollection(HilosDbContext::i18nCatalogUpdates);
        $store = $view?->getObjectCollection();
        if ($store instanceof I18nCatalogUpdates) {
            foreach (array_keys($this->retainedObjects) as $id) {
                $held = $store->heldObject($id);
                if ($held !== null) {
                    $this->retainedObjects[$id][spl_object_id($held)] = $held;
                    $this->retainPair($id, $store, $view, $held);
                }
            }
        }
    }

    /**
     * @param int $id History row key
     * @param I18nCatalogUpdates $store Known backing store
     * @param DbCollection $view Mounted view of that store
     * @param I18nCatalogUpdate $object Object to keep at this key after undo
     * @param ?DbItem $inserted Wrapper issued by the insertion
     */
    private function retainPair(int $id, I18nCatalogUpdates $store, DbCollection $view, I18nCatalogUpdate $object, ?DbItem $inserted = null): void
    {
        $this->retainedStores[$id][spl_object_id($store)] ??= [$store, $object];
        $this->retainedViews[$id][spl_object_id($view)] ??= [$view, $inserted ?? $view->cachedItemForObject($id, $object)];
    }

    /**
     * A different first occupant rules out this transaction unless other evidence contradicts it.
     * A missing position cannot prove a rollback. A failed read leaves the same group pending.
     *
     * @return ?bool True for the complete group, false for a competing write, null while unresolved
     * @throws DatabaseException When the primary evidence or history cannot be read
     * @throws AnnouncementFailedException When a subscriber fails outside a handler after confirmation
     * @throws Throwable When a fresh read or reconciliation fails
     */
    public function isCommitted(): ?bool
    {
        return $this->resolve(appendBarrier: false);
    }

    /**
     * Resolves an absent group by contending for its first position under the confirmed predecessor.
     * The owner of a lost barrier reply can only inspect that same barrier on a later pass.
     *
     * @return ?bool True for the complete group, false for a competing write, null while unresolved
     * @throws Throwable When a read, barrier append, reconciliation or announcement fails
     */
    public function settle(): ?bool
    {
        return $this->resolve(appendBarrier: true);
    }

    /**
     * @param bool $appendBarrier Whether the owner can attempt a barrier after an empty read
     * @return ?bool Proven outcome or null
     * @throws Throwable When a read, write, reconciliation or announcement fails
     */
    private function resolve(bool $appendBarrier): ?bool
    {
        if ($this->committed === null && $this->barrier !== null && $this->barrier->isCommitted() === null) {
            return null;
        }
        $this->committed ??= $this->readOutcome($appendBarrier && $this->barrier === null);
        if ($this->committed === false) {
            $this->announcements = [];
            $this->retainedObjects = [];
            $this->retainedStores = [];
            $this->retainedViews = [];
        } elseif ($this->committed === true && !$this->reconciled) {
            $repairs = $this->reconcile();
            // Detach every entry before the first observer can re-enter or throw.
            $this->reconciled = true;
            $release = [...$repairs, ...$this->announcements];
            $this->announcements = [];
            $this->retainedObjects = [];
            $this->retainedStores = [];
            $this->retainedViews = [];
            ($this->release)(DatabaseConnectionDefaults::PRIMARY_INDEX, $release);
        }

        return $this->committed;
    }

    /**
     * @param bool $appendBarrier Whether an empty result permits contending for the first position
     * @return ?bool Outcome established by the original witness group
     * @throws Throwable When the fresh primary read or the barrier fails
     */
    private function readOutcome(bool $appendBarrier): ?bool
    {
        $collection = Hilos::$db->i18nCatalogWrites->getObjectCollection()
            ?? throw new DatabaseException('Catalog history evidence is not mounted.');
        $rows = $collection->readWitnesses($this)->toArray();
        if ($rows === []) {
            if (!$appendBarrier) {
                return null;
            }
            try {
                Hilos::$db->i18nCatalogWrites->actions->barrier($this);
            } catch (CatalogHistoryCommitUnknownException $failure) {
                $this->barrier = $failure->commit;
                throw $failure->getPrevious() ?? $failure;
            }
            // Read the original group again, including when a competing writer took the position.
            return $this->readOutcome(appendBarrier: false);
        }

        $ours = $rows[array_key_first($rows)]->operation_id === $this->writes[0]->operationId;
        $keys = array_column($this->writes, 'operationId');
        $offset = 0;
        foreach ($rows as $sqlId => $row) {
            $expected = $this->writes[$offset++] ?? null;
            // The ORM's collection key retains the raw BIGINT, even when the entity's int saturated.
            if ($expected === null || (string)$sqlId !== (string)$expected->id) {
                return null;
            }
            if (!$ours) {
                if (in_array($row->operation_id, $keys, true)) {
                    return null;
                }
                continue;
            }
            if ($row->operation_id !== $expected->operationId || $row->kind !== $expected->kind
                || $row->history_id !== $expected->historyId || $row->holder_id !== $expected->holderId) {
                return null;
            }
        }
        if ($ours && count($rows) !== count($this->writes)) {
            return null;
        }

        return $ours;
    }

    /**
     * Read every distinct key before changing any object. A failed read leaves the group intact.
     *
     * @return list<Closure> Mirror repairs and View cache updates to run before any original announcement
     * @throws Throwable When a fresh history row cannot be read or installed
     */
    private function reconcile(): array
    {
        if ($this->retainedObjects === []) {
            return [];
        }
        $collection = Hilos::$db->i18nCatalogUpdates->getObjectCollection()
            ?? throw new DatabaseException('Catalog update history is not mounted.');
        $rows = [];
        foreach (array_keys($this->retainedObjects) as $id) {
            $rows[$id] = $collection->freshHistory((string)$id);
        }

        $mirrors = [];
        $views = [];
        foreach ($rows as $id => $row) {
            $remaining = $this->retainedObjects[$id];
            foreach ($this->retainedStores[$id] ?? [] as [$store, $object]) {
                $held = $store->heldObject($id);
                $change = $store->reconcileHistory((string)$id, $row, $object);
                unset($remaining[spl_object_id($object)]);
                if ($held !== null) {
                    unset($remaining[spl_object_id($held)]);
                }
                if ($change !== null) {
                    $mirrors[] = static fn () => SourceChangeBus::publishToMirrors($change);
                }
            }
            foreach ($remaining as $object) {
                $object->reconcileHistory($row);
            }

            // Membership mirrors evict wrappers by key, including those from another context.
            foreach ($this->retainedViews[$id] ?? [] as [$view, $item]) {
                if ($row === null) {
                    $views[] = static fn () => $view->forgetCachedItem($id);
                } elseif ($item !== null) {
                    $views[] = static fn () => $view->restoreCachedItem($id, $item);
                }
            }
        }
        return [...$mirrors, ...$views];
    }
}
