<?php

declare(strict_types=1);

namespace Hilos\Files\Upload\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Socket master asking the uploads worker about one declaration. */
final class UploadOwnerCheckSignalData extends BaseDTO implements SignalDataInterface
{
    public const string attemptId = 'attemptId';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string clientUploadId = 'clientUploadId';
    public const string tmpIndex = 'tmpIndex';

    /**
     * @param string $attemptId Server correlation for this read
     * @param string $acceptKey Original socket
     * @param string $requestId Original init request
     * @param string $clientUploadId File id on that socket
     * @param string $tmpIndex Temporary file from the addressed success
     */
    public function __construct(
        public readonly string $attemptId,
        public readonly string $acceptKey,
        public readonly string $requestId,
        public readonly string $clientUploadId,
        public readonly string $tmpIndex,
    ) {
    }

    /** @return array<string, string> Internal signal fields */
    public function toArray(): array
    {
        return [
            self::attemptId => $this->attemptId,
            self::acceptKey => $this->acceptKey,
            self::requestId => $this->requestId,
            self::clientUploadId => $this->clientUploadId,
            self::tmpIndex => $this->tmpIndex,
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
            self::requireString($data, self::acceptKey),
            self::requireString($data, self::requestId),
            self::requireString($data, self::clientUploadId),
            self::requireString($data, self::tmpIndex),
        );
    }
}
