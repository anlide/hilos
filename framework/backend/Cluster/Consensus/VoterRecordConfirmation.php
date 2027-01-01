<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

/**
 * Which masters have answered their leader that they saved its voter record.
 *
 * One count belongs to one leadership and one record, in the memory of the leader's process: the next
 * leader writes the record in its own term and counts anew, and so does a leader that changes the
 * voter set, for the record of the change. Only answers to the leader and its own save are entered
 * here, never what the membership topic says about a master. The leader judges an answer before it
 * is entered.
 */
final class VoterRecordConfirmation
{
    /** @var array<string, string> Masters that saved the record, by the identity of their file */
    private array $saved = [];

    /** @var array<string, true> Masters whose request has no outcome yet */
    private array $open = [];

    /**
     * @param VoterSetRecord $record Record the leader wrote in its own term
     * @param list<string> $recipients Masters to ask, by name, the leader among them or not
     */
    public function __construct(
        public readonly VoterSetRecord $record,
        public readonly array $recipients,
    ) {
    }

    /**
     * @param string $nodeId Master that has the record on disk
     * @param string $fileId Identity of the file that holds it
     */
    public function noteSaved(string $nodeId, string $fileId): void
    {
        $this->saved[$fileId] = $nodeId;
    }

    /** @param string $nodeId Master whose request is about to be sent */
    public function noteAsked(string $nodeId): void
    {
        $this->open[$nodeId] = true;
    }

    /** @param string $nodeId Master whose request ended, whatever the outcome */
    public function noteEnded(string $nodeId): void
    {
        unset($this->open[$nodeId]);
    }

    /**
     * @param string $nodeId Master with a live link
     * @param string $fileId Identity of the file it has now
     * @return bool Whether to ask it: this file has not confirmed the record and no request to the master is open
     */
    public function owes(string $nodeId, string $fileId): bool
    {
        return !isset($this->saved[$fileId]) && !isset($this->open[$nodeId]);
    }

    /** @return list<string> Voters of the record that saved it, without the masters whose file it does not name */
    public function savedVoterIds(): array
    {
        $saved = array_filter($this->record->voters, fn (VoterPair $pair): bool => ($this->saved[$pair->fileId] ?? null) === $pair->nodeId);
        return array_column($saved, 'nodeId');
    }

    /** @return bool Whether a majority of the record's full voter list has saved it */
    public function isAccepted(): bool
    {
        return count($this->savedVoterIds()) >= $this->record->quorumSize();
    }
}
