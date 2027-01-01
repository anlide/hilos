<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\GroupNameMatch;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Groups\AbstractHilosStringsGroup;
use Hilos\I18n\Translation\TabTranslationDecision;

/** One socket's accepted join and the exact decision whose texts the library should read. */
final class StringsRefreshSignalData extends BaseDTO implements SignalDataInterface
{
    public const string acceptKey = 'acceptKey';
    public const string group = 'group';
    public const string membershipGeneration = 'membershipGeneration';
    public const string groupOperationId = 'groupOperationId';
    public const string translationRevision = 'translationRevision';
    public const string languageId = 'languageId';
    public const string variantLocaleId = 'variantLocaleId';

    private const string PREFIX = AbstractHilosStringsGroup::GROUP . GroupNameMatch::PARAM_SEPARATOR;

    /**
     * @param string $acceptKey Original socket
     * @param string $group Full accepted name
     * @param int $membershipGeneration Identity generation of the join
     * @param string $groupOperationId Order that created the membership
     * @param int $translationRevision Decision accepted for this generation
     * @param ?int $languageId Language to read, or null for an empty answer
     * @param ?int $variantLocaleId Regional text variant, or null for base texts
     * @throws InvalidFormatException When the address or decision is incomplete or inconsistent
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly string $group,
        public readonly int $membershipGeneration,
        public readonly string $groupOperationId,
        public readonly int $translationRevision,
        public readonly ?int $languageId,
        public readonly ?int $variantLocaleId,
    ) {
        if ($acceptKey === '' || !self::isStringsGroup($group) || $membershipGeneration < 0 || $groupOperationId === '') {
            throw new InvalidFormatException('A strings refresh requires an accepted group address');
        }
        if (!TabTranslationDecision::isSafeNumber($translationRevision) || ($languageId === null && $variantLocaleId !== null)) {
            throw new InvalidFormatException('A strings refresh requires a consistent translation decision');
        }
    }

    /**
     * @param string $group Full membership name
     * @return bool Whether the name carries a nonempty strings key
     */
    public static function isStringsGroup(string $group): bool
    {
        return str_starts_with($group, self::PREFIX) && $group !== self::PREFIX;
    }

    /** @return string Entire case-sensitive catalog key, including any further separators */
    public function catalogKey(): string
    {
        return substr($this->group, strlen(self::PREFIX));
    }

    /** @return array<string, int|string|null> Address and decision, including both nullable fields */
    public function toArray(): array
    {
        return [
            self::acceptKey => $this->acceptKey,
            self::group => $this->group,
            self::membershipGeneration => $this->membershipGeneration,
            self::groupOperationId => $this->groupOperationId,
            self::translationRevision => $this->translationRevision,
            self::languageId => $this->languageId,
            self::variantLocaleId => $this->variantLocaleId,
        ];
    }

    /**
     * @param array<string, mixed> $data Internal payload
     * @return static Request as sent by the socket master
     * @throws InvalidFormatException When a field is missing, mistyped or inconsistent with the others
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, self::acceptKey),
            self::requireString($data, self::group),
            self::requireInt($data, self::membershipGeneration),
            self::requireString($data, self::groupOperationId),
            self::requireInt($data, self::translationRevision),
            self::requireNullableInt($data, self::languageId),
            self::requireNullableInt($data, self::variantLocaleId),
        );
    }
}
