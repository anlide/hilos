<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Reads the return target of a signed OAuth attempt. */
final class OAuthReturnTargetActionDTO extends ActionPayloadDTO
{
    public const array SECRET_FIELDS = [];

    private const int FIELD_COUNT = 2;

    /**
     * @param string $state Signed state returned by the provider
     * @param string $callbackOrigin Canonical origin of the callback page
     */
    public function __construct(
        public readonly string $state,
        public readonly string $callbackOrigin,
    ) {
    }

    /** @return string Action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET;
    }

    /**
     * @param array<string, mixed> $data Request payload
     * @return static Restored request
     * @throws InvalidFormatException When the payload differs from the declared fields or types
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== self::FIELD_COUNT) {
            throw new InvalidFormatException('OAuth return target requires state and callbackOrigin');
        }

        return new static(
            state: self::requireString($data, 'state'),
            callbackOrigin: self::requireString($data, 'callbackOrigin'),
        );
    }

    /** @return array{state: string, callbackOrigin: string} Request payload */
    public function toArray(): array
    {
        return ['state' => $this->state, 'callbackOrigin' => $this->callbackOrigin];
    }
}
