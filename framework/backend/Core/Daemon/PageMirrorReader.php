<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PageMirrorProof;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Router\SignalRouter;
use Throwable;
use WeakMap;
use WeakReference;

/** Reads confirmed starts for the browser sockets on this master. */
final class PageMirrorReader
{
    private const int ADDRESSES_PER_PORTION = 32;
    private const string PLACEMENT_SWEEP = 'placement';

    /** @var WeakMap<AgentId, PageMirrorObservation> Basis held only for a continuous address interest */
    private WeakMap $observations;

    /** @var array<string, PageMirrorSweep> One pending address pass per publisher or authoritative view */
    private array $sweeps = [];

    /** Latest view to revisit the earlier addresses after the current view pass ends. */
    private ?PageMirrorSweep $nextPlacementSweep = null;

    /** @var array<int, WeakReference<AgentId>> Coalesced notifications for live addresses */
    private array $offers = [];

    /** @var ?Closure(AgentId, PageMirrorProof, ?int): void $listener Downstream owner of recovery work */
    private ?Closure $listener = null;

    /** @var ?Closure(?string, ?PeerNodeSession): void Exact placement binding */
    private ?Closure $wake = null;

    private ?ReadyWork $work = null;
    private ?EventLoop $loop = null;
    private int $binding = 0;

    /**
     * @param ClusterPlacement $placement Placement and publication owner
     * @param SignalRouter $router Registry of this master's sockets
     */
    public function __construct(public readonly ClusterPlacement $placement, public readonly SignalRouter $router)
    {
        $this->observations = new WeakMap();
    }

    /**
     * Temporary detachment retains the live interests and their comparison bases.
     *
     * @param ?EventLoop $loop Current master base, absent to detach
     */
    public function bind(?EventLoop $loop): void
    {
        if ($this->loop === $loop) {
            return;
        }
        if ($this->wake !== null) {
            $this->placement->removePageMirrorWake($this->wake);
            $this->wake = null;
        }
        $this->work?->close();
        $this->work = null;
        $binding = ++$this->binding;
        $this->loop = $loop;
        if ($loop === null) {
            return;
        }

        $owner = WeakReference::create($this);
        $this->work = $loop->createReadyWork(static function () use ($owner): void {
            $reader = $owner->get();
            try {
                $reader?->dispatch();
            } catch (Throwable $failure) {
                $reader?->bind(null);
                throw $failure;
            }
        });
        $this->wake = static function (?string $agentId, ?PeerNodeSession $source) use ($owner, $binding): void {
            $reader = $owner->get();
            if ($reader !== null && $reader->binding === $binding) {
                $reader->note($agentId, $source);
            }
        };
        $this->placement->setPageMirrorWake($this->wake);
        $this->note(null, null);
    }

    /**
     * A non-null cutoff offers a newly proved launch to prior slots.
     * A null cutoff cues only work already waiting for usable proof.
     *
     * @param ?Closure(AgentId, PageMirrorProof, ?int): void $listener Recovery owner, absent to detach
     */
    public function setListener(?Closure $listener): void
    {
        if ($this->listener === $listener) {
            return;
        }
        $this->listener = $listener;
        if ($listener === null) {
            $this->offers = [];
        } elseif ($this->loop !== null) {
            $this->note(null, null);
        }
    }

    /**
     * @param AgentId $address Effective owner of the page
     * @return ?PageMirrorProof Exact proof at the time of this read
     */
    public function currentProof(AgentId $address): ?PageMirrorProof
    {
        $proof = $this->loop === null ? null : $this->placement->currentPageMirrorProof($address);
        if ($proof === null && ($interest = $this->router->servingPageAddress($address)) !== null
            && isset($this->observations[$interest])) {
            $this->observations[$interest]->usable = null;
        }
        return $proof;
    }

    /**
     * @param AgentId $address Effective owner of the page
     * @return ?PageMirrorProof Prior observation for legacy returns, which may no longer be usable by the writer
     */
    public function lastConfirmedStart(AgentId $address): ?PageMirrorProof
    {
        $interest = $this->router->servingPageAddress($address);
        return $interest === null ? null : ($this->observations[$interest]->basis ?? null);
    }

    /**
     * @param AgentId $address Effective owner of the page
     * @param PageMirrorProof $proof Exact proof captured by the caller
     * @return bool Whether that proof still has a live source and matching placement
     */
    public function isCurrent(AgentId $address, PageMirrorProof $proof): bool
    {
        return $proof->matches($this->currentProof($address));
    }

    private function note(?string $agentId, ?PeerNodeSession $source): void
    {
        $through = $this->router->servingPageWatermark();
        if ($agentId !== null) {
            $address = $this->router->servingPageAddress(AgentId::fromId($agentId));
            if ($address !== null) {
                $this->observe($address, $through, $source);
            }
            return;
        }

        $floor = $source?->placementTopic(PeerTopicName::HostedAgents)?->freshSinceVersion();
        $key = $source === null ? self::PLACEMENT_SWEEP : serialize($source->nodeId);
        $sweep = new PageMirrorSweep($through, $this->router->servingPageAddresses($through), $source, $floor);
        if ($source === null && isset($this->sweeps[$key])) {
            $this->nextPlacementSweep = $sweep;
        } else {
            $this->sweeps[$key] = $sweep;
        }
        $this->work?->markReady();
    }

