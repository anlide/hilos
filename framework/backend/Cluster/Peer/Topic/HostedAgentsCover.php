<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\Placement\PlacementId;

/** The exact-order projection of an accepted full hosted picture. */
final class HostedAgentsCover
{
    public const int ENTRIES_PER_BLOCK = 64;

    /** @var array<string, int> Direct address lookup into the retained blocks */
    private array $directory = [];

    /** @var array<int, array<string, ?PlacementId>> Blocks of exact orders */
    private array $blocks = [];

    /** @var ?Closure(): void Credit returned only after the last block is gone */
    private ?Closure $release = null;

    /**
     * @param int $bytes Size of the source frame, used to charge retained cover capacity
     * @param Closure(Closure(): bool): void $discard Schedules one block per physical release step
     */
    public function __construct(public readonly int $bytes, private readonly Closure $discard)
    {
    }

    /**
     * @param string $address Address in the full picture
     * @param ?PlacementId $order Exact hosted order, if any
     */
    public function index(string $address, ?PlacementId $order): void
    {
        if ($order === null && !isset($this->directory[$address])) {
            return;
        }
        $block = $this->directory[$address] ??= intdiv(count($this->directory), self::ENTRIES_PER_BLOCK);
        $this->blocks[$block][$address] = $order;
    }

    /**
     * @param string $address Address being checked
     * @return ?PlacementId Order in this picture
     */
    public function order(string $address): ?PlacementId
    {
        $block = $this->directory[$address] ?? null;
        return $block === null ? null : $this->blocks[$block][$address];
    }

    /** @param Closure(): void $release Returns this cover's capacity to its exact session */
    public function retain(Closure $release): void
    {
        $this->release = $release;
    }

    /** Surrenders the index to the peer cleanup owner. */
    public function discard(): void
    {
        ($this->discard)($this->releaseBlock(...));
    }

    /** @return bool Whether one more block still needs physical release */
    private function releaseBlock(): bool
    {
        $block = array_key_last($this->blocks);
        if ($block !== null) {
            foreach ($this->blocks[$block] as $address => $order) {
                unset($this->directory[$address]);
            }
            unset($this->blocks[$block]);
        }
        if ($this->blocks !== []) {
            return true;
        }
        $release = $this->release;
        $this->release = null;
        $release?->__invoke();
        return false;
    }
}
