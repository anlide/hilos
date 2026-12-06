<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use DirectoryIterator;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Socket\DeliveryClass;
use PHPUnit\Framework\Attributes\TestWith;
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

        self::assertGreaterThanOrEqual(54, $count, 'Peer frame census is incomplete');
    }

    /**
     * @param array<string, string> $meta Declared delivery of the carried signal
     * @param DeliveryClass $agentClass Expected agent frame class
     * @param DeliveryClass $clientClass Expected browser frame class
     */
    #[TestWith([[], DeliveryClass::Request, DeliveryClass::Reliable])]
    #[TestWith([[SignalDelivery::META_KEY => 'unconfirmed'], DeliveryClass::Unguaranteed, DeliveryClass::Unguaranteed])]
    public function testPeerSignalFramesDeclareDelivery(array $meta, DeliveryClass $agentClass, DeliveryClass $clientClass): void
    {
        $agent = new PeerSignalDTO('a', 'b', 'reader', null, $this->signal(SignalTypeConstants::AGENT_SIGNAL, $meta));
        self::assertEquals(new PeerFrameDelivery($agentClass, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Agent]),
            $agent->frameDelivery());

        $client = new PeerClientSignalDTO('a', 'b', 'viewer', $this->signal(SignalTypeConstants::WS_USER, $meta));
        $fanout = new PeerClientFanoutDTO('a', $this->signal(SignalTypeConstants::WS_ALL, $meta));
        $clientDelivery = new PeerFrameDelivery($clientClass, PeerLane::Control, afterWrites: false, orderGroups: []);
        self::assertEquals($clientDelivery, $client->frameDelivery());
        self::assertEquals($clientDelivery, $fanout->frameDelivery());
    }

    /** An upload reservation uses its own declaration even when the signal is marked unconfirmed. */
    public function testUploadPortionDeclaresDelivery(): void
    {
        $this->assertOrderGroups(PeerSignalDTO::uploadPortionDelivery(), PeerSignalDTO::class . '::uploadPortionDelivery');
        $upload = new PeerSignalDTO('a', 'b', 'reader', null,
            $this->signal(SignalTypeConstants::FRAME_BINARY, [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value]),
            new UploadMemoryReservationData('window', 'portion', 1));
        $delivery = new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Data, afterWrites: false, orderGroups: []);
        self::assertEquals($delivery, PeerSignalDTO::uploadPortionDelivery());
        self::assertEquals($delivery, $upload->frameDelivery());
    }

    /**
     * @param string $type Type of signal carried by the frame
     * @param array<string, string> $meta Signal envelope metadata
     * @return SignalDTO Signal for a peer frame declaration
     */
    private function signal(string $type, array $meta): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType($type), new SignalName('progress'), new SignalData(), $meta);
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
