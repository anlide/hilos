<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Auth\SecondFactor\SecondFactorNotificationType;
use Hilos\Auth\SecondFactor\SecondFactorResetNotifier;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Notification\HilosNotifier;
use Hilos\Notification\NotificationDraft;
use PHPUnit\Framework\TestCase;

/**
 * The first removal notice and its reminders link to the current primary installation origin.
 */
final class SecondFactorResetNotifierTest extends TestCase
{
    /** Token both notices are asked with. */
    private const string TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** Person both notices are addressed to. */
    private const int USER_ID = 7;

    /** Moment both notices name (epoch milliseconds). */
    private const int EFFECTIVE_AT_MS = 1_800_000_000_000;

    /** Moment between two seconds (epoch milliseconds of 2026-01-15 12:34:56.456 UTC). */
    private const int FRACTIONAL_EFFECTIVE_AT_MS = 1_768_480_496_456;

    /** @var ?HilosNotifier Notifier the suite had, put back so this file does not decide the next one */
    private ?HilosNotifier $previousNotify = null;

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousNotify = Hilos::$notify;
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://primary.example.test:8443,https://secondary.example.test:443');
        putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . '=utc');
    }

    protected function tearDown(): void
    {
        Hilos::$notify = $this->previousNotify;
        Hilos::$env = $this->previousEnv;

        parent::tearDown();
    }

    /**
     * The link keeps the removal token while following the first canonical origin.
     */
    public function testNoticesLinkToTheCurrentPrimaryOrigin(): void
    {
        $capture = new SecondFactorResetNotifierCapture();
        Hilos::$notify = $capture;
        $legacyKey = 'HILOS_SECOND_FACTOR_CANCEL_URL';
        putenv($legacyKey . '=https://legacy.example.test/cancel');
        self::assertArrayNotHasKey($legacyKey, EnvCatalogStub::getCatalog());

        SecondFactorResetNotifier::requested(self::USER_ID, self::TOKEN, self::EFFECTIVE_AT_MS);
        SecondFactorResetNotifier::reminder(self::USER_ID, self::TOKEN, self::EFFECTIVE_AT_MS);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://secondary.example.test:443,https://primary.example.test:8443');
        SecondFactorResetNotifier::reminder(self::USER_ID, self::TOKEN, self::EFFECTIVE_AT_MS);

        self::assertCount(3, $capture->drafts);
        [$requested, $reminder, $nextReminder] = $capture->drafts;
        $url = 'https://primary.example.test:8443/auth/second-factor/cancel?token=' . self::TOKEN;
        $nextUrl = 'https://secondary.example.test/auth/second-factor/cancel?token=' . self::TOKEN;
        self::assertSame(SecondFactorNotificationType::RESET_REQUESTED, $requested->type);
        self::assertSame(SecondFactorNotificationType::RESET_REMINDER, $reminder->type);
        self::assertSame(SecondFactorNotificationType::RESET_REMINDER, $nextReminder->type);
        self::assertSame(['url' => $url], $requested->data);
        self::assertSame(['url' => $url], $reminder->data);
        self::assertSame(['url' => $nextUrl], $nextReminder->data);
        self::assertStringEndsWith($url, (string)$requested->body);
        self::assertStringEndsWith($url, (string)$reminder->body);
        self::assertStringEndsWith($nextUrl, (string)$nextReminder->body);
    }

    /**
     * A moment between seconds is written as the minute of the second below it.
     */
    public function testAFractionalSecondIsWrittenAsTheSameMinute(): void
    {
        $capture = new SecondFactorResetNotifierCapture();
        Hilos::$notify = $capture;

        SecondFactorResetNotifier::requested(self::USER_ID, self::TOKEN, self::FRACTIONAL_EFFECTIVE_AT_MS);
        SecondFactorResetNotifier::reminder(self::USER_ID, self::TOKEN, self::FRACTIONAL_EFFECTIVE_AT_MS);
        SecondFactorResetNotifier::requested(
            self::USER_ID,
            self::TOKEN,
            self::FRACTIONAL_EFFECTIVE_AT_MS - TimeConstants::MS_PER_SECOND,
        );

        self::assertCount(3, $capture->drafts);
        $writtenMinute = '2026-01-15 12:34 +00:00 (UTC)';
        self::assertStringContainsString($writtenMinute, (string)$capture->drafts[0]->body);
        self::assertStringContainsString($writtenMinute, (string)$capture->drafts[1]->body);
        self::assertStringContainsString($writtenMinute, (string)$capture->drafts[2]->body);
    }
}

/**
 * Keeps the drafts a removal's notifier emits, instead of queueing them.
 */
final class SecondFactorResetNotifierCapture extends HilosNotifier
{
    /** @var list<NotificationDraft> Drafts emitted, in order */
    public array $drafts = [];

    /**
     * @param NotificationDraft $draft The notification a removal asked to send
     */
    public function emit(NotificationDraft $draft): void
    {
        $this->drafts[] = $draft;
    }
}
