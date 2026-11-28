<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use Hilos\I18n\I18nTestCommandConstants;

/** Set a country's switch and default locale through the i18n library (test-only). */
final class I18nTestCountrySetCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    /** The operator's word for clearing the default locale, printed where a reply carries null. */
    private const string NONE = 'none';

    /** The operator's word for a switched-on country. */
    private const string ON = 'on';

    /** The operator's word for a switched-off country. */
    private const string OFF = 'off';

    /** Two lowercase letters and nothing after them: the only country code this command sends. */
    private const string COUNTRY_PATTERN = '/^[a-z]{2}$/D';

    /** A language and a country joined by a hyphen: the only locale code this command sends. */
    private const string LOCALE_PATTERN = '/^[a-z]{2}-[A-Z]{2}$/D';

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::I18N_TEST_COUNTRY_SET;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Set a country\'s switch and default locale (test-only)';
    }

    /** @return string Multi-line help text */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:i18n:country:set <code> <on|off> <defaultLocale|none>

Description:
  Set a country's switch and default locale through the live i18n library.
  The reply names what it found, so cleanup restores it.
  Refuses on a production-like environment.

Arguments:
  <code>                 Two lowercase Latin letters
  <on|off>               on switches the country on, off switches it off
  <defaultLocale|none>   Locale code, or none to clear the default

Usage:
  php cli.php test:i18n:country:set at on de-AT
  php cli.php test:i18n:country:set at off none
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional arguments: country code, on or off, locale code or none
     * @return int Exit code
     * @throws CommandException When the command name is not registered as test-only
     */
    protected function run(array $options, array $args): int
    {
        $code = $args[0] ?? null;
        $switch = $args[1] ?? null;
        $localeArgument = $args[2] ?? null;
        $localeAccepted = $localeArgument === self::NONE
            || (is_string($localeArgument) && preg_match(self::LOCALE_PATTERN, $localeArgument) === 1);
        if (
            count($args) !== 3
            || !is_string($code)
            || preg_match(self::COUNTRY_PATTERN, $code) !== 1
            || ($switch !== self::ON && $switch !== self::OFF)
            || !$localeAccepted
        ) {
            echo "Usage: test:i18n:country:set <code> <on|off> <defaultLocale|none>\n";

            return ExitCode::INVALID_ARGUMENT;
        }
        $enabled = $switch === self::ON;
        $defaultLocale = $localeArgument === self::NONE ? null : $localeArgument;

        try {
            $result = $this->sendCommand($this->getName(), [
                I18nTestCommandConstants::FIELD_CODE => $code,
                I18nTestCommandConstants::FIELD_ENABLED => $enabled,
                I18nTestCommandConstants::FIELD_DEFAULT_LOCALE => $defaultLocale,
            ]);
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
        $replyCode = $payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        $replyEnabled = $payload[I18nTestCommandConstants::FIELD_ENABLED] ?? null;
        $hasLocale = array_key_exists(I18nTestCommandConstants::FIELD_DEFAULT_LOCALE, $payload);
        $replyLocale = $hasLocale ? $payload[I18nTestCommandConstants::FIELD_DEFAULT_LOCALE] : false;
        $previous = $payload[I18nTestCommandConstants::FIELD_PREVIOUS] ?? null;
        if (
            !is_string($replyCode)
            || $replyCode !== $code
            || $replyEnabled !== $enabled
            || !$hasLocale
            || $replyLocale !== $defaultLocale
            || !$this->previousStateAccepted($previous)
        ) {
            echo "Command failed: the reply carries no country state\n";

            return ExitCode::ERROR;
        }

        $state = $replyEnabled ? self::ON : self::OFF;
        $localeText = is_string($replyLocale) ? $replyLocale : self::NONE;
        $wasEnabled = $previous[I18nTestCommandConstants::FIELD_ENABLED];
        $wasLocale = $previous[I18nTestCommandConstants::FIELD_DEFAULT_LOCALE];
        $wasState = $wasEnabled ? self::ON : self::OFF;
        $wasLocaleText = is_string($wasLocale) ? $wasLocale : self::NONE;
        echo "Country {$replyCode}: {$state}, default locale {$localeText} (was: {$wasState}, {$wasLocaleText})\n";

        return ExitCode::SUCCESS;
    }

    /**
     * @param mixed $previous Reply field the command found before the write
     * @return bool Whether previous carries an enabled flag and a locale code or null
     */
    private function previousStateAccepted(mixed $previous): bool
    {
        if (
            !is_array($previous)
            || count($previous) !== 2
            || !array_key_exists(I18nTestCommandConstants::FIELD_ENABLED, $previous)
            || !array_key_exists(I18nTestCommandConstants::FIELD_DEFAULT_LOCALE, $previous)
            || !is_bool($previous[I18nTestCommandConstants::FIELD_ENABLED])
        ) {
            return false;
        }
        $locale = $previous[I18nTestCommandConstants::FIELD_DEFAULT_LOCALE];

        return $locale === null || (is_string($locale) && preg_match(self::LOCALE_PATTERN, $locale) === 1);
    }
}
