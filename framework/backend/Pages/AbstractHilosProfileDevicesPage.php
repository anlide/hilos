<?php

declare(strict_types=1);

namespace Hilos\Pages;

use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageConflictException;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * The current user's push devices, served by their agent or the project's shared agent.
 *
 * The answer carries the notification channels beside the project's device list: the push toggle of
 * this browser needs the push channel and its public key on the first render.
 */
abstract class AbstractHilosProfileDevicesPage extends AbstractHilosProfileSectionPage
{
    public const string PAGE = HilosPageConstants::HILOS_PROFILE_DEVICES;
    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PROFILE_DEVICES,
    ];

    /** @var list<string> Second-factor sources from parent plus the sources of the notification section */
    public const array READS_DB = [
        ...parent::READS_DB,
        HilosDbContext::identities,
        HilosDbContext::notificationPreferences,
        HilosDbContext::pushSubscriptions,
    ];

    /**
     * @param string $acceptKey WebSocket accept key of the subscribing connection
     * @param PageRouteParams $params Route params (unused; the page has none)
     * @return ?PagePayload Notification section, or null outside a signed-in session
     * @throws PageConflictException When the serving personal agent does not own the signed-in person
     * @throws HilosException When admission is refused or a preference, address or setting cannot be read
     */
    protected function buildProfilePagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        if ($userId === null) {
            return null;
        }

        return new PagePayload(data: [
            AbstractHilosProfileNotificationsPage::NOTIFICATION_SECTION => $this->notificationPreferencesOf($userId)->toArray(),
        ]);
    }
}
