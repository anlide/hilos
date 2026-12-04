<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Placement\PlacementAsk;
use Hilos\Cluster\Placement\PlacementPause;
use Hilos\Cluster\Placement\PlacementAsks;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

/** Scalar deadline inputs; no clock is replaced or waited out. */
final class PlacementAsksTest extends TestCase
{
    public function testAnOpenRequestSurvivesExpiryUntilItIsClosedWithAPause(): void
    {
        $asks = new PlacementAsks();
        $ask = $asks->open('render:9', 'leader', 1);
        $asks->expire(100.0, 1);
        self::assertTrue($asks->isCurrent($ask));
        self::assertTrue($asks->matchesAuthority('render:9', 'leader', 1));
        self::assertFalse($asks->matchesAuthority('render:9', 'next', 1));
        self::assertFalse($asks->matchesAuthority('render:9', 'leader', 2));
        self::assertNull($asks->deadlineOf('render:9'));

        $asks->pauseUntil('render:9', 105.0);
        self::assertFalse($asks->isCurrent($ask));
        self::assertFalse($asks->matchesAuthority('render:9', 'leader', 1));
        $asks->expire(104.999, 1);
        self::assertSame(105.0, $asks->deadlineOf('render:9'));
        self::assertNull($asks->deadlineOf('other'));
        self::assertCount(1, $this->pending($asks));
        $asks->expire(105.0, 1);
        self::assertSame([], $this->pending($asks));
    }

    public function testRetiredAndCanceledEntriesEachSpendOneVisitWithoutExpiringAReplacement(): void
    {
        $asks = new PlacementAsks();
        $asks->pauseUntil('replaced', 5.0);
        $asks->pauseUntil('replaced', 15.0);
        $asks->pauseUntil('canceled', 6.0);
        $asks->forget('canceled');
        $asks->pauseUntil('first', 7.0);
        $asks->pauseUntil('last', 8.0);
        $asks->expire(10.0, 1);
        self::assertSame(['replaced', 'first', 'last'], array_keys($this->pending($asks)));
        self::assertSame(15.0, $asks->deadlineOf('replaced'));
        self::assertNull($asks->deadlineOf('canceled'));
        $asks->expire(10.0, 1);
        self::assertSame(['replaced', 'first', 'last'], array_keys($this->pending($asks)));
        $asks->expire(10.0, 1);
        self::assertSame(['replaced', 'last'], array_keys($this->pending($asks)));
        $asks->expire(10.0, 1);
        self::assertSame(['replaced'], array_keys($this->pending($asks)));
        self::assertSame(15.0, $asks->deadlineOf('replaced'));
    }

    public function testAnExpiredHeapEntryCannotRetireAnotherPauseAtTheSameTime(): void
    {
        $asks = new PlacementAsks();
        $asks->pauseUntil('room', 15.0);
        $original = $asks->pauseOf('room');
        $asks->pauseUntil('room', 15.0);
        $replacement = $asks->pauseOf('room');
        self::assertNotSame($original, $replacement);
        self::assertSame([], $asks->expire(15.0, 1));
        self::assertSame($replacement, $asks->pauseOf('room'));
        self::assertSame(['room'], $asks->expire(15.0, 1));
    }

    public function testDuePeerRefusalsSpendOneVisitAndLetOtherDueAddressesAdvance(): void
    {
        $asks = new PlacementAsks();
        $unarmed = true;
        $walk = static function () use (&$unarmed): bool {
            return $unarmed;
        };
        $asks->pauseUntil('first', 10.0);
        $asks->pauseUntil('second', 11.0);
        $asks->pauseUntil('ready', 12.0);
        $first = $asks->pauseOf('first');
        $second = $asks->pauseOf('second');
        $first->peerRefusals = WeakReference::create($walk);
        $second->peerRefusals = WeakReference::create($walk);

        self::assertSame([], $asks->expire(12.0, 1));
        self::assertSame([], $asks->expire(12.0, 1));
        self::assertSame(['ready'], $asks->expire(12.0, 1));
        self::assertSame($first, $asks->pauseOf('first'));
        self::assertSame($second, $asks->pauseOf('second'));

        $unarmed = false;
        self::assertSame(['first'], $asks->expire(12.0, 1));
        self::assertSame(['second'], $asks->expire(12.0, 1));
        self::assertSame([], $this->pending($asks));
    }

    public function testDeadlineOrderIsIndependentOfInsertionOrderAndTimeMovingBackwards(): void
    {
        $asks = new PlacementAsks();
        $asks->pauseUntil('future', 100.0);
        $asks->pauseUntil('earlier', 5.0);
        $asks->expire(10.0, 64);
        self::assertSame(['future'], array_keys($this->pending($asks)));
        $asks->pauseUntil('backwards', 2.0);
        $asks->expire(3.0, 1);
        self::assertSame(['future'], array_keys($this->pending($asks)));
        $asks->expire(99.999, 64);
        self::assertSame(100.0, $asks->deadlineOf('future'));
        $asks->expire(100.0, 1);
        self::assertSame([], $this->pending($asks));
    }

    /**
     * @param PlacementAsks $asks Process-private index under test
     * @return array<string, PlacementAsk|PlacementPause> Physically retained address metadata, including entries not yet visited
     */
    private function pending(PlacementAsks $asks): array
    {
        return new ReflectionProperty(PlacementAsks::class, 'pending')->getValue($asks);
    }
}
