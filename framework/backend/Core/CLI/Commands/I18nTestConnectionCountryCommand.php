<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use Hilos\I18n\I18nTestCommandConstants;

/** Set the country new connections are read as, through the sessions library (test-only). */
final class I18nTestConnectionCountryCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    /** The operator's word for clearing the substitute, printed where a reply carries null. */
    private const string NONE = 'none';

    /** Two uppercase letters and nothing after them: the only country this command sends. */
    private const string COUNTRY_PATTERN = '/^[A-Z]{2}$/D';

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::I18N_TEST_CONNECTION_COUNTRY;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Set the country new connections are read as (test-only)';
    }

    /** @return string Multi-line help text */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:i18n:connection-country <country>

Description:
  Set the country every new connection is read as. While set, the IP-to-country
  file is not read. none removes the substitute.
  Refuses on a production-like environment.

Arguments:
  <country>  Two uppercase Latin letters, or none to remove the substitute

Usage:
  php cli.php test:i18n:connection-country AT
  php cli.php test:i18n:connection-country none
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional arguments: one country, or none
     * @return int Exit code
     * @throws CommandException When the command name is not registered as test-only
     */
    protected function run(array $options, array $args): int
    {
        $argument = $args[0] ?? null;
        if (
            !is_string($argument)
            || count($args) !== 1
            || ($argument !== self::NONE && preg_match(self::COUNTRY_PATTERN, $argument) !== 1)
        ) {
            echo "Usage: test:i18n:connection-country <country>\n";

            return ExitCode::INVALID_ARGUMENT;
        }
        $sent = $argument === self::NONE ? null : $argument;

        try {
            $result = $this->sendCommand($this->getName(), [I18nTestCommandConstants::FIELD_COUNTRY => $sent]);
        } catch (EnvException $e) {
            echo "Error: {$e->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, $this->getName());
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        $payload = $result->reply->payload;
        $hasCountry = array_key_exists(I18nTestCommandConstants::FIELD_COUNTRY, $payload);
        $hasPrevious = array_key_exists(I18nTestCommandConstants::FIELD_PREVIOUS, $payload);
        $replyCountry = $hasCountry ? $payload[I18nTestCommandConstants::FIELD_COUNTRY] : false;
        $replyPrevious = $hasPrevious ? $payload[I18nTestCommandConstants::FIELD_PREVIOUS] : false;
        $previousKnown = $replyPrevious === null
            || (is_string($replyPrevious) && preg_match(self::COUNTRY_PATTERN, $replyPrevious) === 1);
        if (!$hasCountry || !$hasPrevious || $replyCountry !== $sent || !$previousKnown) {
            echo "Command failed: the reply carries no connection country\n";

            return ExitCode::ERROR;
        }

        $countryText = is_string($replyCountry) ? $replyCountry : self::NONE;
        $previousText = is_string($replyPrevious) ? $replyPrevious : self::NONE;
        echo "Connection country {$countryText} (was {$previousText})\n";

        return ExitCode::SUCCESS;
    }
}
