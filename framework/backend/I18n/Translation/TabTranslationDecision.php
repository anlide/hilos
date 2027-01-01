<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\Core\Feature\HilosFeature;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\HilosSessionConnection;

/** The accepted decision seen while building an answer, including a decision without a language. */
final readonly class TabTranslationDecision
{
    /** Largest integer a browser can distinguish from both neighbors. */
    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /**
     * @param ?HilosSessionConnection $connection Original incarnation of the physical connection
     * @param ?int $generation Membership admitted when the answer started
     * @param ?int $revision Accepted decision in that generation, absent until confirmation
     * @param ?int $languageId Language accepted with the revision, including a deliberate null
     * @param ?int $variantLocaleId Text variant accepted with that language
     */
    private function __construct(
        private ?HilosSessionConnection $connection,
        public ?int $generation,
        public ?int $revision,
        public ?int $languageId,
        public ?int $variantLocaleId,
    ) {
    }

    /**
     * @param int $number Revision or opening number
     * @return bool Whether the number is positive and safe on the browser wire
     */
    public static function isSafeNumber(int $number): bool
    {
        return $number > 0 && $number <= self::MAX_SAFE_INTEGER;
    }

    /**
     * @param string $acceptKey Connection addressed by the answer
     * @return ?self Original row and its decision, or null outside I18N
     */
    public static function capture(string $acceptKey): ?self
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            return null;
        }
        $row = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);

        $revision = self::acceptedRevision($row);

        return new self(
            $row, $row?->membershipGeneration, $revision,
            $revision === null ? null : $row->languageId,
            $revision === null ? null : $row->translationVariantId,
        );
    }

    /**
     * @param string $acceptKey Connection addressed by the answer
     * @return bool Whether the same row, recipient and decision still apply
     */
    public function isCurrent(string $acceptKey): bool
    {
        $row = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);

        return $this->connection === $row && $this->generation === $row?->membershipGeneration
            && $this->revision === self::acceptedRevision($row);
    }

    /**
     * @param string $acceptKey Connection whose answer is being assembled
     * @return bool Whether a new decision was accepted for the same recipient during assembly
     */
    public function hasNewerDecision(string $acceptKey): bool
    {
        $row = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);

        return $row !== null && $row === $this->connection && $row->membershipGeneration === $this->generation
            && self::acceptedRevision($row) > $this->revision;
    }

    /**
     * @param ?HilosSessionConnection $row Current connection state
     * @return ?int Revision usable for the current membership
     */
    private static function acceptedRevision(?HilosSessionConnection $row): ?int
    {
        if ($row === null || $row->translationGeneration !== $row->membershipGeneration) {
            return null;
        }

        $revision = $row->translationRevision;

        return $revision !== null && self::isSafeNumber($revision) ? $revision : null;
    }
}
