<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

/** What asked for an update of the language and country catalogs from outside sources. */
enum CatalogUpdateTrigger: string
{
    /** A person asked, and may have chosen only some of the groups. */
    case Manual = 'manual';

    /** The schedule came due; such an update always covers every group. */
    case Scheduled = 'scheduled';
}
