<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** What a page opening or a page update did to the page a browser shows. */
enum AnalyticsPageViewKind: string
{
    /** The browser came to the page. */
    case Open = 'open';

    /** The page stayed and its route parameters became others. */
    case Change = 'change';

    /** The same page under the same parameters was subscribed again; nobody viewed anything new. */
    case Repeat = 'repeat';
}
