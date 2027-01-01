<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Closure;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\I18n\Translation\TabTranslationDecision;
use Throwable;
use WeakReference;

/**
 * Local outcome and queue admission state for one synchronous page answer attempt.
 *
 * Kept strictly in worker-local memory for the span of one assembly and its queued
 * frames; no other worker or node observes it, so it does not belong in Hilos::$rt.
 *
 * The attempt also holds what its answer changes, until the answer's main frame leaves the
 * worker: the consequences staged while it was assembled and the draft of the windows it
 * wrote for its connection. The exit applies them once, in the order they were staged; a main
 * frame that does not leave throws them away. Nobody but the attempt itself reads them before.
 */
final class PageAnswerAttempt
{
    /** @var string Connection addressed by this page attempt */
    public readonly string $acceptKey;

    /** Decision shared by the answer and its companion frames until worker exit. */
    public readonly ?TabTranslationDecision $translation;

    /** @var ?string Page key bound to this attempt, or null until the frame names it */
    private ?string $page;

    /** @var Closure(): bool Queue-time address validity check for the original router and target */
    private Closure $addressGuard;

    /** @var PageAnswerOutcome Main frame accepted into FIFO by this attempt */
    private PageAnswerOutcome $outcome = PageAnswerOutcome::None;

    /** @var ?WeakReference<SignalDTO> Full answer envelope owned by the queue */
    private ?WeakReference $queuedResponse = null;

    /** @var bool Whether a concrete page handler frame has already claimed this attempt */
    private bool $claimed = false;

    /** @var bool Whether assembly cancellation revoked admission for every frame of this attempt */
    private bool $canceled = false;

    /** @var ?bool Whether the main frame left the worker, or null while that is not decided */
    private ?bool $left = null;

    /** @var list<Closure(): void> Consequences of the answer and window draft writes, in the order they were staged */
    private array $consequences = [];

    /** @var array<string, TableViewportSubscription> Windows this answer wrote for its connection, by table key */
    private array $draftViewports = [];

    /** @var array<string, array<string, list<int|float|string|bool>>> Options to count this answer wrote, by table key */
    private array $draftFacets = [];

    /** @var array<string, true> Tables whose row in focus this answer released */
    private array $draftFocusReleases = [];

    /** @var array<string, bool> Window debts this answer set or cleared, by table key */
    private array $draftWindowDebts = [];

    /** @var list<Closure(): void> Drawn fields the tab declared in flight, laid over the answer's windows after the last consequence */
    private array $renderedOverlays = [];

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
        $this->translation = TabTranslationDecision::capture($acceptKey);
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

    /** @param SignalDTO $signal First accepted whole page for this attempt */
    public function rememberQueuedResponse(SignalDTO $signal): void
    {
        $this->queuedResponse ??= WeakReference::create($signal);
    }

    /** @return ?SignalDTO Full answer an early companion depends on */
    public function queuedResponse(): ?SignalDTO
    {
        return $this->hasAcceptedResponse() ? $this->queuedResponse?->get() : null;
    }

    /**
     * @param PageAnswerOutcome $outcome Main frame kind just offered to FIFO
     * @return bool Whether this attempt holds that kind as its accepted, uncanceled main frame
     */
    public function holdsMainFrame(PageAnswerOutcome $outcome): bool
    {
        return !$this->canceled && $outcome !== PageAnswerOutcome::None && $this->outcome === $outcome;
    }

    /** @return Closure(): bool Queue applicability check for a companion frame of this attempt */
    public function companionFrameGuard(): Closure
    {
        return fn (): bool => !$this->canceled
            && $this->outcome === PageAnswerOutcome::Response
            && ($this->addressGuard)()
            && ($this->hasLeft() || $this->translation?->isCurrent($this->acceptKey) !== false);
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
            && ($this->addressGuard)()
            && $this->translation?->isCurrent($this->acceptKey) !== false;
    }

