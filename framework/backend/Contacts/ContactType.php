<?php

declare(strict_types=1);

namespace Hilos\Contacts;

use Hilos\Auth\PhoneNumber;
use Hilos\Core\Exception\ValidationException;

/**
 * Closed framework list of contact types with decorative icon, validation, and server-side href assembly.
 */
enum ContactType: string
{
    case EMAIL = 'email';
    case PHONE = 'phone';
    case WEBSITE = 'website';
    case TELEGRAM = 'telegram';
    case LINKEDIN = 'linkedin';
    case GITHUB = 'github';

    public const string CATALOG_KEY = 'key';
    public const string CATALOG_LABEL = 'label';
    public const string CATALOG_ICON = 'icon';
    public const string CATALOG_HINT = 'hint';

    private const int MAX_EMAIL_BYTES = 254;
    private const int MAX_PHONE_CHARS = 64;
    private const int MAX_WEBSITE_CHARS = 2048;

    private const string SCHEME_HTTPS = 'https';
    private const string HTTPS_PREFIX = 'https://';
    private const string MAILTO_PREFIX = 'mailto:';
    private const string TEL_PREFIX = 'tel:';
    private const string TELEGRAM_HOST = 't.me';
    private const string TELEGRAM_HREF_PREFIX = 'https://t.me/';
    private const array LINKEDIN_HOSTS = ['linkedin.com', 'www.linkedin.com'];
    private const array LINKEDIN_KINDS = ['in', 'company', 'school'];
    private const string LINKEDIN_HREF_PREFIX = 'https://www.linkedin.com/';
    private const array GITHUB_HOSTS = ['github.com', 'www.github.com'];
    private const string GITHUB_HREF_PREFIX = 'https://github.com/';

    private const string CONTROL_CHAR_PATTERN = '/[\x00-\x1F\x7F]/';
    private const string WHITESPACE_PATTERN = '/\s/u';
    private const string TELEGRAM_USER_PATTERN = '/\A[A-Za-z][A-Za-z0-9_]{3,30}[A-Za-z0-9]\z/';
    private const string SLUG_PATTERN = '/\A[A-Za-z0-9._-]{1,100}\z/';
    private const string GITHUB_OWNER_PATTERN = '/\A[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9])){0,38}\z/';

    private const string REFUSAL_UNKNOWN_TYPE = 'Unknown contact type.';
    private const string REFUSAL_EMAIL = 'Enter a valid email address.';
    private const string REFUSAL_PHONE = 'Enter a valid phone number with 8 to 15 digits.';
    private const string REFUSAL_WEBSITE = 'Enter a valid https:// website address.';
    private const string REFUSAL_TELEGRAM = 'Enter a valid Telegram username or https://t.me/<username> link.';
    private const string REFUSAL_LINKEDIN = 'Enter a valid LinkedIn path (in/, company/, or school/) or https://www.linkedin.com link.';
    private const string REFUSAL_GITHUB = 'Enter a valid GitHub owner, owner/repo, or https://github.com link.';

    /**
     * Resolves a contact type from its key.
     *
     * @param string $key Stored or submitted contact type key
     * @return self Matching contact type
     * @throws ValidationException When the key does not match any known contact type
     */
    public static function fromKey(string $key): self
    {
        return self::tryFrom($key) ?? throw new ValidationException(self::REFUSAL_UNKNOWN_TYPE);
    }

    /**
     * Returns the ordered catalog of closed contact types for the admin contact form.
     *
     * @return list<array{key: string, label: string, icon: string, hint: string}>
     */
    public static function catalog(): array
    {
        return array_map(
            static fn (self $case): array => [
                self::CATALOG_KEY => $case->value,
                self::CATALOG_LABEL => $case->label(),
                self::CATALOG_ICON => $case->icon(),
                self::CATALOG_HINT => $case->valueHint(),
            ],
            self::cases(),
        );
    }

