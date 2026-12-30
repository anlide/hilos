<?php

declare(strict_types=1);

require_once __DIR__ . '/framework-pieces.php';

/**
 * The full test run, as a graph instead of a script.
 *
 * `scripts/run-test-suite.php` executes this graph for both composer and an
 * external pipeline, including on a fresh checkout with no pipeline beside it.
 * Adding a demo is an entry in this list, not an edit to anyone's control flow.
 *
 * This file returns a list of steps. A step is:
 *   id       the name the run reports it under. These ids are load-bearing: the
 *            ops playbook, every archived verify log and every rc file already
 *            speak them, and attribution of past red depends on them not moving.
 *   command  a shell line, run through `/bin/sh -c` from `cwd`.
 *   cwd      relative to the repository root.
 *   deps     ids that must have finished GREEN before this one may start. A
 *            failed dependency skips this step rather than failing it.
 *   group    steps sharing a group never run at the same time. Unlike `deps` this
 *            is mutual exclusion only: no member waits for another to go green,
 *            and a red member does not skip its group-mates. Of the members ready
 *            to go the shortest starts first (`scripts/launch-order.php`).
 *   tags     selectors: `run-test-suite.php frontend` runs everything tagged
 *            `frontend` plus whatever those steps depend on.
 *   stand    the id of a record in `scripts/test-stands.php`, from which the run's
 *            snapshot takes the directory to run docker from, the compose file, and
 *            what narrows that file to this stand's own containers. A step without one
 *            has no stand at all and is not asked about.
 *   downsStand  whether this step takes its stand down the moment it ends, at any
 *            outcome. Separate from `stand` because twelve steps drive one and
 *            deliberately leave it standing.
 *   database  the database inside the stand this step works in, when it is not
 *            the one the stand's database container names as MYSQL_DATABASE;
 *            the step's snapshot reads this one.
 *   playwrightDir  optional Playwright project directory for artifact collection,
 *            relative to the step's working directory; defaults to `tests/e2e`.
 *   seconds  a rough duration. HIL-2023 refreshed every number here from the median
 *            of green full runs 2345…2377 on the test box, 2026-11-12. HIL-2043
 *            refreshed the eleven fleet steps from snapshot seconds in full run
 *            2550, 2026-11-16, n=1, rounded to 5 s. These are not kept current:
 *            specs land every day and move them. A scheduling
 *            HINT only (`scripts/launch-order.php`): of the steps ready to go, the
 *            one that starts the longest chain goes first — its own seconds, or its
 *            group's, plus the longest chain waiting behind it — and inside a group
 *            the shortest step goes ahead of the rest. A stale number costs wall clock, never
 *            correctness — and with twelve demos the wall clock is minutes: in run
 *            2361 online-testing-e2e, hinted at 111 s for 500 s of work, started at
 *            18m30s and pushed its cluster browser step to the end of the run.
 *            It is no measure of load: the demo a new spec file is born in is
 *            chosen from the durations of the latest green full run
 *            (docs/agents/frontend/testing-strategy.md, "Which demo carries a
 *            spec").
 *
 * WHAT BOUNDS A FULL RUN: the sum of its steps over the lanes. The order moves its
 * end, the lane count does not.
 *
 * History: measured 2026-09-29 (HIL-1227) on the test box, run 0659, the first green
 * run at seven lanes, when the chat demo carried most of the e2e:
 *
 *   22m19s  the floor, at ANY lane count. chat-php, chat-e2e and chat-check share
 *           `group => 'chat'` — one stand — so no two of them ever overlap:
 *           106 + 1227 + 6 is 1339s that has to be laid end to end.
 *   22m20s  what the run took. The chat chain started with the run and ended it;
 *           every other step was done by 7m08s, after which chat-e2e ran alone.
 *    6m25s  what the sum of every step (2698s) would allow at seven lanes if
 *           nothing were serialized. It sits far BELOW the floor, which is the
 *           whole point: lanes wider than the graph do not shorten the run. Three
 *           lanes took 22m00s–24m32s on the same day, the difference being
 *           chat-e2e's own length and nothing the lanes did.
 *
 * Measured 2026-11-12 (HIL-2023) on the test box at seven lanes, twelve demos, green
 * full runs 2345…2377, medians. The chat chain, which ended the run at 26.8 minutes
 * with six demos (runs 2232…2283), now ends by 17.4 minutes, and the run takes 28.1.
 * The steps add up to 166.3 minutes, which seven lanes could pack into 23.8 if
 * nothing were serialized — the bound of a perfect packing, not a promise. The order
 * moves the end by minutes, through the hints: in run 2361 fe-checks started at
 * 18m28s and online-testing-e2e at 18m30s, both ranked late on hints far below their
 * work, and its last step ended at 28m42s. The lane count is still no lever: fifteen lanes
 * ran the box out of CPU (2026-10-02).
 *
 * Green full runs 3425…3451 (2026-12-05…08) at seven lanes took 41.8 minutes at the median.
 * The steps add up to 36.7 minutes per lane. The gap was mostly a tail: the order ranked each
 * step by its own hint, so ecommerce-shop-e2e started last and its cluster browser step ran
 * alone for the last 2.5 minutes of every run. Since 2026-12-08 the order ranks by the chain
 * behind a step (`scripts/launch-order.php` has the replay).
 *
 * THE FRAMEWORK SUITE IN PIECES (HIL-1328). The unit suite runs beside four
 * integration pieces, each using its own database in one MariaDB container. A
 * class belongs to one piece by the crc32 of its short name, as declared in
 * scripts/framework-pieces.php. On the test box at seven lanes, run 0789
 * (2026-10-04), framework-deps through the last integration piece took 7m38s,
 * then down took 2s. Before the split, the `framework` step took 10m14s in green
 * run 0788 on the parent base. Archived id `framework` meant both suites in one
 * process; rc=1 there meant either unit or integration failed.
 *
 * WHO MAY RUN BESIDE WHOM. Any cluster fleet — `binance-btc-tracker-cluster`,
 * `ecommerce-shop-cluster`, `online-testing-cluster`, `file-gallery-manager-cluster`,
 * `roblox-game-server-cluster` and `concert-tickets-cluster` — may run beside any
 * e2e step. Neither an edge nor the order keeps them apart, and a fleet leaves
 * with its own step (`downsStand`), which is hygiene rather than separation.
 * Decided by the owner on 2026-09-29 on 43 full runs on the test box (27–29.09),
 * where cluster overlapped chat-e2e for 1.5–6 minutes and every one was green;
 * run 0659 added three more e2e suites beside them. A red step beside a fleet
 * is read like any other: the full verdict stays red; neighbors in the step's
 * SNAPSHOT.txt and narrow re-runs supply diagnostic evidence. Keeping the fleets
 * apart from EACH OTHER, should that be needed, belongs to the leaves that add
 * them. The first three fleets need nothing of the kind: in run 0747 on the test box
 * (2026-10-02, HIL-1216),
 * `binance-btc-tracker-cluster`, `ecommerce-shop-cluster` and
 * `online-testing-cluster` started in the same second, ran all three together
 * for 1m21s, and all were green. Full run 2550 on the test box (2026-11-16,
 * seven lanes, n=1) also ran Gallery, Roblox and Tickets beside the original
 * carriers; all eleven fleet steps had green main verdicts, with existing skips
 * and quarantine kept separate. This measures step durations, not simultaneous
 * container resource peaks; the sampled resource acceptance belongs to HIL-2043.
 * Log-streams may run beside any fleet too: in
 * 23 full runs on the test box (2026-10-02/03, runs 0748–0773) it overlapped
 * ecommerce-shop-cluster, which carries scenario 9, for 113–136s, and every run
 * was green (HIL-1218). Two steps of the same cluster stand share a group: each
 * takes that compose project down before it runs (HIL-1232).
 */

