<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;

/** One finite placement walk can reuse its last negative receipt scan across a physical lookup. */
final class PlacementRefusalCheck
{
    private ?int $checkedId = null;

    private ?array $checkedBasis = null;

    /**
     * @param Closure(int): ?array{bool, ?PlacementRefusalIndex, int, ?array} $readBasis Hold kind, receipt index, prefix and placement facts
     */
    public function __construct(private readonly Closure $readBasis)
    {
    }

    /**
     * @param int $id Original hold identity within the caller's cutoff
     * @return Generator<int, null, void, bool> Whether no earlier live receipt covers this hold in the current portion
     */
    public function permits(int $id): Generator
    {
        $basis = ($this->readBasis)($id);
        while ($basis !== null) {
            if ($id === $this->checkedId && $basis === $this->checkedBasis) {
                return true;
            }
            [$agentSignal, $receipts, $through] = $basis;
            foreach ($receipts?->candidates($through) ?? [] as $sequence) {
                if ($receipts->get($sequence)?->covers($id, $agentSignal)) {
                    return false;
                }
                yield;
                $now = ($this->readBasis)($id);
                if ($now !== $basis) {
                    $basis = $now;
                    continue 2;
                }
            }
            $this->checkedBasis = $basis;
            $this->checkedId = $id;
            return true;
        }
        return false;
    }
}