    /**
     * @return string Human-readable contact type label
     */
    public function label(): string
    {
        return match ($this) {
            self::EMAIL => 'Email',
            self::PHONE => 'Phone',
            self::WEBSITE => 'Website',
            self::TELEGRAM => 'Telegram',
            self::LINKEDIN => 'LinkedIn',
            self::GITHUB => 'GitHub',
        };
    }

    /**
     * @return string Bootstrap Icons class name for the decorative type icon
     */
    public function icon(): string
    {
        return match ($this) {
            self::EMAIL => 'bi-envelope',
            self::PHONE => 'bi-telephone',
            self::WEBSITE => 'bi-globe',
            self::TELEGRAM => 'bi-telegram',
            self::LINKEDIN => 'bi-linkedin',
            self::GITHUB => 'bi-github',
        };
    }

    /**
     * @return string Human-readable value format hint for the admin contact form
     */
    public function valueHint(): string
    {
        return match ($this) {
            self::EMAIL => 'Email address, e.g. support@example.com',
            self::PHONE => 'Phone number with 8 to 15 digits, e.g. +1 555 123 4567',
            self::WEBSITE => 'Full https:// URL, e.g. https://example.com',
            self::TELEGRAM => 'Username or t.me link, e.g. @username or https://t.me/username',
            self::LINKEDIN => 'Path (in/, company/, school/) or linkedin.com link, e.g. in/your-name',
            self::GITHUB => 'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
        };
    }

    /**
     * Validates and normalizes a raw contact value for persistence.
     *
     * @param string $raw Submitted or stored contact value
     * @return string Normalized value ready for persistence
     * @throws ValidationException When the value violates this contact type's rules
     */
    public function normalizeValue(string $raw): string
    {
        return match ($this) {
            self::EMAIL => self::normalizeEmail($raw),
            self::PHONE => self::normalizePhone($raw),
            self::WEBSITE => self::normalizeWebsite($raw),
            self::TELEGRAM => self::normalizeTelegram($raw),
            self::LINKEDIN => self::normalizeLinkedIn($raw),
            self::GITHUB => self::normalizeGitHub($raw),
        };
    }

    /**
     * Re-validates the value and builds the canonical link href on the server.
     *
     * @param string $value Stored or submitted contact value
     * @return string Canonical href with an allowed scheme
     * @throws ValidationException When the value violates this contact type's rules
     */
    public function buildHref(string $value): string
    {
        $normalized = $this->normalizeValue($value);

        return match ($this) {
            self::EMAIL => self::MAILTO_PREFIX . $normalized,
            self::PHONE => self::buildPhoneHref($normalized),
            self::WEBSITE => $normalized,
            self::TELEGRAM => self::TELEGRAM_HREF_PREFIX . substr($normalized, 1),
            self::LINKEDIN => self::LINKEDIN_HREF_PREFIX . $normalized,
            self::GITHUB => self::GITHUB_HREF_PREFIX . $normalized,
        };
    }

    /**
     * @param string $raw Raw input value
     * @param string $refusal Person-facing refusal text
     * @return string Non-empty trimmed string without control characters
     * @throws ValidationException When the value is invalid UTF-8, contains control characters, or is empty
     */
    private static function prepareInput(string $raw, string $refusal): string
    {
        if (!mb_check_encoding($raw, 'UTF-8') || preg_match(self::CONTROL_CHAR_PATTERN, $raw) === 1) {
            throw new ValidationException($refusal);
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new ValidationException($refusal);
        }

        return $trimmed;
    }

    /**
     * @param string $raw Raw email input
     * @return string Trimmed valid email address
     * @throws ValidationException When the email is malformed or exceeds the byte limit
     */
    private static function normalizeEmail(string $raw): string
    {
        $trimmed = self::prepareInput($raw, self::REFUSAL_EMAIL);
        if (
            strlen($trimmed) > self::MAX_EMAIL_BYTES
            || str_starts_with(strtolower($trimmed), self::MAILTO_PREFIX)
            || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new ValidationException(self::REFUSAL_EMAIL);
        }

        return $trimmed;
    }

