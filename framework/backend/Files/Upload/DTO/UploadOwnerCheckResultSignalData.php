<?php

declare(strict_types=1);

namespace Hilos\Files\Upload\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** The uploads worker’s answer to one addressed read. */
final class UploadOwnerCheckResultSignalData extends BaseDTO implements SignalDataInterface
{
    public const string attemptId = 'attemptId';
    public const string accepting = 'accepting';

    /**
     * @param string $attemptId Server correlation from the check
     * @param bool $accepting Whether the exact declaration still receives bytes
     */
    public function __construct(
        public readonly string $attemptId,
        public readonly bool $accepting,
    ) {
    }

    /** @return array<string, string|bool> Internal signal fields */
    public function toArray(): array
    {
        return [
            self::attemptId => $this->attemptId,
            self::accepting => $this->accepting,
        ];
    }

    /**
     * @param array<string, mixed> $data Internal signal fields
     * @return static The addressed payload
     * @throws InvalidFormatException When a required field is missing or mistyped
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, self::attemptId),
            self::requireBool($data, self::accepting),
        );
    }
}
