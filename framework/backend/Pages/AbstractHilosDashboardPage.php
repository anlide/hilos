<?php

declare(strict_types=1);

namespace Hilos\Pages;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\I18n\Translation\TranslationReader;

/**
 * AbstractHilosDashboardPage - Abstract base for Hilos dashboard page.
 *
 * Projects must implement concrete class (e.g. Demo\Chat\Pages\Hilos\DashboardPage).
 */
abstract class AbstractHilosDashboardPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_DASHBOARD;

    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_DASHBOARD,
    ];

    /**
     * Sends the dashboard its cards: every section, with each item's page key and identity.
     *
     * The dashboard is the one page that needs more of the catalog than its own entry, and it is
     * also the only page the cards are drawn on, so they ride its subscription rather than a
     * delivery of their own. A card is drawn only when the project serves its page, the same
     * question the signal router asks a subscription. Feature activation needs no second list:
     * its validator prevents an inactive feature's page from being registered.
     *
     * The item lookup is not guarded: topology validation refuses a section naming a page with no
     * catalog entry before the daemon serves anything, so a card without identity cannot reach
     * here, and a guard would swallow the typo the startup check exists to show.
     *
     * @param string $acceptKey WebSocket accept key (unused when selecting the cards)
     * @param PageRouteParams $params Route params from page subscription
     * @return ?PagePayload Dashboard sections in display order
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        $sections = [];
        foreach (PageCatalogResolver::dashboardSections() as $section) {
            $items = [];
            foreach ($section[PageCatalogConstants::SECTION_ITEMS] as $page) {
                $items[] = [PageCatalogConstants::WIRE_ITEM_PAGE => $page]
                    + PageCatalogResolver::identity($page);
            }

            $items = static::servedPageCards($items, PageCatalogConstants::WIRE_ITEM_PAGE);
            if ($items === []) {
                continue;
            }

            $sections[] = [
                PageCatalogConstants::SECTION_TITLE => $section[PageCatalogConstants::SECTION_TITLE],
                PageCatalogConstants::SECTION_DESCRIPTION => $section[PageCatalogConstants::SECTION_DESCRIPTION],
                PageCatalogConstants::SECTION_ITEMS => $items,
            ];
        }

        return new PagePayload(data: [PageCatalogConstants::WIRE_DASHBOARD_SECTIONS => $sections]);
    }

    /**
     * @param array<string, mixed> $data Page data with the selected dashboard cards
     * @param TranslationReader $reader Texts for this response
     * @return array<string, mixed> Page data with the translated dashboard cards
     */
    protected function translatedPageCards(array $data, TranslationReader $reader): array
    {
        $sectionsKey = PageCatalogConstants::WIRE_DASHBOARD_SECTIONS;
        $itemsKey = PageCatalogConstants::SECTION_ITEMS;
        foreach ($data[$sectionsKey] ?? [] as $sectionIndex => $section) {
            foreach ($section[$itemsKey] as $itemIndex => $card) {
                $data[$sectionsKey][$sectionIndex][$itemsKey][$itemIndex] = array_replace(
                    $card,
                    PageCatalogResolver::identity($card[PageCatalogConstants::WIRE_ITEM_PAGE], $reader),
                );
            }
        }

        return $data;
    }

    /**
     * Declares the sections not personal: they are the page catalog - titles, descriptions and the
     * identity of each page - and without them the landing of the admin section would show a viewer of
     * the admin view mode nothing at all (HIL-1250).
     *
     * @return array<string, WireField> The sections, shown as they are
     */
    protected function dataFields(): array
    {
        return [PageCatalogConstants::WIRE_DASHBOARD_SECTIONS => WireField::notPersonal()];
    }
}