/**
 * Demos the full run covers, with rough per-step durations for the launch order
 * (`seconds` above) — not the load that places a new spec. Each is the median of green
 * full runs 2345…2377 on the test box, 2026-11-12 (HIL-2023).
 *
 * A demo without an e2e duration has no e2e step (hilos-website: accepted by hand,
 * HIL-2185); its durations are a rough estimate until runs give a median.
 *
 * A demo with a `build` duration builds its frontend in a step of its own, `<demo>-build`,
 * and its e2e step serves that build instead of making one (`test:e2e-prebuilt`). Only
 * binance-btc-tracker needs it: its cluster browser serves the same frontend/dist beside
 * the demo's e2e, and a build empties dist before it writes it (HOTFIX 2026-10-25).
 */
$demos = [
    'chat' => ['check' => 35, 'php' => 235, 'e2e' => 700],
    'tasks' => ['check' => 30, 'php' => 30, 'e2e' => 420],
    'polls' => ['check' => 45, 'php' => 30, 'e2e' => 405],
    'binance-btc-tracker' => ['check' => 35, 'php' => 30, 'build' => 15, 'e2e' => 750],
    'pmd' => ['check' => 35, 'php' => 40, 'e2e' => 520],
    'roblox-game-server' => ['check' => 30, 'php' => 40, 'e2e' => 530],
    'ecommerce-shop' => ['check' => 30, 'php' => 25, 'e2e' => 400],
    'online-testing' => ['check' => 50, 'php' => 25, 'e2e' => 500],
    'preferans' => ['check' => 60, 'php' => 25, 'e2e' => 425],
    'concert-tickets' => ['check' => 45, 'php' => 25, 'e2e' => 430],
    'solar-system-model' => ['check' => 30, 'php' => 30, 'e2e' => 515],
    'file-gallery-manager' => ['check' => 30, 'php' => 35, 'e2e' => 455],
    'hilos-website' => ['check' => 30, 'php' => 25],
];

