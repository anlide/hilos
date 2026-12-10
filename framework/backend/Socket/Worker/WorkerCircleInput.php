<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Topic\FreezeJsonReader;
use Hilos\Cluster\Peer\Topic\FreezeJsonReaderContainer;
use Hilos\Cluster\Peer\Topic\FreezeJsonScan;
use Hilos\Cluster\Peer\Topic\FreezePartData;
use Hilos\Cluster\Peer\Topic\FreezeWireShape;
use Hilos\Constants\AgentConstants;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\WorkerCirclePhoto;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;

/** One logical photograph on its original worker connection. */
final class WorkerCircleInput
{
    public ?EventLoopTimer $timer = null;
    public ?WorkerCirclePhoto $photo = null;
    public int $nextPart = 0;
    private ?FreezeJsonReaderContainer $root;
    private ?FreezeJsonReader $reader;

    /**
     * @param int $deadlineAtMs Original deadline for the request
     * @param Closure(Generator<int, ?int>): void $retire Work owner that releases the assembled storage
     * @param ?ProtectedModeQuiesceData $standaloneFreeze Exact local freeze when the original part arrived
     */
    public function __construct(
        public readonly int $deadlineAtMs,
        Closure $retire,
        public readonly ?ProtectedModeQuiesceData $standaloneFreeze = null,
    ) {
        $this->root = new FreezeJsonReaderContainer(FreezeWireShape::WorkerCircle, true, $retire);
        $this->reader = new FreezeJsonReader($this->root);
    }

    /**
     * @param WorkerProtectedModeCircleDTO $part Next part accepted from the original IPC
     * @return Generator<int, FreezeJsonScan|int> Work before decoding bytes, reading tokens and closing the part
     * @throws PeerTransportException When this part cannot continue or finish the photograph
     */
    public function receive(WorkerProtectedModeCircleDTO $part): Generator
    {
        yield FreezePartData::decodedLength($part->data);
        yield from $this->reader->feed(FreezePartData::decode($part->data));
        yield 0;
        ++$this->nextPart;
        if ($part->last) {
            $photo = $this->reader->finish();
            if (!$photo instanceof WorkerCirclePhoto) {
                throw new PeerTransportException('Worker circle body did not close a photograph');
            }
            $this->photo = $photo;
            $this->reader = null;
            $this->root = null;
        }
    }

    /** @return ?string Known initiator of an incomplete or complete request */
    public function sender(): ?string
    {
        $type = $this->photo?->initiatorAgentType ?? $this->root?->field(ProtectedModeCircleSignalData::initiatorAgentType);
        if (!is_string($type)) {
            return null;
        }
        $index = $this->photo?->initiatorAgentIndex ?? $this->root?->field(ProtectedModeCircleSignalData::initiatorAgentIndex);

        return is_int($index) ? $type . AgentConstants::ID_SEPARATOR . $index : $type;
    }

    /** @return Generator<int, int> Paid release of the suspended string and validated storage */
    public function retire(): Generator
    {
        yield 0;
        $this->timer?->close();
        $this->timer = null;
        if ($this->reader !== null) {
            yield from $this->reader->retireString();
            $this->reader = null;
            $this->root = null;
        }
        $this->photo = null;
    }
}
