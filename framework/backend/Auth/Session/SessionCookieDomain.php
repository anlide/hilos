<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\InstallationOrigin;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;

/**
 * SessionCookieDomain - the single owner of the session cookie Domain attribute rule (HIL-2559).
 *
 * When HILOS_SESSION_COOKIE_DOMAIN is declared, the session cookie and its rotation ticket
 * cookie carry Domain=<domain> for requests whose Host matches or sits beneath that domain,
 * allowing a split page host and WebSocket host to share one session.
 *
 * The declared domain is read from Hilos::$env on every call, with no I/O or process cache,
 * keeping {@see forHost()} safe on the master WebSocket handshake path.
 */
final class SessionCookieDomain
{
    /** @var string Bare host name: dot-separated labels of letters, digits and inner hyphens, read in lower case */
    private const string HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/D';

    /** @var int Longest host name a declaration accepts, in characters */
    private const int MAX_HOST_CHARS = 253;

    /** @var string DNS label separator */
    private const string LABEL_SEPARATOR = '.';

    /** @var string Cookie name prefix that browsers reject whenever Domain is present */
    private const string HOST_ONLY_COOKIE_PREFIX = '__Host-';

    /**
     * Declared session cookie domain, trimmed and read in lower case.
     *
     * Empty or blank is not a domain. This does not judge the shape of the value;
     * assertConfigured() does that and quotes it as declared.
     *
     * @return ?string Lowercase domain; null when the variable is unset or blank
     * @throws EnvException When the environment value cannot be read
     */
    public static function declared(): ?string
    {
        $declared = trim(Hilos::$env[EnvConstants::HILOS_SESSION_COOKIE_DOMAIN]->string());
        if ($declared === '') {
            return null;
        }

        return strtolower($declared);
    }

    /**
     * Resolves the cookie Domain attribute for a request Host header.
     *
     * Pure memory lookup (env and header string only, no I/O), safe to call on the master
     * WebSocket handshake path.
     *
     * @param ?string $hostHeader Raw HTTP Host header value; null when absent
     * @return ?string Lowercase declared domain when Host equals it or is a subdomain of it; null otherwise
     * @throws EnvException When the environment value cannot be read
     */
    public static function forHost(?string $hostHeader): ?string
    {
        $domain = self::declared();
        if ($domain === null || $hostHeader === null) {
            return null;
        }

        $host = self::extractHost($hostHeader);
        if ($host === null) {
            return null;
        }

        if ($host === $domain || str_ends_with($host, self::LABEL_SEPARATOR . $domain)) {
            return $domain;
        }

        return null;
    }

    /**
     * Validates HILOS_SESSION_COOKIE_DOMAIN at daemon startup before any client connects.
     *
     * Empty or unset leaves host-only cookies active and skips validation, including the
     * __Host- cookie prefix check.
     *
     * @throws EnvException When an environment value cannot be read
     * @throws EnvInvalidValueException When the declared domain is an IP address, not a bare host name,
     *     a single-label host without a dot, or paired with a __Host- session cookie name
     */
    public static function assertConfigured(): void
    {
        $declared = trim(Hilos::$env[EnvConstants::HILOS_SESSION_COOKIE_DOMAIN]->string());
        if ($declared === '') {
            return;
        }

        $domain = strtolower($declared);
        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw self::invalid('an IP address', $declared);
        }

        if (strlen($domain) > self::MAX_HOST_CHARS || preg_match(self::HOST_PATTERN, $domain) !== 1) {
            throw self::invalid('a host that is not a bare host name', $declared);
        }

        if (!str_contains($domain, self::LABEL_SEPARATOR)) {
            throw self::invalid('a single-label host without a dot', $declared);
        }

        $cookieName = SessionCookieName::resolve();
        if (str_starts_with($cookieName, self::HOST_ONLY_COOKIE_PREFIX)) {
            throw new EnvInvalidValueException(
                "Environment variable '" . EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name
                . "' cannot be set while session cookie name '{$cookieName}' starts with '"
                . self::HOST_ONLY_COOKIE_PREFIX . "'",
            );
        }
    }

    /**
     * Startup line naming which hosts of HILOS_ORIGINS sit under the session cookie domain.
     *
     * Hosts keep the order of the list, each named once and without its port, which a cookie domain
     * does not know. The line speaks about those hosts, not about a session: the cookie is decided by
     * the Host of each handshake ({@see forHost()}). Environment only, no I/O.
     *
     * @return string Info line for the daemon log
     * @throws EnvException When an environment value cannot be read
     * @throws EnvInvalidValueException When HILOS_ORIGINS is malformed, which the daemon start has refused already
     */
    public static function coverage(): string
    {
        $hosts = array_unique(array_map(
            static fn (InstallationOrigin $entry): string => $entry->host,
            InstallationOrigins::fromEnv()->entries(),
        ));
        $covered = [];
        $outside = [];
        foreach ($hosts as $position => $host) {
            $label = $position === 0 ? $host . ' (primary)' : $host;
            if (self::forHost($host) !== null) {
                $covered[] = $label;
            } else {
                $outside[] = $label;
            }
        }

        $domain = self::declared();
        if ($domain === null) {
            // A domain that is not declared covers no host, so every one of them is outside.
            return 'Session cookie domain is not set (' . EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name
                . '): each installation host keeps its own session cookie: ' . implode(', ', $outside);
        }
        if ($covered === []) {
            return "Session cookie domain '{$domain}' covers no installation host; outside it: " . implode(', ', $outside);
        }

        return "Session cookie domain '{$domain}' covers installation hosts: " . implode(', ', $covered)
            . ($outside === [] ? '' : '; outside it: ' . implode(', ', $outside));
    }

    /**
     * Extracts a lowercase bare hostname from an HTTP Host header value.
     *
     * @param string $hostHeader Raw HTTP Host header value
     * @return ?string Lowercase bare hostname, or null when empty, IPv6, or malformed
     */
    private static function extractHost(string $hostHeader): ?string
    {
        $trimmed = trim($hostHeader);
        if ($trimmed === '' || str_starts_with($trimmed, '[')) {
            return null;
        }

        $colonPos = strpos($trimmed, ':');
        if ($colonPos !== false) {
            $port = substr($trimmed, $colonPos + 1);
            if ($port === '' || !ctype_digit($port)) {
                return null;
            }
            $trimmed = substr($trimmed, 0, $colonPos);
        }

        $host = strtolower($trimmed);
        if ($host === '' || strlen($host) > self::MAX_HOST_CHARS || preg_match(self::HOST_PATTERN, $host) !== 1) {
            return null;
        }

        return $host;
    }

    /**
     * @param string $problem What is wrong with the declared domain
     * @param string $value Declared value quoted in the refusal
     * @return EnvInvalidValueException Refusal naming the variable, reason, and value
     */
    private static function invalid(string $problem, string $value): EnvInvalidValueException
    {
        return new EnvInvalidValueException(
            "Environment variable '" . EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . "' has {$problem} in '{$value}'",
        );
    }
}
