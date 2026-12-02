<?php

declare(strict_types=1);

namespace Hilos\DaemonSection;

/** Environment string key presence for one node in the collector's picture. */
final readonly class IntegrationsEnvNodePresence
{
    /**
     * @param string $nodeId Stable node id
     * @param ?list<string> $nonEmptyStringKeys Reported names, or null without a fresh presence report
     */
    public function __construct(public string $nodeId, public ?array $nonEmptyStringKeys)
    {
    }
}
