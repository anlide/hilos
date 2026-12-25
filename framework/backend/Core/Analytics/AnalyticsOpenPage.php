<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** An open page of a connection as the master remembers it, at the view its last frame made of it. */
final readonly class AnalyticsOpenPage
{
    /**
     * @param string $key Page session key, 32 lowercase hex characters
     * @param string $pageName Page name from the subscribing frame
     * @param ?array<string, mixed> $params Whole route parameters of the page now, or null for none
     * @param AnalyticsPageView $view View the last frame of the page stands for
     */
    public function __construct(
        public string $key,
        public string $pageName,
        public ?array $params,
        public AnalyticsPageView $view,
    ) {
    }

    /**
     * Lays an update over the top level of the parameters, as the page subscription does, and numbers its view.
     *
     * Every update takes the next number; one that leaves the parameters as they were is a repeat.
     *
     * @param ?array<string, mixed> $params Parameters the update carries; null or empty changes nothing
     * @return self Same page at its next view
     */
    public function updated(?array $params): self
    {
        $merged = $params === null || $params === [] ? $this->params : array_merge($this->params ?? [], $params);
        $kind = AnalyticsCanonicalMap::same($this->params, $merged) ? AnalyticsPageViewKind::Repeat : AnalyticsPageViewKind::Change;

        return new self(
            $this->key,
            $this->pageName,
            $merged,
            new AnalyticsPageView($this->view->pageOpeningKey, $kind, $this->view->viewNo + 1),
        );
    }
}
