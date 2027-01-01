<?php

declare(strict_types=1);

namespace Hilos\Core\Group\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataEnvelope;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\Translation\TranslationPair;

/** One content of a translated group update and every reader it is written for. */
final class TranslatedGroupEdition extends BaseDTO
{
    public const string readers = 'readers';

    /**
     * @param list<TranslationPair> $readers Language pairs that read this same content
     * @param SignalDataInterface $data Content as the browser receives it
     * @throws InvalidFormatException When the edition has no readers
     */
    public function __construct(
        public readonly array $readers,
        public readonly SignalDataInterface $data,
    ) {
        if ($readers === []) {
            throw new InvalidFormatException('A translated group edition requires at least one reader');
        }
    }

    /** @return array<string, mixed> Readers beside the `{data, dataType}` envelope of the content */
    public function toArray(): array
    {
        return [
            self::readers => array_map(static fn (TranslationPair $reader): array => $reader->toArray(), $this->readers),
        ] + SignalDataEnvelope::encode($this->data);
    }

    /**
     * Refuses content the envelope could not restore as its own type: a browser must not get it untyped.
     *
     * @param array<string, mixed> $data Internal payload
     * @return static Restored edition
     * @throws InvalidFormatException When a field is missing or malformed, or the content is not of its declared type
     */
    public static function fromArray(array $data): static
    {
        $readers = [];
        foreach (self::requireArray($data, self::readers) as $reader) {
            if (!is_array($reader)) {
                throw new InvalidFormatException('Translated group edition carries a reader that is not an object');
            }
            $readers[] = TranslationPair::fromArray($reader);
        }

        $dataType = self::requireString($data, SignalPayloadConstants::FIELD_DATA_TYPE);
        $content = SignalDataEnvelope::decode(self::requireArray($data, SignalPayloadConstants::FIELD_DATA), $dataType);
        if ($content::class !== $dataType) {
            throw new InvalidFormatException('Translated group edition content does not restore as ' . $dataType);
        }

        return new static($readers, $content);
    }
}
