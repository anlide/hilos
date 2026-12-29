<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\Constants\HttpConstants;

/**
 * FlagIconsRoutes - the file host of the flag-icons package the stand pretends to be (HIL-2948).
 *
 * The provider half serves one picture per release and country code at the path the package keeps it
 * under, `flags/4x3/<code>.svg`, below the channel, the key of the test and the release. A spec says
 * through the test half what lies at each address - a good picture, a broken one, or nothing - and
 * what it said holds for every read until it says otherwise.
 *
 * The kind of resident is the interlocutor: nothing it is asked is delivered to a person, so there is
 * no mail domain or forward to Mailpit.
 *
 * The two releases, `v1.0.0` and `v2.0.0`, are conditional: nothing of the real package is copied here
 * or fetched, and the pictures are the stand's own geometry - one good picture per release, the same
 * for every code. What a spec has to tell apart is an old file from a new one, not one country from
 * another.
 *
 * The key of the test is a part of the ADDRESS, so parallel tests read files of their own although
 * they name the same release and the same country. It identifies a test and grants no access.
 *
 * A one-time refusal is not a mode of the file: it is the house's status lever, dictated for the
 * registered path, placeholders included, and the key `<key>:<version>:<code>`. It leaves the
 * prepared file as it is, so the next read gets the picture.
 */
final class FlagIconsRoutes implements GatewayResident
{
    /** Channel name, which is also the prefix every route of this resident lives under. */
    public const string CHANNEL = 'flag-icons';

    /** Route the picture is read at; a behavior declaration names it as it is written here. */
    private const string PATH_IMAGE = '/flag-icons/{key}/{version}/flags/4x3/{code}.svg';

    /** Route a spec says at what lies at one address. */
    private const string PATH_TEST_IMAGE = '/flag-icons/test/image';

    /** Route a spec drops everything of its key at. */
    private const string PATH_TEST_FORGET = '/flag-icons/test/forget';

    /** Field carrying the key of the test, unique per test. */
    private const string FIELD_KEY = 'key';

    /** Field carrying the release. */
    private const string FIELD_VERSION = 'version';

    /** Field carrying the country code. */
    private const string FIELD_CODE = 'code';

    /** Field carrying what lies at the address. */
    private const string FIELD_MODE = 'mode';

    /** Fields the placeholders of the picture's path stand for, in the order they appear in it. */
    private const array IMAGE_PATH_FIELDS = [self::FIELD_KEY, self::FIELD_VERSION, self::FIELD_CODE];

    /** Every field a preparation may carry. */
    private const array IMAGE_FIELDS = [self::FIELD_KEY, self::FIELD_VERSION, self::FIELD_CODE, self::FIELD_MODE];

    /** Whole key of a test: it has no colon, which separates the parts of a behavior's key. */
    private const string KEY_PATTERN = '/^[A-Za-z0-9_-]+$/D';

    /** Whole country code. */
    private const string CODE_PATTERN = '/^[a-z]{2}$/D';

    /** The older of the two conditional releases. */
    private const string VERSION_OLD = 'v1.0.0';

    /** The newer of the two conditional releases. */
    private const string VERSION_NEW = 'v2.0.0';

    /** The address holds the good picture of its release. */
    private const string MODE_VALID = 'valid';

    /** The address holds nothing, as before any preparation. */
    private const string MODE_MISSING = 'missing';

    /** The address holds a picture that breaks off. */
    private const string MODE_INVALID = 'invalid';

    /** Everything a preparation may say of an address. */
    private const array MODES = [self::MODE_VALID, self::MODE_MISSING, self::MODE_INVALID];

    /** Good picture of each release: a square for the older one, a triangle for the newer. */
    private const array IMAGES = [
        self::VERSION_OLD => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 3">'
            . '<rect width="4" height="3" fill="#d9dee4"/><rect x="1" y="0.5" width="2" height="2" fill="#8a4fbf"/></svg>',
        self::VERSION_NEW => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 3">'
            . '<rect width="4" height="3" fill="#30363d"/><path d="M2 0.5 3.25 2.5H0.75Z" fill="#f0a030"/></svg>',
    ];

    /** Broken picture of either release: it breaks off inside a tag, so it is not a well-formed document. */
    private const string IMAGE_BROKEN = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 3"><rect width="4" height="3"';

    /** Media type every picture is served with, the broken one too. */
    private const string CONTENT_TYPE_SVG = 'image/svg+xml';

    /** Separator of the parts of the key a behavior is declared by. */
    private const string BEHAVIOR_KEY_SEPARATOR = ':';

    /** Refusal a read gets when nothing lies at its address. */
    private const string ERROR_IMAGE_NOT_FOUND = 'IMAGE_NOT_FOUND';

