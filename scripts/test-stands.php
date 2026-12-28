<?php

declare(strict_types=1);

/**
 * The stands a test run raises, as a list instead of five spellings of the same teardown.
 *
 * `scripts/stand-teardown.php` knows HOW a stand is dropped and `scripts/down-stands.php`
 * is the command that walks them; this file only says WHO exists and in what order. A new
 * demo is an entry here, not an edit to anyone's control flow — the same split
 * `scripts/test-suite.php` already uses for steps.
 *
 * A stand is:
 *   id           the name it is called by, both in an argument and in the printed line.
 *   cwd          relative to the repository root; the compose command runs from there.
 *   composeFile  relative to `cwd`.
 *   project      the compose project name, read off the file's own `name:` line. This is
 *                what docker labels every container and network of the stand with, and
 *                therefore what the residue is looked up by. It ends with the suffix of the
 *                stand instance this process runs in (`scripts/stand-instance.php`), the way
 *                the `name:` line itself does, so a teardown never reaches another instance.
 *   mode         `project` drops the whole compose project; `profile` drops only the
 *                profiles named below and leaves the rest of the project standing.
 *   profiles     `profile` only: the compose profiles the stand's services sit behind. The
 *                services themselves are NOT listed: compose resolves them out of the file
 *                by these profiles, so one added to a profile is taken down without an edit
 *                here. Empty on a `project` stand, which owns its whole file.
 *   networks     `profile` only: the FULL docker names of the networks the stand owns, since
 *                the project label is shared with whatever else lives in the file. A network
 *                without its own `name:` is called the project name, an underscore and the
 *                key it carries in the file — hence
 *                `hilos-framework_hilos-framework-test-network` for the key
 *                `hilos-framework-test-network` at
 *                `framework/docker/docker-compose.yml:266`, with the instance suffix after
 *                the project part. Empty on a `project` stand, which
 *                finds its networks by project label.
 *   holdsDatabase whether the stand holds a database the collector must ask; false
 *                means there is nothing to ask, and is not the same as a database that
 *                failed to come up.
 */

require_once __DIR__ . '/stand-instance.php';

return [
    [
        'id' => 'framework',
        'cwd' => '.',
        'composeFile' => 'framework/docker/docker-compose.yml',
        'project' => 'hilos-framework' . standInstanceSuffix(),
        'mode' => 'profile',
        'profiles' => ['test'],
        'networks' => ['hilos-framework' . standInstanceSuffix() . '_hilos-framework-test-network'],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'frontend',
        'cwd' => '.',
        'composeFile' => 'framework/docker/docker-compose.frontend.yml',
        'project' => 'hilos-frontend' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => false,
    ],
    [
        'id' => 'component-stands',
        'cwd' => '.',
        'composeFile' => 'framework/docker/docker-compose.stands.yml',
        'project' => 'hilos-component-stands' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => false,
    ],
    [
        'id' => 'chat',
        'cwd' => 'demo/chat',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-chat-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'pmd',
        'cwd' => 'demo/pmd',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-pmd-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'roblox-game-server',
        'cwd' => 'demo/roblox-game-server',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-roblox-game-server-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'roblox-game-server-cluster',
        'cwd' => 'demo/roblox-game-server',
        'composeFile' => 'docker/docker-compose.cluster.yml',
        'project' => 'hilos-roblox-game-server-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'solar-system-model',
        'cwd' => 'demo/solar-system-model',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-solar-system-model-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'file-gallery-manager',
        'cwd' => 'demo/file-gallery-manager',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-file-gallery-manager-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'hilos-website',
        'cwd' => 'demo/hilos-website',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-hilos-website-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'file-gallery-manager-cluster',
        'cwd' => 'demo/file-gallery-manager',
        'composeFile' => 'docker/docker-compose.cluster.yml',
        'project' => 'hilos-file-gallery-manager-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'tasks',
        'cwd' => 'demo/tasks',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-tasks-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'polls',
        'cwd' => 'demo/polls',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-polls-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'binance-btc-tracker',
        'cwd' => 'demo/binance-btc-tracker',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-binance-btc-tracker-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'binance-btc-tracker-cluster',
        'cwd' => 'demo/binance-btc-tracker',
        'composeFile' => 'docker/docker-compose.cluster.yml',
        'project' => 'hilos-binance-btc-tracker-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'ecommerce-shop',
        'cwd' => 'demo/ecommerce-shop',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-ecommerce-shop-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'ecommerce-shop-cluster',
        'cwd' => 'demo/ecommerce-shop',
        'composeFile' => 'docker/docker-compose.cluster.yml',
        'project' => 'hilos-ecommerce-shop-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'ecommerce-shop-cluster-e2e',
        'cwd' => 'demo/ecommerce-shop',
        'composeFile' => 'docker/docker-compose.cluster-browser.yml',
        'project' => 'hilos-ecommerce-shop-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'online-testing',
        'cwd' => 'demo/online-testing',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-online-testing-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'online-testing-cluster',
        'cwd' => 'demo/online-testing',
        'composeFile' => 'docker/docker-compose.cluster.yml',
        'project' => 'hilos-online-testing-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'concert-tickets-cluster',
        'cwd' => 'demo/concert-tickets',
        'composeFile' => 'docker/docker-compose.cluster.yml',
        'project' => 'hilos-concert-tickets-cluster' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'preferans',
        'cwd' => 'demo/preferans',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-preferans-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
    [
        'id' => 'concert-tickets',
        'cwd' => 'demo/concert-tickets',
        'composeFile' => 'docker/docker-compose.test.yml',
        'project' => 'hilos-concert-tickets-test' . standInstanceSuffix(),
        'mode' => 'project',
        'profiles' => [],
        'networks' => [],
        'holdsDatabase' => true,
    ],
];
