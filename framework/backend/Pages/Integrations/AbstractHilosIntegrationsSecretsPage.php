<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeysData;

/**
 * Service keys tab of Integrations.
 */
abstract class AbstractHilosIntegrationsSecretsPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_INTEGRATIONS_SECRETS;
    public const PageReach REACH = PageReach::ROUTE;

    public const array ACTIONS = [
        HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET => HilosIntegrationsServiceKeySetActionDTO::class,
    ];

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS_SECRETS,
    ];

    public const array READS_DB = [...parent::READS_DB, HilosDbContext::oauthProviders];

    /**
     * @param string $acceptKey WebSocket accept key for the client
     * @param string $action Action name from the WebSocket envelope
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Null so the standard acknowledgement carries no key data
     * @throws AgentUnknownActionException When the page does not support the action
     * @throws InvalidActionPayloadException When the payload does not match the action
     * @throws TableActionException When the catalog or owner refuses the write
     * @throws HilosException When the catalog cannot read or write the key
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET:
                if (!$dto instanceof HilosIntegrationsServiceKeySetActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosIntegrationsServiceKeySetActionDTO::class, $dto);
                }

                $this->handleSet($dto);

                return null;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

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

    /**
     * @param HilosIntegrationsServiceKeySetActionDTO $dto Requested key and its new value
     * @throws TableActionException When the catalog or owner refuses the write
     * @throws HilosException When the catalog cannot read or write the key
     */
    private function handleSet(HilosIntegrationsServiceKeySetActionDTO $dto): void
    {
        (new ServiceKeyCatalog())->set($dto->code, $dto->value, $this->getAgentSignalSource());
    }
}