    /**
     * Registers the channel's provider and test routes on one connection.
     *
     * The provider route is keyed by the three parts of its path. An address that does not name a
     * file this resident could have is keyed by the empty string, which the house's contract asks
     * for and which no declaration can carry, so it spends nothing.
     *
     * @param GatewayRoutes $routes Routes of the connection being accepted
     */
    public function register(GatewayRoutes $routes): void
    {
        // Provider side: the address of one picture.
        $routes->provider(
            HttpConstants::METHOD_GET,
            self::PATH_IMAGE,
            $this->image(...),
            static fn(array $fields): string => implode(self::BEHAVIOR_KEY_SEPARATOR, self::address($fields) ?? []),
            self::IMAGE_PATH_FIELDS,
        );

        // Test side: what lies at an address, and the cleanup of one test.
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_IMAGE, $this->testImage(...));
        $routes->test(HttpConstants::METHOD_POST, self::PATH_TEST_FORGET, $this->testForget(...));
    }

    /**
     * Reads which file an address names.
     *
     * @param array<string, mixed> $fields Fields of the path
     * @return ?array{string, string, string} Key, version and code, null when a part is missing or malformed
     */
    private static function address(array $fields): ?array
    {
        try {
            return [self::key($fields), self::version($fields), self::code($fields)];
        } catch (InvalidFlagIconException) {
            return null;
        }
    }

    /**
     * Refuses a test request carrying a field its contract does not list.
     *
     * @param array<string, mixed> $fields Request fields
     * @param list<string> $known Fields the request may carry
     * @throws InvalidFlagIconException When any other field is present
     */
    private static function refuseUnknownField(array $fields, array $known): void
    {
        if (array_diff(array_keys($fields), $known) !== []) {
            throw new InvalidFlagIconException(InvalidFlagIconException::FIELD_UNKNOWN);
        }
    }

    /**
     * @param array<string, mixed> $fields Request fields
     * @return string Key of the test
     * @throws InvalidFlagIconException When the key is missing, not a string, or malformed
     */
    private static function key(array $fields): string
    {
        $key = $fields[self::FIELD_KEY] ?? null;
        if (!is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidFlagIconException(InvalidFlagIconException::KEY_INVALID);
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $fields Request fields
     * @return string One of the two releases
     * @throws InvalidFlagIconException When the version is missing or is neither of them
     */
    private static function version(array $fields): string
    {
        $version = $fields[self::FIELD_VERSION] ?? null;
        if (!is_string($version) || !isset(self::IMAGES[$version])) {
            throw new InvalidFlagIconException(InvalidFlagIconException::VERSION_INVALID);
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $fields Request fields
     * @return string Two-letter country code
     * @throws InvalidFlagIconException When the code is missing, not a string, or malformed
     */
    private static function code(array $fields): string
    {
        $code = $fields[self::FIELD_CODE] ?? null;
        if (!is_string($code) || preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new InvalidFlagIconException(InvalidFlagIconException::CODE_INVALID);
        }

        return $code;
    }

    /**
     * Serves the picture lying at an address; a read changes nothing, so repeated reads agree.
     *
     * @param array<string, mixed> $fields Fields of the path
     * @return array{status: int, headers: array<string, string>, body: string} Picture, or a 404 when nothing lies there
     */
    private function image(array $fields): array
    {
        $address = self::address($fields);
        $mode = $address === null ? null : Store::flagIcon(...$address);
        if ($mode === null) {
            return StandGatewayTlsServer::json(['ok' => false, 'error' => self::ERROR_IMAGE_NOT_FOUND], HttpConstants::HTTP_NOT_FOUND);
        }

        return [
            HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_OK,
            HttpConstants::RESPONSE_KEY_HEADERS => [HttpConstants::HEADER_CONTENT_TYPE => self::CONTENT_TYPE_SVG],
            HttpConstants::RESPONSE_KEY_BODY => $mode === self::MODE_VALID ? self::IMAGES[$fields[self::FIELD_VERSION]] : self::IMAGE_BROKEN,
        ];
    }

    /**
     * Test route: say what lies at one address from now on.
     *
     * The request is checked in the order its contract lists - an unknown field, the key, the
     * version, the code, then the mode - and a refusal is a 400 with the code, given before
     * anything is written: what was prepared earlier stays.
     *
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement, or a 400 naming the refusal
     */
    private function testImage(array $fields): array
    {
        try {
            self::refuseUnknownField($fields, self::IMAGE_FIELDS);

            $key = self::key($fields);
            $version = self::version($fields);
            $code = self::code($fields);

            $mode = $fields[self::FIELD_MODE] ?? null;
            if (!in_array($mode, self::MODES, true)) {
                throw new InvalidFlagIconException(InvalidFlagIconException::MODE_INVALID);
            }

            if ($mode === self::MODE_MISSING) {
                Store::dropFlagIcon($key, $version, $code);
            } else {
                Store::putFlagIcon($key, $version, $code, $mode);
            }
        } catch (InvalidFlagIconException $refusal) {
            return StandGatewayTlsServer::json(['ok' => false, 'error' => $refusal->error], HttpConstants::HTTP_BAD_REQUEST);
        }

        return ['ok' => true];
    }

    /**
     * Test route: drop every file of one test and every unspent behavior and release declared for its addresses.
     *
     * @param array<string, mixed> $fields Request fields
     * @return array<string, mixed> Acknowledgement, a repeated cleanup included, or a 400 naming the refusal
     */
    private function testForget(array $fields): array
    {
        try {
            self::refuseUnknownField($fields, [self::FIELD_KEY]);

            $key = self::key($fields);
            Store::forgetFlagIcons(self::PATH_IMAGE, $key, $key . self::BEHAVIOR_KEY_SEPARATOR);
        } catch (InvalidFlagIconException $refusal) {
            return StandGatewayTlsServer::json(['ok' => false, 'error' => $refusal->error], HttpConstants::HTTP_BAD_REQUEST);
        }

        return ['ok' => true];
    }
}
