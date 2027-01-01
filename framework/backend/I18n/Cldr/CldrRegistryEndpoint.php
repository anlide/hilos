<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\I18n\Exception\CldrReleaseException;

/**
 * Fixed registry endpoint for fetching Unicode CLDR JSON packages.
 *
 * Production always uses the npm registry. The stand gateway endpoint is gated strictly to
 * APP_ENV=test and never exposed through operator settings or custom URL environment variables.
 */
final readonly class CldrRegistryEndpoint
{
    private const string NPM_HOST = 'registry.npmjs.org';
    private const int NPM_PORT = 443;
    private const string NPM_BASE_PATH = '';
    private const string NPM_CANONICAL_ORIGIN = 'https://registry.npmjs.org';

    private const string STAND_GATEWAY_HOST = 'stand-gateway';
    private const int STAND_GATEWAY_PORT = 18000;
    private const string STAND_GATEWAY_PATH_PREFIX = '/cldr/';
    private const string STAND_GATEWAY_CANONICAL_ORIGIN = 'https://stand-gateway:18000';
    private const string TEST_KEY_PATTERN = '/^[A-Za-z0-9_-]+$/D';

    /**
     * @param string $host Canonical HTTPS host name
     * @param int $port Canonical TCP port
     * @param bool $useTls Whether TLS is required
     * @param string $basePath Canonical URL base path (empty for npm, '/cldr/<key>' for stand gateway)
     * @param string $canonicalOrigin Canonical scheme, host, and non-default port prefix
     * @param bool $standGateway Whether this endpoint targets the test stand gateway
     */
    private function __construct(
        public string $host,
        public int $port,
        public bool $useTls,
        public string $basePath,
        public string $canonicalOrigin,
        private bool $standGateway,
    ) {
    }

    /**
     * Returns the fixed production npm registry endpoint.
     *
     * @return self Canonical npm registry endpoint
     */
    public static function npm(): self
    {
        return new self(
            self::NPM_HOST,
            self::NPM_PORT,
            true,
            self::NPM_BASE_PATH,
            self::NPM_CANONICAL_ORIGIN,
            false,
        );
    }

    /**
     * Returns the test stand gateway endpoint for a single test release key under APP_ENV=test.
     *
     * @param string $testKey Test namespace key matching /^[A-Za-z0-9_-]+$/D
     * @return self Canonical stand gateway endpoint
     * @throws CldrReleaseException When APP_ENV is not test or cannot be read
     * @throws InvalidArgumentException When the test key format is invalid
     */
    public static function standGateway(string $testKey): self
    {
        try {
            if (
                Hilos::$env === null
                || !isset(Hilos::$env[EnvConstants::APP_ENV])
                || AppEnv::fromString(Hilos::$env[EnvConstants::APP_ENV]->string()) !== AppEnv::TEST
            ) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::StandEndpointForbidden,
                    null,
                    'CLDR stand gateway endpoint is permitted only when APP_ENV is test',
                );
            }
        } catch (EnvException $e) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::StandEndpointForbidden,
                null,
                'CLDR stand gateway endpoint refused because APP_ENV could not be verified as test',
                $e,
            );
        }

        if (preg_match(self::TEST_KEY_PATTERN, $testKey) !== 1) {
            throw new InvalidArgumentException(
                'CLDR stand gateway test key must contain only ASCII letters, digits, underscores, or hyphens',
            );
        }

        return new self(
            self::STAND_GATEWAY_HOST,
            self::STAND_GATEWAY_PORT,
            true,
            self::STAND_GATEWAY_PATH_PREFIX . $testKey,
            self::STAND_GATEWAY_CANONICAL_ORIGIN,
            true,
        );
    }

    /**
     * Whether this endpoint was created for the test stand gateway.
     *
     * @return bool True only for standGateway() endpoints
     */
    public function isStandGateway(): bool
    {
        return $this->standGateway;
    }

    /**
     * Returns the canonical source URL recorded for a fetched release.
     *
     * @return string Canonical origin concatenated with base path
     */
    public function source(): string
    {
        return $this->canonicalOrigin . $this->basePath;
    }

    /**
     * Builds the HTTP request path for a package's latest manifest.
     *
     * @param CldrPackage $package Target CLDR package
     * @return string Request path for GET <basePath>/<package>/latest
     */
    public function manifestPath(CldrPackage $package): string
    {
        return $this->basePath . '/' . $package->value . '/latest';
    }

    /**
     * Builds the HTTP request path for a specific versioned package tarball.
     *
     * @param CldrPackage $package Target CLDR package
     * @param string $version Verified package version
     * @return string Request path for GET <basePath>/<package>/-/<package>-<version>.tgz
     */
    public function archivePath(CldrPackage $package, string $version): string
    {
        return $this->basePath . '/' . $package->value . '/-/' . $package->value . '-' . $version . '.tgz';
    }

    /**
     * Builds the exact dist.tarball URL required in a package manifest.
     *
     * @param CldrPackage $package Target CLDR package
     * @param string $version Verified package version
     * @return string Exact expected tarball URL
     */
    public function expectedTarballUrl(CldrPackage $package, string $version): string
    {
        return $this->canonicalOrigin . $this->archivePath($package, $version);
    }
}
