<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\HandoverGatekeeperTrait;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockAddActionDTO;

/**
 * Abstract base for the Hilos admin `/hilos/contacts` section page.
 *
 * Projects bind the owning agent type and wire {@see HilosContactBlocksBrowserList} and
 * {@see HilosAdminContactsBrowserList} in `BROWSER_LISTS` and `PAGE_LISTS`. Each subscription
 * answers with the current intro-line page data (open to admin-view-mode viewers), shared
 * catalog page-head identity, and both live lists covering empty blocks and hidden contacts.
 * Acts as the ADMIN gatekeeper handing block writes to the Contacts library.
 */
abstract class AbstractHilosContactsPage extends AbstractHilosPage
{
    use HandoverGatekeeperTrait;

    public const string PAGE = HilosPageConstants::HILOS_CONTACTS;

    public const PageReach REACH = PageReach::ROUTE;

    /** Wire page-data key carrying the section-level intro line. */
    public const string DATA_INTRO_LINE = AbstractHilosPublicContactsPage::DATA_INTRO_LINE;

    public const array ACTIONS = [
        HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD => HilosContactsBlockAddActionDTO::class,
    ];

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE => HandoverAnswerSignalData::class,
        ],
    ];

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
     * @param string $acceptKey Initiating connection
     * @param string $action Browser action name
     * @param ActionPayloadDTO $dto Typed action payload
     * @return ?ActionReplyDTO Deferred until the contacts library answers
     * @throws AgentUnknownActionException When the action is not declared here
     * @throws InvalidActionPayloadException When the action has the wrong DTO
     * @throws InvalidArgumentException When forwarding fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD:
                if (!$dto instanceof HilosContactsBlockAddActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsBlockAddActionDTO::class, $dto);
                }
                $this->forward(HilosSignalConstants::CONTACTS_BLOCK_ADD, new ContactsBlockAddSignalData(
                    title: $dto->title,
                    description: $dto->description,
                    replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                    acceptKey: $acceptKey,
                    requestId: $this->currentActionRequestId(),
                    action: HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD,
                    successMessage: 'Contact block added.',
                ));

                break;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }

        return null;
    }

    /**
     * @param AgentSignalData $data Writer's wrapped answer
     * @param string $sender Sending agent identity (unused)
     * @param string $name Page-owned reply name
     * @throws AgentUnknownSignalException When the reply name is unknown
     * @throws InvalidAgentSignalPayloadException When the reply has the wrong DTO
     * @throws InvalidArgumentException When the action answer cannot be queued
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE:
                $answer = $data->data;
                if (!$answer instanceof HandoverAnswerSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, HandoverAnswerSignalData::class, $answer);
                }
                $this->answerHandover($answer);

                break;

            default:
                throw new AgentUnknownSignalException($name);
        }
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
