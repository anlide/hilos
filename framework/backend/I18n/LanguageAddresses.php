<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Constants\EnvConstants;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\InstallationOrigin;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\DTO\TabLanguageAddresses;

/**
 * Says what the project's declaration of language addresses means and which language the
 * address of a page names (HIL-2313).
 *
 * The address of a page is its Origin, not its Host: Host names the socket, and a preview or a
 * VITE_WS_URL keeps the socket on a host of its own. An Origin is compared by its host name
 * alone - without the scheme and the port, in any case and with or without a final dot.
 *
 * The declaration is read anew on every call, with no memory in the process, as the default
 * language is ({@see DefaultLanguage}); changing it takes a restart. Whether the language of an
 * address is available is not this class's question: the language ladder decides it
 * ({@see TabLanguageLadder}).
 *
 * The main host (HIL-2314) is where a language without an address of its own leads from a language
 * address: a tab on `de.example.org` that chooses a language no host is declared for goes to the main
 * host, with the same path. It is required once any language address is declared, and it is never the
 * host of a language. Whether the tab goes there is decided by the tab itself, in the browser core,
 * from the addresses its handshake response hands over ({@see forTab()}); the server does not refuse
 * a choice made on a language address.
 *
 * Language addresses are public addresses of the installation (HIL-2813), so HILOS_ORIGINS has to list
 * the main host and every language host. A choice of language changes only the host in the address of a
 * page, so they have to stand there on the scheme and the port of each entry of a language host. The
 * start of the daemon asks this ({@see assertListedFor()}); the other reads do not look at the list.
 */
final class LanguageAddresses
{
    /** @var string Separator between the code=host pairs of HILOS_LANGUAGE_HOSTS */
    public const string PAIR_SEPARATOR = ',';

    /** @var string Separator between the language code and the host inside one pair */
    public const string CODE_HOST_SEPARATOR = '=';

    /** @var string Bare host name: dot-separated labels of letters, digits and inner hyphens, read in lower case */
    private const string HOST_PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/D';

    /** @var int Longest host name a declaration accepts, in characters */
    private const int MAX_HOST_CHARS = 253;

    /** @var string Origin a browser sends from an opaque origin - a sandbox, a file:// page */
    private const string OPAQUE_ORIGIN = 'null';

    /** @var string Character a fully qualified host name may end with */
    private const string HOST_FINAL_DOT = '.';

    /**
     * @return array<string, string> Host of every declared language address, keyed by the exact built-in
     *     language code; empty when nothing is declared
     * @throws EnvException When the key is absent from the environment catalog
     * @throws EnvInvalidValueException When an element is not one code=host pair, its code is not a built-in one,
     *     its host is not a bare host name, or a code or a host is declared twice
     */
    public static function hosts(): array
    {
        $declaration = trim(Hilos::$env[EnvConstants::HILOS_LANGUAGE_HOSTS]->string());
        if ($declaration === '') {
            return [];
        }
        $hosts = [];
        foreach (explode(self::PAIR_SEPARATOR, $declaration) as $element) {
            $element = trim($element);
            if ($element === '') {
                continue;
            }
            $pair = explode(self::CODE_HOST_SEPARATOR, $element);
            if (count($pair) !== 2) {
                throw self::invalid(EnvConstants::HILOS_LANGUAGE_HOSTS, 'a malformed code=host pair', $element);
            }
            $code = trim($pair[0]);
            if (BuiltInI18nCatalog::language($code) === null) {
                throw self::invalid(EnvConstants::HILOS_LANGUAGE_HOSTS, 'an unknown language code', $element);
            }
            $host = self::assertBareHost(EnvConstants::HILOS_LANGUAGE_HOSTS, strtolower(trim($pair[1])), $element);
            if (isset($hosts[$code])) {
                throw self::invalid(EnvConstants::HILOS_LANGUAGE_HOSTS, 'a second host for one language', $element);
            }
            if (in_array($host, $hosts, true)) {
                throw self::invalid(EnvConstants::HILOS_LANGUAGE_HOSTS, 'a second language for one host', $element);
            }
            $hosts[$code] = $host;
        }

        return $hosts;
    }

