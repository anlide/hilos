<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations;

use Closure;
use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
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
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyCatalog;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeyResetInfoReplyDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeySetActionDTO;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsServiceKeysData;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Utils\Logger;

/**
 * Service keys tab of Integrations.
 */
abstract class AbstractHilosIntegrationsSecretsPage extends AbstractHilosIntegrationsSectionPage
{
    public const string PAGE = HilosPageConstants::HILOS_INTEGRATIONS_SECRETS;
    public const PageReach REACH = PageReach::ROUTE;

    public const array ACTIONS = [
        HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET => HilosIntegrationsServiceKeySetActionDTO::class,
        HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO => HilosIntegrationsServiceKeyResetInfoActionDTO::class,
        HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET => HilosIntegrationsServiceKeyResetActionDTO::class,
    ];

    public const array READING_ACTIONS = [
        HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO,
    ];

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS_SECRETS,
    ];

    public const array READS_DB = [...parent::READS_DB, HilosDbContext::oauthProviders];

    /**
     * @param ClusterServiceKeyPresence $before Leased picture before the frame
     * @param ClusterServiceKeyPresence $after Leased picture after the frame
     * @param list<string> $acceptKeys Served Service keys connections
     * @param ?Closure(): void $published Called when the current window was served
     * @param bool $reconcile Whether the complete projection is owed
     */
    public static function publishPresence(
        ClusterServiceKeyPresence $before,
        ClusterServiceKeyPresence $after,
        array $acceptKeys,
        ?Closure $published = null,
        bool $reconcile = false,
    ): void {
        $mutations = null;
        $build = static function () use ($before, $after, &$mutations, $reconcile): array {
            return $mutations ??= HilosIntegrationsServiceKeysTable::pictureMutations($reconcile ? null : $before, $after);
        };
        foreach ($acceptKeys as $acceptKey) {
            if ($published === null && !$reconcile) {
                Hilos::$browser?->publishTableMutations(self::PAGE, $acceptKey, HilosIntegrationsServiceKeysTable::TABLE, $build);
            } else {
                Hilos::$browser?->publishRecoveringTableMutations(
                    self::PAGE, $acceptKey, HilosIntegrationsServiceKeysTable::TABLE, $build, $published, reconcile: $reconcile,
                );
            }
        }
    }

    /**
     * @param string $acceptKey WebSocket accept key for the client
     * @param string $action Action name from the WebSocket envelope
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO The read-only reset preview, or null for a write acknowledgement
     * @throws AgentUnknownActionException When the page does not support the action
     * @throws InvalidActionPayloadException When the payload does not match the action
     * @throws TableActionException When the catalog or owner refuses the request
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

            case HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO:
                if (!$dto instanceof HilosIntegrationsServiceKeyResetInfoActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosIntegrationsServiceKeyResetInfoActionDTO::class, $dto);
                }

                return $this->handleResetInfo($dto);

            case HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET:
                if (!$dto instanceof HilosIntegrationsServiceKeyResetActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosIntegrationsServiceKeyResetActionDTO::class, $dto);
                }

                $this->handleReset($dto);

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

    /**
     * @param HilosIntegrationsServiceKeyResetInfoActionDTO $dto Requested service key
     * @return HilosIntegrationsServiceKeyResetInfoReplyDTO Key sources and plain-text guidance
     * @throws TableActionException When the key's reset information is unavailable
     */
    private function handleResetInfo(HilosIntegrationsServiceKeyResetInfoActionDTO $dto): HilosIntegrationsServiceKeyResetInfoReplyDTO
    {
        try {
            return new HilosIntegrationsServiceKeyResetInfoReplyDTO((new ServiceKeyCatalog())->resetInfo($dto->code));
        } catch (TableActionException $failure) {
            throw $failure;
        } catch (HilosException $failure) {
            Logger::error('Service key reset information could not be read.', ['exception' => $failure::class]);
            throw new TableActionException('The reset details could not be read.');
        }
    }

    /**
     * @param HilosIntegrationsServiceKeyResetActionDTO $dto Confirmed reset and expected result
     * @throws TableActionException When the key cannot be reset or confirmation has gone stale
     */
    private function handleReset(HilosIntegrationsServiceKeyResetActionDTO $dto): void
    {
        try {
            (new ServiceKeyCatalog())->reset($dto->code, $dto->expectedAfterSource, $dto->warningShown, $this->getAgentSignalSource());
        } catch (TableActionException $failure) {
            throw $failure;
        } catch (HilosException $failure) {
            Logger::error('Service key reset could not be completed.', ['exception' => $failure::class]);
            throw new TableActionException('The service key could not be reset.');
        }

        $this->setActionSuccessMessage('The service key was reset to its default.');
    }
}