    /**
     * @param string $raw Raw phone input
     * @return string Trimmed readable phone string validated against E.164 rules
     * @throws ValidationException When the phone fails length, prefix, or E.164 checks
     */
    private static function normalizePhone(string $raw): string
    {
        $trimmed = self::prepareInput($raw, self::REFUSAL_PHONE);
        if (
            mb_strlen($trimmed, 'UTF-8') > self::MAX_PHONE_CHARS
            || str_starts_with(strtolower($trimmed), self::TEL_PREFIX)
            || PhoneNumber::normalize($trimmed) === null
        ) {
            throw new ValidationException(self::REFUSAL_PHONE);
        }

        return $trimmed;
    }

    /**
     * @param string $normalized Validated readable phone value
     * @return string Canonical tel: URI in E.164 form
     * @throws ValidationException When the value does not normalize to E.164
     */
    private static function buildPhoneHref(string $normalized): string
    {
        $e164 = PhoneNumber::normalize($normalized);
        if ($e164 === null) {
            throw new ValidationException(self::REFUSAL_PHONE);
        }

        return self::TEL_PREFIX . $e164;
    }

    /**
     * @param string $raw Raw website URL input
     * @return string Valid URL with lowercase https:// scheme
     * @throws ValidationException When the URL is malformed, too long, contains spaces, or is not https
     */
    private static function normalizeWebsite(string $raw): string
    {
        $trimmed = self::prepareInput($raw, self::REFUSAL_WEBSITE);
        if (
            mb_strlen($trimmed, 'UTF-8') > self::MAX_WEBSITE_CHARS
            || preg_match(self::WHITESPACE_PATTERN, $trimmed) === 1
            || filter_var($trimmed, FILTER_VALIDATE_URL) === false
        ) {
            throw new ValidationException(self::REFUSAL_WEBSITE);
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            throw new ValidationException(self::REFUSAL_WEBSITE);
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (
            !is_string($scheme)
            || strtolower($scheme) !== self::SCHEME_HTTPS
            || !str_starts_with(strtolower($trimmed), self::HTTPS_PREFIX)
            || !is_string($host)
            || $host === ''
        ) {
            throw new ValidationException(self::REFUSAL_WEBSITE);
        }

        return self::HTTPS_PREFIX . substr($trimmed, strlen(self::HTTPS_PREFIX));
    }

    /**
     * @param string $raw Raw Telegram handle or https://t.me/<user> URL
     * @return string Canonical @<user> handle
     * @throws ValidationException When the input is not a valid Telegram handle or link
     */
    private static function normalizeTelegram(string $raw): string
    {
        $trimmed = self::prepareInput($raw, self::REFUSAL_TELEGRAM);
        if (preg_match(self::WHITESPACE_PATTERN, $trimmed) === 1) {
            throw new ValidationException(self::REFUSAL_TELEGRAM);
        }

        if (str_contains($trimmed, '://')) {
            $relative = substr(self::extractHttpsPath($trimmed, [self::TELEGRAM_HOST], self::REFUSAL_TELEGRAM), 1);
            $user = str_ends_with($relative, '/') ? substr($relative, 0, -1) : $relative;
        } else {
            $user = str_starts_with($trimmed, '@') ? substr($trimmed, 1) : $trimmed;
        }

        if (preg_match(self::TELEGRAM_USER_PATTERN, $user) !== 1) {
            throw new ValidationException(self::REFUSAL_TELEGRAM);
        }

        return '@' . $user;
    }

    /**
     * @param string $raw Raw LinkedIn path or https://(www.)?linkedin.com link
     * @return string Canonical <kind>/<slug> path with lowercase kind
     * @throws ValidationException When the input is not a valid LinkedIn path or link
     */
    private static function normalizeLinkedIn(string $raw): string
    {
        $trimmed = self::prepareInput($raw, self::REFUSAL_LINKEDIN);
        if (
            preg_match(self::WHITESPACE_PATTERN, $trimmed) === 1
            || str_contains($trimmed, '?')
            || str_contains($trimmed, '#')
        ) {
            throw new ValidationException(self::REFUSAL_LINKEDIN);
        }

        if (str_contains($trimmed, '://')) {
            $relative = substr(self::extractHttpsPath($trimmed, self::LINKEDIN_HOSTS, self::REFUSAL_LINKEDIN), 1);
        } else {
            $relative = str_starts_with($trimmed, '/') ? substr($trimmed, 1) : $trimmed;
        }

        if (str_ends_with($relative, '/')) {
            $relative = substr($relative, 0, -1);
        }

        $segments = explode('/', $relative);
        if (count($segments) !== 2) {
            throw new ValidationException(self::REFUSAL_LINKEDIN);
        }

        $kind = strtolower($segments[0]);
        $slug = $segments[1];
        if (!in_array($kind, self::LINKEDIN_KINDS, true) || !self::isValidSlug($slug)) {
            throw new ValidationException(self::REFUSAL_LINKEDIN);
        }

        return $kind . '/' . $slug;
    }

    /**
     * @param string $raw Raw GitHub owner, owner/repo, or https://(www.)?github.com link
     * @return string Canonical <owner> or <owner>/<repo> path
     * @throws ValidationException When the input is not a valid GitHub handle or link
     */
    private static function normalizeGitHub(string $raw): string
    {
        $trimmed = self::prepareInput($raw, self::REFUSAL_GITHUB);
        if (
            preg_match(self::WHITESPACE_PATTERN, $trimmed) === 1
            || str_contains($trimmed, '?')
            || str_contains($trimmed, '#')
        ) {
            throw new ValidationException(self::REFUSAL_GITHUB);
        }

        if (str_contains($trimmed, '://')) {
            $relative = substr(self::extractHttpsPath($trimmed, self::GITHUB_HOSTS, self::REFUSAL_GITHUB), 1);
            if (str_ends_with($relative, '/')) {
                $relative = substr($relative, 0, -1);
            }
        } else {
            $relative = $trimmed;
        }

        $segments = explode('/', $relative);
        if (count($segments) > 2) {
            throw new ValidationException(self::REFUSAL_GITHUB);
        }

        $owner = $segments[0];
        if (preg_match(self::GITHUB_OWNER_PATTERN, $owner) !== 1) {
            throw new ValidationException(self::REFUSAL_GITHUB);
        }

        if (count($segments) === 1) {
            return $owner;
        }

        $repo = $segments[1];
        if (!self::isValidSlug($repo)) {
            throw new ValidationException(self::REFUSAL_GITHUB);
        }

        return $owner . '/' . $repo;
    }

    /**
     * Extracts the path from a strict https URL on an allowed host with no query, fragment, port, or credentials.
     *
     * @param string $url Trimmed URL input containing a scheme separator
     * @param list<string> $allowedHosts Lowercase host names accepted for this contact type
     * @param string $refusal Person-facing refusal text
     * @return string Path beginning with '/'
     * @throws ValidationException When scheme, host, or URL structure is refused
     */
    private static function extractHttpsPath(string $url, array $allowedHosts, string $refusal): string
    {
        if (
            str_contains($url, '?')
            || str_contains($url, '#')
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            throw new ValidationException($refusal);
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ValidationException($refusal);
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        $path = $parts['path'] ?? null;
        if (
            !is_string($scheme)
            || strtolower($scheme) !== self::SCHEME_HTTPS
            || !is_string($host)
            || !in_array(strtolower($host), $allowedHosts, true)
            || isset($parts['port'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !is_string($path)
            || !str_starts_with($path, '/')
        ) {
            throw new ValidationException($refusal);
        }

        return $path;
    }

    /**
     * @param string $slug Candidate path segment
     * @return bool True when the segment matches the allowed slug charset and is not dot navigation
     */
    private static function isValidSlug(string $slug): bool
    {
        return $slug !== '.' && $slug !== '..' && preg_match(self::SLUG_PATTERN, $slug) === 1;
    }
}
