<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Auth\CodeChannel\SmsCodeChannel;
use Hilos\Auth\CodeChannel\TelegramCodeChannel;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Hilos;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\AbstractDeliveryChannel;
use Hilos\Push\Delivery\PushDeliveryChannel;
use Hilos\Sms\Delivery\SmsDeliveryChannel;

/**
 * A framework consumer that determines when its service key is listed and where it points.
 */
enum ServiceKeyUse: string
{
    case EMAIL = 'email';
    case SMS = 'sms';
    case PUSH = 'push';
    case TELEGRAM_CODES = 'telegram_codes';
    case OUTSIDE_MODEL = 'outside_model';
    case BACKUP_SHIP = 'backup_ship';
    case WATCHDOG_MAIL = 'watchdog_mail';

    /**
     * @return bool Whether the active project has this consumer
     */
    public function isPresent(): bool
    {
        return match ($this) {
            self::EMAIL => self::deliveryChannel(MailDeliveryChannel::NAME) !== null,
            self::SMS => self::deliveryChannel(SmsDeliveryChannel::NAME) !== null
                || Hilos::codeChannelRegistryClass()::get(SmsCodeChannel::NAME) !== null,
            self::PUSH => self::deliveryChannel(PushDeliveryChannel::NAME) !== null,
            self::TELEGRAM_CODES => Hilos::codeChannelRegistryClass()::get(TelegramCodeChannel::NAME) !== null,
            self::BACKUP_SHIP => Hilos::hasFeature(HilosFeature::BACKUP),
            self::OUTSIDE_MODEL, self::WATCHDOG_MAIL => true,
        };
    }

    /**
     * @return ?ServiceKeySection Section served by the project, or null
     */
    public function section(): ?ServiceKeySection
    {
        $section = match ($this) {
            self::EMAIL => self::communicationsSection(MailDeliveryChannel::NAME),
            self::SMS => self::communicationsSection(SmsDeliveryChannel::NAME),
            self::PUSH => self::communicationsSection(PushDeliveryChannel::NAME),
            self::OUTSIDE_MODEL => new ServiceKeySection(HilosPageConstants::HILOS_SETTINGS, [], 'Settings'),
            self::BACKUP_SHIP => new ServiceKeySection(HilosPageConstants::HILOS_BACKUP, [], 'Backups'),
            self::TELEGRAM_CODES, self::WATCHDOG_MAIL => null,
        };

        return $section !== null && isset(Hilos::appClass()::getPageRoutes()[$section->page]) ? $section : null;
    }

    /**
     * @param string $name Channel registry key
     * @return ?AbstractDeliveryChannel Registered delivery channel, or null
     */
    private static function deliveryChannel(string $name): ?AbstractDeliveryChannel
    {
        return Hilos::notificationChannelRegistryClass()::get($name);
    }

    /**
     * @param string $name Channel registry key
     * @return ?ServiceKeySection Configuration section for a registered delivery channel, or null
     */
    private static function communicationsSection(string $name): ?ServiceKeySection
    {
        $channel = self::deliveryChannel($name);
        if ($channel === null) {
            return null;
        }

        return new ServiceKeySection(
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            [HilosPageRouteParams::HILOS_COMMUNICATIONS_CHANNEL_ID => $name],
            'Communications · ' . $channel->label(),
        );
    }
}
