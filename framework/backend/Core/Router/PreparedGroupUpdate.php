<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Hilos\Core\Daemon\BrowserDeliveryTarget;

/** Original membership and address awaiting the group owner's update admission. */
final readonly class PreparedGroupUpdate
{
    /**
     * @param BrowserDeliveryTarget $target Exact original socket address
     * @param string $group Full name resolved on the socket master
     * @param int $generation Original membership generation
     * @param GroupOperationAuthority $authority Exact name observations made before dispatch
     */
    public function __construct(
        public BrowserDeliveryTarget $target,
        public string $group,
        public int $generation,
        public GroupOperationAuthority $authority,
    ) {
    }
}
