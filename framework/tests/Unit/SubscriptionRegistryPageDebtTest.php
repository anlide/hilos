<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Router\PageAnswerAttempt;
use Hilos\Core\Router\SubscriptionRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the three states of a connection's page debt: none, standing, being paid (HIL-2525).
 *
 * A whole page accepted into the queue does not pay the debt yet — the connection has its page only
 * once the main frame leaves the worker. Until then the debt is being paid by that attempt, still
 * reads as owed, and goes back to standing if the frame never leaves.
 */
final class SubscriptionRegistryPageDebtTest extends TestCase
{
    public function testAnAcceptedAnswerGivesNoDebtToAConnectionThatOwesNone(): void
    {
        $registry = new SubscriptionRegistry();

        $registry->payPageDeliveryFailure($this->attempt());

        $this->assertFalse($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));
    }

    public function testTheDebtIsPaidWhenTheMainFrameLeavesNotWhenItIsAccepted(): void
    {
        $registry = new SubscriptionRegistry();
        $attempt = $this->attempt();
        $registry->markPageDeliveryFailure('ak');

        $registry->payPageDeliveryFailure($attempt);

        $this->assertTrue($registry->hasPageDeliveryFailure('ak'));
        $this->assertSame($attempt, $registry->pageDeliveryFailurePayer('ak'));

        $registry->settlePageDeliveryFailure($attempt);

        $this->assertFalse($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));
        $this->assertTrue($registry->markPageDeliveryFailure('ak'));
    }

    public function testAMainFrameThatDidNotLeaveLeavesTheDebtStanding(): void
    {
        $registry = new SubscriptionRegistry();
        $attempt = $this->attempt();
        $registry->markPageDeliveryFailure('ak');
        $registry->payPageDeliveryFailure($attempt);

        $registry->restorePageDeliveryFailure($attempt);
        $registry->settlePageDeliveryFailure($attempt);

        $this->assertTrue($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));
        $this->assertFalse($registry->markPageDeliveryFailure('ak'));
    }

    public function testAFailureWhileTheDebtIsPaidIsToldOncePerFlightAndOutlivesTheExit(): void
    {
        $registry = new SubscriptionRegistry();
        $attempt = $this->attempt();
        $registry->markPageDeliveryFailure('ak');
        $registry->payPageDeliveryFailure($attempt);

        $this->assertTrue($registry->markPageDeliveryFailure('ak'));
        $this->assertFalse($registry->markPageDeliveryFailure('ak'));

        $registry->settlePageDeliveryFailure($attempt);

        $this->assertTrue($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));
        $this->assertFalse($registry->markPageDeliveryFailure('ak'));
    }

    public function testAFailureWhileTheDebtIsPaidLeavesStandingDebtWhenTheMainFrameStaysBehind(): void
    {
        $registry = new SubscriptionRegistry();
        $attempt = $this->attempt();
        $registry->markPageDeliveryFailure('ak');
        $registry->payPageDeliveryFailure($attempt);

        $this->assertTrue($registry->markPageDeliveryFailure('ak'));
        $this->assertFalse($registry->markPageDeliveryFailure('ak'));

        $registry->restorePageDeliveryFailure($attempt);

        $this->assertTrue($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));
        $this->assertFalse($registry->markPageDeliveryFailure('ak'));
    }

    public function testANewAttemptTakesTheDebtOverAndTheOldOneNoLongerMovesIt(): void
    {
        $registry = new SubscriptionRegistry();
        $first = $this->attempt();
        $second = $this->attempt();
        $registry->markPageDeliveryFailure('ak');
        $registry->payPageDeliveryFailure($first);
        $registry->markPageDeliveryFailure('ak');

        $registry->payPageDeliveryFailure($second);
        $registry->settlePageDeliveryFailure($first);
        $registry->restorePageDeliveryFailure($first);

        $this->assertTrue($registry->hasPageDeliveryFailure('ak'));
        $this->assertSame($second, $registry->pageDeliveryFailurePayer('ak'));

        $registry->settlePageDeliveryFailure($second);

        $this->assertFalse($registry->hasPageDeliveryFailure('ak'));
    }

    public function testClearingDropsADebtBeingPaidAtOnce(): void
    {
        $registry = new SubscriptionRegistry();
        $attempt = $this->attempt();
        $registry->markPageDeliveryFailure('ak');
        $registry->payPageDeliveryFailure($attempt);
        $registry->markPageDeliveryFailure('ak');

        $this->assertTrue($registry->clearPageDeliveryFailure('ak'));
        $this->assertFalse($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));

        $this->assertTrue($registry->markPageDeliveryFailure('ak'));
        $registry->restorePageDeliveryFailure($attempt);
        $registry->settlePageDeliveryFailure($attempt);

        $this->assertTrue($registry->hasPageDeliveryFailure('ak'));
    }

    public function testLeavingThePageTakesTheDebtBeingPaidWithIt(): void
    {
        $registry = new SubscriptionRegistry();
        $attempt = $this->attempt();
        $registry->subscribeToPage('ak', 'page', []);
        $registry->markPageDeliveryFailure('ak');
        $registry->payPageDeliveryFailure($attempt);
        $registry->markPageDeliveryFailure('ak');

        $registry->unsubscribeFromPage('ak', 'page');
        $registry->settlePageDeliveryFailure($attempt);

        $this->assertFalse($registry->hasPageDeliveryFailure('ak'));
        $this->assertNull($registry->pageDeliveryFailurePayer('ak'));
        $this->assertTrue($registry->markPageDeliveryFailure('ak'));
    }

    /** @return PageAnswerAttempt Attempt of the connection these tests follow */
    private function attempt(): PageAnswerAttempt
    {
        return new PageAnswerAttempt('ak', 'page', static fn (): bool => true);
    }
}