    /**
     * The main host of the installation: where a language without an address of its own leads from a
     * language address (HIL-2314).
     *
     * @return ?string Bare main host name in lower case; null when it is not declared and neither is any
     *     language address
     * @throws EnvException When a key is absent from the environment catalog
     * @throws EnvInvalidValueException When language addresses are declared and the main host is not, the
     *     main host is not a bare host name or it is the host of a language, or the declaration of language
     *     addresses is malformed
     */
    public static function mainHost(): ?string
    {
        $mainHost = trim(Hilos::$env[EnvConstants::HILOS_LANGUAGE_MAIN_HOST]->string());
        $hosts = self::hosts();
        if ($mainHost === '') {
            if ($hosts === []) {
                return null;
            }
            throw new EnvInvalidValueException(
                "Environment variable '" . EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . "' must name the main host when "
                . EnvConstants::HILOS_LANGUAGE_HOSTS->name . ' declares language addresses',
            );
        }
        $host = self::assertBareHost(EnvConstants::HILOS_LANGUAGE_MAIN_HOST, strtolower($mainHost), $mainHost);
        $code = array_search($host, $hosts, true);
        if ($code !== false) {
            throw self::invalid(EnvConstants::HILOS_LANGUAGE_MAIN_HOST, "the host of language '{$code}'", $mainHost);
        }

        return $host;
    }

    /**
     * Refuses a facade that switches i18n on with a malformed declaration of language addresses or of
     * the main host.
     *
     * The daemon preflight asks this of the facade it is starting, right after the default
     * language, so the refusal comes before any tab is given a language; a facade without I18N is
     * not asked for either variable at all.
     *
     * @param class-string<Hilos> $hilosClass Facade class whose feature declaration decides
     * @throws EnvException When a key is absent from the environment catalog
     * @throws EnvInvalidValueException When the facade declares I18N and the declaration of language addresses
     *     is malformed, or the main host is missing or malformed
     */
    public static function assertConfiguredFor(string $hilosClass): void
    {
        if (in_array(HilosFeature::I18N, Hilos::featuresOf($hilosClass), true)) {
            self::hosts();
            self::mainHost();
        }
    }

    /**
     * Refuses a facade that switches i18n on with language addresses that disagree with HILOS_ORIGINS.
     *
     * The daemon preflight asks this right after it has validated the list itself. The first
     * disagreement is the one refused: the main host, then the language hosts in declared order, then
     * where a choice of language leads from each listed entry of a language host. An entry of the main
     * host starts no such check, because a tab on the main host stays there whatever it chooses.
     *
     * @param class-string<Hilos> $hilosClass Facade class whose feature declaration decides
     * @throws EnvException When a key is absent from the environment catalog
     * @throws EnvInvalidValueException When the facade declares I18N and HILOS_ORIGINS lists no entry for the
     *     main host or a language host, or lacks one that a choice of language leads to; or when a
     *     declaration is malformed, which the daemon start has refused already
     */
    public static function assertListedFor(string $hilosClass): void
    {
        if (!in_array(HilosFeature::I18N, Hilos::featuresOf($hilosClass), true)) {
            return;
        }
        $mainHost = self::mainHost();
        if ($mainHost === null) {
            return;
        }
        $hosts = self::hosts();
        $installationOrigins = InstallationOrigins::fromEnv();
        $entries = $installationOrigins->entries();

        $listedHosts = array_map(static fn (InstallationOrigin $entry): string => $entry->host, $entries);
        $notListed = 'a host that ' . EnvConstants::HILOS_ORIGINS->name . ' does not list';
        if (!in_array($mainHost, $listedHosts, true)) {
            throw self::invalid(EnvConstants::HILOS_LANGUAGE_MAIN_HOST, $notListed, $mainHost);
        }
        foreach ($hosts as $code => $host) {
            if (!in_array($host, $listedHosts, true)) {
                throw self::invalid(EnvConstants::HILOS_LANGUAGE_HOSTS, $notListed, $code . self::CODE_HOST_SEPARATOR . $host);
            }
        }

        // The list is canonical, so one string compares the scheme, the host and the port at once.
        $listedOrigins = $installationOrigins->origins();
        foreach ($entries as $entry) {
            if (!in_array($entry->host, $hosts, true)) {
                continue;
            }
            foreach ([$mainHost, ...array_values($hosts)] as $targetHost) {
                $target = "{$entry->scheme}://{$targetHost}" . ($entry->hasDefaultPort() ? '' : ":{$entry->port}");
                if (!in_array($target, $listedOrigins, true)) {
                    throw self::invalid(
                        EnvConstants::HILOS_ORIGINS,
                        "a language address whose language choice leads to unlisted '{$target}'",
                        $entry->origin,
                    );
                }
            }
        }
    }

