<?php

declare(strict_types=1);

/**
 * The order in which the steps of a run are offered a free lane.
 *
 * Steps sharing a group run one after another whatever their order, since they share
 * a stand, so the order inside a group never moves the end of the run. It decides
 * one thing: when each verdict arrives. Inside a group the shortest step goes first,
 * so a demo's `check` reports minutes into the run instead of after the e2e it used
 * to wait behind (2026-10-02, the owner's decision: in run 0754 chat-check started
 * at 17m47s, after chat-e2e, and was the last step of the run).
 *
 * Among themselves the steps go by the chain they start, longest first. A step's
 * chain is its own `seconds` plus the longest chain of the steps that depend on it.
 * A step in a group counts the seconds of its whole group instead of its own, since
 * the members run end to end, and a dependent in the same group adds only what waits
 * behind that dependent. A group is ranked by the longest chain among its members.
 * So `fe-install`, a few seconds long, goes first: the frontend build and every e2e
 * wait behind it.
 *
 * Until 2026-12-08 each step was ranked by its own duration, and a group by its
 * longest member. With twelve demos that left a tail: ecommerce-shop-e2e, the
 * shortest e2e, waited about 23 minutes for a lane, and its cluster browser step
 * then ran alone at the end of every full run. A replay of green full runs 3425…3451
 * through the runner's lanes and groups put the end 1.2–2.4 minutes earlier, 1.9 at
 * the median of 11 runs. The checks also finish earlier: 15.0 minutes into the
 * run at the median instead of 21.0. The replay reproduced the old order's real
 * ends within half a minute. In run 0754 the chat chain alone bounded the run, and
 * ordering by chain bought 22 s (HIL-854). The head of `scripts/test-suite.php` says
 * what a full run is bound by (HIL-854, HIL-1227, HIL-2023).
 *
 * This file only declares functions and executes nothing, so that the runner and
 * `framework/tests/Unit/LaunchOrderTest.php` can both require it.
 */

/**
 * Plan ids in launch order: by the longest chain a step starts, a group by the
 * longest among its members, and inside a group the shortest step first.
 *
 * @param array<string, array{deps: array<int, string>, group: string|null, seconds: int}> $manifest Steps by id.
 * @param array<int, string> $plan Step ids to run.
 * @return array<int, string>
 */
function launchOrder(array $manifest, array $plan): array
{
    $chains = launchChains($manifest, $plan);
    $groupRank = [];
    foreach ($plan as $id) {
        $group = $manifest[$id]['group'];
        if ($group !== null) {
            $groupRank[$group] = max($groupRank[$group] ?? 0, $chains[$id]);
        }
    }
    $rank = static fn(string $id): int => $manifest[$id]['group'] === null
        ? $chains[$id]
        : $groupRank[$manifest[$id]['group']];
    usort(
        $plan,
        static fn(string $a, string $b): int => [$rank($b), $manifest[$a]['seconds']] <=> [$rank($a), $manifest[$b]['seconds']],
    );

    return $plan;
}

/**
 * The chain each plan step starts, in seconds: its own (or its group's) and the longest
 * chain waiting behind it. Only members of the plan count, as group members and as dependents.
 *
 * @param array<string, array{deps: array<int, string>, group: string|null, seconds: int}> $manifest Steps by id.
 * @param array<int, string> $plan Step ids to run.
 * @return array<string, int> Seconds by plan id.
 */
function launchChains(array $manifest, array $plan): array
{
    $groupSeconds = [];
    $dependents = array_fill_keys($plan, []);
    foreach ($plan as $id) {
        $group = $manifest[$id]['group'];
        if ($group !== null) {
            $groupSeconds[$group] = ($groupSeconds[$group] ?? 0) + $manifest[$id]['seconds'];
        }
    }
    foreach ($plan as $id) {
        foreach ($manifest[$id]['deps'] as $dependency) {
            if (array_key_exists($dependency, $dependents)) {
                $dependents[$dependency][] = $id;
            }
        }
    }
    $chains = [];
    foreach ($plan as $id) {
        launchChain($manifest, $groupSeconds, $dependents, $id, $chains);
    }

    return $chains;
}

/**
 * One step's chain, remembered in `$chains` so that a step shared by many chains is walked once.
 *
 * @param array<string, array{deps: array<int, string>, group: string|null, seconds: int}> $manifest Steps by id.
 * @param array<string, int> $groupSeconds Seconds of each group, summed over its members in the plan.
 * @param array<string, array<int, string>> $dependents Plan ids that depend on each plan id.
 * @param string $id The step.
 * @param array<string, int> $chains Chains found so far by id, filled in place.
 * @return int The step's chain in seconds.
 */
function launchChain(array $manifest, array $groupSeconds, array $dependents, string $id, array &$chains): int
{
    if (array_key_exists($id, $chains)) {
        return $chains[$id];
    }
    $group = $manifest[$id]['group'];
    $own = $group === null ? $manifest[$id]['seconds'] : $groupSeconds[$group];
    // An edge back into a chain still being walked counts nothing. A cycle is not this
    // file's to report: the runner never starts its steps and reports them skipped.
    $chains[$id] = 0;
    $behind = 0;
    foreach ($dependents[$id] as $dependent) {
        $tail = launchChain($manifest, $groupSeconds, $dependents, $dependent, $chains);
        if ($group !== null && $manifest[$dependent]['group'] === $group) {
            $tail -= $own;
        }
        $behind = max($behind, $tail);
    }
    $chains[$id] = $own + $behind;

    return $chains[$id];
}
