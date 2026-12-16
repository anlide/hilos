<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Contacts\DTO\ContactsBlockDeleteSignalData;
use Hilos\Contacts\DTO\ContactsBlockMoveSignalData;
use Hilos\Contacts\DTO\ContactsBlockUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\DTO\ContactsContactMoveSignalData;
use Hilos\Contacts\DTO\ContactsContactUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactVisibilitySetSignalData;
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
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Pages\Contacts\DTO\HilosContactAddActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockAddActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockUpdateActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactDeleteActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactUpdateActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactVisibilitySetActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsIntroLineUpdateActionDTO;

/**
 * Abstract base for the Hilos admin `/hilos/contacts` section page.
 *
 * Projects bind the owning agent type and wire {@see HilosContactBlocksBrowserList} and
 * {@see HilosAdminContactsBrowserList} in `BROWSER_LISTS` and `PAGE_LISTS`. Each subscription
 * answers with the current intro-line and contact-type catalog page data (both open to
 * admin-view-mode viewers), shared catalog page-head identity, and both live lists covering empty
 * blocks and hidden contacts. Acts as the ADMIN gatekeeper handing block and contact writes to
 * the Contacts library and intro-line writes to the settings library.
 */
abstract class AbstractHilosContactsPage extends AbstractHilosPage
{
    use HandoverGatekeeperTrait;

    public const string PAGE = HilosPageConstants::HILOS_CONTACTS;

    public const PageReach REACH = PageReach::ROUTE;

    /** Wire page-data key carrying the section-level intro line. */
    public const string DATA_INTRO_LINE = AbstractHilosPublicContactsPage::DATA_INTRO_LINE;

    /** Wire page-data key carrying the closed contact-type catalog for contact forms. */
    public const string DATA_CONTACT_TYPES = 'contactTypes';

    public const array ACTIONS = [
        HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD => HilosContactsBlockAddActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE => HilosContactsBlockDeleteActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE => HilosContactsBlockMoveActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE => HilosContactsBlockUpdateActionDTO::class,
        HilosSignalConstants::HILOS_CONTACT_ADD => HilosContactAddActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE => HilosContactsContactDeleteActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE => HilosContactsContactMoveActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE => HilosContactsContactUpdateActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET => HilosContactsContactVisibilitySetActionDTO::class,
        HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE => HilosContactsIntroLineUpdateActionDTO::class,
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
     * @return ?ActionReplyDTO Deferred until the owning library answers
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

            case HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE:
                if (!$dto instanceof HilosContactsBlockDeleteActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsBlockDeleteActionDTO::class, $dto);
                }
                $this->handleBlockDelete($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE:
                if (!$dto instanceof HilosContactsBlockMoveActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsBlockMoveActionDTO::class, $dto);
                }
                $this->handleBlockMove($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE:
                if (!$dto instanceof HilosContactsBlockUpdateActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsBlockUpdateActionDTO::class, $dto);
                }
                $this->handleBlockUpdate($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACT_ADD:
                if (!$dto instanceof HilosContactAddActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactAddActionDTO::class, $dto);
                }
                $this->handleContactAdd($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE:
                if (!$dto instanceof HilosContactsContactDeleteActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsContactDeleteActionDTO::class, $dto);
                }
                $this->handleContactDelete($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE:
                if (!$dto instanceof HilosContactsContactMoveActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsContactMoveActionDTO::class, $dto);
                }
                $this->handleContactMove($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE:
                if (!$dto instanceof HilosContactsContactUpdateActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsContactUpdateActionDTO::class, $dto);
                }
                $this->handleContactUpdate($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET:
                if (!$dto instanceof HilosContactsContactVisibilitySetActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsContactVisibilitySetActionDTO::class, $dto);
                }
                $this->handleContactVisibilitySet($acceptKey, $dto);

                break;