    /**
     * The language addresses a tab is handed in its handshake response (HIL-2314).
     *
     * Only a tab whose language was decided by the address rung gets them.
     *
     * @param bool $byAddress Whether the ladder took its address rung
     * @return ?TabLanguageAddresses Every declared language host and the main host; null when the tab's
     *     language is not set by its address, or when no language address is declared to hand over
     * @throws EnvException When a key is absent from the environment catalog
     * @throws EnvInvalidValueException When a declaration is malformed, which the daemon start has refused already
     */
    public static function forTab(bool $byAddress): ?TabLanguageAddresses
    {
        if (!$byAddress) {
            return null;
        }
        $mainHost = self::mainHost();
        if ($mainHost === null) {
            return null;
        }

        return new TabLanguageAddresses(self::hosts(), $mainHost);
    }

    /**
     * The language whose address a page was opened on. A malformed header does not throw: it names no
     * address, and the page is then on the main one.
     *
     * @param ?string $origin Value of the page's Origin header; null when the browser sent none
     * @return ?string Exact built-in code of the language declared for the Origin's host; null when there is
     *     no Origin, it is opaque, it has no host or its host is not declared
     * @throws EnvException When the key is absent from the environment catalog
     * @throws EnvInvalidValueException When the declaration is malformed, which the daemon start has refused already
     */
    public static function languageOfOrigin(?string $origin): ?string
    {
        if ($origin === null || $origin === '' || $origin === self::OPAQUE_ORIGIN) {
            return null;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $code = array_search(rtrim(strtolower($host), self::HOST_FINAL_DOT), self::hosts(), true);

        return $code === false ? null : $code;
    }

    /**
     * One rule of a bare host name for both variables that name hosts.
     *
     * @param EnvConstants $variable Variable the host is declared in, as the refusal names it
     * @param string $host Host name, already in lower case
     * @param string $element The element of the declaration the host comes from, as the refusal quotes it
     * @return string The same host name
     * @throws EnvInvalidValueException When the host is not a bare host name
     */
    private static function assertBareHost(EnvConstants $variable, string $host, string $element): string
    {
        if (strlen($host) > self::MAX_HOST_CHARS || preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw self::invalid($variable, 'a host that is not a bare host name', $element);
        }

        return $host;
    }

    /**
     * @param EnvConstants $variable Variable whose declaration is wrong
     * @param string $problem What is wrong with the element, as the refusal names it
     * @param string $element The element of the declaration that is wrong
     * @return EnvInvalidValueException Refusal that names the variable and the element
     */
    private static function invalid(EnvConstants $variable, string $problem, string $element): EnvInvalidValueException
    {
        return new EnvInvalidValueException("Environment variable '{$variable->name}' has {$problem} in '{$element}'");
    }
}
