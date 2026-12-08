<?php

declare(strict_types=1);

namespace Hilos\Files\Upload\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionReplyDTO;

/** The owner's successful declaration, carried in the addressed signal's internal metadata. */
final class UploadInitReplyDTO extends ActionReplyDTO
{
    public const string uploadTmpIndex = 'uploadTmpIndex';

    /** @param string $tmpIndex Index of the temporary file opened by this request */
    public function __construct(public readonly string $tmpIndex)
    {
    }

    /** @return array{uploadTmpIndex: string} Server envelope metadata */
    public function toArray(): array
    {
        return [self::uploadTmpIndex => $this->tmpIndex];
    }

    /**
     * @param array<string, mixed> $data Internal declaration result
     * @return static Restored identity of the created file
     * @throws InvalidFormatException When the file index is missing or mistyped
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireString($data, self::uploadTmpIndex));
    }
}
