<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use InvalidArgumentException;
use stdClass;

/**
 * A master and the identity of the file that gives this instance its vote.
 */
final readonly class VoterPair
{
    public const string FIELD_NODE_ID = 'nodeId';
    public const string FIELD_FILE_ID = 'fileId';

    private const array FIELDS = [self::FIELD_NODE_ID, self::FIELD_FILE_ID];
    private const string FILE_ID_PATTERN = '/\A[0-9a-f]{32}\z/';

    /**
     * @param string $nodeId Configured master name
     * @param string $fileId Identity of the master's local voter set file
     * @throws InvalidArgumentException If either identity is invalid
     */
    public function __construct(
        public string $nodeId,
        public string $fileId,
    ) {
        if ($nodeId === '') {
            throw new InvalidArgumentException('A voter must have a node name');
        }

        self::validateFileId($fileId);
    }

    /**
     * @param string $fileId Identity to check
     * @throws InvalidArgumentException If the identity is not 32 lowercase hexadecimal characters
     */
    public static function validateFileId(string $fileId): void
    {
        if (preg_match(self::FILE_ID_PATTERN, $fileId) !== 1) {
            throw new InvalidArgumentException('A voter file ID must have 32 lowercase hexadecimal characters');
        }
    }

    /**
     * @param mixed $value A decoded JSON voter pair
     * @return self The validated pair
     * @throws InvalidArgumentException If the pair has an invalid shape or identity
     */
    public static function fromObject(mixed $value): self
    {
        if (!$value instanceof stdClass || count(get_object_vars($value)) !== count(self::FIELDS)) {
            throw new InvalidArgumentException('A voter pair must contain nodeId and fileId');
        }

        $nodeId = $value->{self::FIELD_NODE_ID} ?? null;
        $fileId = $value->{self::FIELD_FILE_ID} ?? null;
        if (!is_string($nodeId) || !is_string($fileId)) {
            throw new InvalidArgumentException('A voter pair must carry string node and file IDs');
        }

        return new self($nodeId, $fileId);
    }

    /**
     * @param mixed $value A wire voter pair decoded into an associative array
     * @return self The validated pair
     * @throws InvalidArgumentException When the wire pair has an invalid shape or identity
     */
    public static function fromArray(mixed $value): self
    {
        return self::fromObject(is_array($value) ? (object) $value : null);
    }

    /**
     * @return array{nodeId: string, fileId: string} The pair in its serialized shape
     */
    public function toArray(): array
    {
        return [
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_FILE_ID => $this->fileId,
        ];
    }
}
