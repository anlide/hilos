<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\Catalog\IntegerFormRules;

/** Cardinal forms for the tag of a complete translation. */
final class IntegerForms
{
    /** @var int Largest count magnitude in the shared safe integer range */
    private const int MAX_COUNT_MAGNITUDE = 9_007_199_254_740_991;

    /** @var string Canonical language tag with an optional region */
    private const string TAG_PATTERN = '/\A(?<language>[a-z]{2,3})(?:-[A-Z]{2})?\z/';

    /** @var string CLDR tag used when neither the full tag nor the base language has a rule */
    private const string FALLBACK_TAG = 'und';

    /**
     * @param string $tag Canonical tag of the complete translation
     * @return list<IntegerForm> Reachable integer forms in CLDR order
     * @throws InvalidArgumentException When the tag is not canonical
     */
    public static function forms(string $tag): array
    {
        return array_map(IntegerForm::from(...), IntegerFormRules::categories(self::resolveGroup($tag)));
    }

    /**
     * @param string $tag Canonical tag of the complete translation
     * @param int $count Signed count with magnitude at most 2^53 - 1
     * @return IntegerForm Cardinal form for the magnitude of the count
     * @throws InvalidArgumentException When the tag is not canonical or the count is outside the supported range
     */
    public static function select(string $tag, int $count): IntegerForm
    {
        if ($count < -self::MAX_COUNT_MAGNITUDE || $count > self::MAX_COUNT_MAGNITUDE) {
            throw new InvalidArgumentException('Count is outside the supported integer form range.');
        }

        return IntegerForm::from(IntegerFormRules::select(self::resolveGroup($tag), $count));
    }

    /**
     * @param string $tag Canonical tag of the complete translation
     * @return int Group for the exact tag, base language or CLDR fallback
     * @throws InvalidArgumentException When the tag is not canonical
     */
    private static function resolveGroup(string $tag): int
    {
        if (preg_match(self::TAG_PATTERN, $tag, $matches) !== 1) {
            throw new InvalidArgumentException('Expected a canonical language tag for integer forms.');
        }

        return IntegerFormRules::groupForTag($tag)
            ?? IntegerFormRules::groupForTag($matches['language'])
            ?? IntegerFormRules::groupForTag(self::FALLBACK_TAG);
    }
}
