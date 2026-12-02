<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations;

use Closure;
use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsOverviewData;

/**
 * AbstractHilosIntegrationsPage - Integrations section overview.
 */
abstract class AbstractHilosIntegrationsPage extends AbstractHilosIntegrationsSectionPage
{
    public const string PAGE = HilosPageConstants::HILOS_INTEGRATIONS;

    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS,
    ];

    public const array READS_DB = [HilosDbContext::oauthProviders];

    /**
     * @param ClusterServiceKeyPresence $before Leased picture before the frame
     * @param ClusterServiceKeyPresence $after Leased picture after the frame
     * @param list<string> $acceptKeys Served Overview connections
     * @param ?Closure(): void $published Called when the current address was served
     * @param bool $reconcile Whether the complete projection is owed
     */
    public static function publishPresence(
        ClusterServiceKeyPresence $before,
        ClusterServiceKeyPresence $after,
        array $acceptKeys,
        ?Closure $published = null,
        bool $reconcile = false,
    ): void {
        $payload = null;
        $build = static function () use ($before, $after, &$payload, $reconcile): PagePayload {
            if ($payload === null) {
                $rows = (new ServiceKeyCatalog())->rows();
                $current = HilosIntegrationsOverviewData::fromRows($rows, $after)->toArray();
                $changed = $reconcile || $current !== HilosIntegrationsOverviewData::fromRows($rows, $before)->toArray();
                $payload = new PagePayload(data: $changed ? [HilosIntegrationsOverviewData::DATA => $current] : []);
            }

            return $payload;
        };
        foreach ($acceptKeys as $acceptKey) {
            if ($published === null) {
                Hilos::$browser?->publishPageData(self::PAGE, $acceptKey, $build, self::overviewFields());
            } else {
                Hilos::$browser?->publishRecoveringPageData(self::PAGE, $acceptKey, $build, self::overviewFields(), $published);
            }
        }
    }

    /**
     * @param SourceChange $change Committed source fact offered to the overview
     * @return bool Whether any mutation of this source requires a complete overview
     */
    public static function observesOverviewChange(SourceChange $change): bool
    {
        return $change->kind === SourceChange::KIND_DB && in_array($change->sourceKey, self::READS_DB, true);
    }

    /**
     * @param string $acceptKey Subscribing connection accept key
     * @param PageRouteParams $params Route params from page subscription
     * @return PagePayload Complete integrations overview from the service-key catalog
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: [
            HilosIntegrationsOverviewData::DATA => HilosIntegrationsOverviewData::fromCatalog()->toArray(),
        ]);
    }

    /**
     * @return array<string, WireField> Visibility of each overview value for an admin-view-mode viewer
     */
    protected function dataFields(): array
    {
        return self::overviewFields();
    }

    /** @return array<string, WireField> Shared initial and live overview visibility */
    private static function overviewFields(): array
    {
        return [HilosIntegrationsOverviewData::DATA => WireField::each([
            HilosIntegrationsOverviewData::SERVICE_KEYS => WireField::each([
                HilosIntegrationsOverviewData::COUNT => WireField::notPersonal(),
                HilosIntegrationsOverviewData::NOT_SET => WireField::notPersonal(),
                HilosIntegrationsOverviewData::NOT_ON_ALL_NODES => WireField::notPersonal(),
                HilosIntegrationsOverviewData::ENV_COVERAGE => WireField::notPersonal(),
            ]),
        ])];
    }
}
