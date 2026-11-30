<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

/**
 * The address and label of a section that uses a service key.
 */
final readonly class ServiceKeySection
{
    /**
     * @param string $page Page key
     * @param array<string, string> $params Route parameters
     * @param string $label Section label
     */
    public function __construct(
        public string $page,
        public array $params,
        public string $label,
    ) {
    }
}
