<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\HilosException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** Prepared master files for fixtures that build a server past the boot module. */
final class PeerTestVoting
{
    /**
     * @param string $nodeId Owner of the simulated voter file
     * @param int $currentTerm Term saved beside the record
     * @param int $recordTerm Term that authored the record
     * @param ?list<string> $voters Ordered names in the saved set, or just the owner
     * @return LocalVoterSet Prepared local file
     */
    public static function local(string $nodeId, int $currentTerm = 0, int $recordTerm = 0, ?array $voters = null): LocalVoterSet
    {
        $pairs = array_map(static fn (string $name): VoterPair => new VoterPair($name, self::fileId($name)), $voters ?? [$nodeId]);
        $fileId = self::fileId($nodeId);
        $record = new VoterSetRecord($recordTerm, VoterSetRecord::FIRST_RECORD_NUMBER, $pairs, null);
        $state = new VoterSetState($fileId, $currentTerm, null, $record);
        $local = new ReflectionClass(LocalVoterSet::class)->newInstanceWithoutConstructor();
        new ReflectionMethod(LocalVoterSet::class, '__construct')->invoke($local, $fileId, $state);
        return $local;
    }

    /**
     * Starts the model after every initial master has been observed saving the first set.
     * Each coordinator writes to its own file even when several share one test process.
     *
     * @param ClusterConsensusConfig $config Election timings and fixture voter names
     * @param ConsensusMesh $mesh Live peers or their deterministic model
     * @param LeadershipObserver $observer Observer whose transitions the model exercises
     * @param ?Closure(HilosException): void $onFailure Optional fake process departure for failure tests
     * @param int $savedTerm Positive author term when starting after the first election
     * @return ClusterCoordinator Coordinator with an isolated, saved record
     */
    public static function coordinator(
        ClusterConsensusConfig $config, ConsensusMesh $mesh, LeadershipObserver $observer, ?Closure $onFailure = null, int $savedTerm = 0,
    ): ClusterCoordinator {
        $names = $config->masterSet;
        sort($names, SORT_STRING);
        $prepared = self::local($config->selfNodeId, $savedTerm, $savedTerm, $names);
        $local = $mesh instanceof PeerServer ? new ReflectionProperty(PeerServer::class, 'localVoterSet')->getValue($mesh) : null;
        $local ??= $prepared;
        $directory = tempnam(sys_get_temp_dir(), 'hilos-test-voters');
        unlink($directory);
        mkdir($directory);
        register_shutdown_function(static function () use ($directory): void {
            array_map(unlink(...), glob($directory . '/*'));
            rmdir($directory);
        });
        $store = new VoterSetStore($directory);
        new ReflectionProperty(LocalVoterSet::class, 'store')->setValue($local, $store);
        $local->save($savedTerm, null, $prepared->state()->record);
        $coordinator = new ClusterCoordinator($config, $mesh, $observer, $local, $onFailure ?? static function (HilosException $failure): never {
            throw $failure;
        });
        new ReflectionProperty(ClusterCoordinator::class, 'firstAssemblyComplete')->setValue($coordinator, true);
        new ReflectionProperty(ClusterCoordinator::class, 'voterElectionsObserved')->setValue($coordinator, true);
        return $coordinator;
    }

    /**
     * Gives a follower that has just polled the consent it asked for, and then the votes of its campaign.
     *
     * @param ClusterCoordinator $candidate Master whose election timer has expired
     * @param int $term Term the test expects it to stand in, which the helper never reads from the candidate
     * @param string ...$voters Enough voters to make a majority with the candidate
     */
    public static function elect(ClusterCoordinator $candidate, int $term, string ...$voters): void
    {
        foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
            foreach ($voters as $voter) {
                $candidate->onVoteReply(self::reply($candidate, $term, $voter, $stage));
            }
        }
    }

    /**
     * @param ClusterCoordinator $candidate Master whose saved record the attempt stands on
     * @param int $term Term the voter was asked about
     * @param string $voter Voter that answers
     * @param VoteStage $stage Stage of the request answered
     * @param bool $granted Whether the voter consents
     * @param ?int $voterTerm Voter's own term, or null for one that has followed every earlier term
     * @return PeerVoteReplyDTO Answer to that attempt
     */
    public static function reply(
        ClusterCoordinator $candidate, int $term, string $voter, VoteStage $stage = VoteStage::Election, bool $granted = true,
        ?int $voterTerm = null,
    ): PeerVoteReplyDTO {
        $record = $candidate->voterRecord();
        return new PeerVoteReplyDTO(
            $voterTerm ?? ($stage === VoteStage::Poll ? $term - 1 : $term), $granted, $voter, $stage, $term, $record->term, $record->number,
        );
    }

    /**
     * @param ClusterCoordinator $voter Master asked, whose saved record the candidate shares
     * @param int $term Term the candidate asks about
     * @param string $candidate Master that asks
     * @param VoteStage $stage What it asks for
     * @return PeerRequestVoteDTO Request of a candidate with the same record
     */
    public static function request(
        ClusterCoordinator $voter, int $term, string $candidate, VoteStage $stage = VoteStage::Election,
    ): PeerRequestVoteDTO {
        return new PeerRequestVoteDTO($term, $candidate, $stage, $voter->voterRecord());
    }

    /** @return ?MembershipVoting Master fact or the slave's null field */
    public static function forRole(string $nodeId, NodeRole $role = NodeRole::Master): ?MembershipVoting
    {
        return $role === NodeRole::Master ? MembershipVoting::fromLocal(self::local($nodeId), [$nodeId]) : null;
    }

    /**
     * @param NodeIdentity $identity Identity the server will advertise
     * @return array{localVoterSet: ?LocalVoterSet, initialVoters: list<string>, stopAfterVoterSetFailure: Closure} Startup facts of the fixture
     */
    public static function startup(NodeIdentity $identity): array
    {
        return self::startupFor($identity->nodeId, $identity->role);
    }

    /**
     * @param string $nodeId Owner of the simulated voter file
     * @param NodeRole $role Role the server advertises
     * @return array{localVoterSet: ?LocalVoterSet, initialVoters: list<string>, stopAfterVoterSetFailure: Closure} Startup facts of the fixture
     */
    public static function startupFor(string $nodeId, NodeRole $role = NodeRole::Master): array
    {
        return [
            'localVoterSet' => $role === NodeRole::Master ? self::local($nodeId) : null,
            'initialVoters' => $role === NodeRole::Master ? [$nodeId] : [],
            'stopAfterVoterSetFailure' => static function (HilosException $failure): never {
                throw $failure;
            },
        ];
    }

    /**
     * @param string $nodeId Owner of the simulated voter file
     * @return string Stable file identity across transport replacements
     */
    public static function fileId(string $nodeId): string
    {
        return substr(hash('sha256', $nodeId), 0, 32);
    }
}
