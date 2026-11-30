<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * Request that ages change-log receipts, plus the keys of the agent's ok reply.
 *
 * The reply keys are read by the CLI and filled by the agent. They are not part of
 * {@see self::toArray()}: a request carries only the receipts, how far back, and split.
 */
final class ChangeLogAgeCommandData extends BaseDTO implements SignalDataInterface
{
    public const string receiptIds = 'receiptIds';

    public const string monthsAgo = 'monthsAgo';

    public const string split = 'split';

    /** @var string Ok-reply key: month the receipts were aged into, YYYY-MM */
    public const string month = 'month';

    /** @var string Ok-reply key: month the receipts' entries were aged into, YYYY-MM */
    public const string changesMonth = 'changesMonth';

    /** @var string Ok-reply key: one row per aged receipt */
    public const string receipts = 'receipts';

    /** @var string Ok-reply receipt key: receipt id */
    public const string id = 'id';

    /** @var string Ok-reply receipt key: createdAt in epoch milliseconds */
    public const string createdAt = 'createdAt';

    /** @var string Ok-reply receipt key: how many entries moved */
    public const string entries = 'entries';

    /** @var list<int> Receipt ids in call order, nonempty and unique */
    public readonly array $receiptIds;

    public readonly int $monthsAgo;

    public readonly bool $split;

    /**
     * @param array<mixed> $receiptIds Receipt ids in call order
     * @param int $monthsAgo Whole months to move back
     * @param bool $split Split flag from the command line
     * @throws InvalidFormatException When the list is empty, an id is not a positive integer, an id repeats, or monthsAgo is below 1
     */
    public function __construct(array $receiptIds, int $monthsAgo, bool $split)
    {
        if ($receiptIds === []) {
            throw new InvalidFormatException('Change log age needs at least one receipt id');
        }
        if ($monthsAgo < 1) {
            throw new InvalidFormatException('Change log age monthsAgo must be at least 1');
        }

        $ids = [];
        $seen = [];
        foreach ($receiptIds as $receiptId) {
            if (!is_int($receiptId) || $receiptId < 1) {
                throw new InvalidFormatException('Change log age receipt id must be a positive integer');
            }
            if (array_key_exists($receiptId, $seen)) {
                throw new InvalidFormatException('Change log age receipt ids must not repeat');
            }
            $seen[$receiptId] = true;
            $ids[] = $receiptId;
        }

        $this->receiptIds = $ids;
        $this->monthsAgo = $monthsAgo;
        $this->split = $split;
    }

    /** @return array{receiptIds: list<int>, monthsAgo: int, split: bool} Command payload */
    public function toArray(): array
    {
        return [
            self::receiptIds => $this->receiptIds,
            self::monthsAgo => $this->monthsAgo,
            self::split => $this->split,
        ];
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Strictly parsed request
     * @throws InvalidFormatException When a field is absent or mistyped, or the receipt list is empty, non-positive, or repeating
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireArray($data, self::receiptIds),
            self::requireInt($data, self::monthsAgo),
            self::requireBool($data, self::split),
        );
    }
}
