<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** The allowed source fields of one browser arrival, before it is tied to a connection. */
final readonly class AnalyticsBrowserEntry
{
    private const string KEY_PATTERN = '/\A[0-9a-f]{32}\z/';
    private const string DNS_PATTERN = '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/';
    private const int DOMAIN_MAX_CHARS = 253;
    private const int UTM_MAX_CHARS = 255;

    /**
     * @param string $entryKey Browser-generated key shared by every delivery of this arrival
     * @param ?string $referrerDomain External DNS name
     * @param ?string $utmSource Campaign source
     * @param ?string $utmMedium Campaign medium
     * @param ?string $utmCampaign Campaign name
     * @param ?string $utmTerm Campaign term
     * @param ?string $utmContent Campaign content
     */
    private function __construct(
        public string $entryKey,
        public ?string $referrerDomain,
        public ?string $utmSource,
        public ?string $utmMedium,
        public ?string $utmCampaign,
        public ?string $utmTerm,
        public ?string $utmContent,
    ) {
    }

    /**
     * Normalizes the individual browser fields against the host of the socket's Upgrade Origin.
     *
     * @param ?string $originHost Canonical host from self::originHost(), if available
     * @param mixed $entryKey Claimed arrival key
     * @param mixed $referrerDomain Claimed referring domain
     * @param mixed $utmSource Claimed campaign source
     * @param mixed $utmMedium Claimed campaign medium
     * @param mixed $utmCampaign Claimed campaign name
     * @param mixed $utmTerm Claimed campaign term
     * @param mixed $utmContent Claimed campaign content
     * @return ?self Arrival with safe fields, or null when the key is invalid
     */
    public static function fromBrowser(
        ?string $originHost,
        mixed $entryKey,
        mixed $referrerDomain = null,
        mixed $utmSource = null,
        mixed $utmMedium = null,
        mixed $utmCampaign = null,
        mixed $utmTerm = null,
        mixed $utmContent = null,
    ): ?self {
        if (!self::isValidEntryKey($entryKey)) {
            return null;
        }

        $domain = self::normalizeDomain($referrerDomain);

        return new self(
            $entryKey,
            $originHost === null || $originHost === $domain ? null : $domain,
            self::normalizeUtm($utmSource),
            self::normalizeUtm($utmMedium),
            self::normalizeUtm($utmCampaign),
            self::normalizeUtm($utmTerm),
            self::normalizeUtm($utmContent),
        );
    }

    /**
     * Restores a journal value only when every stored field is already canonical.
     *
     * @param string $entryKey Stored arrival key
     * @param ?string $referrerDomain Stored domain, already compared with the Origin at collection
     * @param ?string $utmSource Stored campaign source
     * @param ?string $utmMedium Stored campaign medium
     * @param ?string $utmCampaign Stored campaign name
     * @param ?string $utmTerm Stored campaign term
     * @param ?string $utmContent Stored campaign content
     * @return ?self Stored arrival, or null for a malformed journal record
     */
    public static function fromJournal(
        string $entryKey,
        ?string $referrerDomain,
        ?string $utmSource,
        ?string $utmMedium,
        ?string $utmCampaign,
        ?string $utmTerm,
        ?string $utmContent,
    ): ?self {
        if (!self::isValidEntryKey($entryKey)
            || !self::isCanonicalSource($referrerDomain, $utmSource, $utmMedium, $utmCampaign, $utmTerm, $utmContent)
        ) {
            return null;
        }

        return new self($entryKey, $referrerDomain, $utmSource, $utmMedium, $utmCampaign, $utmTerm, $utmContent);
    }

    /**
     * @internal
     * @param mixed $value Candidate arrival key
     * @return bool Whether the value is exactly 32 lowercase hexadecimal characters
     */
    public static function isValidEntryKey(mixed $value): bool
    {
        return is_string($value) && preg_match(self::KEY_PATTERN, $value) === 1;
    }

    /**
     * @internal
     * @param ?string $referrerDomain Expected referring domain
     * @param ?string $utmSource Expected campaign source
     * @param ?string $utmMedium Expected campaign medium
     * @param ?string $utmCampaign Expected campaign name
     * @param ?string $utmTerm Expected campaign term
     * @param ?string $utmContent Expected campaign content
     * @return bool Whether all source fields already match their canonical forms
     */
    public static function isCanonicalSource(
        ?string $referrerDomain,
        ?string $utmSource,
        ?string $utmMedium,
        ?string $utmCampaign,
        ?string $utmTerm,
        ?string $utmContent,
    ): bool {
        return self::normalizeDomain($referrerDomain) === $referrerDomain
            && self::normalizeUtm($utmSource) === $utmSource
            && self::normalizeUtm($utmMedium) === $utmMedium
            && self::normalizeUtm($utmCampaign) === $utmCampaign
            && self::normalizeUtm($utmTerm) === $utmTerm
            && self::normalizeUtm($utmContent) === $utmContent;
    }

    /**
     * @param ?string $origin Serialized HTTP(S) Origin from the Upgrade
     * @return ?string Canonical DNS name or IP literal of a known origin
     */
    public static function originHost(?string $origin): ?string
    {
        if ($origin === null || preg_match('~\Ahttps?://([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?\z~i', $origin, $parts) !== 1) {
            return null;
        }
        if (isset($parts[2]) && (int)$parts[2] > 65535) {
            return null;
        }

        $host = $parts[1];
        $ip = str_starts_with($host, '[') ? substr($host, 1, -1) : $host;
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }

        return self::normalizeDomain($host);
    }

    /**
     * @param mixed $value Candidate DNS name
     * @return ?string Lowercase DNS name without a root dot, if valid
     */
    private static function normalizeDomain(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $domain = strtolower(str_ends_with($value, '.') ? substr($value, 0, -1) : $value);
        if (strlen($domain) > self::DOMAIN_MAX_CHARS
            || preg_match(self::DNS_PATTERN, $domain) !== 1
            || filter_var($domain, FILTER_VALIDATE_IP) !== false
        ) {
            return null;
        }

        return $domain;
    }

    /**
     * @param mixed $value Candidate campaign label
     * @return ?string Trimmed Unicode text, if valid
     */
    private static function normalizeUtm(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) !== 0) {
            return null;
        }
        $label = preg_replace('/\A\p{Zs}+|\p{Zs}+\z/u', '', $value);
        if ($label === null || $label === '' || mb_strlen($label, 'UTF-8') > self::UTM_MAX_CHARS) {
            return null;
        }

        // Reject path, query and fragment separators, URI schemes, joined parameters and encoded delimiters.
        if (strpbrk($label, '/\\?#') !== false
            || preg_match('/\b[a-z][a-z0-9+.-]*:[^\s]|[&;]\s*[^\s&;=]+\s*=|%(?:23|26|2f|3a|3b|3d|3f|40|5b|5c|5d)/iu', $label) === 1
        ) {
            return null;
        }

        return $label;
    }
}
