<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Exception;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\MalformedInput;

/**
 * Exception thrown when an upgrade request names an address the installation did not declare.
 *
 * The message names the header and its value: whoever forgot to declare an address, or runs a proxy
 * that drops the port, reads the reason in the journal. The marker its grandparent already carries is
 * repeated here because the check that asks for it reads one level of inheritance.
 */
final class HandshakeAddressRefusedException extends HandshakeFailedException implements MalformedInput
{
    /**
     * @param string $host Host header value outside HILOS_ORIGINS
     * @return static Refusal naming the Host header
     */
    public static function unlistedHost(string $host): static
    {
        return static::unlisted(HttpConstants::HEADER_HOST, $host);
    }

    /**
     * @param string $origin Origin header value outside HILOS_ORIGINS
     * @return static Refusal naming the Origin header
     */
    public static function unlistedOrigin(string $origin): static
    {
        return static::unlisted(HttpConstants::HEADER_ORIGIN, $origin);
    }

    /**
     * @return static Refusal of a request that names no host
     */
    public static function missingHost(): static
    {
        return new static(HttpConstants::HEADER_HOST . ' header is missing');
    }

    /**
     * @param string $header Header name
     * @param string $value Header value as received; quoted as JSON because its bytes are the client's
     * @return static Refusal naming the header and its value
     */
    private static function unlisted(string $header, string $value): static
    {
        $quoted = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        return new static("{$header} {$quoted} is not listed in " . EnvConstants::HILOS_ORIGINS->name);
    }
}
