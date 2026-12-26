<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsActionContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsActionContextTest extends TestCase
{
    private const int CONFIRMED_AT = 1767225600123;

    /** @return iterable<string, array{?int, ?int, array<string, int>}> Confirmed identities and their exact metadata */
    public static function confirmedIdentities(): iterable
    {
        yield 'guest' => [null, null, [AnalyticsActionContext::META_TS => self::CONFIRMED_AT]];
        yield 'person without a session' => [17, null, [
            AnalyticsActionContext::META_TS => self::CONFIRMED_AT,
            AnalyticsActionContext::META_USER_ID => 17,
        ]];
        yield 'person with a session' => [17, 29, [
            AnalyticsActionContext::META_TS => self::CONFIRMED_AT,
            AnalyticsActionContext::META_USER_ID => 17,
            AnalyticsActionContext::META_SESSION_ID => 29,
        ]];
        yield 'guest with a session' => [null, 29, [
            AnalyticsActionContext::META_TS => self::CONFIRMED_AT,
            AnalyticsActionContext::META_SESSION_ID => 29,
        ]];
    }

    /** @return iterable<string, array{array<string, mixed>}> Metadata without valid confirmation */
    public static function invalidContexts(): iterable
    {
        yield 'no timestamp' => [[AnalyticsActionContext::META_USER_ID => 17]];

        $valid = new AnalyticsActionContext(17, 29, self::CONFIRMED_AT)->toMeta();
        foreach (array_keys($valid) as $key) {
            foreach ([null, '12', 12.0, true, [], 0, -1] as $value) {
                yield $key . ' ' . var_export($value, true) => [[$key => $value] + $valid];
            }
        }
    }

    /**
     * @param ?int $userId Confirmed person
     * @param ?int $sessionId Confirmed session
     * @param array<string, int> $meta Exact keys emitted for the identity
     */
    #[DataProvider('confirmedIdentities')]
    public function testTheContextRoundTripsOnlyItsOwnFields(?int $userId, ?int $sessionId, array $meta): void
    {
        $context = new AnalyticsActionContext($userId, $sessionId, self::CONFIRMED_AT);

        self::assertSame($meta, $context->toMeta());
        $restored = AnalyticsActionContext::fromMeta($meta + ['otherField' => 'kept by the envelope']);
        self::assertEquals($context, $restored);
        self::assertSame($meta, $restored->toMeta());
    }

    /** @param array<string, mixed> $meta Metadata with an invalid or missing value */
    #[DataProvider('invalidContexts')]
    public function testMissingOrInvalidValuesLeaveTheContextUnknown(array $meta): void
    {
        self::assertNull(AnalyticsActionContext::fromMeta($meta));
    }
}
