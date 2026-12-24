<?php

declare(strict_types=1);

namespace Hilos\Auth\MagicLink;

use Hilos\Auth\Verification\VerificationService;
use Hilos\Environment\InstallationOrigins;

/**
 * MagicLinkUrl - assembles the clickable address a magic-link letter carries (HIL-417).
 *
 * The link opens the fixed {@see self::PATH} on the installation's primary address
 * ({@see InstallationOrigins::primaryOrigin()}), its port included. The assembly is a pure
 * function of that origin, so it can be read and tested without an environment behind it:
 * the origins are read one level up, by {@see VerificationService::issue()}, which is also
 * where the token exists.
 *
 * Both params are RFC-3986 encoded.
 */
final class MagicLinkUrl
{
    /** Path of the screen the link opens; AUTH_MAGIC_LINK_PATH on the frontend. */
    public const string PATH = '/auth/magic';

    /** Query param carrying the address the link was issued for. */
    public const string PARAM_EMAIL = 'email';

    /** Query param carrying the issued sign-in token. */
    public const string PARAM_TOKEN = 'token';

    /**
     * Builds the sign-in link on the primary origin from the address and its token.
     *
     * @param string $primaryOrigin Canonical primary origin, without a path or a query
     * @param string $email Normalized address the token was issued for
     * @param string $token Plaintext sign-in token
     * @return string Clickable magic-link URL
     */
    public static function build(string $primaryOrigin, string $email, string $token): string
    {
        $query = http_build_query(
            [
                self::PARAM_EMAIL => $email,
                self::PARAM_TOKEN => $token,
            ],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );

        return $primaryOrigin . self::PATH . '?' . $query;
    }
}
