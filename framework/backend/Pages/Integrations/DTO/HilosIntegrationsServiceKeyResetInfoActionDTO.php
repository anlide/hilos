<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Requests the effect of removing a service key's local override. */
final class HilosIntegrationsServiceKeyResetInfoActionDTO extends ActionPayloadDTO
{
    public const string code = 'code';

    public const array SECRET_FIELDS = [];

    /** @param string $code Service key code */
    public function __construct(public readonly string $code)
    {
    }

    /** @return string Action name constant */
    public function getAction(): string
    {
        return HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET_INFO;
    }

    /**
     * @param array<string, mixed> $data Raw payload, optionally wrapped in FIELD_DATA
     * @return static Parsed reset preview request
     * @throws InvalidFormatException When the code is absent or not a string
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            $inner = [];
        }

        return new static(self::requireString($inner, self::code));
    }

    /** @return array{code: string} Service key code */
    public function toArray(): array
    {
        return [self::code => $this->code];
    }
}
