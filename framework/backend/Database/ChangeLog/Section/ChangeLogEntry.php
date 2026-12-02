<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Section;

/** One changed record and its field changes. */
final readonly class ChangeLogEntry
{
    /**
     * @param int $id Journal row number
     * @param int $createdAt UTC source moment
     * @param ?int $receiptId Receipt in the database, or null without one, including an archived receipt
     * @param string $table Journal dictionary table name
     * @param ?list<int|string|null> $recordKey Null after anonymized restore
     * @param string $mutation create, update, or delete
     * @param list<ChangeLogFieldChange> $changes Fields in trigger order
     * @param ?string $archivedReceiptMonth Calendar month of the operation's archive, if the receipt has left the database
     */
    public function __construct(
        public int $id,
        public int $createdAt,
        public ?int $receiptId,
        public string $table,
        public ?array $recordKey,
        public string $mutation,
        public array $changes,
        public ?string $archivedReceiptMonth = null,
    ) {
    }
}
