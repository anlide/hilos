<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Exception\InvalidFormatException;

/** Source and plain-text guidance for a service-key reset. */
final readonly class ServiceKeyResetInfo
{
    /**
     * @param ServiceKeySource $source Effective source
     * @param ?ServiceKeySource $afterSource Default source when a local override can be removed
     * @param ?string $warning Consequence of removing the override, if any
     * @param ?string $reason Explanation when there is no override to remove
     */
    private function __construct(
        public ServiceKeySource $source,
        public ?ServiceKeySource $afterSource,
        public ?string $warning,
        public ?string $reason,
    ) {
    }

    /**
     * @param ServiceKeySource $afterSource Source after removing the override
     * @param ?string $warning Consequence of removing the override, if any
     * @return self Preview for a local override
     * @throws InvalidFormatException When the default source is a local override
     */
    public static function withOverride(ServiceKeySource $afterSource, ?string $warning): self
    {
        self::requireDefaultSource($afterSource);

        return new self(ServiceKeySource::HERE, $afterSource, $warning, null);
    }

    /**
     * @param ServiceKeySource $source Source after removing the override
     * @throws InvalidFormatException When the reset result is a local override
     */
    public static function requireDefaultSource(ServiceKeySource $source): void
    {
        if ($source === ServiceKeySource::HERE) {
            throw new InvalidFormatException('The reset result must be an environment value or no value.');
        }
    }

    /**
     * @param ServiceKeySource $source Effective source without a local override
     * @param string $reason Explanation of why there is no override to remove
     * @return self Guidance for a key without an override
     * @throws InvalidFormatException When the source is a local override
     */
    public static function withoutOverride(ServiceKeySource $source, string $reason): self
    {
        if ($source === ServiceKeySource::HERE) {
            throw new InvalidFormatException('A local service key requires a reset preview.');
        }

        return new self($source, null, null, $reason);
    }
}
