<?php

declare(strict_types=1);

// SCAFFOLD: HIL-2927 adds these steps to the suite with the Vue modal stand and its specs.
// The one-lane graph probe on 2026-12-29 measured 7.4 s for the build and 8.4 s for e2e.
// The duration hints round those measurements up to the next multiple of 5 s.
return [
    [
        'id' => 'stands-build',
        'command' => 'composer run test:framework:frontend:stands:build',
        'cwd' => '.',
        'stand' => 'frontend',
        'deps' => ['fe-build'],
        'group' => null,
        'tags' => ['framework', 'frontend'],
        'seconds' => 10,
    ],
    [
        'id' => 'stands-e2e',
        'command' => 'composer run test:framework:frontend:stands:e2e',
        'cwd' => '.',
        'stand' => 'component-stands',
        'deps' => ['stands-build'],
        'group' => null,
        'tags' => ['framework', 'frontend', 'e2e'],
        'seconds' => 10,
        'takesTests' => true,
        'downsStand' => true,
        'playwrightDir' => 'framework/frontend/stands/e2e',
    ],
];
