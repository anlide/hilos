<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Closure;

/**
 * Local outcome and queue admission state for one synchronous page answer attempt.
 *
 * Kept strictly in worker-local memory for the span of one assembly and its queued
 * frames; no other worker or node observes it, so it does not belong in Hilos::$rt.
 */
final class PageAnswerAttempt
{
    /** @var string Connection addressed by this page attempt */
    public readonly string $acceptKey;

    /** @var ?string Page key bound to this attempt, or null until the frame names it */
    private ?string $page;

    /** @var Closure(): bool Queue-time address validity check for the original router and target */
    private Closure $addressGuard;

    /** @var PageAnswerOutcome Main frame accepted into FIFO by this attempt */
    private PageAnswerOutcome $outcome = PageAnswerOutcome::None;

    /** @var bool Whether a concrete page handler frame has already claimed this attempt */
    private bool $claimed = false;

    /** @var bool Whether assembly cancellation revoked admission for every frame of this attempt */
    private bool $canceled = false;

    /**
     * @param string $acceptKey Connection addressed by this page attempt
     * @param ?string $page Page key when known at authority entry, or null until bound
     * @param Closure(): bool $addressGuard Queue-time address check for this attempt
     */
    public function __construct(
        string $acceptKey,
        ?string $page,
        Closure $addressGuard,
    ) {
        $this->acceptKey = $acceptKey;
        $this->page = $page === '' ? null : $page;
        $this->addressGuard = $addressGuard;
    }

    /** @return bool Whether a page handler frame has already claimed this attempt */
    public function isClaimed(): bool
    {
        return $this->claimed;
    }

    /**
     * @param string $page Page key carried by a frame or main signal
     * @return bool Whether this attempt belongs to that page (or has not bound its page yet)
     */
    public function matchesPage(string $page): bool
    {
        return $page !== '' && ($this->page === null || $this->page === $page);
    }

    /**
     * Claims this attempt for one page handler execution and fixes its page key.
     *
     * @param string $page Page key handled by this frame
     */
    public function claim(string $page): void
    {
        $this->claimed = true;
        if ($this->page === null && $page !== '') {
            $this->page = $page;
        }
    }

    /**
     * Records a main frame accepted into the router FIFO for this attempt.
     *
     * Once a full page_response has been accepted, a later diagnostic error in the same
     * attempt does not downgrade the accepted full response into a terminal replacement.
     *
     * @param PageAnswerOutcome $outcome Main frame kind accepted into FIFO
     */
    public function acceptMainFrame(PageAnswerOutcome $outcome): void
    {
        if ($this->canceled || $outcome === PageAnswerOutcome::None) {
            return;
        }
        if ($this->outcome === PageAnswerOutcome::Response) {
            return;
        }
        $this->outcome = $outcome;
    }

    /** Revokes queue admission for every frame linked to this attempt. */
    public function cancel(): void
    {
        $this->canceled = true;
    }

    /** @return bool Whether a full page_response was accepted into FIFO and the attempt was not canceled */
    public function hasAcceptedResponse(): bool
    {
        return !$this->canceled && $this->outcome === PageAnswerOutcome::Response;
    }

    /** @return Closure(): bool Queue applicability check for a companion frame of this attempt */
    public function companionFrameGuard(): Closure
    {
        return fn (): bool => !$this->canceled
            && $this->outcome === PageAnswerOutcome::Response
            && ($this->addressGuard)();
    }

    /**
     * @param PageAnswerOutcome $frameOutcome Main frame kind queued by this attempt
     * @return Closure(): bool Queue applicability check for that main frame
     */
    public function mainFrameGuard(PageAnswerOutcome $frameOutcome): Closure
    {
        return fn (): bool => !$this->canceled
            && match ($frameOutcome) {
                PageAnswerOutcome::Response => $this->outcome === PageAnswerOutcome::Response,
                PageAnswerOutcome::Moved => $this->outcome === PageAnswerOutcome::Moved,
                PageAnswerOutcome::Error => $this->outcome === PageAnswerOutcome::Error
                    || $this->outcome === PageAnswerOutcome::Response,
                PageAnswerOutcome::None => false,
            }
            && ($this->addressGuard)();
    }
}
