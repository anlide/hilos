<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\ReceiptFreeSignalData;

/** A committed ORM write whose table and event can fire custom triggers. */
final class CustomTriggerFiredSignalData extends BaseDTO implements ReceiptFreeSignalData
{
    public const string INSERT = 'INSERT';
    public const string UPDATE = 'UPDATE';
    public const string DELETE = 'DELETE';

    private const string collectionKey = 'collectionKey';
    private const string idString = 'idString';
    private const string event = 'event';
    private const string receiptId = 'receiptId';
    private const string writerAgentId = 'writerAgentId';

    /**
     * @param string $collectionKey Key of the source object collection
     * @param string $idString Source row key in ORM form
     * @param self::INSERT|self::UPDATE|self::DELETE $event SQL event of the original write
     * @param int $receiptId Receipt under which the database recorded the change
     * @param ?string $writerAgentId Agent that made the write, when there was one
     */
    public function __construct(
        public readonly string $collectionKey,
        public readonly string $idString,
        public readonly string $event,
        public readonly int $receiptId,
        public readonly ?string $writerAgentId,
    ) {
    }

    /** @return array<string, mixed> Committed source write and its original receipt and writer */
    public function toArray(): array
    {
        return [
            self::collectionKey => $this->collectionKey,
            self::idString => $this->idString,
            self::event => $this->event,
            self::receiptId => $this->receiptId,
            self::writerAgentId => $this->writerAgentId,
        ];
    }

    /**
     * @param array<string, mixed> Serialized source write
     * @return static Restored notification of the committed write
     * @throws InvalidFormatException When a field is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        $event = self::requireString($data, self::event);
        if (!in_array($event, [self::INSERT, self::UPDATE, self::DELETE], true)) {
            throw new InvalidFormatException('Custom trigger event must be INSERT, UPDATE or DELETE');
        }

        return new static(
            self::requireString($data, self::collectionKey),
            self::requireString($data, self::idString),
            $event,
            self::requireInt($data, self::receiptId),
            self::optionalString($data, self::writerAgentId),
        );
    }
}
