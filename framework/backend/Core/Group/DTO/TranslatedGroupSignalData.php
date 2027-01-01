<?php

declare(strict_types=1);

namespace Hilos\Core\Group\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * Internal content of one group update written in every reader's language.
 * The browser is never sent this form, only the content of its own edition.
 */
final class TranslatedGroupSignalData extends BaseDTO implements SignalDataInterface
{
    public const string editions = 'editions';

    /** @param list<TranslatedGroupEdition> $editions Distinct contents, each with its readers */
    public function __construct(public readonly array $editions)
    {
    }

    /** @return array<string, mixed> Editions with their typed contents */
    public function toArray(): array
    {
        return [
            self::editions => array_map(static fn (TranslatedGroupEdition $edition): array => $edition->toArray(), $this->editions),
        ];
    }

    /**
     * @param array<string, mixed> $data Internal payload
     * @return static Restored editions
     * @throws InvalidFormatException When the list or an edition is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        $editions = [];
        foreach (self::requireArray($data, self::editions) as $edition) {
            if (!is_array($edition)) {
                throw new InvalidFormatException('Translated group update carries an edition that is not an object');
            }
            $editions[] = TranslatedGroupEdition::fromArray($edition);
        }

        return new static($editions);
    }
}