    /**
     * Keeps a consequence of this answer until its main frame leaves the worker.
     *
     * The consequence runs as the code that staged it: in the execution frame current now —
     * the agent, connection and request the answer was assembled for — and not in the one
     * that drains the queue, so a write its truth source allows still lands. Staged after the
     * decision, the consequence follows it: it runs at once behind a frame that left and is
     * dropped behind one that did not.
     *
     * @param Closure(): void $consequence Write the answer makes once it is on its way
     */
    public function stage(Closure $consequence): void
    {
        if ($this->left === true) {
            $consequence();
        } elseif ($this->left === null) {
            $frame = new ExecutionFrame(
                ExecutionContext::currentAgentId(),
                ExecutionContext::currentAcceptKey(),
                ExecutionContext::currentRequestId(),
            );
            $this->consequences[] = static fn () => ExecutionContext::run($frame, $consequence);
        }
    }

    /** @return bool Whether the main frame's exit has been decided, either way */
    public function isDecided(): bool
    {
        return $this->left !== null;
    }

    /** @return bool Whether the main frame of this attempt left the worker */
    public function hasLeft(): bool
    {
        return $this->left === true;
    }

    /**
     * Applies the staged consequences and the window draft once, as the main frame leaves the worker.
     *
     * The drawn fields the tab declared in flight over a window of the answer are laid over it last,
     * once every write of the answer is done. A second exit, and an exit after the frame stayed,
     * changes nothing.
     *
     * @throws Throwable When a staged consequence fails; the ones after it do not run
     */
    public function leave(): void
    {
        if ($this->left !== null) {
            return;
        }

        $this->left = true;
        $consequences = $this->consequences;
        $this->consequences = [];
        foreach ($consequences as $consequence) {
            $consequence();
        }
        $overlays = $this->renderedOverlays;
        $this->renderedOverlays = [];
        foreach ($overlays as $overlay) {
            $overlay();
        }
        $this->forgetDraft();
    }

    /** Throws the staged consequences and the window draft away: the main frame did not leave the worker. */
    public function stayBehind(): void
    {
        if ($this->left !== null) {
            return;
        }

        $this->left = false;
        $this->consequences = [];
        $this->forgetDraft();
    }

    /**
     * Writes a window into the draft, to replace on exit the one the registry holds now.
     *
     * The exit does not overwrite a window changed meanwhile: the tab's own newer window wins.
     * Only the drawn fields the tab declared over the window it held ride over the answer's window,
     * whether the answer kept that window or wrote a new one instead: the tab's table_rendered names
     * its table, not a window, and lands on whatever window the registry holds for it.
     * The registry takes the draft itself, so the answer's window data lands in it whether it was
     * staged before or after the draft's first write, and those fields go over it only after the
     * last consequence: a copy taken earlier would miss the data staged behind it.
     *
     * @param SubscriptionRegistry $registry Registry of the router this attempt belongs to
     * @param TableViewportSubscription $viewport Window the answer holds for its table
     */
    public function draftTableViewport(SubscriptionRegistry $registry, TableViewportSubscription $viewport): void
    {
        $tableKey = $viewport->tableKey;
        if (!isset($this->draftViewports[$tableKey])) {
            $before = $registry->getTableViewport($this->acceptKey, $tableKey);
            $this->consequences[] = function () use ($registry, $tableKey, $before): void {
                $draft = $this->draftViewports[$tableKey];
                $now = $registry->getTableViewport($this->acceptKey, $tableKey);
                if ($now === $before) {
                    $registry->setTableViewport($this->acceptKey, $draft);
                } elseif ($now !== null && $before !== null && $now->isSameWindow($before)) {
                    $registry->setTableViewport($this->acceptKey, $draft);
                    if ($now->rendered !== $draft->rendered) {
                        $this->renderedOverlays[] = function () use ($registry, $draft, $now): void {
                            if ($registry->getTableViewport($this->acceptKey, $draft->tableKey) === $draft) {
                                $registry->setTableViewport($this->acceptKey, $draft->withRendered($now->rendered, []));
                            }
                        };
                    }
                }
            };
        }
        $this->draftViewports[$tableKey] = $viewport;
    }