            case HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE:
                if (!$dto instanceof HilosContactsIntroLineUpdateActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosContactsIntroLineUpdateActionDTO::class, $dto);
                }
                $this->handleIntroLineUpdate($acceptKey, $dto);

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
     * @return PagePayload Page data carrying the current intro line and closed contact-type catalog
     * @throws DatabaseException When persisted setting lookup fails
     * @throws SettingException When the settings accessor or catalog entry is unavailable or invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: [
            self::DATA_INTRO_LINE => AbstractHilosPublicContactsPage::readIntroLine(),
            self::DATA_CONTACT_TYPES => ContactType::catalog(),
        ]);
    }

    /**
     * @return array<string, WireField> Visibility of each page-data field for an admin-view-mode viewer
     */
    protected function dataFields(): array
    {
        return self::introLineWireFields() + [
            self::DATA_CONTACT_TYPES => WireField::each([
                ContactType::CATALOG_KEY => WireField::notPersonal(),
                ContactType::CATALOG_LABEL => WireField::notPersonal(),
                ContactType::CATALOG_ICON => WireField::notPersonal(),
                ContactType::CATALOG_HINT => WireField::notPersonal(),
            ]),
        ];
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactAddActionDTO $dto Target block and raw contact fields
     * @throws InvalidArgumentException When forwarding to the contacts library fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleContactAdd(string $acceptKey, HilosContactAddActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_CONTACT_ADD, new ContactsContactAddSignalData(
            blockId: $dto->blockId,
            type: $dto->type,
            label: $dto->label,
            value: $dto->value,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACT_ADD,
            successMessage: 'Contact added.',
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsBlockDeleteActionDTO $dto Captured block target and confirmation snapshot
     * @throws InvalidArgumentException When forwarding the ask fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleBlockDelete(string $acceptKey, HilosContactsBlockDeleteActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_BLOCK_DELETE, new ContactsBlockDeleteSignalData(
            id: $dto->id,
            expectedTitle: $dto->expectedTitle,
            expectedContactCount: $dto->expectedContactCount,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE,
            successMessage: 'Block "' . $dto->expectedTitle . '" deleted.',
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsBlockMoveActionDTO $dto Validated block target and step direction
     * @throws InvalidArgumentException When forwarding the ask fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleBlockMove(string $acceptKey, HilosContactsBlockMoveActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_BLOCK_MOVE, new ContactsBlockMoveSignalData(
            id: $dto->id,
            direction: $dto->direction,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE,
            successMessage: null,
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsBlockUpdateActionDTO $dto Replacement text and the pair the editor last saw
     * @throws InvalidArgumentException When forwarding the ask fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleBlockUpdate(string $acceptKey, HilosContactsBlockUpdateActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_BLOCK_UPDATE, new ContactsBlockUpdateSignalData(
            id: $dto->id,
            title: $dto->title,
            description: $dto->description,
            expectedTitle: $dto->expectedTitle,
            expectedDescription: $dto->expectedDescription,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE,
            successMessage: 'Contact block saved.',
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsContactDeleteActionDTO $dto Validated contact target
     * @throws InvalidArgumentException When forwarding to the contacts library fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleContactDelete(string $acceptKey, HilosContactsContactDeleteActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_CONTACT_DELETE, new ContactsContactDeleteSignalData(
            id: $dto->id,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
            successMessage: 'Contact deleted.',
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsContactMoveActionDTO $dto Validated contact target and step direction
     * @throws InvalidArgumentException When forwarding to the contacts library fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleContactMove(string $acceptKey, HilosContactsContactMoveActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_CONTACT_MOVE, new ContactsContactMoveSignalData(
            id: $dto->id,
            direction: $dto->direction,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE,
            successMessage: null,
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsContactUpdateActionDTO $dto Replacement values and the snapshot last seen
     * @throws InvalidArgumentException When forwarding to the contacts library fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleContactUpdate(string $acceptKey, HilosContactsContactUpdateActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_CONTACT_UPDATE, new ContactsContactUpdateSignalData(
            id: $dto->id,
            blockId: $dto->blockId,
            type: $dto->type,
            value: $dto->value,
            label: $dto->label,
            expectedBlockId: $dto->expectedBlockId,
            expectedType: $dto->expectedType,
            expectedValue: $dto->expectedValue,
            expectedLabel: $dto->expectedLabel,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE,
            successMessage: 'Contact saved.',
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsContactVisibilitySetActionDTO $dto Target contact and requested visibility
     * @throws InvalidArgumentException When forwarding to the contacts library fails
     * @throws InvalidFormatException When handover metadata is invalid
     */
    private function handleContactVisibilitySet(string $acceptKey, HilosContactsContactVisibilitySetActionDTO $dto): void
    {
        $this->forward(HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET, new ContactsContactVisibilitySetSignalData(
            id: $dto->id,
            visible: $dto->visible,
            replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET,
            successMessage: null,
        ));
    }

    /**
     * @param string $acceptKey Initiating connection
     * @param HilosContactsIntroLineUpdateActionDTO $dto Replacement text and the last observed intro line
     * @throws InvalidArgumentException When forwarding to the settings library fails
     */
    private function handleIntroLineUpdate(string $acceptKey, HilosContactsIntroLineUpdateActionDTO $dto): void
    {
        $this->forward(
            HilosSignalConstants::HILOS_SETTING_WRITE,
            new SettingWriteSignalData(
                replySignal: HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
                acceptKey: $acceptKey,
                requestId: $this->currentActionRequestId(),
                action: HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE,
                successMessage: 'Intro line saved.',
                key: ContactsSettingsCatalog::INTRO_LINE_KEY,
                value: $dto->introLine,
                expectedString: $dto->expectedIntroLine,
            ),
        );
    }
}
