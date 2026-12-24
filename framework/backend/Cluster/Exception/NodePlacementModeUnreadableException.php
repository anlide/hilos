<?php

declare(strict_types=1);

namespace Hilos\Cluster\Exception;

use Hilos\Cluster\Placement\NodePlacementModeStore;

/**
 * A placement mode was left on disk and this daemon cannot tell what it said (HIL-2777).
 *
 * Raised by {@see NodePlacementModeStore::load()} for a file that exists but cannot be read, does
 * not decode, carries a version this build does not know, names an unknown mode, or holds no valid
 * revision. It refuses the startup rather than degrading to "open": the file may have said that the
 * node is blocked, and reading it as open would lift a block nobody lifted.
 *
 * A missing file is not this: a node whose mode was never changed has none, and that is the
 * ordinary startup.
 */
final class NodePlacementModeUnreadableException extends ClusterException
{
}
