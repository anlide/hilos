<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;

/**
 * Abstract base for the Hilos admin `/hilos/contacts` section page.
 *
 * Projects bind the owning agent type and wire {@see HilosContactBlocksBrowserList} and
 * {@see HilosAdminContactsBrowserList} in `BROWSER_LISTS` and `PAGE_LISTS`. Each subscription
 * answers with the current intro-line page data (open to admin-view-mode viewers), shared
 * catalog page-head identity, and both live lists covering empty blocks and hidden contacts.
 */
abstract class AbstractHilosContactsPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_CONTACTS;

    public const PageReach REACH = PageReach::ROUTE;

    /** Wire page-data key carrying the section-level intro line. */
    public const string DATA_INTRO_LINE = AbstractHilosPublicContactsPage::DATA_INTRO_LINE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CONTACTS,
    ];

    public const array REQUIRED_LISTS = [
        HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::class,
    ];

    public const array READS_DB = [...parent::READS_DB, HilosDbContext::settings];

    /**
     * Visibility map for the section intro line on initial answers and live page-data fan-out.
     *
     * @return array<string, WireField> Non-personal declaration matching ContactsSettingsCatalog
     */
    public static function introLineWireFields(): array
    {
        return [self::DATA_INTRO_LINE => WireField::notPersonal()];
    }

    /**
     * @param string $acceptKey Subscribing connection, unused
     * @param PageRouteParams $params Route parameters, unused
     * @return PagePayload Page data carrying the current intro line
     * @throws DatabaseException When persisted setting lookup fails
     * @throws SettingException When the settings accessor or catalog entry is unavailable or invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: [self::DATA_INTRO_LINE => AbstractHilosPublicContactsPage::readIntroLine()]);
    }

    /**
     * @return array<string, WireField> Visibility of each page-data field for an admin-view-mode viewer
     */
    protected function dataFields(): array
    {
        return self::introLineWireFields();
    }
}
