<?php

declare(strict_types=1);

namespace Hilos\Contacts\Library;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Core\Agent\Config\AgentCommandConfigKey;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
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
 * Concrete and registered without a project subclass; answers test-only fixture commands over the
 * command channel, while admin write signals arrive with the admin section leaves.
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

    public const array AGENT_SIGNALS = [];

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
}
