<?php

declare(strict_types=1);

namespace Hilos\Cluster;

/** Successful local cluster configuration reload. */
final readonly class ClusterReloadResult
{
    /**
     * @param bool $changed Whether the local node record changed
     * @param list<string> $restartRequiredKeys Memory ceiling keys whose effective values differ from startup
     */
    public function __construct(public bool $changed, public array $restartRequiredKeys)
    {
    }
}
