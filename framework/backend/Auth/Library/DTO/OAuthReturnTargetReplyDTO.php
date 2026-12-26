<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\DTO;

use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionReplyDTO;

/** Verified return target and remaining lifetime of a signed OAuth attempt. */
final class OAuthReturnTargetReplyDTO extends ActionReplyDTO
{
    private const int FIELD_COUNT = 5;

    /**
     * @param string $mode Signed attempt mode, login or link
     * @param string $provider Signed provider key
     * @param ?string $openerOrigin Signed origin of the tab that began login, or null for a link
     * @param bool $sameSession Whether the calling session began this attempt
     * @param int $validForMs Remaining lifetime in milliseconds
     */
    public function __construct(
        public readonly string $mode,
        public readonly string $provider,
        public readonly ?string $openerOrigin,
        public readonly bool $sameSession,
        public readonly int $validForMs,
    ) {
    }

    /** @return array{mode: string, provider: string, openerOrigin: ?string, sameSession: bool, validForMs: int} Reply payload */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode,
            'provider' => $this->provider,
            'openerOrigin' => $this->openerOrigin,
            'sameSession' => $this->sameSession,
            'validForMs' => $this->validForMs,
        ];
    }

    /**
     * @param array<string, mixed> $data Reply payload
     * @return static Restored reply
     * @throws InvalidFormatException When the payload differs from the declared fields, types or modes
     */
    public static function fromArray(array $data): static
    {
        $mode = self::requireString($data, 'mode');
        if (count($data) !== self::FIELD_COUNT
            || !in_array($mode, [OAuthStateSigner::MODE_LOGIN, OAuthStateSigner::MODE_LINK], true)
        ) {
            throw new InvalidFormatException('Invalid OAuth return target reply');
        }

        return new static(
            mode: $mode,
            provider: self::requireString($data, 'provider'),
            openerOrigin: self::requireNullableString($data, 'openerOrigin'),
            sameSession: self::requireBool($data, 'sameSession'),
            validForMs: self::requireInt($data, 'validForMs'),
        );
    }
}
