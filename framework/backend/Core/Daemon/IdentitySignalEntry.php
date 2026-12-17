<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;

/** An identity obligation whose payload belongs to the original parked or ready array. */
final class IdentitySignalEntry
{
    public ?int $releaseId = null;

    /** Refusal owed on expiry of a policy opening's wait, cleared on any other release. */
    public ?PageDeliveryRefusal $identityDeadlineRefusal = null;

    /** @var ?Closure(): bool Original verification authority of a code-admitted Maintenance subscribe */
    public ?Closure $windowCurrent = null;

    /** @var ?Closure(): void Removes the original verification authority watch */
    public ?Closure $stopWindowWatch = null;

    /**
     * @param int $id Original monotonic parked identity
     * @param string $acceptKey Original browser connection
     * @param string $page Original requested page
     */
    public function __construct(public readonly int $id, public readonly string $acceptKey, public readonly string $page)
    {
    }
}
