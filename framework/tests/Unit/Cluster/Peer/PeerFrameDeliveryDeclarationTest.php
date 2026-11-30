<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use DirectoryIterator;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerOrderGroup;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks delivery declarations for the peer frame types discovered through the PSR-4 layout. */
final class PeerFrameDeliveryDeclarationTest extends TestCase
{
    /** Every concrete frame in the DTO directory must supply a complete declaration. */
    public function testEveryConcretePeerFrameDeclaresDelivery(): void
    {
        $count = 0;
        foreach (new DirectoryIterator(dirname(__DIR__, 4) . '/backend/Cluster/Peer/DTO') as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Hilos\\Cluster\\Peer\\DTO\\' . $file->getBasename('.php');
            if (!class_exists($class) || !is_subclass_of($class, PeerDTO::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $this->assertOrderGroups($class::delivery(), $class);
            ++$count;
        }

        self::assertGreaterThanOrEqual(60, $count, 'Peer frame census is incomplete');
    }

    /** Upload portions have a separate declaration on the ordinary signal frame type. */
    public function testUploadPortionDeclaresDelivery(): void
    {
        $this->assertOrderGroups(PeerSignalDTO::uploadPortionDelivery(), PeerSignalDTO::class . '::uploadPortionDelivery');
    }

    /**
     * @param PeerFrameDelivery $delivery Declaration returned by the frame type
     * @param string $source Frame type or variant to identify in a failure
     */
    private function assertOrderGroups(PeerFrameDelivery $delivery, string $source): void
    {
        self::assertTrue(array_is_list($delivery->orderGroups), "$source must declare a list of order groups");
        $seen = [];
        foreach ($delivery->orderGroups as $group) {
            self::assertInstanceOf(PeerOrderGroup::class, $group, $source);
            self::assertArrayNotHasKey($group->value, $seen, "$source repeats the $group->value order group");
            $seen[$group->value] = true;
        }
    }
}