$steps = [
    // HIL-1795: the Python regressions of the cluster tooling, through the container gateway;
    // no stand is raised. Seconds: the median of green full runs 2345…2377 on the test box,
    // 2026-11-12 (HIL-2023).
    [
        'id' => 'cluster-unit',
        'command' => 'composer run test:cluster:unit',
        'cwd' => '.',
        'deps' => [],
        'group' => null,
        'tags' => ['cluster', 'backend'],
        'seconds' => 8,
    ],
    // Rebuilding cli-test up front, because `docker compose run` only builds an
    // image when there is NONE: an edited Dockerfile.test-cli otherwise rides the
    // old image silently (HIL-274 added default-mysql-client to it, and without
    // the rebuild the integration suite failed with `mysql: not found`). With an
    // unchanged Dockerfile this is a cache hit measured in seconds.
    [
        'id' => 'framework-image',
        'command' => 'docker compose -f framework/docker/docker-compose.yml build hilos-cli-test',
        'cwd' => '.',
        'deps' => [],
        'group' => null,
        'tags' => ['framework', 'backend'],
        'seconds' => 2,
    ],
    // Install dependencies before raising the stand: both composer commands use the
    // same Compose project, whose network the first command creates. Unit failures
    // must not hide integration verdicts, so both branches depend on deps instead
    // of making unit a gate. Down also waits for unit and sample checks, because it
    // removes the network their PHP CLI uses. A red step leaves the stand for triage.
    [
        'id' => 'framework-deps',
        'command' => 'composer run test:framework:install-deps',
        'cwd' => '.',
        'stand' => 'framework',
        'deps' => ['framework-image'],
        'group' => null,
        'tags' => ['framework', 'backend', 'framework-php'],
        'seconds' => 7,
    ],
    [
        'id' => 'wire-contract-samples',
        'command' => 'sh scripts/check-wire-contract-samples.sh',
        'cwd' => '.',
        'stand' => 'framework',
        'deps' => ['framework-deps', 'fe-install'],
        'group' => null,
        'tags' => ['framework'],
        'seconds' => 20,
    ],
    [
        'id' => 'framework-unit',
        'command' => 'composer run test:framework:unit -- --do-not-cache-result',
        'cwd' => '.',
        'stand' => 'framework',
        'deps' => ['framework-deps'],
        'group' => null,
        'tags' => ['framework', 'backend', 'framework-php'],
        'seconds' => 95,
    ],
    [
        'id' => 'framework-up',
        'command' => 'composer run test:framework:up && composer run test:framework:databases',
        'cwd' => '.',
        'stand' => 'framework',
        'deps' => ['framework-deps'],
        'group' => null,
        'tags' => ['framework', 'backend', 'framework-php'],
        'seconds' => 15,
    ],
];

