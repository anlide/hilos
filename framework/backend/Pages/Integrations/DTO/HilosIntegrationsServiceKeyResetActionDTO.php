<?php

declare(strict_types=1);

namespace Hilos\Pages\Integrations\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Integrations\ServiceKey\ServiceKeySource;

/** Confirms removal of a service key's local override and its expected effect. */
final class HilosIntegrationsServiceKeyResetActionDTO extends ActionPayloadDTO
{
    public const string code = 'code';
    public const string expectedAfterSource = 'expectedAfterSource';
    public const string warningShown = 'warningShown';

    public const array SECRET_FIELDS = [];

    /**
     * @param string $code Service key code
     * @param ServiceKeySource $expectedAfterSource Default source shown at confirmation
     * @param bool $warningShown Whether confirmation showed a consequence of the reset
     * @throws InvalidFormatException When the expected default source is a local override
     */
    public function __construct(
        public readonly string $code,
        public readonly ServiceKeySource $expectedAfterSource,
        public readonly bool $warningShown,
    ) {
        if ($expectedAfterSource === ServiceKeySource::HERE) {
            throw new InvalidFormatException('The reset result must be an environment value or no value.');
        }
    }

    /** @return string Action name constant */
    public function getAction(): string
    {
        return HilosSignalConstants::INTEGRATIONS_SERVICE_KEY_RESET;
    }

    /**
     * @param array<string, mixed> $data Raw payload, optionally wrapped in FIELD_DATA
     * @return static Parsed reset confirmation
     * @throws InvalidFormatException When a required field is missing or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = $data[SignalPayloadConstants::FIELD_DATA] ?? $data;
        if (!is_array($inner)) {
            $inner = [];
        }
        $expectedSource = ServiceKeySource::tryFrom(self::requireString($inner, self::expectedAfterSource));
        if ($expectedSource === null) {
            throw new InvalidFormatException('Invalid service key default source.');
        }

        return new static(
            code: self::requireString($inner, self::code),
            expectedAfterSource: $expectedSource,
            warningShown: self::requireBool($inner, self::warningShown),
        );
    }

    /** @return array{code: string, expectedAfterSource: string, warningShown: bool} Reset confirmation */
    public function toArray(): array
    {
        return [
            self::code => $this->code,
            self::expectedAfterSource => $this->expectedAfterSource->value,
            self::warningShown => $this->warningShown,
        ];
    }
}
