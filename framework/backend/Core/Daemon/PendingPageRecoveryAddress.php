<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Original selected address of an attempt that an open registration's recovery may include. */
final class PendingPageRecoveryAddress
{
    /** Ledger revision ending visibility to future facts, after any owed freeze release. */
    public ?int $retiredAt = null;

    /** Source revision of a later selection of the same socket token. */
    public ?int $replacedAt = null;

    /**
     * @param string $acceptKey Original connection address
     * @param string $page Original open page
     * @param int $sourceId Original generation of the selected address
     * @param string $deliveryId Original socket delivery token
     * @param ?string $nodeId Selected remote node, absent for a local attempt
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly string $page,
        public readonly int $sourceId,
        public readonly string $deliveryId,
        public readonly ?string $nodeId,
    ) {
    }
}