$frameworkPieceIds = [];
// The median of green full runs 2345…2377 on the test box, 2026-11-12 (HIL-2023).
$frameworkPieceSeconds = [1 => 65, 2 => 75, 3 => 85, 4 => 90];
for ($piece = 1; $piece <= FRAMEWORK_INTEGRATION_PIECES; $piece++) {
    $frameworkPieceIds[] = frameworkPieceStepId($piece);
    $steps[] = [
        'id' => frameworkPieceStepId($piece),
        'command' => 'composer run test:framework:piece -- ' . $piece,
        'cwd' => '.',
        'stand' => 'framework',
        'database' => frameworkPieceDatabase($piece),
        'deps' => ['framework-up'],
        'group' => 'framework-integration-catalog',
        'tags' => ['framework', 'backend', 'framework-php'],
        'seconds' => $frameworkPieceSeconds[$piece],
    ];
}
$steps[] = [
    'id' => 'framework-down',
    'command' => 'composer run test:framework:down',
    'cwd' => '.',
    'stand' => 'framework',
    'deps' => ['framework-unit', 'wire-contract-samples', ...$frameworkPieceIds],
    'group' => null,
    'tags' => ['framework', 'backend', 'framework-php'],
    'seconds' => 5,
];

$steps = array_merge($steps, [
    [
        'id' => 'fe-install',
        'command' => 'composer run test:framework:frontend:install',
        'cwd' => '.',
        'stand' => 'frontend',
        'deps' => [],
        'group' => null,
        'tags' => ['framework', 'frontend'],
        'seconds' => 3,
    ],
    [
        'id' => 'fe-build',
        'command' => 'composer run test:framework:frontend:build',
        'cwd' => '.',
        'stand' => 'frontend',
        'deps' => ['fe-install'],
        'group' => null,
        'tags' => ['framework', 'frontend'],
        'seconds' => 85,
    ],
    [
        'id' => 'fe-checks',
        'command' => 'composer run test:framework:frontend',
        'cwd' => '.',
        'stand' => 'frontend',
        // READS fe-build's OUTPUT — NOT an ordering preference. The initial bundle
        // budget suite resolves the real @hilos/angular package, whose exports live
        // only in the APF manifest ng-packagr writes to angular/dist, and ng-packagr
        // deletes that directory before it rebuilds. Beside a running fe-build the
        // suite found no manifest ("missing generated Angular APF exports") in runs
        // 1340 and 1342; alone it read a dist left by an older build.
        'deps' => ['fe-install', 'fe-build'],
        'group' => null,
        'tags' => ['framework', 'frontend'],
        'seconds' => 495,
    ],
    // The four checks of what fe-build shipped (HIL-2119): `test:dist` of @hilos/vue,
    // @hilos/react and @hilos/angular, and `test:dist:consumer`, a real Angular CLI AOT
    // consumer of the finalized APF. The consumer compiles with the toolchain installed in
    // demo/online-testing/frontend and has no install of its own: online-testing-check
    // installs it with its first command, and a red check skips this step. No group: every
    // check writes only to a temporary directory, and nothing writes the SDK dist after
    // fe-build. CI=1 turns the Angular disk cache off, so the consumer build leaves no
    // root-owned .angular/cache in the demo beside its dev server. Seconds: 50s, kept
    // below 90 so the step ranks behind the integration catalog, into the free end of the run.
    [
        'id' => 'fe-dist',
        'command' => 'composer run test:framework:frontend:dist',
        'cwd' => '.',
        'stand' => 'frontend',
        'deps' => ['fe-build', 'online-testing-check'],
        'group' => null,
        'tags' => ['framework', 'frontend'],
        'seconds' => 50,
    ],
    // The fleet of binance-btc-tracker (HIL-1215): five nodes of the whole demo on one
    // database, and a stranger scenario 17 raises. It may run beside the other fleets and any
    // e2e step - no edge keeps them apart (the head of this file). It shares a group only with
    // its own browser step: both reset the same compose project (HIL-1232). Takes its stand
    // down at any outcome: a fleet has no reason to outlive its step, and one forgotten on
    // the old box kept eating cores for the rest of the run, turning chat-e2e into 16m10s against
    // 9m36s with fourteen failures that were only the leak (HIL-752). This is hygiene, not what
    // lets the step run beside an e2e (the head of this file). It is declared here instead of
    // appended to the composer chain because that chain breaks at the first red, while the
    // runner holds the outcome. The demo's unit suite runs in binance-btc-tracker-php.
    // Scenarios 23 and 25 freeze the masters last (HIL-1125, HIL-1128). Scenarios 29 and 30
    // recreate and kill a slave (HIL-1243); scenario 32 recreates one twice (HIL-1274).
    // Seconds from the ordinary green Binance cluster matrix on the test box,
    // 2026-11-21, n=1, rounded to 5 s (HIL-2013), plus 120 s for scenario 62 (HIL-2367).
    [
        'id' => 'binance-btc-tracker-cluster',
        'command' => 'composer run test:cluster:scenarios',
        'cwd' => 'demo/binance-btc-tracker',
        'stand' => 'binance-btc-tracker-cluster',
        'deps' => ['binance-btc-tracker-deps'],
        'group' => 'binance-btc-tracker-cluster',
        'tags' => ['cluster', 'backend'],
        'seconds' => 990,
        'downsStand' => true,
    ],
    // A browser on the cluster stand through its entry (HIL-1232, HIL-1304).
    // Runs beside the demo's e2e, not after it (HOTFIX 2026-10-25): behind the
    // 27-minute e2e it was the last six minutes of every full run, alone on the box.
    // The two still share three things, and each has its own keeper. frontend/dist,
    // which the entry serves: binance-btc-tracker-build makes it, and in this graph
    // nothing else writes it. tests/e2e/node_modules: binance-btc-tracker-check
    // installs it, after which every install-if-stale skips. The Playwright output
    // folders: the demo's main run writes test-results/main and playwright-report/main,
    // so neither its start nor its report clears the cluster-* and quarantine/* folders.
    // The group keeps the two cluster steps from taking the same compose project down
    // beneath each other.
    //
    // Both timeout factors are pinned at 2 here, the owner's decision of the same day:
    // beside four e2e steps the box is loaded when this step reads its factor and may
    // be more loaded later. A pin silences the load term and keeps the memory floor
    // (docs/agents/testing/full-run.md, "The full run — one graph").
    [
        'id' => 'binance-btc-tracker-cluster-e2e',
        'command' => 'HILOS_E2E_TIMEOUT_SCALE=2 CLUSTER_E2E_TIMEOUT_SCALE=2 composer run test:cluster:e2e',
        'cwd' => 'demo/binance-btc-tracker',
        'stand' => 'binance-btc-tracker-cluster',
        'deps' => ['binance-btc-tracker-build', 'binance-btc-tracker-check'],
        'group' => 'binance-btc-tracker-cluster',
        'tags' => ['cluster', 'e2e'],
        // Snapshot seconds, full run 2550 on the test box, 2026-11-16, n=1; rounded to 5 s (HIL-2043).
        'seconds' => 315,
        'downsStand' => true,
    ],
    // The fleet of ecommerce-shop (HIL-1216): one master and two slaves of unequal room, the
    // whole demo on one MariaDB server with primary and derived journal (HIL-1453). The group
    // serializes the two shop configurations because both reset the same compose project. The
    // demo's unit suite runs in ecommerce-shop-php. Seconds: snapshot duration in full run 2550
    // on the test box, 2026-11-16, n=1, rounded to 5 s (HIL-2043).
    [
        'id' => 'ecommerce-shop-cluster',
        'command' => 'composer run test:cluster:scenarios',
        'cwd' => 'demo/ecommerce-shop',
        'stand' => 'ecommerce-shop-cluster',
        'deps' => ['ecommerce-shop-deps'],
        'group' => 'ecommerce-shop-cluster',
        'tags' => ['cluster', 'backend'],
        'seconds' => 455,
        'downsStand' => true,
    ],
    // The ordinary e2e step finishes using the shared storefront build, dependencies
    // and reports. The browser stand adds a second master and requires both stock phases.
    [
        'id' => 'ecommerce-shop-cluster-e2e',
        'command' => 'composer run test:cluster:e2e',
        'cwd' => 'demo/ecommerce-shop',
        'stand' => 'ecommerce-shop-cluster-e2e',
        'deps' => ['ecommerce-shop-e2e'],
        'group' => 'ecommerce-shop-cluster',
        'tags' => ['cluster', 'e2e'],
        // Fresh two-phase harness run on the test box, 2026-11-23, rounded to 5 s.
        'seconds' => 375,
        'downsStand' => true,
    ],
    // The fleet of online-testing (HIL-1217): three equal masters that carry the work themselves,
    // the whole demo on one MariaDB server with primary and derived journal (HIL-1453). Beside
    // the other fleets and unrelated e2e steps, sharing a group with its browser step; takes its
    // stand down with it, at any outcome, for the reason binance-btc-tracker-cluster does.
    // The demo's unit suite runs in online-testing-php. Seconds: snapshot duration in full run 2550
    // on the test box, 2026-11-16, n=1, rounded to 5 s (HIL-2043).
    [
        'id' => 'online-testing-cluster',
        'command' => 'composer run test:cluster:scenarios',
        'cwd' => 'demo/online-testing',
        'stand' => 'online-testing-cluster',
        'deps' => ['online-testing-deps'],
        'group' => 'online-testing-cluster',
        'tags' => ['cluster', 'backend'],
        'seconds' => 135,
        'downsStand' => true,
    ],
    // Analytics in three source/viewer rotations, live only. The single-node e2e
    // finishes using the shared dist, node_modules and reports before this starts;
    // the cluster group keeps the scenario matrix from resetting the browser stand.
    [
        'id' => 'online-testing-cluster-e2e',
        'command' => 'composer run test:cluster:e2e',
        'cwd' => 'demo/online-testing',
        'stand' => 'online-testing-cluster',
        'deps' => ['online-testing-e2e'],
        'group' => 'online-testing-cluster',
        'tags' => ['cluster', 'e2e'],
        // Snapshot seconds, full run 2550 on the test box, 2026-11-16, n=1; rounded to 5 s (HIL-2043).
        'seconds' => 190,
        'downsStand' => true,
    ],
    // The file-gallery-manager fleet: two masters without capacity and three slave workers,
    // on a MariaDB primary with a read-only replica. Scenario 52 loses the leader of the two
    // masters and returns it, scenario 55 loses the primary and then the replica and returns both,
    // 50 holds the primary and the replica to one journal, and 31 checks the replica.
    // The stand group keeps a browser step from running beneath the scenario matrix; takes
    // its stand down at any outcome, for the reason binance-btc-tracker-cluster does.
    // Seconds: snapshot duration in full run 2550 on the test box, 2026-11-16, n=1,
    // rounded to 5 s (HIL-2043), including the primary's and replica's loss and return.
    [
        'id' => 'file-gallery-manager-cluster',
        'command' => 'composer run test:cluster:scenarios',
        'cwd' => 'demo/file-gallery-manager',
        'stand' => 'file-gallery-manager-cluster',
        'deps' => ['file-gallery-manager-deps'],
        'group' => 'file-gallery-manager-cluster',
        'tags' => ['cluster', 'backend'],
        'seconds' => 90,
        'downsStand' => true,
    ],
    // React sign-in and admin access through the non-leader master. The single-node e2e
    // finishes using the shared dist, node_modules and reports before this starts;
    // the cluster group keeps the scenario matrix from resetting the browser stand.
    // Seconds: snapshot duration in full run 2550 on the test box, 2026-11-16, n=1,
    // rounded to 5 s (HIL-2043).
    [
        'id' => 'file-gallery-manager-cluster-e2e',
        'command' => 'composer run test:cluster:e2e',
        'cwd' => 'demo/file-gallery-manager',
        'stand' => 'file-gallery-manager-cluster',
        'deps' => ['file-gallery-manager-e2e'],
        'group' => 'file-gallery-manager-cluster',
        'tags' => ['cluster', 'e2e'],
        'seconds' => 135,
        'downsStand' => true,
    ],
    // The fleet of roblox-game-server (HIL-2029): three masters and one slave over a MariaDB
    // Galera cluster of two data members and an arbitrator behind HAProxy. Scenario 26 writes
    // through both data members, scenario 49 reads what one node wrote through the other one,
    // scenario 50 holds both data members to one journal, and scenario 51 cuts off a working
    // master that does not lead, which stops its work before it runs on another node.
    // Scenario 27 kills the data member under the settings library under load and brings it
    // back, with the journal oracle; 53 loses and returns the arbitrator; 54 cuts a data member
    // off the majority and mends it.
    // Beside the other fleets and any e2e step, in the group of its stand, so that a browser step
    // over the same compose project would not run beneath it (the head of this file); takes its
    // stand down with it, at any outcome, for the reason binance-btc-tracker-cluster does. The
    // demo's unit suite runs in roblox-game-server-php. Seconds: snapshot duration in full run
    // 2550 on the test box, 2026-11-16, n=1, rounded to 5 s (HIL-2043). That run predates the
    // stricter scenario-51 oracle; its duration is a scheduling hint, not proof of that fix.
    [
        'id' => 'roblox-game-server-cluster',
        'command' => 'composer run test:cluster:scenarios',
        'cwd' => 'demo/roblox-game-server',
        'stand' => 'roblox-game-server-cluster',
        'deps' => ['roblox-game-server-deps'],
        'group' => 'roblox-game-server-cluster',
        'tags' => ['cluster', 'backend'],
        'seconds' => 295,
        'downsStand' => true,
    ],
    // Daemon clock, environment mismatch and orphans, and section navigation; one
    // person's tabs and rights, theme delivery and protected mode with manual
    // maintenance across masters; the daemon phase stays disabled by F-023. The
    // single-node e2e finishes using the shared dist, node_modules and reports
    // before this starts; the cluster group keeps the scenario matrix from
    // resetting the browser stand.
    [
        'id' => 'roblox-game-server-cluster-e2e',
        'command' => 'composer run test:cluster:e2e',
        'cwd' => 'demo/roblox-game-server',
        'stand' => 'roblox-game-server-cluster',
        'deps' => ['roblox-game-server-e2e'],
        'group' => 'roblox-game-server-cluster',
        'tags' => ['cluster', 'e2e'],
        // Snapshot seconds, full run 2550 on the test box, 2026-11-16, n=1; rounded to 5 s (HIL-2043).
        'seconds' => 315,
        'downsStand' => true,
    ],
    // The fleet of concert-tickets (HIL-2033): five equal masters that carry the work themselves,
    // on production cluster timers, over a MariaDB Galera cluster of three data members behind
    // HAProxy. Scenario 21 rolls the schema out once from five nodes started together on an empty
    // Galera database, scenario 26 finds every member synced in one cluster and written to;
    // scenario 27 kills one data member under load and brings it back, with the journal oracle
    // checking all three servers in the same cycle.
    // Beside the other fleets and any e2e step, in the group of its stand, so that a browser step
    // over the same compose project would not run beneath it (the head of this file); takes its
    // stand down with it, at any outcome, for the reason binance-btc-tracker-cluster does. The
    // demo's unit suite runs in concert-tickets-php. Seconds: snapshot duration in full run 2550
    // on the test box, 2026-11-16, n=1, rounded to 5 s (HIL-2043), with scenarios 21, 26 and 27.
    [
        'id' => 'concert-tickets-cluster',
        'command' => 'composer run test:cluster:scenarios',
        'cwd' => 'demo/concert-tickets',
        'stand' => 'concert-tickets-cluster',
        'deps' => ['concert-tickets-deps'],
        'group' => 'concert-tickets-cluster',
        'tags' => ['cluster', 'backend'],
        'seconds' => 170,
        'downsStand' => true,
    ],
    // Moderation in five author/observer rotations over the five masters, live only. The
    // single-node e2e builds the frontend/dist the entry serves and finishes using the shared
    // node_modules and reports before this starts; the cluster group keeps the scenario matrix
    // from resetting the browser stand.
    [
        'id' => 'concert-tickets-cluster-e2e',
        'command' => 'composer run test:cluster:e2e',
        'cwd' => 'demo/concert-tickets',
        'stand' => 'concert-tickets-cluster',
        'deps' => ['concert-tickets-e2e'],
        'group' => 'concert-tickets-cluster',
        'tags' => ['cluster', 'e2e'],
        // Snapshot seconds, full run 2550 on the test box, 2026-11-16, n=1; rounded to 5 s (HIL-2043).
        'seconds' => 265,
        'downsStand' => true,
        'takesTests' => true,
    ],
    // Where every log line of a node lands, proven on the live tasks stand (HIL-1018): five
    // scenarios in sequence over demo/tasks, judged against scripts/log-streams.php. In the
    // tasks group so it never overlaps tasks-check, tasks-php or tasks-e2e over one stand,
    // and on tasks rather than chat because the chat group was the floor of the whole run when
    // this step was placed (1339s end to end, 2026-09-29) and this step would have lifted it;
    // the tasks group has the room. Takes its stand down at any outcome, standalone as well as
    // here.
    //
    // No ordering edge: the old cluster step held back log-streams after scenario 9 ("s1 seen
    // offline after its daemon died") timed out beside it twice on the old box (2026-09-17, runs
    // 0350/0351). On the test box, ecommerce-shop-cluster carries that scenario and overlapped
    // log-streams for 113–136s in 23 full runs (2026-10-02/03, runs 0748–0773), all green.
    // Like any fleet it may run beside this step (the head of this file); a red beside a fleet
    // is read by its SNAPSHOT.txt and a re-run alone.
    [
        'id' => 'log-streams',
        'command' => 'composer run test:log-streams',
        'cwd' => '.',
        'stand' => 'tasks',
        'deps' => ['tasks-deps'],
        'group' => 'tasks',
        'tags' => ['backend', 'demo'],
        'seconds' => 175,
        'downsStand' => true,
    ],
]);

