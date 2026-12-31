<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Closure;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Utils\Helpers\RandomHelper;
use InvalidArgumentException;
use Random\RandomException;

/** The file identity and last confirmed snapshot of this master. */
final class LocalVoterSet
{
    private const int FILE_ID_BYTES = 16;

    /**
     * @param string $fileId Identity kept through every publication of this file
     * @param ?VoterSetState $state Last confirmed snapshot, absent before the first publication
     * @param VoterSetStore $store Store serving this local identity
     */
    private function __construct(public readonly string $fileId, private ?VoterSetState $state, private VoterSetStore $store = new VoterSetStore())
    {
    }

    /**
     * Compensates for a previous process stopping after rename but before a confirmed directory sync.
     * An absent file leaves only the newly minted identity in memory.
     *
     * @param ?Closure(string, string, Closure): mixed $run Replacement filesystem operation runner for tests
     * @param ?Closure(): string $mintFileId Replacement secure entropy source for tests
     * @return self Prepared state carried from boot to consensus
     * @throws EnvException When the daemon log path cannot be read
     * @throws FileReadException When the file is invalid or its absence cannot be established
     * @throws FileWriteException When the recovered file cannot be written or synchronized
     * @throws FileMoveException When the recovered file cannot be replaced
     * @throws RandomException When the secure source cannot mint an identity for an absent file
     */
    public static function restore(?Closure $run = null, ?Closure $mintFileId = null): self
    {
        $store = new VoterSetStore();
        $state = $store->load();
        if ($state === null) {
            return new self($mintFileId !== null ? $mintFileId() : RandomHelper::secureHex(self::FILE_ID_BYTES), null, $store);
        }

        $store->save($state, $run);
        return new self($state->fileId, $state, $store);
    }

    /** @return ?VoterSetState Last confirmed snapshot, absent before the first publication */
    public function state(): ?VoterSetState
    {
        return $this->state;
    }

    /**
     * @param int $term Current term to save
     * @param ?VoterPair $vote Vote to save in this term
     * @param VoterSetRecord $record Voter record to save
     * @param ?Closure(string, string, Closure): mixed $run Replacement filesystem operation runner for tests
     * @throws InvalidArgumentException When the requested snapshot is inconsistent
     * @throws EnvException When the daemon log path cannot be read
     * @throws FileWriteException When the new snapshot cannot be written or synchronized
     * @throws FileMoveException When the completed temporary file cannot replace the snapshot
     */
    public function save(int $term, ?VoterPair $vote, VoterSetRecord $record, ?Closure $run = null): void
    {
        $state = new VoterSetState($this->fileId, $term, $vote, $record);
        $this->store->save($state, $run);
        $this->state = $state;
    }
}
