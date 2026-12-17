<?php

declare(strict_types=1);

namespace Hilos\Core\Group;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\DeferredGroupSocketReplies;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\RtStaleness;

/**
 * GroupMembership - the framework rule that a group membership does not outlive the person behind a connection (HIL-1284).
 *
 * One rule rather than a concern of every group: a group addressed by a person was copied
 * without a way out more than once, and the next one would be too. So the rule hangs on the
 * change of person ({@see HilosConnectionActions::bindUser()}) and not on any group, and it
 * ends EVERY membership the connection held - a group needs to declare nothing to be covered.
 * The connection is let back in by whoever lets it in today: the bell by the client, the
 * profile sections by the page's answer for the new person.
 * The other half, a join the server makes for a group no browser can name, is {@see self::join()}.
 */
final class GroupMembership
{
    /**
     * @param string $acceptKey Connection being let in
     * @param string $group Full group name admitted by the server
     * @param SignalSourceInterface $source Agent letting the connection in
     * @param ?string $family Family whose selection changes with the join
     * @param ?Closure(?ConnectionOrderResult, ?string): void $complete Continuation of the exact server entry
     * @param ?DeferredGroupSocketReplies $socketReplies Replies explicitly produced for this family change
     * @throws InvalidArgumentException When the join cannot be named
     */
    public static function join(
        string $acceptKey, string $group, SignalSourceInterface $source, ?string $family = null, ?Closure $complete = null,
        ?DeferredGroupSocketReplies $socketReplies = null,
    ): void {
        $generation = self::generation($acceptKey);
        if ($generation === null) {
            $complete?->__invoke(null, null);
            return;
        }
        try {
            $operation = new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, $generation, $group, [], $family);
        } catch (PeerTransportException $failure) {
            throw new InvalidArgumentException($failure->getMessage(), previous: $failure);
        }
        self::request($acceptKey, $source, $operation, $complete, socketReplies: $socketReplies);
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $family Family the server is leaving
     * @param SignalSourceInterface $source Agent clearing the family
     * @param ?Closure(?ConnectionOrderResult, ?string): void $complete Continuation of the exact server entry
     * @param ?DeferredGroupSocketReplies $socketReplies Replies explicitly produced for this family change
     * @throws InvalidArgumentException When the operation cannot be named
     */
    public static function leaveFamily(
        string $acceptKey, string $family, SignalSourceInterface $source, ?Closure $complete = null,
        ?DeferredGroupSocketReplies $socketReplies = null,
    ): void {
        $generation = self::generation($acceptKey);
        if ($generation === null) {
            $complete?->__invoke(null, null);
            return;
        }
        try {
            $operation = new ConnectionsGroupOperation(ConnectionsOrderKind::LeaveGroupFamily, $generation, family: $family);
        } catch (PeerTransportException $failure) {
            throw new InvalidArgumentException($failure->getMessage(), previous: $failure);
        }
        self::request($acceptKey, $source, $operation, $complete, socketReplies: $socketReplies);
    }

    /**
     * @param string $acceptKey Original connection
     * @param SignalSourceInterface $source Agent initiating the operation
     * @param ConnectionsGroupOperation $operation Admitted operation on its original generation
     * @param ?Closure(?ConnectionOrderResult, ?string): void $complete Continuation of the exact request
     * @param ?Closure(): bool $current Whether the initiating attempt still owns the effect
     * @param ?DeferredGroupSocketReplies $socketReplies Replies explicitly produced for this family change
     * @throws InvalidArgumentException When the operation cannot be named
     */
    public static function request(
        string $acceptKey, SignalSourceInterface $source, ConnectionsGroupOperation $operation,
        ?Closure $complete = null, ?Closure $current = null, ?DeferredGroupSocketReplies $socketReplies = null,
    ): void {
        if ($acceptKey === '' || Hilos::$sr === null) {
            $complete?->__invoke(null, null);
            return;
        }
        Hilos::$sr->queueSignalEnvelope(new GroupOperationDispatch($source, $acceptKey, $operation, $complete, $current, $socketReplies));
    }

    /**
     * @param string $acceptKey Connection whose identity is being checked
     * @return ?int Generation from a readable row, absent until it can certify the identity
     */
    public static function generation(string $acceptKey): ?int
    {
        $connections = Hilos::$rt?->connectionsRegistry();
        if ($connections === null || RtStaleness::staleSince($connections->getCollectionName(), $acceptKey) !== null) {
            return null;
        }
        try {
            return ($connections[$acceptKey] ?? null)?->membershipGeneration;
        } catch (RtCollectionNotReadableException | RtActionsStateCollectionNullException) {
            return null;
        }
    }

    /**
     * Ends every group membership of one connection, everywhere it was written.
     *
     * The worker orders the previous generation's cutoff before later group requests.
     * The caller queues this after the identity write commits.
     *
     * @param string $acceptKey Connection whose person changed
     * @param int $throughMembershipGeneration Largest generation to remove
     * @throws InvalidArgumentException When the leave-all announcement cannot be named
     */
    public static function leaveAll(string $acceptKey, int $throughMembershipGeneration): void
    {
        if ($acceptKey === '') {
            return;
        }

        Hilos::$sr?->queueSignal(
            signalSource: new SignalSource(SignalSource::RT),
            signalType: new SignalType(SignalTypeConstants::GROUP_LEAVE_ALL),
            signalName: new SignalName(SignalTypeConstants::GROUP_LEAVE_ALL),
            signalData: new GroupLeaveAllSignalData([$acceptKey], throughMembershipGeneration: $throughMembershipGeneration),
        );
    }
}
