<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

/** One journal receipt after a test aging shift. */
final readonly class ChangeLogAgedReceipt
{
    /**
     * @param int $id Receipt row id
     * @param int $createdAt New receipt time, epoch milliseconds
     * @param int $entries Journal rows of this receipt that were shifted
     */
    public function __construct(
        public int $id,
        public int $createdAt,
        public int $entries,
    ) {
    }
}
