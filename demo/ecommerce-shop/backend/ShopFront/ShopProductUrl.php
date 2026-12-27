<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\ShopFront;

use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\InstallationOrigins;

/** Reads storefront product addresses and builds links on the primary installation origin. */
final readonly class ShopProductUrl
{
    private const string PATH_PREFIX = '/product/';
    private const string ADDRESS_PATTERN = '~\A(?:(?<origin>[^/]+://[^/]+))?' . self::PATH_PREFIX . '(?<slug>[^/]+)\z~';
    private const string INVALID_ESCAPE_PATTERN = '/%(?![0-9A-Fa-f]{2})/';

    /** @param InstallationOrigins $origins Public origins of the shop installation */
    public function __construct(private InstallationOrigins $origins)
    {
    }

    /**
     * @return self Product address reader and link builder for the active installation
     * @throws EnvException When the installation environment cannot be read
     * @throws EnvInvalidValueException When the installation origins are missing or invalid
     */
    public static function fromEnv(): self
    {
        return new self(InstallationOrigins::fromEnv());
    }

    /**
     * @param string $address Root-relative product path or full URL on an installation origin
     * @return ?string Exact decoded slug, or null when the address is invalid
     */
    public function parseSlug(string $address): ?string
    {
        $address = substr($address, 0, strcspn($address, '?#'));
        if (preg_match(self::ADDRESS_PATTERN, $address, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        if ($parts['origin'] !== null && !$this->origins->isAllowedOrigin($parts['origin'])) {
            return null;
        }
        if (preg_match(self::INVALID_ESCAPE_PATTERN, $parts['slug']) === 1) {
            return null;
        }

        $slug = rawurldecode($parts['slug']);
        if (!mb_check_encoding($slug, 'UTF-8') || strpbrk($slug, '/\\') !== false) {
            return null;
        }

        return $slug;
    }

    /**
     * @param string $slug Current stored product slug
     * @return string Absolute product URL on the primary installation origin
     */
    public function currentUrl(string $slug): string
    {
        return $this->origins->primaryOrigin() . self::PATH_PREFIX . rawurlencode($slug);
    }
}