foreach ($demos as $demo => $seconds) {
    // The demo's counterpart of framework-deps: `composer install` of its own lock in its test
    // CLI container. A working tree carries no vendor/ until something installs it, and a stale
    // one runs the tests on versions the lock no longer names - each post of the line held its
    // own, put there by hand, so a demo that arrived with the base went red on the first post
    // that had not installed it (pmd, 2026-11-10). Every step that runs the demo's code waits
    // for it; against an unchanged lock it is a cache hit of a few seconds.
    $steps[] = [
        'id' => $demo . '-deps',
        'command' => 'composer run test:install-deps',
        'cwd' => 'demo/' . $demo,
        'stand' => $demo,
        'deps' => [],
        'group' => $demo,
        'tags' => ['backend', 'demo'],
        'seconds' => 10,
    ];
    $steps[] = [
        'id' => $demo . '-check',
        'command' => 'composer run test:check',
        'cwd' => 'demo/' . $demo,
        'stand' => $demo,
        // SHARED SDK WORKSPACE INVARIANT — NOT an ordering preference, do not
        // delete it to "free up a lane". Every demo's frontend resolves @hilos/*
        // to framework/frontend, and its prebuild hook runs prebuild-sdk.mjs and
        // npm-install-if-stale.mjs against that ONE workspace and its ONE
        // node_modules. Two stale demos at once means two npm installs and two
        // core builds writing the same tree. What makes concurrency safe is that
        // fe-install and fe-build leave the SDK current, after which every demo
        // prebuild prints "current — skipped" and writes nothing.
        'deps' => ['fe-build', $demo . '-deps'],
        'group' => $demo,
        'tags' => ['frontend', 'demo'],
        'seconds' => $seconds['check'],
    ];
    $steps[] = [
        'id' => $demo . '-php',
        'command' => 'composer run test:db-reset && composer run test:phpunit && composer run test:down',
        'cwd' => 'demo/' . $demo,
        'stand' => $demo,
        // Backend only: no SDK, no built frontend, so it waits for nothing but the
        // demo's own dependencies. It is held apart from its demo's other steps by
        // `group`, not by an edge — `test:e2e-full` starts with a `docker compose down`
        // of the whole project, which would pull the database out from under a phpunit
        // run next door.
        'deps' => [$demo . '-deps'],
        'group' => $demo,
        'tags' => ['backend', 'demo'],
        'seconds' => $seconds['php'],
    ];
    // A demo without an e2e duration is accepted by hand: it has neither a build step nor
    // an e2e step (the head of $demos).
    if (!isset($seconds['e2e'])) {
        continue;
    }
    $ownBuild = isset($seconds['build']);
    if ($ownBuild) {
        // The demo's frontend build, made once for its e2e and its cluster browser; in
        // the demo's group, because `test:e2e-full` next door takes the project down.
        $steps[] = [
            'id' => $demo . '-build',
            'command' => 'composer run test:e2e-build',
            'cwd' => 'demo/' . $demo,
            'stand' => $demo,
            'deps' => ['fe-build', $demo . '-deps'],
            'group' => $demo,
            'tags' => ['frontend', 'e2e', 'demo'],
            'seconds' => $seconds['build'],
        ];
    }
    $steps[] = [
        'id' => $demo . '-e2e',
        'command' => $ownBuild ? 'composer run test:e2e-prebuilt' : 'composer run test:e2e-full',
        'cwd' => 'demo/' . $demo,
        'stand' => $demo,
        'deps' => [$ownBuild ? $demo . '-build' : 'fe-build', $demo . '-deps'],
        'group' => $demo,
        'tags' => ['frontend', 'e2e', 'demo'],
        'seconds' => $seconds['e2e'],
        // Every part of either chain but `playwright test` is marked
        // `@no_additional_args`, so the tests a re-run names reach Playwright alone.
        'takesTests' => true,
    ];
}

// HIL-2927 appends component-stand-steps.php here once, with the Vue modal stand and its specs.
return $steps;
