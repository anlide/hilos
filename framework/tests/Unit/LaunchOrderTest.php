<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../scripts/launch-order.php';

/**
 * The order a run offers its steps a lane: by the longest chain a step starts, a group
 * by the longest among its members, and inside a group the shortest step first — so a
 * demo's `check` no longer waits for its e2e to report.
 *
 * Required by path, the way `scripts/run-test-suite.php` loads it; the runner itself
 * is deliberately not loaded here, because requiring it would run a whole test suite.
 */
final class LaunchOrderTest extends TestCase
{
    /** Inside a group the e2e goes last, so the check and the unit run report before it. */
    public function testRunsTheShortStepsOfAGroupBeforeItsLongOne(): void
    {
        $manifest = [
            'chat-check' => ['deps' => [], 'group' => 'chat', 'seconds' => 11],
            'chat-php' => ['deps' => [], 'group' => 'chat', 'seconds' => 106],
            'chat-e2e' => ['deps' => [], 'group' => 'chat', 'seconds' => 849],
        ];

        $this->assertSame(
            ['chat-check', 'chat-php', 'chat-e2e'],
            launchOrder($manifest, ['chat-e2e', 'chat-php', 'chat-check']),
        );
    }

    /**
     * A group is ranked by the seconds of all its members, since they run end to end:
     * four pieces of 90 s go ahead of a single step of 300 s.
     */
    public function testRanksAGroupByTheSecondsOfAllItsMembers(): void
    {
        $manifest = [
            'fe-checks' => ['deps' => [], 'group' => null, 'seconds' => 300],
            'piece-1' => ['deps' => [], 'group' => 'pieces', 'seconds' => 90],
            'piece-2' => ['deps' => [], 'group' => 'pieces', 'seconds' => 90],
            'piece-3' => ['deps' => [], 'group' => 'pieces', 'seconds' => 90],
            'piece-4' => ['deps' => [], 'group' => 'pieces', 'seconds' => 90],
        ];

        $this->assertSame(
            ['piece-1', 'piece-2', 'piece-3', 'piece-4', 'fe-checks'],
            launchOrder($manifest, array_keys($manifest)),
        );
    }

    /**
     * The shortest e2e goes first when a cluster browser step waits behind it, and a
     * step of a few seconds goes first when the whole frontend chain waits behind it.
     */
    public function testRanksAStepByTheChainWaitingBehindIt(): void
    {
        $manifest = [
            'fe-install' => ['deps' => [], 'group' => null, 'seconds' => 3],
            'fe-build' => ['deps' => ['fe-install'], 'group' => null, 'seconds' => 85],
            'polls-e2e' => ['deps' => ['fe-build'], 'group' => 'polls', 'seconds' => 405],
            'ecommerce-shop-e2e' => ['deps' => ['fe-build'], 'group' => 'ecommerce-shop', 'seconds' => 400],
            'ecommerce-shop-cluster-e2e' => [
                'deps' => ['ecommerce-shop-e2e'],
                'group' => 'ecommerce-shop-cluster',
                'seconds' => 375,
            ],
            'chat-php' => ['deps' => [], 'group' => 'chat', 'seconds' => 450],
        ];

        $this->assertSame(
            ['fe-install', 'fe-build', 'ecommerce-shop-e2e', 'chat-php', 'polls-e2e', 'ecommerce-shop-cluster-e2e'],
            launchOrder($manifest, array_keys($manifest)),
        );
    }

    /**
     * A dependent in the same group is already in the group's seconds: a demo whose
     * e2e waits for its own deps step is not counted twice and goes behind a longer step.
     */
    public function testCountsAGroupOnceAlongItsOwnEdges(): void
    {
        $manifest = [
            'tasks-deps' => ['deps' => [], 'group' => 'tasks', 'seconds' => 10],
            'tasks-e2e' => ['deps' => ['tasks-deps'], 'group' => 'tasks', 'seconds' => 400],
            'fe-checks' => ['deps' => [], 'group' => null, 'seconds' => 600],
        ];

        $this->assertSame(['fe-checks', 'tasks-deps', 'tasks-e2e'], launchOrder($manifest, array_keys($manifest)));
    }

    /**
     * A step outside the plan counts for nothing: a check run without its e2e ranks by
     * its own length, as a member of its group and as the step its e2e depends on.
     */
    public function testRanksOnlyTheStepsThePlanCarries(): void
    {
        $manifest = [
            'framework' => ['deps' => [], 'group' => null, 'seconds' => 425],
            'chat-check' => ['deps' => [], 'group' => 'chat', 'seconds' => 11],
            'chat-e2e' => ['deps' => ['chat-check'], 'group' => 'chat', 'seconds' => 849],
        ];

        $this->assertSame(['framework', 'chat-check'], launchOrder($manifest, ['chat-check', 'framework']));
    }
}