    /**
     * Writes the options to count into the draft, unless the registry's options change before the exit.
     *
     * @param SubscriptionRegistry $registry Registry of the router this attempt belongs to
     * @param string $tableKey Table key the options are for
     * @param array<string, list<int|float|string|bool>> $facets Options to count, by filter key
     */
    public function draftTableFacets(SubscriptionRegistry $registry, string $tableKey, array $facets): void
    {
        if (!isset($this->draftFacets[$tableKey])) {
            $before = $registry->getTableFacets($this->acceptKey, $tableKey);
            $this->consequences[] = function () use ($registry, $tableKey, $before): void {
                if ($registry->getTableFacets($this->acceptKey, $tableKey) === $before) {
                    $registry->setTableFacets($this->acceptKey, $tableKey, $this->draftFacets[$tableKey]);
                }
            };
        }
        $this->draftFacets[$tableKey] = $facets;
    }

    /**
     * Releases the row in focus in the draft, unless the registry's focus changes before the exit.
     *
     * @param SubscriptionRegistry $registry Registry of the router this attempt belongs to
     * @param string $tableKey Table key the row belongs to
     */
    public function draftTableFocusRelease(SubscriptionRegistry $registry, string $tableKey): void
    {
        if (isset($this->draftFocusReleases[$tableKey])) {
            return;
        }

        $before = $registry->getTableFocus($this->acceptKey, $tableKey);
        $this->draftFocusReleases[$tableKey] = true;
        $this->consequences[] = function () use ($registry, $tableKey, $before): void {
            if ($registry->getTableFocus($this->acceptKey, $tableKey) === $before) {
                $registry->clearTableFocus($this->acceptKey, $tableKey);
            }
        };
    }

    /**
     * Sets or clears a window debt in the draft, unless the registry's debt changes before the exit.
     *
     * @param SubscriptionRegistry $registry Registry of the router this attempt belongs to
     * @param string $tableKey Table key of the window
     * @param bool $owed Whether the window is owed whole
     */
    public function draftTableWindowDebt(SubscriptionRegistry $registry, string $tableKey, bool $owed): void
    {
        if (!isset($this->draftWindowDebts[$tableKey])) {
            $before = $registry->isTableWindowOwed($this->acceptKey, $tableKey);
            $this->consequences[] = function () use ($registry, $tableKey, $before): void {
                if ($registry->isTableWindowOwed($this->acceptKey, $tableKey) !== $before) {
                    return;
                }
                if ($this->draftWindowDebts[$tableKey]) {
                    $registry->oweTableWindow($this->acceptKey, $tableKey);
                } else {
                    $registry->clearTableWindowDebt($this->acceptKey, $tableKey);
                }
            };
        }
        $this->draftWindowDebts[$tableKey] = $owed;
    }

    /**
     * @param string $tableKey Table key
     * @return ?TableViewportSubscription Window this answer wrote for the table, or null when it wrote none
     */
    public function draftedTableViewport(string $tableKey): ?TableViewportSubscription
    {
        return $this->draftViewports[$tableKey] ?? null;
    }

    /** @return array<string, TableViewportSubscription> Windows this answer wrote, by table key */
    public function draftedTableViewports(): array
    {
        return $this->draftViewports;
    }

    /**
     * @param string $tableKey Table key
     * @return ?array<string, list<int|float|string|bool>> Options this answer wrote for the table, or null when it wrote none
     */
    public function draftedTableFacets(string $tableKey): ?array
    {
        return $this->draftFacets[$tableKey] ?? null;
    }

    /**
     * @param string $tableKey Table key
     * @return bool Whether this answer released the table's row in focus
     */
    public function releasesTableFocus(string $tableKey): bool
    {
        return isset($this->draftFocusReleases[$tableKey]);
    }

    /**
     * @param string $tableKey Table key of the window
     * @return ?bool Window debt this answer wrote, or null when it wrote none
     */
    public function draftedTableWindowDebt(string $tableKey): ?bool
    {
        return $this->draftWindowDebts[$tableKey] ?? null;
    }

    /** Drops the window draft once the exit is decided. */
    private function forgetDraft(): void
    {
        $this->draftViewports = [];
        $this->draftFacets = [];
        $this->draftFocusReleases = [];
        $this->draftWindowDebts = [];
        $this->renderedOverlays = [];
    }
}
