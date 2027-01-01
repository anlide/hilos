<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Hilos;
use PHPUnit\Framework\Assert;

/** Masters of a scripted network that keep real voter files, each in a directory of its own that outlives its restarts. */
trait ScriptedVoterMasters
{
    private const array INITIAL = ['a', 'b', 'c'];

    private ScriptedPeerNetwork $network;
    private string $directory;

    /** @param ?string $root Where to keep the directories of the nodes, or null for the system's temporary directory */
    private function openNetwork(?string $root = null): void
    {
        $this->directory = tempnam($root ?? sys_get_temp_dir(), 'hilos-voter-assembly');
        unlink($this->directory);
        mkdir($this->directory);
        $this->network = new ScriptedPeerNetwork();
    }

    private function closeNetwork(): void
    {
        $this->network->close();
        foreach (glob($this->directory . '/*') as $directory) {
            array_map(unlink(...), glob($directory . '/*'));
            rmdir($directory);
        }
        rmdir($this->directory);
    }

    /**
     * @param list<string> $names Initial configuration of this master
     * @param list<string> $capabilities Capabilities the master advertises for placement
     */
    private function addMaster(string $node, array $names = self::INITIAL, array $capabilities = []): void
    {
        $directory = $this->nodeDirectory($node);
        $this->network->addNode($node, capabilities: $capabilities, logFile: $directory . '/diagnostics.log',
            stateDirectory: $directory, initialVoters: $names);
    }

    private function nodeDirectory(string $node): string
    {
        $directory = $this->directory . '/' . $node;
        mkdir($directory);
        return $directory;
    }

    private function diagnostics(string $node): string
    {
        return file_get_contents($this->directory . '/' . $node . '/diagnostics.log');
    }

    private function state(string $node): ?VoterSetState
    {
        return $this->network->within($node, static fn () => new VoterSetStore()->load());
    }

    private function coordinator(string $node): ClusterCoordinator
    {
        return $this->network->within($node, static fn () => Hilos::$cluster->leadership());
    }

    private function tick(string $node, float $now): void
    {
        $this->network->within($node, fn () => $this->coordinator($node)->tick($now));
    }

    /** @return list<VoterPair> Pairs announced by these masters, in the supplied order */
    private function pairs(string ...$nodes): array
    {
        return array_map(fn (string $node): VoterPair => new VoterPair($node, $this->network->server($node)->localVoting()->fileId), $nodes);
    }

    private function save(string $node, VoterSetRecord $record, int $term, ?VoterPair $vote = null): void
    {
        $this->network->within($node, function () use ($node, $record, $term, $vote): void {
            $this->coordinator($node)->persistVoterSet($term, $vote, $record);
            Assert::assertFalse($this->coordinator($node)->voterSetFailed());
            $this->network->server($node)->publishLocalVoting();
        });
    }
}
