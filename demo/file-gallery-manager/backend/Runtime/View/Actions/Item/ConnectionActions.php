<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Runtime\View\Actions\Item;

use Demo\FileGalleryManager\Runtime\View\Item\Connection as RuntimeConnection;
use Hilos\Runtime\View\Actions\Item\HilosSessionConnectionActions;

/**
 * Write operations for a single connection (RtItem).
 *
 * Nothing of this demo's own: closing a socket and writing the accepted session identity
 * on its row are the framework's own writes, and this demo makes no others.
 *
 * @extends HilosSessionConnectionActions<RuntimeConnection>
 */
final class ConnectionActions extends HilosSessionConnectionActions
{
}
