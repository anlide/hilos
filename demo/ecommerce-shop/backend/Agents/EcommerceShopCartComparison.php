<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Agents;

use Hilos\Cluster\Connections\ConnectionOrderResult;

/** One comparison of a tab's cart group with the cart its session holds now, asked at the socket's node. */
final class EcommerceShopCartComparison
{
    /** @var bool Whether the request has ended, with an outcome or without one */
    public bool $answered = false;

    /** @var ?ConnectionOrderResult What the socket's node answered, or null when it gave no answer */
    public ?ConnectionOrderResult $outcome = null;

    /**
     * @param ?string $cartGroup Cart group the session holds now, or null when it holds none
     * @param int $generation Membership generation of the row the comparison was asked on
     */
    public function __construct(public readonly ?string $cartGroup, public readonly int $generation)
    {
    }
}
