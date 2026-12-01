<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

/**
 * Service key metadata and presence for the current node.
 */
final readonly class ServiceKeyRow
{
    /**
     * @param string $code Stable key code
     * @param string $label Credential label
     * @param string $service Outside service label
     * @param ?ServiceKeySection $section Section that uses the key, or null
     * @param ServiceKeySource $source Effective configuration source
     * @param ?string $envKey Environment variable name, or null when none is declared
     * @param bool $settable Whether the owner offers a write for this row
     */
    public function __construct(
        public string $code,
        public string $label,
        public string $service,
        public ?ServiceKeySection $section,
        public ServiceKeySource $source,
        public ?string $envKey,
        public bool $settable = false,
    ) {
    }

    /**
     * @return bool Whether the key has a configured value
     */
    public function isSet(): bool
    {
        return $this->source !== ServiceKeySource::NONE;
    }
}
