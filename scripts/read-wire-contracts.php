<?php

declare(strict_types=1);

use Hilos\Tests\CodeStyle\RootKind;
use Hilos\Tests\CodeStyle\Rule\WireContractCoverageRule;
use Hilos\Tests\CodeStyle\ScannedRoots;
use Hilos\Tests\CodeStyle\Throws\SourceIndex;

const WIRE_CONTRACT_READ_FAILED = 1;

$root = $argv[1] ?? dirname(__DIR__);
set_error_handler(
    static fn(int $severity, string $message, string $file, int $line): never => throw new ErrorException($message, 0, $severity, $file, $line),
    E_WARNING,
);

try {
    require dirname(__DIR__) . '/vendor/autoload.php';

    $roots = array_keys(array_filter(ScannedRoots::all($root), static fn(RootKind $kind): bool => $kind !== RootKind::Suite));
    $rule = WireContractCoverageRule::forRepository($root);
    ['addresses' => $addresses, 'violations' => $violations] = $rule->readDeclarations(SourceIndex::forRoots($root, $roots));
    if ($violations !== []) {
        foreach ($violations as $violation) {
            fwrite(STDERR, $violation->describe($rule->doc()) . PHP_EOL);
        }
        exit(WIRE_CONTRACT_READ_FAILED);
    }
    echo json_encode($addresses, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, "WIRE-CONTRACT PHP reader for {$root}: {$exception->getMessage()}" . PHP_EOL);
    exit(WIRE_CONTRACT_READ_FAILED);
}
