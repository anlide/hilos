<?php

declare(strict_types=1);

use Hilos\Testing\TimeLimit\TestTimeLimitRegistry;

require dirname(__DIR__) . '/vendor/autoload.php';

const TIME_LIMIT_INVALID_INPUT = 2;

if (count($argv) !== 3) {
    fwrite(STDERR, "Usage: php scripts/check-phpunit-time-limits.php BASE.json HEAD.json\n");
    exit(TIME_LIMIT_INVALID_INPUT);
}

try {
    $base = TestTimeLimitRegistry::fromFile($argv[1]);
    $head = TestTimeLimitRegistry::fromFile($argv[2]);
} catch (UnexpectedValueException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(TIME_LIMIT_INVALID_INPUT);
}

$baseLimits = $base->limits();
$headLimits = $head->limits();
$status = 0;
foreach (array_keys($baseLimits + $headLimits) as $project) {
    $baseTests = $baseLimits[$project] ?? [];
    $headTests = $headLimits[$project] ?? [];
    foreach (array_keys($baseTests + $headTests) as $testId) {
        $before = $base->secondsFor((string) $project, (string) $testId);
        $after = $head->secondsFor((string) $project, (string) $testId);
        if ($after === $before || $after === $before + TestTimeLimitRegistry::STEP_SECONDS) {
            continue;
        }

        fwrite(STDERR, sprintf("%s %s %d -> %d seconds\n", $project, $testId, $before, $after));
        $status = 1;
    }
}

exit($status);
