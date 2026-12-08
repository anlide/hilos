<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use SplQueue;
use Throwable;

/** Local handoffs ahead of ordinary file actions in one direction of an exact node session. */
final class PeerUploadFileOrder
{
    /** @var array<string, int> Unfinished portions for each file */
    private array $pending = [];
    /** @var array<string, SplQueue<array{int, Closure(bool): void}>> Ordinary actions in arrival order */
    private array $waiting = [];
    /** @var array<int, array{int, PeerFrameReply}> Bytes and browser correlations still waiting behind RT on this session */
    private array $unnumbered = [];
    private int $waitingBytes = 0;
    private bool $closed = false;

    /**
     * @param PeerCleanup $cleanup Master's shared allowance for ready and abandoned queues
     * @param string $nodeId Original destination of a turn awaiting numbering
     */
    public function __construct(private readonly PeerCleanup $cleanup, private readonly string $nodeId)
    {
    }

    /**
     * @param PeerSignalDTO $frame Ordinary signal on its selected route
     * @return ?string Composite file key for an action that can replace or remove its declaration
     */
    public static function actionFile(PeerSignalDTO $frame): ?string
    {
        $action = $frame->signal->data;
        if ($frame->agentType !== HilosAgentType::HILOS_UPLOADS || $frame->signal->signalType->getType() !== SignalTypeConstants::ACTION
            || !$action instanceof WebSocketActionSignalDTO
            || !in_array($action->action, [HilosSignalConstants::HILOS_UPLOAD_CANCEL, HilosSignalConstants::HILOS_UPLOAD_INIT], true)) {
            return null;
        }
        $id = $action->data[HilosUpload::clientUploadId] ?? null;
        return is_string($id) ? HilosUpload::keyFor($action->acceptKey, $id) : null;
    }

    /**
     * @param int $bytes Encoded action or retained correlation sharing this direction's allowance
     * @return bool Whether the live session reserved the bytes
     */
    public function holdBytes(int $bytes): bool
    {
        if ($this->closed || $bytes > PeerSession::RESEND_LIMIT_BYTES - $this->waitingBytes) {
            return false;
        }
        $this->waitingBytes += $bytes;
        return true;
    }

    /** @param int $bytes Original charge whose action or correlation has left the queue */
    public function releaseBytes(int $bytes): void
    {
        $this->waitingBytes -= $bytes;
    }

    /** @param string $file Connection and upload id of one admitted portion */
    public function begin(string $file): void
    {
        $this->pending[$file] = ($this->pending[$file] ?? 0) + 1;
    }

    /** @param string $file File whose portion reached its destination or was finally discarded */
    public function finish(string $file): void
    {
        if ($this->closed || --$this->pending[$file] !== 0) {
            return;
        }
        unset($this->pending[$file]);
        if (isset($this->waiting[$file])) {
            $this->cleanup->start(fn (): bool => $this->advance($file));
        }
    }

    /**
     * @param string $file File named by the action
     * @param PeerSignalDTO $frame Action whose encoded bytes occupy this wait
     * @param Closure(bool): void $deliver True when ready for delivery, false when the session discards the queued action
     * @return ?PeerSendAdmission Null when the ordinary path can proceed now
     */
    public function defer(string $file, PeerSignalDTO $frame, Closure $deliver): ?PeerSendAdmission
    {
        if (!isset($this->pending[$file]) && !isset($this->waiting[$file])) {
            return null;
        }
        $json = $frame->toJson();
        $bytes = strlen($json);
        if ($json === PeerSignalDTO::JSON_ENCODING_FAILURE || !$this->holdBytes($bytes)) {
            return PeerSendAdmission::Refused;
        }
        ($this->waiting[$file] ??= new SplQueue())->enqueue([$bytes, $deliver]);
        return PeerSendAdmission::Accepted;
    }

    /**
     * @param PeerFrameReply $reply Browser refusal until the turn enters numbered admission
     * @param int $bytes Size of the packed action waiting in the RT stream
     * @param Closure(): void $write Ordinary admission on the session's current writer
     * @return ?Closure(): void The turn that transfers the correlation to numbered admission, or null when full
     */
    public function awaitNumbering(PeerFrameReply $reply, int $bytes, Closure $write): ?Closure
    {
        if (!$this->holdBytes($bytes)) {
            return null;
        }
        $id = spl_object_id($reply);
        $this->unnumbered[$id] = [$bytes, $reply];
        return function () use ($id, $bytes, $write): void {
            if ($this->closed) {
                return;
            }
            unset($this->unnumbered[$id]);
            $this->releaseBytes($bytes);
            $write();
        };
    }

    /**
     * @param string $file Queue whose oldest action is now eligible
     * @return bool Whether another action remains in this queue
     */
    private function advance(string $file): bool
    {
        if (!isset($this->waiting[$file]) || isset($this->pending[$file])) {
            return false;
        }
        [$bytes, $deliver] = $this->waiting[$file]->dequeue();
        $this->releaseBytes($bytes);
        $more = !$this->waiting[$file]->isEmpty();
        if (!$more) {
            unset($this->waiting[$file]);
        }
        try {
            $deliver(!$this->closed);
        } catch (Throwable $failure) {
            if ($more && !$this->closed) {
                $this->cleanup->schedule(fn (): bool => $this->advance($file));
            }
            throw $failure;
        }
        return $more;
    }

    /** Abandon this generation's action turns without handing one to a later generation. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->waiting !== [] || $this->pending !== [] || $this->unnumbered !== []) {
            $this->cleanup->discard($this->discardNext(...));
        }
    }

    /** @return bool Whether the ended session has more local file state or action refusals to retire */
    private function discardNext(): bool
    {
        try {
            $id = array_key_first($this->unnumbered);
            if ($id !== null) {
                [$bytes, $reply] = $this->unnumbered[$id];
                unset($this->unnumbered[$id]);
                $this->releaseBytes($bytes);
                if (!$this->cleanup->terminal) {
                    $reply->reportUnwritten($this->nodeId, null);
                }
            } else {
                $file = array_key_first($this->waiting) ?? array_key_first($this->pending);
                if ($file === null) {
                    return false;
                }
                unset($this->pending[$file]);
                $this->advance($file);
            }
        } catch (Throwable $failure) {
            $this->cleanup->discard($this->discardNext(...));
            throw $failure;
        }
        return $this->waiting !== [] || $this->pending !== [] || $this->unnumbered !== [];
    }
}
