<?php

declare(strict_types=1);

namespace Hilos\DataExport;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Daemon\DeferredGroupSocketReplies;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Router\SignalSourceInterface;

/** The per-person group for changes to a data export. */
final class DataExportGroup
{
    /** Name the group answers to, and the head of every full name. */
    public const string NAME = 'hilos_data_export';

    /** Group-name prefix; the person's user id is appended. */
    public const string PREFIX = self::NAME . ':';

    /**
     * Builds the group name of a person.
     *
     * @param int $userId Person whose surface it is
     * @return string Group name the person's connections join
     */
    public static function forUser(int $userId): string
    {
        return self::PREFIX . $userId;
    }

    /**
     * @param string $acceptKey WebSocket accept key of the subscribing connection
     * @param int $userId Person the connection may export for
     * @param SignalSourceInterface $source Agent admitting this membership
     * @param ?Closure(?ConnectionOrderResult, ?string): void $complete Continuation of this exact family change
     * @param ?DeferredGroupSocketReplies $socketReplies Replies explicitly produced for this family change
     * @throws InvalidArgumentException When the join cannot be named
     */
    public static function join(
        string $acceptKey, int $userId, SignalSourceInterface $source, ?Closure $complete = null,
        ?DeferredGroupSocketReplies $socketReplies = null,
    ): void {
        GroupMembership::join($acceptKey, self::forUser($userId), $source, self::NAME, $complete, $socketReplies);
    }

    /**
     * Ends the membership of the Access closed card ({@see AbstractAgent::sendHandshakeResponse()}).
     *
     * @param string $acceptKey Connection leaving its previous export group
     * @param SignalSourceInterface $source Session holder announcing the leave
     * @param ?Closure(?ConnectionOrderResult, ?string): void $complete Continuation of this exact family change
     * @param ?DeferredGroupSocketReplies $socketReplies Replies explicitly produced for this family change
     * @throws InvalidArgumentException When the operation cannot be named
     */
    public static function leave(
        string $acceptKey, SignalSourceInterface $source, ?Closure $complete = null, ?DeferredGroupSocketReplies $socketReplies = null,
    ): void {
        GroupMembership::leaveFamily($acceptKey, self::NAME, $source, $complete, $socketReplies);
    }
}
