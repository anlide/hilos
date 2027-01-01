<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\BaseDTO;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use stdClass;

/** One expected action occurrence on the connection addressed by an arrival key. */
final class AnalyticsVisitExpectedAction extends BaseDTO
{
    public const int MAX_ACTION_NAME_CHARS = 100;
    public const int MAX_OCCURRENCE = 500;

    private const int REQUIRED_FIELD_COUNT = 3;
    private const string INVALID_PROBE = 'Invalid analytics visit probe';

    /**
     * @param string $entryKey Browser arrival key encoded as 32 lowercase hex characters
     * @param string $actionName Exact stored action name, 1 to 100 characters and not whitespace-only
     * @param int $occurrence One-based repetition number on that connection, 1 to 500
     * @throws InvalidFormatException When any field violates the expected action format or bounds
     */
    public function __construct(
        public readonly string $entryKey,
        public readonly string $actionName,
        public readonly int $occurrence,
    ) {
        if (!AnalyticsBrowserEntry::isValidEntryKey($entryKey)
            || !mb_check_encoding($actionName, 'UTF-8')
            || trim($actionName) === ''
            || preg_match('/\A\s*\z/u', $actionName) !== 0
            || mb_strlen($actionName, 'UTF-8') > self::MAX_ACTION_NAME_CHARS
            || $occurrence < 1
            || $occurrence > self::MAX_OCCURRENCE
        ) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }
    }

    /**
     * @param array<string, mixed> $data Serialized expected action payload
     * @return static Validated expected action
     * @throws InvalidFormatException When required fields are missing, unexpected, mistyped or out of bounds
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== self::REQUIRED_FIELD_COUNT) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        try {
            $entryKey = self::requireString($data, SignalPayloadConstants::FIELD_ENTRY_KEY);
            $actionName = self::requireString($data, AnalyticsCommandConstants::FIELD_ACTION_NAME);
            $occurrence = self::requireInt($data, AnalyticsCommandConstants::FIELD_OCCURRENCE);
        } catch (InvalidFormatException) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        return new static($entryKey, $actionName, $occurrence);
    }

    /**
     * @param string $json JSON-encoded expected action object
     * @return static Validated expected action restored from the JSON object
     * @throws InvalidFormatException When the JSON is not an object or any field is invalid
     */
    public static function fromJson(string $json): static
    {
        $decoded = json_decode($json);
        if (!($decoded instanceof stdClass)) {
            throw new InvalidFormatException(self::INVALID_PROBE);
        }

        return static::fromArray(get_object_vars($decoded));
    }

    /** @return array<string, int|string> Exact expected action payload */
    public function toArray(): array
    {
        return [
            SignalPayloadConstants::FIELD_ENTRY_KEY => $this->entryKey,
            AnalyticsCommandConstants::FIELD_ACTION_NAME => $this->actionName,
            AnalyticsCommandConstants::FIELD_OCCURRENCE => $this->occurrence,
        ];
    }
}
