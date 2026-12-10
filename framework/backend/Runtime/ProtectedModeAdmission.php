<?php

declare(strict_types=1);

namespace Hilos\Runtime;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeStringIndex;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException as FrameworkLogicException;
use Hilos\Runtime\Row\RtRowCursor;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use LogicException;

/** Queue-time admission values, prepared once before a local notification visits its transports. */
final class ProtectedModeAdmission
{
    public private(set) bool $ready = false;

    private readonly StateProtectedModeRuntime $policy;

    private readonly ?RtRowValues $admitted;

    private readonly FreezeStringIndex $admittedByHash;
    private readonly FreezeStringIndex $circleByHash;

    /** @var list<string> Original distinct circle hashes in RT order */
    private array $circleRecipients = [];

    /**
     * @param ProtectedModeRuntime $view Rule as it stands when the notification is ordered
     * @param ?RtRowValues $circle Original photograph's immutable session list
     * @param ?Closure(Generator<int, ?int>): void $retire Shared budget owner for the temporary indexes
     */
    public function __construct(
        ProtectedModeRuntime $view,
        private readonly ?RtRowValues $circle,
        ?Closure $retire = null,
    ) {
        $this->policy = StateProtectedModeRuntime::create();
        $this->policy->phase = $view->phase;
        $this->policy->initiatorAcceptKey = $view->initiatorAcceptKey;
        $this->policy->initiatorSessionTokenHash = $view->browserInitiatorHash();
        $this->admitted = $view->windowHashValues(passes: false);
        $this->admittedByHash = new FreezeStringIndex($retire);
        $this->circleByHash = new FreezeStringIndex($retire);
        if ($retire !== null) {
            FreezePayloadRetirement::bind($this, $retire);
        }
    }

    /** Returns the admission indexes to the budget owner after the last local batch releases them. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->circleRecipients);
    }

    /**
     * @param ProtectedModeRuntime $view Current window
     * @return bool Whether pass admissions still use the captured values
     * @throws LogicException When a retained value has already closed
     */
    public function hasCurrentPassAdmissions(ProtectedModeRuntime $view): bool
    {
        $current = $view->windowHashValues(passes: false);

        return $this->admitted === $current
            || ($this->admitted !== null && $current !== null && $this->admitted->reader()->sharesValueWith($current->reader()));
    }

    /**
     * @param bool $splitReads Whether the freeze owner meters each read below the hash boundary
     * @return Generator<int, RtWork, int, void> Original membership indexes prepared from immutable list pages
     * @throws InvalidFormatException When stored pages are not session hashes
     * @throws LogicException When a retained value has already closed
     */
    public function build(bool $splitReads = true): Generator
    {
        if ($this->ready) {
            return;
        }
        yield from self::index($this->admitted, $this->admittedByHash, $splitReads);
        yield from self::index($this->circle, $this->circleByHash, $splitReads, function (string $hash): void {
            $this->circleRecipients[] = $hash;
        });
        $this->ready = true;
    }

    /**
     * @return iterable<string> Circle recipients in their original order
     * @throws FrameworkLogicException When the plan has not finished preparing
     */
    public function circleRecipients(): iterable
    {
        if (!$this->ready) {
            throw new FrameworkLogicException('Protected-mode admission preparation is incomplete');
        }

        return $this->circleRecipients;
    }

    /**
     * The canonical policy still decides every phase and identity. Its admission scans receive
     * at most one original candidate from each index and retain their hash_equals comparison.
     *
     * @param ?string $acceptKey Original connection's accept key
     * @param ?string $sessionTokenHash Session hash it carries at its guarded visit
     * @return bool Whether the captured rule locks this connection out
     * @throws FrameworkLogicException When a caller visits a target before completing preparation
     */
    public function locksOut(?string $acceptKey, ?string $sessionTokenHash): bool
    {
        if (!$this->ready) {
            throw new FrameworkLogicException('Protected-mode admission preparation is incomplete');
        }
        $this->policy->admittedSessionTokenHashes = $sessionTokenHash !== null && $this->admittedByHash->contains($sessionTokenHash)
            ? [$sessionTokenHash] : [];
        $this->policy->circleSessionTokenHashes = $sessionTokenHash !== null && $this->circleByHash->contains($sessionTokenHash)
            ? [$sessionTokenHash] : [];
        return $this->policy->locksOut($acceptKey, $sessionTokenHash);
    }

    /**
     * @param ?RtRowValues $values Original list, absent while its field holds the empty default
     * @param FreezeStringIndex $index Exact destination membership
     * @param bool $splitReads Whether the caller meters each cursor read
     * @param ?Closure(string): void $firstSeen Records a newly indexed circle recipient
     * @return Generator<int, RtWork, int, void> Reads and indexes one portion at a time
     * @throws InvalidFormatException When stored pages are not session hashes
     * @throws LogicException When a retained value has already closed
     */
    private static function index(?RtRowValues $values, FreezeStringIndex $index, bool $splitReads, ?Closure $firstSeen = null): Generator
    {
        if ($values === null) {
            return;
        }
        $entries = $values->reader()->entries();
        while (true) {
            $read = self::nextHash($entries);
            $hash = $splitReads ? yield from $read : RtRowValues::completed($read);
            if ($hash === null) {
                return;
            }
            $insertion = $index->include($hash);
            foreach ($insertion as $bytes) {
                yield new RtWork($bytes);
            }
            if (!$insertion->getReturn()) {
                $firstSeen?->__invoke($hash);
            }
        }
    }

    /**
     * @param RtRowCursor $entries Position in one retained list
     * @return Generator<int, RtWork, int, ?string> Next session hash, or null at the end
     * @throws InvalidFormatException When stored pages are not session hashes
     * @throws LogicException When a retained value has already closed
     */
    private static function nextHash(RtRowCursor $entries): Generator
    {
        $entry = yield from $entries->advance();
        if ($entry === null) {
            return null;
        }
        $text = $entry->value->reader()->text();
        $hash = '';
        while (($part = yield from $text->advance()) !== null) {
            $hash .= $part;
        }

        return $hash;
    }
}
