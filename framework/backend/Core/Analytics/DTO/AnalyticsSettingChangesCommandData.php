<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Database\Settings\SettingsCatalogConstants;

/** Typed command request to count the loaded changes of one test setting. */
final class AnalyticsSettingChangesCommandData extends BaseDTO implements SignalDataInterface
{
    /** Keys written by {@see CliCommands::SETTINGS_TEST_WRITE}. */
    private const array TEST_WRITE_KEYS = [
        SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING,
        SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER,
        SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN,
    ];

    private const int FIELD_COUNT = 1;

    private const string INVALID_PAYLOAD = 'Invalid setting changes probe payload';

    /**
     * @param string $settingKey Exact catalog key of a setting the test writer accepts
     * @throws InvalidFormatException When the key is outside the test settings
     */
    public function __construct(public readonly string $settingKey)
    {
        if (!in_array($settingKey, self::TEST_WRITE_KEYS, true)) {
            throw new InvalidFormatException(self::INVALID_PAYLOAD);
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Validated probe with the setting key intact
     * @throws InvalidFormatException When the payload has the wrong fields, type or value
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== self::FIELD_COUNT) {
            throw new InvalidFormatException(self::INVALID_PAYLOAD);
        }

        try {
            $settingKey = self::requireString($data, CommandConstants::FIELD_SETTING_KEY);
        } catch (InvalidFormatException) {
            throw new InvalidFormatException(self::INVALID_PAYLOAD);
        }

        return new static($settingKey);
    }

    /** @return array<string, string> Command payload containing the setting key */
    public function toArray(): array
    {
        return [CommandConstants::FIELD_SETTING_KEY => $this->settingKey];
    }
}
