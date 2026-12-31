<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\Constants\HttpConstants;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * The stand's npm registry for three synthetic Unicode CLDR packages.
 *
 * A test publishes each version under its own key. Each package has its own latest version,
 * and a broken package advertises the complete archive while serving only its first half.
 */
final class CldrRoutes implements GatewayResident
{
    public const string CHANNEL = 'cldr';

    private const string PATH_MANIFEST = '/cldr/{key}/{package}/{version}';
    private const string PATH_ARCHIVE = '/cldr/{key}/{package}/-/{file}';
    private const string PATH_TEST_RELEASE = '/cldr/test/release';
    private const string PATH_TEST_FORGET = '/cldr/test/forget';

    private const string FIELD_KEY = 'key';
    private const string FIELD_PACKAGE = 'package';
    private const string FIELD_VERSION = 'version';
    private const string FIELD_FILE = 'file';
    private const string FIELD_PARTS = 'parts';
    private const string FIELD_OMIT = 'omit';
    private const array RELEASE_FIELDS = [self::FIELD_KEY, self::FIELD_VERSION, self::FIELD_PARTS, self::FIELD_OMIT];
    private const array OMISSION_FIELDS = ['list', 'locale', 'code'];

    private const string ORIGIN = 'https://stand-gateway:18000';
    private const string KEY_PATTERN = '/^[A-Za-z0-9_-]+$/D';
    private const string BEHAVIOR_KEY_SEPARATOR = ':';
    private const string VERSION_LATEST = 'latest';

    private const string MODE_VALID = 'valid';
    private const string MODE_MISSING = 'missing';
    private const string MODE_INVALID = 'invalid';
    private const array MODES = [self::MODE_VALID, self::MODE_MISSING, self::MODE_INVALID];

