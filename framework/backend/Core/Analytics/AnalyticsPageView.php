<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** The view a page opening or a page update stands for, beside the page and the parameters its record carries. */
final readonly class AnalyticsPageView
{
    /**
     * @param string $pageOpeningKey Key of the opening, shared by the page sessions that carry it on: the one the
     *     browser named, or the key of the page session itself when it named none
     * @param AnalyticsPageViewKind $pageViewKind What the record did to the page
     * @param int $viewNo Number of the record within its page session; the opening is 0
     */
    public function __construct(
        public string $pageOpeningKey,
        public AnalyticsPageViewKind $pageViewKind,
        public int $viewNo,
    ) {
    }

    /**
     * Reads the pair a subscribing frame may carry. The browser names no number: an opening is always view 0.
     *
     * @param mixed $pageOpeningKey Claimed key of the opening
     * @param mixed $pageViewKind Claimed kind of the view
     * @return ?self View of the opening, or null when either half is absent or malformed
     */
    public static function fromBrowser(mixed $pageOpeningKey, mixed $pageViewKind): ?self
    {
        $kind = is_string($pageViewKind) ? AnalyticsPageViewKind::tryFrom($pageViewKind) : null;
        if ($kind === null || !is_string($pageOpeningKey)
            || preg_match(AnalyticsJournalRecord::SESSION_KEY_PATTERN, $pageOpeningKey) !== 1
        ) {
            return null;
        }

        return new self($pageOpeningKey, $kind, 0);
    }
}
