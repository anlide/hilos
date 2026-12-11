<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Create a contact fixture through the live contacts library (test-only). */
class ContactsTestContactCreateCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    public const array OPTIONS = ['label', 'visible', 'position'];

    private const int ARGUMENT_COUNT = 3;

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CONTACTS_TEST_CONTACT_CREATE;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Create a contact fixture (test-only)';
    }

    /** @return string Terminal syntax and defaults */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:contacts:contact:create <blockId> <type> <value> [--label=<text>] [--visible=0|1] [--position=<N>]

Description:
  Create a contact inside an existing block through the live contacts library.
  The visible flag defaults to 1; when position is omitted, the contact is appended to the block.
  Refuses on a production-like environment.
HELP;
    }

    /**
     * @param array<string, mixed> $options Declared creation options
     * @param list<string> $args Positional creation arguments
     * @return int Exit code
     * @throws CommandException When the command name is not test-only
     * @throws InvalidFormatException When blockId or explicit position is not positive
     * @throws JsonException When the created contact reply cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        $blockId = $args[0] ?? null;
        $type = $args[1] ?? null;
        $value = $args[2] ?? null;
        $hasLabel = array_key_exists('label', $options);
        $label = $hasLabel ? $options['label'] : null;
        $visible = array_key_exists('visible', $options) ? $options['visible'] : '1';
        $hasPosition = array_key_exists('position', $options);
        $position = $hasPosition ? $options['position'] : null;

        if (count($args) !== self::ARGUMENT_COUNT
            || !self::isPositiveIntString($blockId)
            || !is_string($type) || trim($type) === ''
            || !is_string($value) || trim($value) === ''
            || ($hasLabel && !is_string($label))
            || !in_array($visible, ['0', '1'], true)
            || ($hasPosition && !self::isPositiveIntString($position))) {
            echo "Usage: test:contacts:contact:create <blockId> <type> <value> [--label=<text>] [--visible=0|1] [--position=<N>]\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $result = $this->sendCommand(
                $this->getName(),
                new ContactsTestContactCreateCommandData(
                    (int)$blockId,
                    $type,
                    $value,
                    $hasLabel ? $label : null,
                    $visible === '1',
                    $hasPosition ? (int)$position : null,
                )->toArray(),
            );
        } catch (EnvException $failure) {
            echo "Error: {$failure->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, $this->getName());
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        $id = $result->reply->payload[ContactsTestCommandConstants::FIELD_ID] ?? null;
        $replyBlockId = $result->reply->payload[ContactsTestCommandConstants::FIELD_BLOCK_ID] ?? null;
        $replyType = $result->reply->payload[ContactsTestCommandConstants::FIELD_TYPE] ?? null;
        $hasReplyLabel = array_key_exists(ContactsTestCommandConstants::FIELD_LABEL, $result->reply->payload);
        $replyLabel = $result->reply->payload[ContactsTestCommandConstants::FIELD_LABEL] ?? null;
        $replyValue = $result->reply->payload[ContactsTestCommandConstants::FIELD_VALUE] ?? null;
        $replyPosition = $result->reply->payload[ContactsTestCommandConstants::FIELD_POSITION] ?? null;
        $replyVisible = $result->reply->payload[ContactsTestCommandConstants::FIELD_VISIBLE] ?? null;
        if (!is_int($id) || $id <= 0
            || !is_int($replyBlockId) || $replyBlockId <= 0
            || !is_string($replyType)
            || !$hasReplyLabel
            || ($replyLabel !== null && !is_string($replyLabel))
            || !is_string($replyValue)
            || !is_int($replyPosition) || $replyPosition < 1
            || !is_bool($replyVisible)) {
            echo "Command failed: the reply carries no created contact\n";

            return ExitCode::ERROR;
        }

        echo json_encode([
            ContactsTestCommandConstants::FIELD_ID => $id,
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $replyBlockId,
            ContactsTestCommandConstants::FIELD_TYPE => $replyType,
            ContactsTestCommandConstants::FIELD_LABEL => $replyLabel,
            ContactsTestCommandConstants::FIELD_VALUE => $replyValue,
            ContactsTestCommandConstants::FIELD_POSITION => $replyPosition,
            ContactsTestCommandConstants::FIELD_VISIBLE => $replyVisible,
        ], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }

    /**
     * @param mixed $value Raw terminal argument or option value
     * @return bool True when the value is a strict base-10 positive integer string within PHP int range
     */
    private static function isPositiveIntString(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[1-9][0-9]*$/D', $value) === 1
            && filter_var($value, FILTER_VALIDATE_INT) !== false;
    }
}