    /**
     * Registers the npm endpoints and the test's publication and cleanup handles.
     *
     * @param GatewayRoutes $routes Routes of the connection being accepted
     */
    public function register(GatewayRoutes $routes): void
    {
        $routes->provider(
            HttpConstants::METHOD_GET,
            self::PATH_MANIFEST,
            $this->manifest(...),
            self::behaviorKey(...),
            [self::FIELD_KEY, self::FIELD_PACKAGE, self::FIELD_VERSION],
        );
        $routes->provider(
            HttpConstants::METHOD_GET,
            self::PATH_ARCHIVE,
            $this->archive(...),
            self::behaviorKey(...),
            [self::FIELD_KEY, self::FIELD_PACKAGE, self::FIELD_FILE],
        );
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_RELEASE, $this->testRelease(...), preserveJsonObjects: true);
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_FORGET, $this->testForget(...));
    }

    /**
     * @param array<string, mixed> $fields Path fields
     * @return string Behavior key shared across versions of a package, empty for an incomplete or unknown address
     */
    private static function behaviorKey(array $fields): string
    {
        return implode(self::BEHAVIOR_KEY_SEPARATOR, array_slice(self::address($fields) ?? [], 0, 2));
    }

    /**
     * @param array<string, mixed> $fields Path fields
     * @return ?array{string, string, string} Test key, package and version selector of a recognized address
     */
    private static function address(array $fields): ?array
    {
        try {
            $key = self::key($fields);
        } catch (InvalidCldrReleaseException) {
            return null;
        }

        $package = $fields[self::FIELD_PACKAGE] ?? null;
        if (!in_array($package, CldrRelease::PACKAGES, true)) {
            return null;
        }

        if (isset($fields[self::FIELD_FILE])) {
            foreach (CldrRelease::VERSIONS as $version) {
                if ($fields[self::FIELD_FILE] === self::archiveFile($package, $version)) {
                    return [$key, $package, $version];
                }
            }

            return null;
        }

        $version = $fields[self::FIELD_VERSION] ?? null;
        if ($version === self::VERSION_LATEST || in_array($version, CldrRelease::VERSIONS, true)) {
            return [$key, $package, $version];
        }

        return null;
    }

    /**
     * Selects a published part from a single snapshot of the key's releases.
     *
     * @param string $key Test key
     * @param string $package Requested package
     * @param string $selector Exact release or latest
     * @return ?array{version: string, mode: string, omit: list<array{list: string, locale: string, code: string}>} Selected part, if published
     */
    private static function publishedPart(string $key, string $package, string $selector): ?array
    {
        $releases = Store::cldrReleases($key);
        foreach ($selector === self::VERSION_LATEST ? CldrRelease::VERSIONS : [$selector] as $version) {
            if (!isset($releases[$version])) {
                continue;
            }

            $mode = $releases[$version]['parts'][$package] ?? self::MODE_VALID;
            if ($mode !== self::MODE_MISSING) {
                return ['version' => $version, 'mode' => $mode, 'omit' => $releases[$version]['omit']];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $fields Path fields
     * @return array<string, mixed> Package metadata and full archive statistics, or a 404
     * @throws JsonException When fixture data cannot be encoded as JSON
     * @throws RuntimeException When archive compression fails
     */
    private function manifest(array $fields): array
    {
        $address = self::address($fields);
        $part = $address === null ? null : self::publishedPart(...$address);
        if ($part === null) {
            return self::notPublished();
        }

        [$key, $package] = $address;
        $version = $part['version'];
        $archive = CldrRelease::archive($package, $version, $part['omit']);

        return CldrRelease::packageMetadata($package, $version) + [
            'dist' => [
                'tarball' => self::ORIGIN . '/cldr/' . $key . '/' . $package . '/-/' . self::archiveFile($package, $version),
                'integrity' => 'sha512-' . base64_encode(hash('sha512', $archive['bytes'], true)),
                'fileCount' => $archive['fileCount'],
                'unpackedSize' => $archive['unpackedSize'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $fields Path fields
     * @return array{status: int, headers: array<string, string>, body: string} Archive response or a JSON 404
     * @throws JsonException When fixture data cannot be encoded as JSON
     * @throws RuntimeException When archive compression fails
     */
    private function archive(array $fields): array
    {
        $address = self::address($fields);
        $part = $address === null ? null : self::publishedPart(...$address);
        if ($part === null) {
            return self::notPublished();
        }

        $bytes = CldrRelease::archive($address[1], $part['version'], $part['omit'])['bytes'];
        if ($part['mode'] === self::MODE_INVALID) {
            $bytes = substr($bytes, 0, intdiv(strlen($bytes), 2));
        }

        return [
            HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_OK,
            HttpConstants::RESPONSE_KEY_HEADERS => [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_OCTET_STREAM],
            HttpConstants::RESPONSE_KEY_BODY => $bytes,
        ];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} JSON 404 for an unpublished address */
    private static function notPublished(): array
    {
        return StandGatewayTlsServer::json(['ok' => false, 'error' => 'NOT_PUBLISHED'], HttpConstants::HTTP_NOT_FOUND);
    }

    private static function archiveFile(string $package, string $version): string
    {
        return "$package-$version.tgz";
    }

    /**
     * Checks the fields, key, version, package modes and omissions in that order
     * before replacing the selected release.
     *
     * @param array<string, mixed> $fields Request fields with nested JSON objects preserved
     * @return array<string, mixed> Acknowledgement or a 400 naming the first mistake
     */
    private function testRelease(array $fields): array
    {
        try {
            self::refuseUnknownField($fields, self::RELEASE_FIELDS);
            $key = self::key($fields);
            $version = $fields[self::FIELD_VERSION] ?? null;
            if (!in_array($version, CldrRelease::VERSIONS, true)) {
                throw new InvalidCldrReleaseException(InvalidCldrReleaseException::VERSION_INVALID);
            }

            $fields += [self::FIELD_PARTS => new stdClass(), self::FIELD_OMIT => []];
            $parts = self::parts($fields[self::FIELD_PARTS]);
            $omit = self::omissions($fields[self::FIELD_OMIT], $version);
            Store::putCldrRelease($key, $version, $parts, $omit);
        } catch (InvalidCldrReleaseException $refusal) {
            return self::refuse($refusal);
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement even for an already forgotten key, or a 400 naming the mistake
     */
    private function testForget(array $fields): array
    {
        try {
            self::refuseUnknownField($fields, [self::FIELD_KEY]);
            $key = self::key($fields);
            Store::forgetCldr($key, [self::PATH_MANIFEST, self::PATH_ARCHIVE], $key . self::BEHAVIOR_KEY_SEPARATOR);
        } catch (InvalidCldrReleaseException $refusal) {
            return self::refuse($refusal);
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $fields Request fields
     * @param list<string> $known Fields the route accepts
     * @throws InvalidCldrReleaseException When an unknown field is present
     */
    private static function refuseUnknownField(array $fields, array $known): void
    {
        if (array_diff(array_keys($fields), $known) !== []) {
            throw new InvalidCldrReleaseException(InvalidCldrReleaseException::FIELD_UNKNOWN);
        }
    }

    /**
     * @param array<string, mixed> $fields Request or path fields
     * @return string Test key
     * @throws InvalidCldrReleaseException When the key is missing or malformed
     */
    private static function key(array $fields): string
    {
        $key = $fields[self::FIELD_KEY] ?? null;
        if (!is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidCldrReleaseException(InvalidCldrReleaseException::KEY_INVALID);
        }

        return $key;
    }

    /**
     * @param mixed $value JSON package map after gateway decoding
     * @return array<string, string> Explicit package modes
     * @throws InvalidCldrReleaseException When the map, a package name or a mode is invalid
     */
    private static function parts(mixed $value): array
    {
        if (!$value instanceof stdClass) {
            throw new InvalidCldrReleaseException(InvalidCldrReleaseException::PARTS_INVALID);
        }

        foreach ($value as $package => $mode) {
            if (!in_array($package, CldrRelease::PACKAGES, true) || !in_array($mode, self::MODES, true)) {
                throw new InvalidCldrReleaseException(InvalidCldrReleaseException::PARTS_INVALID);
            }
        }

        return (array)$value;
    }

    /**
     * @param mixed $value JSON omission list after gateway decoding
     * @param string $version Published version whose lists the omissions refer to
     * @return list<array{list: string, locale: string, code: string}> Checked omissions
     * @throws InvalidCldrReleaseException When the list or an entry has the wrong shape or names an unknown pair
     */
    private static function omissions(mixed $value, string $version): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidCldrReleaseException(InvalidCldrReleaseException::OMIT_INVALID);
        }
        if ($value === []) {
            return [];
        }

        $languages = CldrRelease::languageCodes();
        $codesByList = [CldrRelease::TERRITORIES => CldrRelease::territoryCodes($version), CldrRelease::LANGUAGES => $languages];
        $omissions = [];
        foreach ($value as $entry) {
            if (!$entry instanceof stdClass) {
                throw new InvalidCldrReleaseException(InvalidCldrReleaseException::OMIT_INVALID);
            }

            $fields = (array)$entry;
            if (
                array_diff(array_keys($fields), self::OMISSION_FIELDS) !== []
                || !is_string($fields['list'] ?? null)
                || !isset($codesByList[$fields['list']])
                || !in_array($fields['locale'] ?? null, $languages, true)
                || !in_array($fields['code'] ?? null, $codesByList[$fields['list']], true)
            ) {
                throw new InvalidCldrReleaseException(InvalidCldrReleaseException::OMIT_INVALID);
            }

            $omissions[] = $fields;
        }

        return $omissions;
    }

    /**
     * @param InvalidCldrReleaseException $refusal Declaration error
     * @return array{status: int, headers: array<string, string>, body: string} JSON 400 with the refusal code
     */
    private static function refuse(InvalidCldrReleaseException $refusal): array
    {
        return StandGatewayTlsServer::json(['ok' => false, 'error' => $refusal->error], HttpConstants::HTTP_BAD_REQUEST);
    }
}
