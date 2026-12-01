<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use SensitiveParameter;

/**
 * Carries a service key code and its new write-only value.
 */
final class HilosIntegrationsServiceKeySetActionDTO extends ActionPayloadDTO
{
    public const string code = 'code';
    public const string value = 'value';

    public const array SECRET_FIELDS = [self::value];

    /**
     * @param string $code Service key code
     * @param string $value New value, as sent
     */
    public function __construct(
        public readonly string $code,
        #[SensitiveParameter] public readonly string $value,
    ) {
    }

    /**
     * @return string Action name constant
     */
    public function getAction(): string
    {
        return HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_SET;
    }

    /**
     * @param array<string, mixed> $data Raw payload, optionally wrapped in FIELD_DATA
     * @return static Parsed set action
     * @throws InvalidFormatException When the code or value is absent or not a string
     */
    public static function fromArray(#[SensitiveParameter] array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            $inner = [];
        }

        return new static(
            code: self::requireString($inner, self::code),
            value: self::requireString($inner, self::value),
        );
    }

    /**
     * @return array{code: string} Service key code safe to serialize
     */
    public function toArray(): array
    {
        return [self::code => $this->code];
    }
}
