<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

/** What one step of an update attempt left behind. */
enum CatalogUpdateStep
{
    /** The work is not over: it waits for something or has more to do, and wants another step. */
    case Pending;

    /** The work is over and did what the request asked. */
    case Succeeded;

    /** The work is over without doing what the request asked. */
    case Failed;
}
