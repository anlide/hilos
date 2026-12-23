<?php

declare(strict_types=1);

namespace Hilos\Environment;

use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Mail\SmtpSecurity;
use Hilos\Moderation\ModerationLlmConstants;
use Hilos\Utils\LogLevel;

/**
 * Framework default catalog for environment variables.
 */
final class EnvCatalogStub implements CatalogProviderInterface
{
    /**
     * Returns the framework environment catalog.
     *
     * @return array<string, array<string, mixed>> Catalog keyed by env variable name
     */
    public static function getCatalog(): array
    {
        return [
            EnvConstants::HILOS_DAEMON_HOST->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::HTTP_STATUS_HOST->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::HTTP_STATUS_PORT->name => self::required(EnvCatalogConstants::TYPE_INTEGER),
            EnvConstants::HTTP_STATUS_KEEP_ALIVE->name => self::entry(
                EnvCatalogConstants::TYPE_BOOLEAN,
                true,
                emptyIsMissing: true,
            ),
            EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                10000,
                emptyIsMissing: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::STATUS_POLL_INTERVAL_SECONDS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                30,
                emptyIsMissing: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::STATUS_STALE_AFTER_SECONDS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                120,
                emptyIsMissing: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::HILOS_STATUS_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::WORKER_COMM_HOST->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::WORKER_COMM_PORT->name => self::required(EnvCatalogConstants::TYPE_INTEGER),
            EnvConstants::COMMAND_HOST->name => self::entry(EnvCatalogConstants::TYPE_STRING, '127.0.0.1', emptyIsMissing: true, perNode: true),
            EnvConstants::COMMAND_PORT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 8094, emptyIsMissing: true),
            EnvConstants::DB_HOST->name => self::entry(EnvCatalogConstants::TYPE_STRING, DatabaseConnectionDefaults::HOST, emptyIsMissing: true),
            EnvConstants::DB_PORT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, DatabaseConnectionDefaults::PORT, emptyIsMissing: true),
            EnvConstants::DB_NAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'hilos_db', emptyIsMissing: true),
            EnvConstants::DB_USER->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'hilos_user', emptyIsMissing: true),
            EnvConstants::DB_PASSWORD->name => self::entry(EnvCatalogConstants::TYPE_STRING, DatabaseConnectionDefaults::PASSWORD, sensitive: true),
            EnvConstants::DB_ROOT_PASSWORD->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::DB_USERNAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, DatabaseConnectionDefaults::USER, emptyIsMissing: true),
            EnvConstants::DB_DATABASE->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::DB_SECONDARY_HOST->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                DatabaseConnectionDefaults::HOST,
                emptyIsMissing: true,
            ),
            EnvConstants::DB_SECONDARY_USERNAME->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                DatabaseConnectionDefaults::USER,
                emptyIsMissing: true,
            ),
            EnvConstants::DB_SECONDARY_PASSWORD->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                DatabaseConnectionDefaults::PASSWORD,
                sensitive: true,
            ),
            EnvConstants::DB_SECONDARY_DATABASE->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'hilos_secondary'),
            EnvConstants::HILOS_DB_REHYDRATE_TIMEOUT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                30,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                30,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_PROTECTED_MODE_SILENCE_TIMEOUT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                600,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_PROTECTED_MODE_ALERT_INTERVAL->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                900,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::DB_SECONDARY_PORT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                DatabaseConnectionDefaults::PORT,
                emptyIsMissing: true,
            ),
            EnvConstants::DAEMON_LOG_FILE->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::DAEMON_ERROR_LOG_FILE->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::DOCKER_NETWORK_SUBNET->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '10.190.0.0/16',
                emptyIsMissing: true,
            ),
            EnvConstants::DOCKER_DAEMON_IP->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '10.190.0.10',
                emptyIsMissing: true,
                perNode: true,
            ),
            EnvConstants::DOCKER->name => self::entry(EnvCatalogConstants::TYPE_BOOLEAN, false, emptyIsMissing: true),
            EnvConstants::TERM->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::WEBSOCKET_HOST->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::WEBSOCKET_PORT->name => self::required(EnvCatalogConstants::TYPE_INTEGER),
            EnvConstants::WEBSOCKET_PING_IDLE_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 40000, emptyIsMissing: true),
            EnvConstants::WEBSOCKET_PING_INTERVAL_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 50000, emptyIsMissing: true),
            EnvConstants::WEBSOCKET_PROBABLY_OFFLINE_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 120000, emptyIsMissing: true),
            EnvConstants::WEBSOCKET_CLOSE_TIMEOUT_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 600000, emptyIsMissing: true),
            EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                8388608,
                emptyIsMissing: true,
                perNode: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::SOCKET_READ_BUFFER_SIZE->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                65536,
                emptyIsMissing: true,
            ),
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                1073741824,
                emptyIsMissing: true,
                perNode: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                AgentSignalHolds::MAX_HELD_PER_AGENT,
                emptyIsMissing: true,
                perNode: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::WORKER_MIN_REGULAR->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 3, emptyIsMissing: true),
            EnvConstants::WORKER_MIN_MONOPOLISTIC->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                2,
                emptyIsMissing: true,
            ),
            EnvConstants::WORKER_MAX_REGULAR->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 10, emptyIsMissing: true),
            EnvConstants::DAEMON_MIN_RESTART_INTERVAL->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                20,
                emptyIsMissing: true,
            ),
            EnvConstants::DAEMON_FAILED_START_THRESHOLD->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                3,
                emptyIsMissing: true,
            ),
            EnvConstants::LLM_CHAT_PROVIDER->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::PROVIDER_LOCAL,
                emptyIsMissing: true,
            ),
            EnvConstants::LLM_LOCAL_URL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::DEFAULT_LOCAL_URL,
                emptyIsMissing: true,
            ),
            EnvConstants::LLM_LOCAL_CHAT_MODEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::DEFAULT_LOCAL_CHAT_MODEL,
                emptyIsMissing: true,
            ),
            EnvConstants::LLM_EXTERNAL_URL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::DEFAULT_EXTERNAL_URL,
                emptyIsMissing: true,
            ),
            EnvConstants::LLM_EXTERNAL_API_KEY->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::LLM_EXTERNAL_CHAT_MODEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::DEFAULT_EXTERNAL_CHAT_MODEL,
                emptyIsMissing: true,
            ),
            EnvConstants::LLM_OPENAI_API_KEY->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::LLM_CLAUDE_API_KEY->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::LLM_PROVIDER_ENDPOINT_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_MODERATION_TEXT_PROVIDER->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::PROVIDER_LOCAL,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_MODERATION_TEXT_MODEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                ModerationLlmConstants::DEFAULT_TEXT_MODEL,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_MODERATION_TEXT_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_MODERATION_TEXT_TIMEOUT_SEC->name => self::entry(
                EnvCatalogConstants::TYPE_FLOAT,
                LLMConstants::DEFAULT_TIMEOUT_SEC,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_MODERATION_IMAGE_PROVIDER->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::PROVIDER_LOCAL,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_MODERATION_IMAGE_MODEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                ModerationLlmConstants::DEFAULT_IMAGE_MODEL,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_MODERATION_IMAGE_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_MODERATION_IMAGE_TIMEOUT_SEC->name => self::entry(
                EnvCatalogConstants::TYPE_FLOAT,
                LLMConstants::DEFAULT_TIMEOUT_SEC,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_CONTEXT_ANALYZER_MODEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::DEFAULT_LOCAL_CHAT_MODEL,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_CONTEXT_ANALYZER_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::CHAT_CONTEXT_ANALYZER_TIMEOUT_SEC->name => self::entry(
                EnvCatalogConstants::TYPE_FLOAT,
                LLMConstants::DEFAULT_TIMEOUT_SEC,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_CONTEXT_ANALYZER_PROVIDER->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::PROVIDER_LOCAL,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_BOT_MODEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::DEFAULT_LOCAL_CHAT_MODEL,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_BOT_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::CHAT_BOT_TIMEOUT_SEC->name => self::entry(
                EnvCatalogConstants::TYPE_FLOAT,
                LLMConstants::DEFAULT_TIMEOUT_SEC,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_BOT_PROVIDER->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LLMConstants::PROVIDER_LOCAL,
                emptyIsMissing: true,
            ),
            EnvConstants::CHAT_BOT_LANGUAGE->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'en', emptyIsMissing: true),
            EnvConstants::FRONTEND_DIST_PATH->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::FRONTEND_HTML_HOST->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '0.0.0.0',
                emptyIsMissing: true,
                perNode: true,
            ),
            EnvConstants::FRONTEND_HTML_PORT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                8093,
                emptyIsMissing: true,
            ),
            // Required, with no default on purpose (HIL-566): a node that never sets APP_ENV
            // used to call itself `dev`, which is the one answer that opens every test-only
            // command on a port that authenticates nobody. Refusing to start instead costs a
            // named variable in each deployment and says exactly what is missing.
            EnvConstants::APP_ENV->name => self::required(EnvCatalogConstants::TYPE_STRING),
            EnvConstants::HILOS_ORIGINS->name => self::required(EnvCatalogConstants::TYPE_STRING),
            EnvConstants::HILOS_DEFAULT_LANGUAGE->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            // Per node: every node mounts the shared volume at a path of its own (names, never paths).
            EnvConstants::HILOS_IP_COUNTRY_DIR->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', perNode: true),
            // One value per cluster: a host names the same language whichever node answers it.
            EnvConstants::HILOS_LANGUAGE_HOSTS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            // One value per cluster too: a language without an address leads to the same main host from every node.
            EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            // Absent falls through to UTC. An explicit empty string stays empty: startup refuses it.
            EnvConstants::HILOS_PROJECT_TIME_ZONE->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                TimeConstants::UTC_TIME_ZONE,
                emptyIsMissing: false,
            ),
            EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                ServerTextTimeZoneMode::RECIPIENT->value,
                emptyIsMissing: false,
            ),
            EnvConstants::HILOS_ADMIN_VIEW_MODE_ENABLED->name => self::entry(
                EnvCatalogConstants::TYPE_BOOLEAN,
                false,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_BUILD_TIMESTAMP->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                'dev',
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_SESSION_COOKIE_NAME->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '', // Empty default signals derivation from the declared database name
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_SESSION_COOKIE_MAX_AGE->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                730 * 24 * 60 * 60,
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '', // Empty default keeps host-only cookies
                emptyIsMissing: true,
            ),
            // No emptyIsMissing: the empty value is the choice of the daemon sending the bytes itself.
            EnvConstants::HILOS_FILES_XACCEL_LOCATION->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_DATA_EXPORT_XACCEL_LOCATION->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_LEGAL_EXPORT_XACCEL_LOCATION->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_PENDING_REGISTRATION_SWEEP_CRON->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '*/5 * * * *',
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_VERIFICATION_CODE_LENGTH->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 6, emptyIsMissing: true),
            EnvConstants::HILOS_VERIFICATION_TTL_SEC->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 900, emptyIsMissing: true),
            EnvConstants::HILOS_VERIFICATION_MAX_ATTEMPTS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 5, emptyIsMissing: true),
            EnvConstants::HILOS_VERIFICATION_RESEND_COOLDOWN_SEC->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 60, emptyIsMissing: true),
            EnvConstants::HILOS_VERIFICATION_SEND_WINDOW_SEC->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 3600, emptyIsMissing: true),
            EnvConstants::HILOS_VERIFICATION_SEND_CAP->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 5, emptyIsMissing: true),
            EnvConstants::HILOS_VERIFICATION_SEND_CAP_SMS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 3, emptyIsMissing: true),
            EnvConstants::HILOS_MAGIC_LINK_URL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                'http://localhost:5173/auth/magic',
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_SECOND_FACTOR_CANCEL_URL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                'http://localhost:5173/auth/second-factor/cancel',
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_SECOND_FACTOR_LOCK_MISSES->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 10, emptyIsMissing: true),
            EnvConstants::HILOS_SECOND_FACTOR_LOCK_STEPS->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                '900,3600,21600,86400',
                emptyIsMissing: true,
            ),
            EnvConstants::HILOS_AUTH_THROTTLE_ENABLED->name => self::entry(EnvCatalogConstants::TYPE_BOOLEAN, true, emptyIsMissing: true),
            EnvConstants::HILOS_AUTH_THROTTLE_WINDOW->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 60, emptyIsMissing: true),
            EnvConstants::HILOS_AUTH_THROTTLE_MAX_SESSION->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 10, emptyIsMissing: true),
            EnvConstants::HILOS_AUTH_THROTTLE_MAX_IP->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 30, emptyIsMissing: true),
            EnvConstants::HILOS_AUTH_THROTTLE_STEPS->name => self::entry(EnvCatalogConstants::TYPE_STRING, '30,120,600,3600', emptyIsMissing: true),
            EnvConstants::HILOS_AUTH_THROTTLE_VERDICT_TIMEOUT_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 1000, emptyIsMissing: true),
            EnvConstants::HILOS_TRUSTED_PROXIES->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::BACKUP_DIR->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::BACKUP_ENABLED->name => self::entry(EnvCatalogConstants::TYPE_BOOLEAN, false, emptyIsMissing: true),
            EnvConstants::BACKUP_RESTORE_TIMEOUT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 3600, emptyIsMissing: true),
            EnvConstants::BACKUP_SHIP_TARGET->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::BACKUP_SHIP_SSH_KEY->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::BACKUP_SHIP_SSH_KNOWN_HOSTS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::BACKUP_SHIP_TIMEOUT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 3600, emptyIsMissing: true),
            EnvConstants::CLUSTER_ENABLED->name => self::entry(EnvCatalogConstants::TYPE_BOOLEAN, false, emptyIsMissing: true),
            EnvConstants::CLUSTER_NODE_ID->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', perNode: true),
            EnvConstants::CLUSTER_NODE_NAME->name => self::required(EnvCatalogConstants::TYPE_STRING, perNode: true),
            EnvConstants::CLUSTER_NODE_ROLE->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', perNode: true),
            EnvConstants::CLUSTER_NODE_CAPABILITIES->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', perNode: true),
            EnvConstants::CLUSTER_PEER_HOST->name => self::entry(EnvCatalogConstants::TYPE_STRING, '0.0.0.0', emptyIsMissing: true, perNode: true),
            EnvConstants::CLUSTER_PEER_PORT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 8095, emptyIsMissing: true),
            EnvConstants::CLUSTER_SEEDS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::CLUSTER_PEER_ADVERTISE->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', perNode: true),
            EnvConstants::CLUSTER_MASTER_SET->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::CLUSTER_ELECTION_TIMEOUT_MIN_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 1500, emptyIsMissing: true),
            EnvConstants::CLUSTER_ELECTION_TIMEOUT_MAX_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 3000, emptyIsMissing: true),
            EnvConstants::CLUSTER_HEARTBEAT_INTERVAL_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 500, emptyIsMissing: true),
            EnvConstants::CLUSTER_SLAVE_WORK_GRACE_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 6000, emptyIsMissing: true),
            EnvConstants::CLUSTER_LINK_KEEPALIVE_INTERVAL_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 1000, emptyIsMissing: true),
            EnvConstants::CLUSTER_LINK_TIMEOUT_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 5000, emptyIsMissing: true),
            EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                8388608,
                emptyIsMissing: true,
                perNode: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                PeerSession::RESEND_LIMIT_BYTES,
                emptyIsMissing: true,
                perNode: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                PeerAfterHold::LIMIT_BYTES,
                emptyIsMissing: true,
                perNode: true,
            ) + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1],
            EnvConstants::CLUSTER_CLOCK_SKEW_THRESHOLD_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 300, emptyIsMissing: true),
            EnvConstants::CLUSTER_FAILOVER_GRACE_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 8000, emptyIsMissing: true),
            EnvConstants::CLUSTER_TLS_CERT_FILE->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', perNode: true),
            EnvConstants::CLUSTER_TLS_CA_FILE->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::HILOS_WEBAUTHN_RP_ID->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'localhost', emptyIsMissing: true),
            EnvConstants::HILOS_WEBAUTHN_RP_NAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'Hilos', emptyIsMissing: true),
            EnvConstants::HILOS_WEBAUTHN_ORIGIN->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'http://localhost', emptyIsMissing: true),
            EnvConstants::HILOS_WEBAUTHN_CHALLENGE_TTL_SEC->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 300, emptyIsMissing: true),
            EnvConstants::HILOS_WEBAUTHN_USER_VERIFICATION->name => self::entry(EnvCatalogConstants::TYPE_STRING, 'preferred', emptyIsMissing: true),
            EnvConstants::HILOS_WEBAUTHN_TIMEOUT_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 60000, emptyIsMissing: true),
            EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::MAIL_TRANSPORT->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::MAIL_SMTP_HOST->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::MAIL_SMTP_PORT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 587, emptyIsMissing: true),
            EnvConstants::MAIL_SMTP_SECURITY->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                SmtpSecurity::STARTTLS->value,
                emptyIsMissing: true,
            ),
            EnvConstants::MAIL_SMTP_USERNAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::MAIL_SMTP_PASSWORD->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::MAIL_FROM_ADDRESS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::MAIL_FROM_NAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::MAIL_TIMEOUT_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 10000, emptyIsMissing: true),
            EnvConstants::MAIL_WORKER_COUNT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 1, emptyIsMissing: true),
            EnvConstants::MAIL_MAX_CONCURRENT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 4, emptyIsMissing: true),
            EnvConstants::MAIL_FILE_DIR->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::WATCHDOG_ALERT_SMTP_HOST->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::WATCHDOG_ALERT_SMTP_PORT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                587,
                emptyIsMissing: true,
            ),
            EnvConstants::WATCHDOG_ALERT_SMTP_SECURITY->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                SmtpSecurity::STARTTLS->value,
                emptyIsMissing: true,
            ),
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::WATCHDOG_ALERT_FROM_ADDRESS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::WATCHDOG_ALERT_TO_ADDRESS->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::WATCHDOG_ALERT_TIMEOUT_MS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                5000,
                emptyIsMissing: true,
            ),
            EnvConstants::TELEGRAM_GATEWAY_TOKEN->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::TELEGRAM_GATEWAY_ENDPOINT_URL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                'https://gatewayapi.telegram.org',
                emptyIsMissing: true,
            ),
            EnvConstants::TELEGRAM_GATEWAY_SENDER_USERNAME->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::TELEGRAM_GATEWAY_TIMEOUT_MS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                5000,
                emptyIsMissing: true,
            ),
            EnvConstants::OAUTH_ENDPOINT_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::SMS_PROVIDER->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::SMS_ENDPOINT_URL->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::SMS_FROM->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::SMS_API_KEY->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::SMS_API_PASSWORD->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::SMS_TIMEOUT_MS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 10000, emptyIsMissing: true),
            EnvConstants::SMS_WORKER_COUNT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 1, emptyIsMissing: true),
            EnvConstants::VAPID_PUBLIC->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::VAPID_PRIVATE->name => self::entry(EnvCatalogConstants::TYPE_STRING, '', sensitive: true),
            EnvConstants::VAPID_SUBJECT->name => self::entry(EnvCatalogConstants::TYPE_STRING, ''),
            EnvConstants::PUSH_WORKER_COUNT->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 1, emptyIsMissing: true),
            EnvConstants::LOG_ROTATION_MAX_AGE_SECONDS->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 0, emptyIsMissing: true),
            EnvConstants::LOG_ROTATION_MAX_LIVE_SIZE_BYTES->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                LogSettingsCatalog::ROTATION_MAX_LIVE_SIZE_FALLBACK_BYTES,
                emptyIsMissing: true,
            ),
            // Empty is an answer for this key — the schedule axis is off — and not an absence:
            // with a non-empty default, an empty value treated as missing could never switch it off.
            EnvConstants::LOG_ROTATION_CRON->name => self::entry(EnvCatalogConstants::TYPE_STRING, LogSettingsCatalog::ROTATION_CRON_FALLBACK),
            EnvConstants::LOG_ARCHIVE_RETENTION_KEEP_BATCHES->name => self::entry(EnvCatalogConstants::TYPE_INTEGER, 20, emptyIsMissing: true),
            EnvConstants::LOG_ARCHIVE_RETENTION_MAX_AGE_SECONDS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                2592000,
                emptyIsMissing: true,
            ),
            EnvConstants::LOG_TAKEOUT_UNDO_WINDOW_SECONDS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                LogSettingsCatalog::TAKEOUT_UNDO_WINDOW_FALLBACK_SECONDS,
                emptyIsMissing: true,
            ),
            EnvConstants::LOG_FREE_SPACE_THRESHOLD_PERCENT->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                LogSettingsCatalog::FREE_SPACE_THRESHOLD_FALLBACK_PERCENT,
                emptyIsMissing: true,
            ),
            EnvConstants::LOG_WRITE_LEVEL->name => self::entry(
                EnvCatalogConstants::TYPE_STRING,
                LogLevel::Info->value,
                emptyIsMissing: true,
            ),
            EnvConstants::LOG_INDEX_PUSH_INTERVAL_MS->name => self::entry(
                EnvCatalogConstants::TYPE_INTEGER,
                5000,
                emptyIsMissing: true,
            ),
        ];
    }

    /**
     * @param string $type Catalog value type
     * @param bool $perNode Whether this key is expected to differ between nodes
     * @return array<string, mixed> Required catalog entry
     */
    private static function required(string $type, bool $perNode = false): array
    {
        $entry = [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => $type,
            EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => true,
            EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => true,
        ];

        if ($perNode) {
            $entry[EnvCatalogConstants::CATALOG_ENTRY_PER_NODE] = true;
        }

        return $entry;
    }

    /**
     * @param string $type Catalog value type
     * @param mixed $default Default value
     * @param bool $emptyIsMissing Whether empty values fall back to defaults
     * @param bool $sensitive Whether the value must remain on this node
     * @param bool $perNode Whether this key is expected to differ between nodes
     * @return array<string, mixed> Catalog entry
     */
    private static function entry(
        string $type,
        mixed $default,
        bool $emptyIsMissing = false,
        bool $sensitive = false,
        bool $perNode = false,
    ): array
    {
        $entry = [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => $type,
            EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => $default,
            EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => $emptyIsMissing,
            EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => false,
        ];

        if ($sensitive) {
            $entry[EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE] = true;
        }
        if ($perNode) {
            $entry[EnvCatalogConstants::CATALOG_ENTRY_PER_NODE] = true;
        }

        return $entry;
    }
}
