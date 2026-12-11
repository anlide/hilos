<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Environment;

use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use PHPUnit\Framework\TestCase;

/**
 * Pins the complete framework classification, including keys left closed to viewers.
 */
final class EnvCatalogMetadataTest extends TestCase
{
    public function testFrameworkClassificationsAreExact(): void
    {
        $env = new EnvAccessor(EnvCatalogStub::class);
        $sensitive = [];
        $perNode = [];

        foreach (array_keys(EnvCatalogStub::getCatalog()) as $key) {
            if ($env->sensitiveFor($key)) {
                $sensitive[] = $key;
            }
            if ($env->perNodeFor($key)) {
                $perNode[] = $key;
            }
            $this->assertFalse($env->visibleInAdminViewMode($key), $key);
        }

        $expectedSensitive = [
            'DB_PASSWORD', 'DB_ROOT_PASSWORD', 'DB_SECONDARY_PASSWORD',
            'LLM_EXTERNAL_API_KEY', 'LLM_OPENAI_API_KEY', 'LLM_CLAUDE_API_KEY', 'BACKUP_SHIP_SSH_KEY', 'HILOS_WEBAUTHN_CHALLENGE_SECRET',
            'MAIL_SMTP_PASSWORD', 'MAIL_SMTP_USERNAME', 'WATCHDOG_ALERT_SMTP_PASSWORD',
            'WATCHDOG_ALERT_SMTP_USERNAME', 'TELEGRAM_GATEWAY_TOKEN',
            'SMS_API_KEY', 'SMS_API_PASSWORD', 'VAPID_PRIVATE',
        ];
        $expectedPerNode = [
            'HILOS_DAEMON_HOST', 'HTTP_STATUS_HOST', 'WORKER_COMM_HOST', 'COMMAND_HOST',
            'DAEMON_LOG_FILE', 'DAEMON_ERROR_LOG_FILE', 'DOCKER_DAEMON_IP', 'WEBSOCKET_HOST',
            'WEBSOCKET_WRITE_BUFFER_MAX_BYTES', 'SOCKET_JSON_FRAME_MAX_BYTES',
            'AGENT_SIGNAL_HOLD_MAX_PER_AGENT', 'FRONTEND_HTML_HOST', 'CLUSTER_NODE_ID',
            'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE', 'CLUSTER_NODE_CAPABILITIES',
            'CLUSTER_PEER_HOST', 'CLUSTER_PEER_ADVERTISE', 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES',
            'CLUSTER_SESSION_RESEND_WINDOW_BYTES', 'CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES',
            'CLUSTER_TLS_CERT_FILE', 'HILOS_IP_COUNTRY_DIR',
        ];
        sort($sensitive);
        sort($perNode);
        sort($expectedSensitive);
        sort($expectedPerNode);

        $this->assertSame($expectedSensitive, $sensitive);
        $this->assertSame($expectedPerNode, $perNode);
    }

    public function testTheSharedRequestHeadTimeoutHasAPositiveIntegerBudget(): void
    {
        $key = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS->name;
        $entry = EnvCatalogStub::getCatalog()[$key];

        self::assertSame(EnvCatalogConstants::TYPE_INTEGER, $entry[EnvCatalogConstants::CATALOG_ENTRY_TYPE]);
        self::assertSame(10_000, $entry[EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
        self::assertSame(1, $entry[EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE]);
    }
}
