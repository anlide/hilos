<?php

declare(strict_types=1);

namespace Hilos\Environment;

use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;

/**
 * Validated ordered list of public origins declared in HILOS_ORIGINS.
 *
 * Configuration lives in Hilos::$env and is parsed in memory on each {@see fromEnv()} call
 * with no I/O and no process-wide static cache.
 */
final readonly class InstallationOrigins
{
    /** @var string Separator between entries in HILOS_ORIGINS */
    private const string ENTRY_SEPARATOR = ',';

    /** @var string Delimiter between scheme and authority */
    private const string SCHEME_SEPARATOR = '://';

    /** @var string Delimiter between host and port */
    private const string PORT_SEPARATOR = ':';

    /** @var string Opening delimiter of an IPv6 literal */
    private const string IPV6_OPEN_BRACKET = '[';

    /** @var string Closing delimiter of an IPv6 literal */
    private const string IPV6_CLOSE_BRACKET = ']';

    /** @var string Zone identifier delimiter rejected in IPv6 literals */
    private const string IPV6_ZONE_SEPARATOR = '%';

    /** @var string Opaque browser Origin header value */
    private const string OPAQUE_ORIGIN = 'null';

    /** @var string Pattern matching ASCII whitespace and control bytes */
    private const string FORBIDDEN_CHAR_PATTERN = '/[\x00-\x20\x7f]/';

    /** @var string Characters forbidden inside an origin authority */
    private const string FORBIDDEN_AUTHORITY_CHARS = '@/?#\\';

    /** @var string Pattern identifying dot-and-digit hosts that must be canonical IPv4 */
    private const string NUMERIC_DOT_HOST_PATTERN = '/^[0-9.]+$/D';

    /** @var string Lowercase DNS name with 1..63-character labels and inner hyphens only */
    private const string DNS_HOST_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /** @var string Strict port syntax without sign or leading zeros */
    private const string PORT_PATTERN = '/^[1-9][0-9]{0,4}$/D';

    /** @var int Maximum DNS host length in characters */
    private const int MAX_HOST_LENGTH = 253;

    /** @var int Maximum valid TCP port number */
    private const int MAX_PORT = 65535;

    /** @var int Packed binary byte length of an IPv6 address */
    private const int IPV6_PACKED_BYTES = 16;

    /**
     * @param non-empty-list<InstallationOrigin> $entries Deduplicated canonical origins in declared order
     */
    private function __construct(private array $entries)
    {
    }

    /**
     * Parses, validates, and canonicalizes a comma-separated HILOS_ORIGINS value.
     *
     * Default scheme ports (80 for http, 443 for https) are omitted from the canonical string while
     * keeping the effective port. Duplicate canonical origins collapse to their first occurrence.
     *
     * @param string $rawOrigins Raw HILOS_ORIGINS string
     * @param ?AppEnv $appEnv Active application environment; production-like environments reject http
     * @return self Validated ordered origin set
     * @throws EnvInvalidValueException When HILOS_ORIGINS is empty, malformed, or uses http in a production-like environment
     */
    public static function parse(string $rawOrigins, ?AppEnv $appEnv = null): self
    {
        if ($rawOrigins === '') {
            throw self::invalid('an empty value', $rawOrigins);
        }

        $entries = [];
        $seen = [];
        foreach (explode(self::ENTRY_SEPARATOR, $rawOrigins) as $rawEntry) {
            if ($rawEntry === '') {
                throw self::invalid('an empty entry', $rawOrigins);
            }

            $entry = self::parseEntry($rawEntry, $appEnv);
            if (isset($seen[$entry->origin])) {
                continue;
            }

            $seen[$entry->origin] = true;
            $entries[] = $entry;
        }

        return new self($entries);
    }

    /**
     * Reads and validates HILOS_ORIGINS from the given accessor or Hilos::$env without caching.
     *
     * @param ?EnvAccessor $env Environment accessor to read from; defaults to Hilos::$env
     * @return self Validated ordered origin set
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read from the environment
     * @throws EnvInvalidValueException When the environment accessor is uninitialized or HILOS_ORIGINS is invalid
     */
    public static function fromEnv(?EnvAccessor $env = null): self
    {
        $accessor = $env ?? Hilos::$env;
        if ($accessor === null) {
            throw new EnvInvalidValueException(
                "Environment accessor is not initialized to read '" . EnvConstants::HILOS_ORIGINS->name . "'",
            );
        }

        return self::parse(
            $accessor[EnvConstants::HILOS_ORIGINS]->string(),
            AppEnv::fromString($accessor[EnvConstants::APP_ENV]->string()),
        );
    }

    /**
     * Validates HILOS_ORIGINS from the active environment before startup proceeds.
     *
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read from the environment
     * @throws EnvInvalidValueException When the environment accessor is uninitialized or HILOS_ORIGINS is invalid
     */
    public static function assertConfigured(): void
    {
        self::fromEnv();
    }

    /**
     * Returns the first declared public origin.
     *
     * @return InstallationOrigin Primary origin entry
     */
    public function primary(): InstallationOrigin
    {
        return $this->entries[0];
    }

    /**
     * Returns the canonical string of the primary public origin.
     *
     * @return string Primary canonical origin
     */
    public function primaryOrigin(): string
    {
        return $this->entries[0]->origin;
    }

    /**
     * Returns canonical origin strings in declared order.
     *
     * @return list<string> Canonical origin strings
     */
    public function origins(): array
    {
        return array_map(
            static fn (InstallationOrigin $entry): string => $entry->origin,
            $this->entries,
        );
    }

    /**
     * Returns validated origin entries in declared order.
     *
     * @return list<InstallationOrigin> Validated origin entries
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Checks whether an HTTP Host header matches a declared origin.
     *
     * Hostnames are compared case-insensitively. An explicit port requires an entry with the same
     * host and effective port; an omitted port requires an entry with the same host and its scheme's
     * default port.
     *
     * @param ?string $hostHeader Raw HTTP Host header value; null when absent
     * @return bool True when Host matches an entry in this list
     */
    public function isAllowedHost(?string $hostHeader): bool
    {
        if (
            $hostHeader === null
            || $hostHeader === ''
            || preg_match(self::FORBIDDEN_CHAR_PATTERN, $hostHeader) === 1
            || strpbrk($hostHeader, self::FORBIDDEN_AUTHORITY_CHARS) !== false
        ) {
            return false;
        }

        $parts = self::splitAuthority($hostHeader);
        if ($parts === null) {
            return false;
        }

        [$rawHost, $rawPort] = $parts;
        $host = strtolower($rawHost);
        if (!self::isValidHost($host)) {
            return false;
        }

        $port = null;
        if ($rawPort !== null) {
            $port = self::parsePort($rawPort);
            if ($port === null) {
                return false;
            }
        }

        foreach ($this->entries as $entry) {
            if ($entry->host !== $host) {
                continue;
            }
            if ($port === null ? $entry->hasDefaultPort() : $entry->port === $port) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether a request Origin header exactly matches any declared (scheme, host, port).
     *
     * Scheme and host are matched case-insensitively; empty values, opaque 'null', paths,
     * trailing slashes, queries, fragments, userinfo, and invalid ports are rejected.
     *
     * @param string $originHeader Raw HTTP Origin header value
     * @return bool True when Origin matches an entry in this list
     */
    public function isAllowedOrigin(string $originHeader): bool
    {
        if (
            $originHeader === ''
            || $originHeader === self::OPAQUE_ORIGIN
            || preg_match(self::FORBIDDEN_CHAR_PATTERN, $originHeader) === 1
        ) {
            return false;
        }

        $schemePos = strpos($originHeader, self::SCHEME_SEPARATOR);
        if ($schemePos === false) {
            return false;
        }

        $scheme = strtolower(substr($originHeader, 0, $schemePos));
        if ($scheme !== InstallationOrigin::SCHEME_HTTP && $scheme !== InstallationOrigin::SCHEME_HTTPS) {
            return false;
        }

        $authority = substr($originHeader, $schemePos + strlen(self::SCHEME_SEPARATOR));
        if ($authority === '' || strpbrk($authority, self::FORBIDDEN_AUTHORITY_CHARS) !== false) {
            return false;
        }

        $parts = self::splitAuthority($authority);
        if ($parts === null) {
            return false;
        }

        [$rawHost, $rawPort] = $parts;
        $host = strtolower($rawHost);
        if (!self::isValidHost($host)) {
            return false;
        }

        if ($rawPort !== null) {
            $port = self::parsePort($rawPort);
            if ($port === null) {
                return false;
            }
        } else {
            $port = $scheme === InstallationOrigin::SCHEME_HTTP
                ? InstallationOrigin::DEFAULT_HTTP_PORT
                : InstallationOrigin::DEFAULT_HTTPS_PORT;
        }

        foreach ($this->entries as $entry) {
            if ($entry->scheme === $scheme && $entry->host === $host && $entry->port === $port) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the HTTP refusal status for request Host and Origin headers, or null when allowed.
     *
     * A missing or foreign Host always takes precedence and produces 421 Misdirected Request.
     * When Host is allowed and Origin is absent, the request passes. When Host is allowed and a
     * supplied Origin is foreign or malformed, a mounted MCP route returns 403 Forbidden and any
     * other HTTP route returns 421 Misdirected Request.
     *
     * @param ?string $hostHeader Raw HTTP Host header value; null when absent
     * @param ?string $originHeader Raw HTTP Origin header value; null when absent
     * @param bool $isMountedMcpRoute Whether the matched route is a mounted MCP endpoint
     * @return ?int HTTP refusal status code, or null when the request is allowed
     */
    public function httpRefusalStatus(
        ?string $hostHeader,
        ?string $originHeader,
        bool $isMountedMcpRoute = false,
    ): ?int {
        if (!$this->isAllowedHost($hostHeader)) {
            return HttpConstants::HTTP_MISDIRECTED_REQUEST;
        }

        if ($originHeader === null || $this->isAllowedOrigin($originHeader)) {
            return null;
        }

        return $isMountedMcpRoute
            ? HttpConstants::HTTP_FORBIDDEN
            : HttpConstants::HTTP_MISDIRECTED_REQUEST;
    }

    /**
     * Returns the WebSocket handshake refusal status for Host and Origin headers, or null when allowed.
     *
     * @param ?string $hostHeader Raw HTTP Host header value; null when absent
     * @param ?string $originHeader Raw HTTP Origin header value; null when absent
     * @return ?int 421 Misdirected Request on refusal, or null when allowed
     */
    public function webSocketRefusalStatus(?string $hostHeader, ?string $originHeader): ?int
    {
        return $this->httpRefusalStatus($hostHeader, $originHeader, false);
    }

    /**
     * Parses and validates one entry from HILOS_ORIGINS.
     *
     * @param string $entry Raw entry between commas
     * @param ?AppEnv $appEnv Active application environment
     * @return InstallationOrigin Canonicalized entry
     * @throws EnvInvalidValueException When the entry violates origin syntax or environment policy
     */
    private static function parseEntry(string $entry, ?AppEnv $appEnv): InstallationOrigin
    {
        if (preg_match(self::FORBIDDEN_CHAR_PATTERN, $entry) === 1) {
            throw self::invalid('whitespace or control characters', $entry);
        }

        $schemePos = strpos($entry, self::SCHEME_SEPARATOR);
        if ($schemePos === false) {
            throw self::invalid('a missing scheme', $entry);
        }

        $scheme = substr($entry, 0, $schemePos);
        if ($scheme !== InstallationOrigin::SCHEME_HTTP && $scheme !== InstallationOrigin::SCHEME_HTTPS) {
            throw self::invalid('an unsupported or non-lowercase scheme', $entry);
        }

        if ($scheme === InstallationOrigin::SCHEME_HTTP && $appEnv?->isProductionLike() === true) {
            throw self::invalid("an http origin under APP_ENV={$appEnv->value}", $entry);
        }

        $authority = substr($entry, $schemePos + strlen(self::SCHEME_SEPARATOR));
        if ($authority === '') {
            throw self::invalid('a missing host', $entry);
        }

        if (strpbrk($authority, self::FORBIDDEN_AUTHORITY_CHARS) !== false) {
            throw self::invalid('disallowed userinfo, path, query, or fragment characters', $entry);
        }

        $parts = self::splitAuthority($authority);
        if ($parts === null) {
            throw self::invalid('a malformed host or port', $entry);
        }

        [$host, $rawPort] = $parts;
        if ($host !== strtolower($host) || !self::isValidHost($host)) {
            throw self::invalid('a non-lowercase or invalid host', $entry);
        }

        $defaultPort = InstallationOrigin::defaultPortForScheme($scheme);
        if ($rawPort !== null) {
            $port = self::parsePort($rawPort);
            if ($port === null) {
                throw self::invalid('an invalid port', $entry);
            }
        } else {
            $port = $defaultPort;
        }

        $canonicalOrigin = $port === $defaultPort
            ? $scheme . self::SCHEME_SEPARATOR . $host
            : $scheme . self::SCHEME_SEPARATOR . $host . self::PORT_SEPARATOR . $port;

        return new InstallationOrigin($scheme, $host, $port, $canonicalOrigin);
    }

    /**
     * Splits an authority string into its raw host and optional raw port.
     *
     * @param string $authority Non-empty authority without disallowed delimiter characters
     * @return ?array{string, ?string} Pair of [rawHost, rawPort], or null when structurally invalid
     */
    private static function splitAuthority(string $authority): ?array
    {
        if (str_starts_with($authority, self::IPV6_OPEN_BRACKET)) {
            $closingPos = strpos($authority, self::IPV6_CLOSE_BRACKET);
            if ($closingPos === false) {
                return null;
            }

            $rawHost = substr($authority, 0, $closingPos + 1);
            $tail = substr($authority, $closingPos + 1);
            if ($tail === '') {
                return [$rawHost, null];
            }
            if (!str_starts_with($tail, self::PORT_SEPARATOR)) {
                return null;
            }

            return [$rawHost, substr($tail, 1)];
        }

        if (str_contains($authority, self::IPV6_OPEN_BRACKET) || str_contains($authority, self::IPV6_CLOSE_BRACKET)) {
            return null;
        }

        $colonCount = substr_count($authority, self::PORT_SEPARATOR);
        if ($colonCount > 1) {
            return null;
        }
        if ($colonCount === 1) {
            $colonPos = strpos($authority, self::PORT_SEPARATOR);
            if ($colonPos === false) {
                return null;
            }

            return [substr($authority, 0, $colonPos), substr($authority, $colonPos + 1)];
        }

        return [$authority, null];
    }

    /**
     * Validates a lowercase host as DNS, canonical IPv4, or bracketed canonical IPv6.
     *
     * @param string $host Lowercase host candidate
     * @return bool True when valid
     */
    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, self::IPV6_OPEN_BRACKET)) {
            return self::isValidCanonicalIpv6($host);
        }

        if ($host === '' || strlen($host) > self::MAX_HOST_LENGTH) {
            return false;
        }

        if (preg_match(self::NUMERIC_DOT_HOST_PATTERN, $host) === 1) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return false;
            }
            $packed = inet_pton($host);

            return $packed !== false && inet_ntop($packed) === $host;
        }

        return preg_match(self::DNS_HOST_PATTERN, $host) === 1;
    }

    /**
     * Validates a bracketed lowercase IPv6 literal against canonical RFC 5952 form without zone ID.
     *
     * @param string $bracketedHost Lowercase host beginning with '['
     * @return bool True when canonical IPv6 without zone identifier
     */
    private static function isValidCanonicalIpv6(string $bracketedHost): bool
    {
        if (!str_ends_with($bracketedHost, self::IPV6_CLOSE_BRACKET)) {
            return false;
        }

        $literal = substr($bracketedHost, 1, -1);
        if ($literal === '' || str_contains($literal, self::IPV6_ZONE_SEPARATOR)) {
            return false;
        }

        if (filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }

        $packed = inet_pton($literal);

        return $packed !== false
            && strlen($packed) === self::IPV6_PACKED_BYTES
            && inet_ntop($packed) === $literal;
    }

    /**
     * Parses a strict port token in the 1..65535 range without sign or leading zeros.
     *
     * @param string $rawPort Port substring after ':'
     * @return ?int Valid port number, or null when invalid
     */
    private static function parsePort(string $rawPort): ?int
    {
        if (preg_match(self::PORT_PATTERN, $rawPort) !== 1) {
            return null;
        }

        $port = (int)$rawPort;

        return $port <= self::MAX_PORT ? $port : null;
    }

    /**
     * Builds a diagnostic exception naming HILOS_ORIGINS, the problem, and the offending value.
     *
     * @param string $problem Description of the configuration error
     * @param string $fragment Problematic value or entry
     * @return EnvInvalidValueException Exception for the rejected HILOS_ORIGINS declaration
     */
    private static function invalid(string $problem, string $fragment): EnvInvalidValueException
    {
        return new EnvInvalidValueException(
            "Environment variable '" . EnvConstants::HILOS_ORIGINS->name . "' has {$problem} in '{$fragment}'",
        );
    }
}
