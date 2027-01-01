<?php

declare(strict_types=1);

namespace Hilos\Database\Transaction;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\I18nCatalogUpdate as EntityI18nCatalogUpdate;
use Hilos\Database\Entity\Item\I18nCatalogWrite as EntityI18nCatalogWrite;
use Hilos\Database\Object\Item\I18nCatalogUpdate;
use Hilos\Database\View\Item\I18nCatalogUpdate as CatalogUpdateView;
use Hilos\Utils\Helpers\RandomHelper;
use Random\RandomException;
use Throwable;

/** One intent, its position under the tail lock and any history row key, retained across ORM undo. */
final readonly class CatalogHistoryWrite
{
    public const string CLAIM = 'claim';
    public const string BARRIER = 'barrier';
    public const string OPEN = 'open';
    public const string BUILT_IN = 'built_in';
    public const string SOURCES = 'sources';
    public const string FINISH = 'finish';

    private const int OPERATION_BYTES = 16;

    public string $operationId;
    public ?string $runId;
    public int $id;
    public ?string $holderId;
    public ?EntityI18nCatalogWrite $predecessor;
    public ?int $historyId;
    public ?CatalogHistoryCapture $facts;
    public ?CatalogUpdateView $view;

    /**
     * @param string $kind History operation or service witness
     * @param ?I18nCatalogUpdate $history Object whose saved state follows the transaction, if any
     * @param array<string, int|string|bool|null> $values Initial Object fields or requested Entity changes
     * @param ?string $expectedHolder Holder supplied by the external writer
     * @throws RandomException When a fresh operation id cannot be drawn
     * @throws InvalidArgumentException When the history mapping lacks the attempt key
     */
    public function __construct(
        public string $kind,
        public ?I18nCatalogUpdate $history = null,
        public array $values = [],
        public ?string $expectedHolder = null,
    ) {
        $this->operationId = RandomHelper::secureHex(self::OPERATION_BYTES);
        $this->runId = $history?->valueForColumn(EntityI18nCatalogUpdate::run_id);
        if ($history === null) {
            $this->historyId = null;
            $this->view = null;
        }
    }

    /**
     * A refused action can fail before the paired write enters the ORM, for example on its
     * item grant. Such a failure must also stop the caller from committing an earlier pair.
     *
     * @internal For the four public history actions.
     * @template T
     * @param Closure(): T $action History action including input and grant checks
     * @return T Result of this action
     * @throws Throwable The original refusal
     */
    public static function attempt(Closure $action): mixed
    {
        $level = Database::runtimeTransactionLevel(DatabaseConnectionDefaults::PRIMARY_INDEX);
        try {
            return $action();
        } catch (Throwable $failure) {
            $level?->requireRollback();
            throw $failure;
        }
    }

    /**
     * @param ?EntityI18nCatalogWrite $tail Last witness in the transaction, or null before position one
     * @param ?string $newHolder Holder introduced by a claim
     * @throws DatabaseException When no next position can be represented
     */
    public function follow(?EntityI18nCatalogWrite $tail, ?string $newHolder = null): void
    {
        if ($tail?->id === PHP_INT_MAX) {
            throw new DatabaseException('No next catalog history position is available.');
        }
        $this->predecessor = $tail;
        $this->id = ($tail?->id ?? 0) + 1;
        $this->holderId = $newHolder ?? $tail?->holder_id;
        $this->facts = $this->history === null
            ? null
            : new CatalogHistoryCapture($this->history, $this->kind === self::OPEN || $this->kind === self::BUILT_IN);
    }

    /**
     * @param int $historyId Actual key after the accepted mutation
     * @param ?CatalogUpdateView $inserted Original wrapper returned for an insertion
     * @throws DatabaseException When the insert did not assign a key
     */
    public function bind(int $historyId, ?CatalogUpdateView $inserted): void
    {
        if ($historyId <= 0) {
            throw new DatabaseException('The catalog history write has no row key.');
        }
        $this->historyId = $historyId;
        $this->view = $inserted ?? $this->history->writingView;
    }
}