    private function observe(AgentId $address, int $through, ?PeerNodeSession $source, bool $fromSweep = false): void
    {
        if ($this->router->servingPageAddress($address) !== $address
            || $this->router->servingPageSlotAfter($address->type, $address->index, null, $through) === null) {
            return;
        }
        $proof = $this->placement->currentPageMirrorProof($address);
        $seen = $this->observations[$address] ?? null;
        if ($source !== null && ($proof?->nodeId ?? $seen?->usable?->nodeId) !== $source->nodeId) {
            return;
        }
        if ($proof === null) {
            if ($seen !== null) {
                $seen->usable = null;
            }
            return;
        }

        $seen ??= $this->observations[$address] = new PageMirrorObservation();
        $changed = !$proof->matches($seen->usable);
        if ($changed) {
            if ($seen->basis === null || $proof->replaces($seen->basis)) {
                $seen->through = $fromSweep ? $this->joinedCutoff($through, $source, $proof->nodeId) : $through;
            }
            $seen->basis = $seen->basis === null ? $proof : $proof->comparisonBasis($seen->basis);
            $seen->usable = $proof;
        }
        if ($this->listener !== null && ($changed || ($seen->through !== null && $this->canOfferCutoff($seen, $proof)))) {
            $this->offers[spl_object_id($address)] = WeakReference::create($address);
            $this->work?->markReady();
        }
    }

    private function dispatch(): void
    {
        $work = $this->work;
        for ($count = 0; $count < self::ADDRESSES_PER_PORTION && $this->work === $work; ++$count) {
            $sweepKey = array_key_first($this->sweeps);
            $offerKey = $this->listener !== null ? array_key_first($this->offers) : null;
            if ($sweepKey === null && $offerKey === null) {
                break;
            }
            if ($sweepKey !== null) {
                $this->visit($sweepKey);
            }
            if ($offerKey !== null) {
                $this->offer($offerKey);
            }
        }
        if ($this->sweeps !== [] || ($this->listener !== null && $this->offers !== [])) {
            $this->work?->markReady();
        }
    }

    private function visit(string $key): void
    {
        $sweep = $this->sweeps[$key];
        unset($this->sweeps[$key]);
        if ($this->isCurrentSweep($sweep) && $sweep->addresses->valid()) {
            $this->observe($sweep->addresses->current(), $sweep->through, $sweep->source, fromSweep: true);
            $sweep->addresses->next();
            $this->sweeps[$key] = $sweep;
        } elseif ($key === self::PLACEMENT_SWEEP && $this->nextPlacementSweep !== null) {
            $this->sweeps[$key] = $this->nextPlacementSweep;
            $this->nextPlacementSweep = null;
        }
    }

    /** The second half can become usable while the first half's cursor is still pending. */
    private function joinedCutoff(int $through, ?PeerNodeSession $source, string $ownerNode): int
    {
        $other = $this->sweeps[$source === null ? serialize($ownerNode) : self::PLACEMENT_SWEEP] ?? null;
        $joined = $other !== null && $this->isCurrentSweep($other) ? max($through, $other->through) : $through;
        // The current view can confirm a start while the address pass still walks an earlier cutoff.
        return max($joined, $this->nextPlacementSweep?->through ?? $joined);
    }

    private function isCurrentSweep(PageMirrorSweep $sweep): bool
    {
        $source = $sweep->source;
        return $source === null || ($source->announcedLeaves === $sweep->announcedLeaves
            && $this->placement->currentPageMirrorPicture($source) !== null
            && $source->placementTopic(PeerTopicName::HostedAgents)?->freshSinceVersion() === $sweep->copyFloor);
    }

    private function offer(int $key): void
    {
        $address = $this->offers[$key]->get();
        unset($this->offers[$key]);
        if ($address === null || $this->router->servingPageAddress($address) !== $address) {
            return;
        }
        $seen = $this->observations[$address];
        $proof = $seen->usable;
        if ($proof === null || !$this->isCurrent($address, $proof)) {
            $seen->usable = null;
            return;
        }

        $through = null;
        if ($this->canOfferCutoff($seen, $proof)) {
            $through = $seen->through;
            $seen->through = null;
            if ($through !== null && $this->router->servingPageSlotAfter($address->type, $address->index, null, $through) === null) {
                $through = null;
            }
        }
        ($this->listener)($address, $proof, $through);
    }

    private function canOfferCutoff(PageMirrorObservation $seen, PageMirrorProof $proof): bool
    {
        return $proof->generation !== null || $seen->basis?->generation === null;
    }
}
