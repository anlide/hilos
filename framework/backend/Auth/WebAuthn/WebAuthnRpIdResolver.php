<?php

declare(strict_types=1);

namespace Hilos\Auth\WebAuthn;

use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * Which domain this installation registers passkeys under, the WebAuthn rpId (HIL-2819).
 *
 * A passkey answers only to the domain it was registered under, so the value is recorded in the
 * database once and then holds however HILOS_ORIGINS changes. Three cases, and one rule for the
 * owner and for every reader ({@see resolveFromEnv()}):
 *
 * - recorded in this environment: the recorded domain;
 * - recorded in another one, which is a copy of the database opened elsewhere: the first host of
 *   HILOS_ORIGINS, because the copy has to take keys of its own;
 * - not recorded yet: the first host of HILOS_ORIGINS, unless keys are registered already - then
 *   the domain they were registered under, which an installation of that time was told by the
 *   retired environment variable.
 *
 * Only the users library writes ({@see AbstractUsersLibraryAgent::ensureStoredWebAuthnRpId()}).
 */
final class WebAuthnRpIdResolver
{
    /** Environment variable that named the domain before it was recorded; no longer in the catalog. */
    private const string RETIRED_ENV_KEY = 'HILOS_WEBAUTHN_RP_ID';

    /** Delimiters of an IPv6 literal in an origin, which an rpId is written without */
    private const string IPV6_BRACKETS = '[]';

    /** Lowercase DNS name with 1..63-character labels and inner hyphens only */
    private const string DNS_NAME_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /** Longest DNS name in characters */
    private const int MAX_DNS_NAME_LENGTH = 253;

    /**
     * Answers with the domain of this environment and never writes it.
     *
     * @return string Relying party id: a bare host without scheme or port
     * @throws EnvException When APP_ENV or HILOS_ORIGINS cannot be read or is invalid
     * @throws LogicException When the record's collection classes are not configured
     * @throws InvalidArgumentException When a loaded record has the wrong type
     * @throws DatabaseException When the record or the credentials cannot be read
     */
    public static function resolveFromEnv(): string
    {
        $record = self::isMounted(HilosDbContext::webauthnRps) ? Hilos::$db->webauthnRps->record() : null;
        if ($record !== null) {
            return $record->environment === self::currentEnvironment() ? $record->rpId : self::primaryOriginRpId();
        }

        $hasKeys = self::isMounted(HilosDbContext::passkeyCredentials) && Hilos::$db->passkeyCredentials->hasAny();

        return ($hasKeys ? self::retiredEnvRpId() : null) ?? self::primaryOriginRpId();
    }

    /**
     * Records the domain {@see resolveFromEnv()} answers with, unless it is recorded already.
     *
     * For the owner of the record alone: the write is refused to everybody else.
     *
     * @return string Relying party id now on record
     * @throws HilosException When the domain cannot be resolved, or ownership or the database refuses the write
     */
    public static function ensureStored(): string
    {
        $rpId = self::resolveFromEnv();
        Hilos::$db->webauthnRps->actions->record($rpId, self::currentEnvironment());

        return $rpId;
    }

    /**
     * @return string Environment name; an unrecognized APP_ENV counts as production
     * @throws EnvException When APP_ENV cannot be read
     */
    public static function currentEnvironment(): string
    {
        return (AppEnv::fromString(Hilos::$env[EnvConstants::APP_ENV]->string()) ?? AppEnv::PROD)->value;
    }

    /**
     * @return string Host of the installation's first public address, an IPv6 literal without its brackets
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read or is invalid
     */
    public static function primaryOriginRpId(): string
    {
        return trim(InstallationOrigins::fromEnv()->primary()->host, self::IPV6_BRACKETS);
    }

    /**
     * Reads the variable the domain was configured by before HIL-2819: the process environment first, then .env.
     *
     * Read past the env accessor because the key has left its catalog.
     *
     * @return ?string Lowercase domain, or null when the variable is unset, empty or not a bare DNS name
     */
    public static function retiredEnvRpId(): ?string
    {
        $raw = getenv(self::RETIRED_ENV_KEY);
        if ($raw === false || trim($raw) === '') {
            $raw = Hilos::$env?->readFilesFromDisk()->env[self::RETIRED_ENV_KEY] ?? null;
        }
        if ($raw === null) {
            return null;
        }

        $rpId = strtolower(trim($raw));

        return strlen($rpId) <= self::MAX_DNS_NAME_LENGTH && preg_match(self::DNS_NAME_PATTERN, $rpId) === 1 ? $rpId : null;
    }

    /**
     * @param string $collection Database collection key
     * @return bool Whether this process has a database context that carries the collection
     */
    private static function isMounted(string $collection): bool
    {
        return Hilos::$db?->mountedObjectCollection($collection) !== null;
    }
}
