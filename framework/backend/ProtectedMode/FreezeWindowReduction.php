<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeHashSet;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeProgress;
use Hilos\Cluster\Peer\Topic\FreezeProgressPositions;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use stdClass;

/** One prepared reduction on the leader's existing freeze work budget. */
final class FreezeWindowReduction
{
    public private(set) ?FreezeWindow $window = null;
    public private(set) ?FreezeWindowSource $initiatorSource = null;
    public private(set) ?FreezeProgress $progress = null;
    public private(set) ?FreezeProgressPositions $progressPositions = null;
    public private(set) bool $verify = false;
    public private(set) bool $refreeze = false;

    private readonly FreezeHashSet $passes;
    private readonly FreezeHashSet $sessions;

    /**
     * @param FreezeIntent $intent Exact leader decision from which the reduction started
     * @param stdClass $authority Local tenure, including withdrawals within the same term
     * @param Closure $retirement Owner of the temporary indexes and resulting window
     */
    public function __construct(
        public readonly FreezeIntent $intent,
        public readonly stdClass $authority,
        private readonly Closure $retirement,
    ) {
        $this->passes = new FreezeHashSet($retirement);
        $this->sessions = new FreezeHashSet($retirement);
    }

    /**
     * @param string $hash Pass proved by the accepted target or current initiator
     * @return Generator<int, int> Paid insertion in the accumulated pass index
     */
    public function acceptPass(string $hash): Generator
    {
        yield from $this->passes->include($hash);
    }

    /**
     * @param string $hash Session proved by the accepted target or a verified admission
     * @return Generator<int, int> Paid insertion in the accumulated admission index
     */
    public function acceptSession(string $hash): Generator
    {
        yield from $this->sessions->include($hash);
    }

    /**
     * @param string $hash Pass named by the source of a new admission
     * @return Generator<int, int, mixed, bool> Paid lookup of a pass proved for this window
     */
    public function hasPass(string $hash): Generator
    {
        return yield from $this->passes->contains($hash);
    }

    /**
     * @param FreezeWindowSource $source Source of the checked initiator facts
     * @param bool $verify Whether this active target may enter verification
     * @param bool $refreeze Whether this full verification window may close
     * @param ?FreezeProgress $progress Newly seen step with its original epoch
     * @param ?FreezeProgressPositions $progressPositions Prepared history when this publishes a new position
     */
    public function acceptInitiator(
        FreezeWindowSource $source,
        bool $verify,
        bool $refreeze,
        ?FreezeProgress $progress,
        ?FreezeProgressPositions $progressPositions,
    ): void {
        $this->initiatorSource = $source;
        $this->verify = $verify;
        $this->refreeze = $refreeze;
        $this->progress = $progress;
        $this->progressPositions = $progressPositions;
    }

    /**
     * @param ?FreezeCircle $circle Accepted photograph for this generation
     * @throws PeerTransportException When the window hash sets are invalid
     */
    public function finish(?FreezeCircle $circle): void
    {
        $target = $this->intent->target;
        if ($target?->phase !== ProtectedModeRuntime::PHASE_VERIFYING && $circle === null) {
            return;
        }
        if ($target?->window !== null && $this->passes->count() === count($target->window->passHashes)
            && $this->sessions->count() === count($target->window->admittedSessionTokenHashes) && $circle === $target->window->circle) {
            $this->window = $target->window;
            return;
        }
        $this->window = new FreezeWindow($this->passes, $this->sessions, $circle);
        FreezePayloadRetirement::bind($this->window, $this->retirement);
    }
}
