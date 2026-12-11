<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Constants\EnvConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;

/**
 * Framework declarations that a project can extend with its own environment-backed keys.
 */
final class ServiceKeyCatalogStub implements CatalogProviderInterface
{
    private const string MAIL_SERVER = 'Mail server';
    private const string SMS_GATEWAY = 'SMS gateway';
    private const string WATCHDOG_ALERT_MAIL = 'Watchdog alert mail';

    /**
     * @return array<string, array{label: string, service: string, use: ServiceKeyUse}> Declarations keyed by env variable name
     */
    public static function getCatalog(): array
    {
        return [
            EnvConstants::MAIL_SMTP_USERNAME->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'SMTP username',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => self::MAIL_SERVER,
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::EMAIL,
            ],
            EnvConstants::MAIL_SMTP_PASSWORD->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'SMTP password',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => self::MAIL_SERVER,
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::EMAIL,
            ],
            EnvConstants::SMS_API_KEY->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Gateway API key',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => self::SMS_GATEWAY,
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::SMS,
            ],
            EnvConstants::SMS_API_PASSWORD->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Gateway API password',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => self::SMS_GATEWAY,
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::SMS,
            ],
            EnvConstants::VAPID_PRIVATE->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'VAPID private key',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Browser push',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::PUSH,
            ],
            EnvConstants::TELEGRAM_GATEWAY_TOKEN->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Telegram Gateway token',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Codes through Telegram',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::TELEGRAM_CODES,
            ],
            EnvConstants::LLM_EXTERNAL_API_KEY->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'API key · OpenAI-compatible service',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'OpenAI-compatible service',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::OUTSIDE_MODEL,
            ],
            EnvConstants::LLM_OPENAI_API_KEY->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'API key · OpenAI',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'OpenAI',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::OUTSIDE_MODEL,
            ],
            EnvConstants::LLM_CLAUDE_API_KEY->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'API key · Claude',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Claude',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::OUTSIDE_MODEL,
            ],
            EnvConstants::BACKUP_SHIP_SSH_KEY->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Off-site copy SSH key',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => 'Backup server',
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::BACKUP_SHIP,
            ],
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Watchdog SMTP username',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => self::WATCHDOG_ALERT_MAIL,
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::WATCHDOG_MAIL,
            ],
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name => [
                ServiceKeyCatalogConstants::ENTRY_LABEL => 'Watchdog SMTP password',
                ServiceKeyCatalogConstants::ENTRY_SERVICE => self::WATCHDOG_ALERT_MAIL,
                ServiceKeyCatalogConstants::ENTRY_USE => ServiceKeyUse::WATCHDOG_MAIL,
            ],
        ];
    }
}
