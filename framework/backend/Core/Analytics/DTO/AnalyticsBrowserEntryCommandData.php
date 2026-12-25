<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use stdClass;

/** Test-only probe for stored browser entries with a given source. */
final class AnalyticsBrowserEntryCommandData extends BaseDTO implements SignalDataInterface
{
    public const int MAX_ENTRY_KEYS = 16;

    private const int REQUIRED_FIELD_COUNT = 7;

    /**
     * @param list<string> $entryKeys Arrival keys to look up, with repeats allowed
     * @param ?string $referrerDomain Expected stored referring domain
     * @param ?string $utmSource Expected stored campaign source
     * @param ?string $utmMedium Expected stored campaign medium
     * @param ?string $utmCampaign Expected stored campaign name
     * @param ?string $utmTerm Expected stored campaign term
     * @param ?string $utmContent Expected stored campaign content
     * @throws InvalidFormatException When the key list or a source field is invalid
     */
    public function __construct(
        public readonly array $entryKeys,
        public readonly ?string $referrerDomain,
        public readonly ?string $utmSource,
        public readonly ?string $utmMedium,
        public readonly ?string $utmCampaign,
        public readonly ?string $utmTerm,
        public readonly ?string $utmContent,
    ) {
        if ($entryKeys === [] || count($entryKeys) > self::MAX_ENTRY_KEYS || !array_is_list($entryKeys)) {
            throw new InvalidFormatException('Invalid analytics browser entry key list');
        }

        foreach ($entryKeys as $entryKey) {
            if (!is_string($entryKey) || AnalyticsBrowserEntry::fromJournal(
                $entryKey,
                $referrerDomain,
                $utmSource,
                $utmMedium,
                $utmCampaign,
                $utmTerm,
                $utmContent,
            ) === null) {
                throw new InvalidFormatException('Invalid analytics browser entry probe');
            }
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Probe with validated keys and canonical source fields
     * @throws InvalidFormatException When the payload has unexpected fields or carries invalid types or values
     */
    public static function fromArray(array $data): static
    {
        if (count($data) !== self::REQUIRED_FIELD_COUNT) {
            throw new InvalidFormatException('Invalid analytics browser entry probe fields');
        }

        return new static(
            self::requireArray($data, AnalyticsCommandConstants::FIELD_ENTRY_KEYS),
            self::requireNullableString($data, SignalPayloadConstants::FIELD_REFERRER_DOMAIN),
            self::requireNullableString($data, SignalPayloadConstants::FIELD_UTM_SOURCE),
            self::requireNullableString($data, SignalPayloadConstants::FIELD_UTM_MEDIUM),
            self::requireNullableString($data, SignalPayloadConstants::FIELD_UTM_CAMPAIGN),
            self::requireNullableString($data, SignalPayloadConstants::FIELD_UTM_TERM),
            self::requireNullableString($data, SignalPayloadConstants::FIELD_UTM_CONTENT),
        );
    }

    /**
     * @param string $json CLI probe encoded as JSON
     * @return static Probe restored from the JSON object
     * @throws InvalidFormatException When the JSON object or its fields are invalid
     */
    public static function fromJson(string $json): static
    {
        // Keep nested JSON objects distinct from lists, including objects with numeric keys.
        $data = json_decode($json);
        if (!($data instanceof stdClass)) {
            throw new InvalidFormatException('Invalid analytics browser entry probe JSON');
        }

        return static::fromArray(get_object_vars($data));
    }

    /** @return array<string, mixed> Command payload with explicit null source fields */
    public function toArray(): array
    {
        return [
            AnalyticsCommandConstants::FIELD_ENTRY_KEYS => $this->entryKeys,
            SignalPayloadConstants::FIELD_REFERRER_DOMAIN => $this->referrerDomain,
            SignalPayloadConstants::FIELD_UTM_SOURCE => $this->utmSource,
            SignalPayloadConstants::FIELD_UTM_MEDIUM => $this->utmMedium,
            SignalPayloadConstants::FIELD_UTM_CAMPAIGN => $this->utmCampaign,
            SignalPayloadConstants::FIELD_UTM_TERM => $this->utmTerm,
            SignalPayloadConstants::FIELD_UTM_CONTENT => $this->utmContent,
        ];
    }
}
