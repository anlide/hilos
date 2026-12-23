<?php

declare(strict_types=1);

namespace Hilos\Environment;

use Hilos\Environment\Exception\EnvInvalidValueException;

/**
 * One canonical public origin declared in HILOS_ORIGINS.
 */
final readonly class InstallationOrigin
{
    /** @var string HTTP scheme */
    public const string SCHEME_HTTP = 'http';

    /** @var string HTTPS scheme */
    public const string SCHEME_HTTPS = 'https';

    /** @var int Default TCP port for HTTP */
    public const int DEFAULT_HTTP_PORT = 80;

    /** @var int Default TCP port for HTTPS */
    public const int DEFAULT_HTTPS_PORT = 443;

    /**
     * @param string $scheme Lowercase origin scheme ('http' or 'https')
     * @param string $host Lowercase DNS name, canonical IPv4, or bracketed canonical IPv6
     * @param int $port Effective port in the 1..65535 range
     * @param string $origin Canonical origin string with the scheme's default port omitted
     */
    public function __construct(
        public string $scheme,
        public string $host,
        public int $port,
        public string $origin,
    ) {
    }

    /**
     * Returns the default TCP port for an accepted origin scheme.
     *
     * @param string $scheme Lowercase origin scheme ('http' or 'https')
     * @return int Default port (80 for http, 443 for https)
     * @throws EnvInvalidValueException When the scheme is neither http nor https
     */
    public static function defaultPortForScheme(string $scheme): int
    {
        return match ($scheme) {
            self::SCHEME_HTTP => self::DEFAULT_HTTP_PORT,
            self::SCHEME_HTTPS => self::DEFAULT_HTTPS_PORT,
            default => throw new EnvInvalidValueException("Unsupported origin scheme '{$scheme}'"),
        };
    }

    /**
     * Reports whether this origin uses the default port for its scheme.
     *
     * @return bool True when port is 80 for http or 443 for https
     */
    public function hasDefaultPort(): bool
    {
        return ($this->scheme === self::SCHEME_HTTP && $this->port === self::DEFAULT_HTTP_PORT)
            || ($this->scheme === self::SCHEME_HTTPS && $this->port === self::DEFAULT_HTTPS_PORT);
    }
}
