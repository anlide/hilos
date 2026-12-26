<?php

declare(strict_types=1);

namespace Hilos\Auth\WebAuthn;

use Hilos\Constants\HttpConstants;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\InstallationOrigins;
use JsonException;

/**
 * Invokable handler for GET /.well-known/webauthn, the Related Origin Requests document
 * of W3C WebAuthn Level 3 (section 5.11).
 *
 * Lists the origins of HILOS_ORIGINS in declared order. The list is parsed from the environment
 * in memory on every request, so the handler may run in the master process and never answers
 * with an earlier list. Registered by {@see DaemonManager::boot()} in projects with
 * HilosFeature::AUTH.
 */
final readonly class WebAuthnRelatedOriginsHandler
{
    /** @var string Document key for the list of origins */
    private const string KEY_ORIGINS = 'origins';

    /**
     * Builds the JSON document with the origins of this installation.
     *
     * @param array<string, mixed> $args Route handler arguments (request, params); unused
     * @return array{status: int, headers: array<string, string>, body: string} HTTP response payload
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read or is invalid
     * @throws JsonException When the origin list cannot be encoded
     */
    public function __invoke(array $args): array
    {
        return [
            HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_OK,
            HttpConstants::RESPONSE_KEY_HEADERS => [
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
                HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
                HttpConstants::HEADER_X_CONTENT_TYPE_OPTIONS => HttpConstants::X_CONTENT_TYPE_OPTIONS_NOSNIFF,
            ],
            HttpConstants::RESPONSE_KEY_BODY => json_encode(
                [self::KEY_ORIGINS => InstallationOrigins::fromEnv()->origins()],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        ];
    }
}
