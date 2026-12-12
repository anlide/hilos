<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Database\Settings;

use Demo\RobloxGameServer\Notification\RobloxGameServerDeliveryChannelRegistry;
use Hilos\Core\Analytics\AnalyticsSettingsCatalog;
use Hilos\Auth\AccountDeletion\AccountDeletionSettings;
use Hilos\Auth\StepUp\StepUpSettings;
use Hilos\Auth\Throttle\AuthThrottleSettingsCatalog;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Copyright\CopyrightSettingsCatalog;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Feature\Definition\AuthThrottleFeature;
use Hilos\Core\Feature\Definition\LogsFeature;
use Hilos\Core\Feature\Definition\NotificationDeliveryFeature;
use Hilos\Database\ChangeLog\Archive\ChangeLogSettingsCatalog;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Files\FilesSettingsCatalog;
use Hilos\Files\Upload\UploadsSettingsCatalog;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Moderation\ModerationSettingsCatalog;
use Hilos\Notification\Delivery\ChannelSettingsCatalog;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Notification\Delivery\DeliveryLogSettingsCatalog;
use Hilos\ProtectedMode\ProtectedModeSettingsCatalog;
use Hilos\Theme\ThemeSettingsCatalog;

/**
 * RobloxGameServerSettingsCatalog - Project settings catalog for the roblox-game-server demo.
 *
 * Declares the allowed setting keys, their types, and default values; the framework reads it back
 * through Hilos::$setting->catalog(). Keys present in the DB but absent here are treated as
 * orphans.
 *
 * The catalog is deliberately narrow: it carries what an activated feature requires, the
 * framework example keys, and the shared theme settings. Three features refuse to start without
 * their fragment - the logs section needs the rotation thresholds and the logging modes its
 * screens write, notification delivery needs one block per registered channel and the
 * delivery-journal keys, and the auth throttle needs the grace it gives its agent's silence. The
 * files, uploads and moderation keys come with the profile photo those three features carry. The
 * three example keys are what the settings and toast specs write, so no spec has to invent a
 * project-specific setting. The sign-in fragments are left out on purpose: no spec of this demo
 * reads one, and the step-up list and the deletion grace period answer their declared defaults
 * when the catalog carries no key for them ({@see StepUpSettings},
 * {@see AccountDeletionSettings}).
 *
 * @see SettingsCatalogConstants
 * @see LogsFeature The feature whose required fragment the log keys are
 * @see NotificationDeliveryFeature The feature whose required fragments the channel and journal keys are
 * @see AuthThrottleFeature The feature whose required fragment the throttle grace key is
 * @see LogSettingsCatalog Keys of the logs feature this demo activates
 */
final class RobloxGameServerSettingsCatalog implements CatalogProviderInterface
{
    /**
     * Returns the settings catalog for the roblox-game-server demo.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getCatalog(): array
    {
        return array_replace([
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => '',
            ],
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 0,
            ],
            SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_BOOLEAN,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => false,
            ],
        ],
            ChannelSettingsCatalog::entriesFor(RobloxGameServerDeliveryChannelRegistry::all()),
            [
                DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME) => [
                    SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_BOOLEAN,
                    SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
                    SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => true,
                ],
            ],
            DeliveryLogSettingsCatalog::getCatalog(),
            LogSettingsCatalog::getCatalog(),
            ThemeSettingsCatalog::getCatalog(),
            AnalyticsSettingsCatalog::getCatalog(),
            ProtectedModeSettingsCatalog::getCatalog(),
            AuthThrottleSettingsCatalog::getCatalog(),
            FilesSettingsCatalog::getCatalog(),
            UploadsSettingsCatalog::getCatalog(),
            ModerationSettingsCatalog::getCatalog(),
            ChangeLogSettingsCatalog::getCatalog(),
            ContactsSettingsCatalog::getCatalog(),
            CopyrightSettingsCatalog::entriesFor('Roblox Game Server'),
        );
    }
}
