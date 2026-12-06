<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use WeakMap;

/**
 * One physical source indexes its tails by each observing master's set of live prefixes.
 * Ending a prefix changes that shared set once. Its weak tail entries remain until retirement visits each source.
 */
class SignalDispatchObservers
{
    /** @var WeakMap<WeakMap<SignalDispatchPrefix, true>, WeakMap<SignalDispatchPrefix, int>> Physical tails by their master's live selection */
    private readonly WeakMap $registrations;

    public function __construct()
    {
        $this->registrations = new WeakMap();
    }

    /**
     * @param SignalDispatchPrefix $prefix Boundary capturing work on this source
     * @param int $tail Inclusive physical end, zero for a child or an observed lifetime
     */
    public function register(SignalDispatchPrefix $prefix, int $tail = 0): void
    {
        $tails = $this->registrations[$prefix->livePrefixes] ??= new WeakMap();
        $tails[$prefix] = max($tails[$prefix] ?? 0, $tail);
    }

    /** @param SignalDispatchPrefix $prefix Observer whose physical registration ends */
    public function remove(SignalDispatchPrefix $prefix): void
    {
        $tails = $this->registrations[$prefix->livePrefixes] ?? null;
        if ($tails !== null) {
            unset($tails[$prefix]);
            if (count($tails) === 0) {
                unset($this->registrations[$prefix->livePrefixes]);
            }
        }
    }

    /**
     * @param SignalDispatchPrefix $prefix Candidate at this physical source
     * @return ?int Captured tail, absent before discovery or after release
     */
    public function tail(SignalDispatchPrefix $prefix): ?int
    {
        return $this->registrations[$prefix->livePrefixes][$prefix] ?? null;
    }

    /** @return Generator<SignalDispatchPrefix, int> Live observers with their exact physical membership */
    public function members(): Generator
    {
        $owners = $this->registrations->getIterator();
        while ($owners->valid()) {
            $entries = $owners->key()->getIterator();
            $owners->next();
            while ($entries->valid()) {
                $prefix = $entries->key();
                $entries->next();
                $tail = $this->tail($prefix);
                if ($tail !== null) {
                    yield $prefix => $tail;
                }
            }
        }
    }
}
