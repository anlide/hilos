<?php

declare(strict_types=1);

return [
    'review' => [
        'cwd' => 'scripts',
        'command' => 'composer run test && claude -p "review the diff"',
    ],
    'lint' => ['command' => 'composer run lint', 'owner' => 'codex'],
    'nested' => ['command' => sprintf('%s %s', 'gemini', '-p'), 'label' => 'claude'],
];
