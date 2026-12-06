<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Router;

use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterMeasurementsSignalData;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class FrameworkSignalDeliveryTest extends TestCase
{
    /** @var array<class-string<UnconfirmedSignalData>, string> Why the next signal replaces a lost one */
    private const array UNCONFIRMED = [
        DaemonMasterMeasurementsSignalData::class => 'The next measurement carries a fresh, complete snapshot.',
    ];

    /** Each unconfirmed framework payload must have a reason in the snapshot. */
    public function testUnconfirmedFrameworkSignalTypesMatchTheSnapshot(): void
    {
        $root = dirname(__DIR__, 4) . '/backend/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        $unconfirmed = [];
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php' || $file->getPathname() === $root . 'Bootstrap/phpunit.php') {
                continue;
            }

            $class = 'Hilos\\' . str_replace(DIRECTORY_SEPARATOR, '\\', substr($file->getPathname(), strlen($root), -4));
            if (class_exists($class) && is_subclass_of($class, SignalDataInterface::class) && is_subclass_of($class, UnconfirmedSignalData::class)) {
                $unconfirmed[] = $class;
            }
        }

        self::assertEqualsCanonicalizing(array_keys(self::UNCONFIRMED), $unconfirmed);
        foreach (self::UNCONFIRMED as $class => $reason) {
            self::assertNotSame('', trim($reason), $class);
        }
    }
}
