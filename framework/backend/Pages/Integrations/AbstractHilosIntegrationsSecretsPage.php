<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeysData;

/**
 * Service keys tab of Integrations.
 */
abstract class AbstractHilosIntegrationsSecretsPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_INTEGRATIONS_SECRETS;
    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS_SECRETS,
    ];

    public const array READS_DB = [...parent::READS_DB, HilosDbContext::oauthProviders];

    /**
     * @param string $acceptKey Subscribing connection
     * @param PageRouteParams $params Empty route parameters
     * @return PagePayload Section filter options for the Service keys window
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: [
            HilosIntegrationsServiceKeysData::DATA => HilosIntegrationsServiceKeysData::fromCatalog()->toArray(),
        ]);
    }

    /** @return array<string, WireField> Filter options visible to an admin-view-mode viewer */
    protected function dataFields(): array
    {
        return [HilosIntegrationsServiceKeysData::DATA => WireField::each(HilosIntegrationsServiceKeysData::wireFields())];
    }
}
