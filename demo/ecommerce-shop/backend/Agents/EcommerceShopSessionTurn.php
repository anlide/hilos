<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Agents;

use Closure;

/** One session frame's work on an exact socket, including any wait for its group receipt. */
final readonly class EcommerceShopSessionTurn
{
    /**
     * @param Closure(Closure(): bool, Closure(?bool): void): void $start Starts the frame in its original socket's turn
     * @param Closure(?bool): void $finish Reports application, with null when its identity write failed
     */
    public function __construct(public Closure $start, public Closure $finish)
    {
    }
}
