<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use DirectoryIterator;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks delivery declarations on the message types in the master-worker channel. */
final class WorkerMessageDeliveryDeclarationTest extends TestCase
{
    /** Every concrete worker message in the DTO directory must supply a delivery class. */
    public function testEveryConcreteWorkerMessageDeclaresDelivery(): void
    {
        $count = 0;
        foreach (new DirectoryIterator(dirname(__DIR__, 4) . '/backend/Socket/Worker/DTO') as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Hilos\\Socket\\Worker\\DTO\\' . $file->getBasename('.php');
            if (!is_subclass_of($class, WorkerDTO::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            self::assertInstanceOf(DeliveryClass::class, $class::delivery(), $class);
            ++$count;
        }

        self::assertGreaterThanOrEqual(45, $count, 'Worker message census is incomplete');
    }
}
