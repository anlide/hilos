<?php

declare(strict_types=1);

namespace Hilos\Contacts\Library;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Contacts\DTO\ContactsBlockDeleteSignalData;
use Hilos\Contacts\DTO\ContactsBlockMoveSignalData;
use Hilos\Contacts\DTO\ContactsBlockUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\DTO\ContactsContactMoveSignalData;
use Hilos\Contacts\DTO\ContactsContactUpdateSignalData;
use Hilos\Contacts\DTO\ContactsContactVisibilitySetSignalData;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Config\AgentCommandConfigKey;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\Environment\NonProductionGate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\WiringRefusal;
use Throwable;

/**
 * ContactsLibraryAgent - the single writer of public contact blocks and contacts.
 *
 * Owns `hilos_contact_block` and `hilos_contact` whole: one cluster-wide monopolistic holder placed
 * by policy. Both tables belong to the installation rather than to a user, so every create, update
 * and delete passes through this library while readers read the collections directly without waking
 * the holder.
 *
 * Concrete and registered without a project subclass; answers admin write handovers from the
 * `/hilos/contacts` page alongside test-only fixture commands over the command channel.
 */
final class ContactsLibraryAgent extends AbstractHilosAgent
{
    /**
     * Both contacts tables, whole and for every operation.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::contactBlocks => TruthSourceOperation::ALL,
        HilosDbContext::contacts => TruthSourceOperation::ALL,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_CONTACTS_LIBRARY;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::CONTACTS_BLOCK_ADD => ContactsBlockAddSignalData::class,
        HilosSignalConstants::CONTACTS_BLOCK_DELETE => ContactsBlockDeleteSignalData::class,
        HilosSignalConstants::CONTACTS_BLOCK_MOVE => ContactsBlockMoveSignalData::class,
        HilosSignalConstants::CONTACTS_BLOCK_UPDATE => ContactsBlockUpdateSignalData::class,
        HilosSignalConstants::CONTACTS_CONTACT_ADD => ContactsContactAddSignalData::class,
        HilosSignalConstants::CONTACTS_CONTACT_DELETE => ContactsContactDeleteSignalData::class,
        HilosSignalConstants::CONTACTS_CONTACT_MOVE => ContactsContactMoveSignalData::class,
        HilosSignalConstants::CONTACTS_CONTACT_UPDATE => ContactsContactUpdateSignalData::class,
        HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET => ContactsContactVisibilitySetSignalData::class,
    ];

    public const array AGENT_ACTIONS = [];

    public const array AUTH_ACTIONS = [];

    /**
     * Test-only CLI fixture commands answered by this library as the sole writer of both tables.
     *
     * Receipt address fields carry identifiers only, never block or contact text values.
     *
     * @var array<string, class-string|array<string, mixed>>
     */
    public const array AGENT_COMMANDS = [
        CliCommands::CONTACTS_TEST_BLOCK_CREATE => ContactsTestBlockCreateCommandData::class,
        CliCommands::CONTACTS_TEST_BLOCK_CLEAR => [
            AgentCommandConfigKey::DTO => ContactsTestBlockClearCommandData::class,
            AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_ID],
        ],
        CliCommands::CONTACTS_TEST_CONTACT_CREATE => [
            AgentCommandConfigKey::DTO => ContactsTestContactCreateCommandData::class,
            AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_BLOCK_ID],
        ],
        CliCommands::CONTACTS_TEST_CONTACT_CLEAR => [
            AgentCommandConfigKey::DTO => ContactsTestContactClearCommandData::class,
            AgentCommandConfigKey::ADDRESS => [ContactsTestCommandConstants::FIELD_ID],
        ],
    ];

    /** No queue, timer or tick obligation requires waking sooner while idle. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;

    /**
     * Executes handed-over contacts write signals under this library's sole write claim.
     *
     * @param AgentSignalData $data Gatekeeper's wrapped write ask
     * @param string $sender Sending agent identity (unused)
     * @param string $name Declared write signal
     * @throws AgentUnknownSignalException When the signal name is unknown
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When the answer cannot be queued
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::CONTACTS_BLOCK_ADD:
                $ask = $data->data;
                if (!$ask instanceof ContactsBlockAddSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsBlockAddSignalData::class, $ask);
                }
                $this->handleBlockAdd($ask);

                break;

            case HilosSignalConstants::CONTACTS_BLOCK_DELETE:
                $delete = $data->data;
                if (!$delete instanceof ContactsBlockDeleteSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsBlockDeleteSignalData::class, $delete);
                }
                $this->handleBlockDelete($delete);

                break;

            case HilosSignalConstants::CONTACTS_BLOCK_MOVE:
                $move = $data->data;
                if (!$move instanceof ContactsBlockMoveSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsBlockMoveSignalData::class, $move);
                }
                $this->handleBlockMove($move);

                break;

            case HilosSignalConstants::CONTACTS_BLOCK_UPDATE:
                $update = $data->data;
                if (!$update instanceof ContactsBlockUpdateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsBlockUpdateSignalData::class, $update);
                }
                $this->handleBlockUpdate($update);

                break;

            case HilosSignalConstants::CONTACTS_CONTACT_ADD:
                $ask = $data->data;
                if (!$ask instanceof ContactsContactAddSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsContactAddSignalData::class, $ask);
                }
                $this->handleContactAdd($ask);

                break;

            case HilosSignalConstants::CONTACTS_CONTACT_DELETE:
                $delete = $data->data;
                if (!$delete instanceof ContactsContactDeleteSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsContactDeleteSignalData::class, $delete);
                }
                $this->handleContactDelete($delete);

                break;

            case HilosSignalConstants::CONTACTS_CONTACT_MOVE:
                $move = $data->data;
                if (!$move instanceof ContactsContactMoveSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsContactMoveSignalData::class, $move);
                }
                $this->handleContactMove($move);

                break;

            case HilosSignalConstants::CONTACTS_CONTACT_UPDATE:
                $update = $data->data;
                if (!$update instanceof ContactsContactUpdateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsContactUpdateSignalData::class, $update);
                }
                $this->handleContactUpdate($update);

                break;

            case HilosSignalConstants::CONTACTS_CONTACT_VISIBILITY_SET:
                $ask = $data->data;
                if (!$ask instanceof ContactsContactVisibilitySetSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ContactsContactVisibilitySetSignalData::class, $ask);
                }
                $this->handleContactVisibilitySet($ask);

                break;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Executes test-only contact block and contact fixture commands under this library's write claim.
     *
     * Refuses on production-like environments. A wiring refusal propagates; other Hilos failures
     * become error replies, and unexpected failures raise AgentException.
     *
     * @param CommandRequestDTO $data Command request routed to this agent
     * @param string $source Command source, unused
     * @param string $name Signal name, unused
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     * @throws AgentException When an unexpected failure stops the command
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if (!NonProductionGate::admitted()) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Contacts test commands are test-only.',
            ));

            return;
        }

        try {
            switch ($data->command) {
                case CliCommands::CONTACTS_TEST_BLOCK_CREATE:
                    $request = $data->parsedPayload;
                    if (!$request instanceof ContactsTestBlockCreateCommandData) {
                        throw new InvalidFormatException('Contacts test block create did not receive a block create request.');
                    }
                    $block = Hilos::$db->contactBlocks->actions->create(
                        $request->title,
                        $request->description,
                        $request->position,
                    );
                    $payload = [
                        ContactsTestCommandConstants::FIELD_ID => $block->id,
                        ContactsTestCommandConstants::FIELD_TITLE => $block->title,
                        ContactsTestCommandConstants::FIELD_DESCRIPTION => $block->description,
                        ContactsTestCommandConstants::FIELD_POSITION => $block->position,
                    ];
                    break;
                case CliCommands::CONTACTS_TEST_BLOCK_CLEAR:
                    $request = $data->parsedPayload;
                    if (!$request instanceof ContactsTestBlockClearCommandData) {
                        throw new InvalidFormatException('Contacts test block clear did not receive a block clear request.');
                    }
                    if ($request->id !== null) {
                        if (isset(Hilos::$db->contactBlocks[$request->id])) {
                            Hilos::$db->contactBlocks[$request->id]->actions->delete();
                            $deletedIds = [$request->id];
                        } else {
                            $deletedIds = [];
                        }
                    } else {
                        if ($request->title === null) {
                            throw new InvalidFormatException('Specify either id or title to clear a contact block.');
                        }
                        $normalizedTitle = ObjectContactBlock::assertValidTitle($request->title);
                        $matchedIds = [];
                        foreach (Hilos::$db->contactBlocks->ordered() as $block) {
                            if ($block->title === $normalizedTitle && $block->id !== null) {
                                $matchedIds[] = $block->id;
                            }
                        }
                        $deletedIds = [];
                        foreach ($matchedIds as $blockId) {
                            if (!isset(Hilos::$db->contactBlocks[$blockId])) {
                                continue;
                            }
                            Hilos::$db->contactBlocks[$blockId]->actions->delete();
                            $deletedIds[] = $blockId;
                        }
                    }
                    $payload = [ContactsTestCommandConstants::FIELD_DELETED_IDS => $deletedIds];
                    break;
                case CliCommands::CONTACTS_TEST_CONTACT_CREATE:
                    $request = $data->parsedPayload;
                    if (!$request instanceof ContactsTestContactCreateCommandData) {
                        throw new InvalidFormatException('Contacts test contact create did not receive a contact create request.');
                    }
                    $contact = Hilos::$db->contacts->actions->create(
                        $request->blockId,
                        $request->type,
                        $request->value,
                        $request->label,
                        $request->visible,
                        $request->position,
                    );
                    $payload = [
                        ContactsTestCommandConstants::FIELD_ID => $contact->id,
                        ContactsTestCommandConstants::FIELD_BLOCK_ID => $contact->blockId,
                        ContactsTestCommandConstants::FIELD_TYPE => $contact->type,
                        ContactsTestCommandConstants::FIELD_LABEL => $contact->label,
                        ContactsTestCommandConstants::FIELD_VALUE => $contact->value,
                        ContactsTestCommandConstants::FIELD_POSITION => $contact->position,
                        ContactsTestCommandConstants::FIELD_VISIBLE => $contact->visible,
                    ];
                    break;
                case CliCommands::CONTACTS_TEST_CONTACT_CLEAR:
                    $request = $data->parsedPayload;
                    if (!$request instanceof ContactsTestContactClearCommandData) {
                        throw new InvalidFormatException('Contacts test contact clear did not receive a contact clear request.');
                    }
                    if (isset(Hilos::$db->contacts[$request->id])) {
                        Hilos::$db->contacts[$request->id]->actions->delete();
                        $deleted = true;
                    } else {
                        $deleted = false;
                    }
                    $payload = [
                        ContactsTestCommandConstants::FIELD_ID => $request->id,
                        ContactsTestCommandConstants::FIELD_DELETED => $deleted,
                    ];
                    break;
                default:
                    $payload = null;
                    break;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (HilosException $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        } catch (Throwable $failure) {
            throw new AgentException('Cannot complete the contacts test command', previous: $failure);
        }

        $this->replyToCommand($payload === null
            ? CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}")
            : CommandReplyDTO::ok($data->correlationId, $payload));
    }

    /**
     * @param ContactsBlockAddSignalData $ask Raw block fields and gatekeeper correlation
     * @throws InvalidArgumentException When the answer cannot be queued
     */
    private function handleBlockAdd(ContactsBlockAddSignalData $ask): void
    {
        $refusal = null;
        try {
            Hilos::$db->contactBlocks->actions->create($ask->title, $ask->description);
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Adding a contact block failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsBlockDeleteSignalData $ask Captured contact block, confirmation and gatekeeper correlation
     * @throws InvalidArgumentException When the answer cannot be queued
     */
    private function handleBlockDelete(ContactsBlockDeleteSignalData $ask): void
    {
        $refusal = null;
        try {
            $block = Hilos::$db->contactBlocks[$ask->id] ?? null;
            if ($block === null) {
                throw new ValidationException('The contact block no longer exists.');
            }
            $currentContactCount = count(Hilos::$db->contacts->forBlock($ask->id));
            if ($block->title !== $ask->expectedTitle || $currentContactCount !== $ask->expectedContactCount) {
                throw new ValidationException('The contact block or its contacts changed. Close this window and confirm again.');
            }
            $block->actions->delete();
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Removing a contact block failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsBlockMoveSignalData $ask Target block id, step direction and gatekeeper correlation
     * @throws InvalidArgumentException When the handover answer cannot be queued
     */
    private function handleBlockMove(ContactsBlockMoveSignalData $ask): void
    {
        $refusal = null;
        try {
            $block = Hilos::$db->contactBlocks[$ask->id] ?? null;
            if ($block === null) {
                throw new ValidationException('The contact block no longer exists.');
            }
            $block->actions->move($ask->direction);
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Moving a contact block failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsBlockUpdateSignalData $ask Replacement text, expected pair and gatekeeper correlation
     * @throws InvalidArgumentException When the answer cannot be queued
     */
    private function handleBlockUpdate(ContactsBlockUpdateSignalData $ask): void
    {
        $refusal = null;
        try {
            $block = Hilos::$db->contactBlocks[$ask->id] ?? null;
            if ($block === null) {
                throw new ValidationException('The contact block no longer exists.');
            }
            if ($block->title !== $ask->expectedTitle || $block->description !== $ask->expectedDescription) {
                throw new ValidationException(
                    'The contact block changed elsewhere. Review the current values and save again.',
                );
            }
            $block->actions->update($ask->title, $ask->description);
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Updating a contact block failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsContactAddSignalData $ask Target block, raw contact fields and gatekeeper correlation
     * @throws InvalidArgumentException When the answer cannot be queued
     */
    private function handleContactAdd(ContactsContactAddSignalData $ask): void
    {
        $refusal = null;
        try {
            Hilos::$db->contacts->actions->create(
                $ask->blockId,
                $ask->type,
                $ask->value,
                $ask->label,
                visible: true,
            );
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Adding a contact failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsContactDeleteSignalData $ask Target contact id and gatekeeper correlation
     * @throws InvalidArgumentException When the handover answer cannot be queued
     */
    private function handleContactDelete(ContactsContactDeleteSignalData $ask): void
    {
        $refusal = null;
        try {
            $contact = Hilos::$db->contacts[$ask->id] ?? null;
            if ($contact === null) {
                throw new ValidationException('This contact no longer exists.');
            }
            $contact->actions->delete();
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Deleting a contact failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsContactMoveSignalData $ask Target contact id, step direction and gatekeeper correlation
     * @throws InvalidArgumentException When the handover answer cannot be queued
     */
    private function handleContactMove(ContactsContactMoveSignalData $ask): void
    {
        $refusal = null;
        try {
            $contact = Hilos::$db->contacts[$ask->id] ?? null;
            if ($contact === null) {
                throw new ValidationException('This contact no longer exists.');
            }
            $contact->actions->move($ask->direction);
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Moving a contact failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsContactUpdateSignalData $ask Replacement fields, expected snapshot and gatekeeper correlation
     * @throws InvalidArgumentException When the handover answer cannot be queued
     */
    private function handleContactUpdate(ContactsContactUpdateSignalData $ask): void
    {
        $refusal = null;
        try {
            $contact = Hilos::$db->contacts[$ask->id] ?? null;
            if ($contact === null) {
                throw new ValidationException('This contact no longer exists.');
            }
            if (
                $contact->blockId !== $ask->expectedBlockId
                || $contact->type !== $ask->expectedType
                || $contact->value !== $ask->expectedValue
                || $contact->label !== $ask->expectedLabel
            ) {
                throw new ValidationException(
                    'The contact changed elsewhere. Review the current values and save again.',
                );
            }
            $contact->actions->update($ask->blockId, $ask->type, $ask->value, $ask->label);
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Updating a contact failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * @param ContactsContactVisibilitySetSignalData $ask Requested visibility and gatekeeper correlation
     * @throws InvalidArgumentException When the handover answer cannot be queued
     */
    private function handleContactVisibilitySet(ContactsContactVisibilitySetSignalData $ask): void
    {
        $refusal = null;
        try {
            if (!isset(Hilos::$db->contacts[$ask->id])) {
                throw new ValidationException('This contact no longer exists.');
            }
            if (Hilos::$db->contacts[$ask->id]->visible !== $ask->visible) {
                Hilos::$db->contacts[$ask->id]->actions->setVisible($ask->visible);
            }
        } catch (WiringRefusal $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        }
        if ($refusal?->isInternal()) {
            $this->logAgentError('Changing contact visibility failed: ' . $refusal->errorDetail);
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }
}
