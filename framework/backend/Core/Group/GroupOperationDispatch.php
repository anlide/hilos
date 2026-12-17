<?php

declare(strict_types=1);

namespace Hilos\Core\Group;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\DeferredGroupSocketReplies;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;

/** Local queue entry that reserves the operation's place behind earlier RT writes and cutoffs. */
final class GroupOperationDispatch extends SignalDTO
{
    /**
     * @param SignalSourceInterface $source Agent initiating the operation
     * @param string $acceptKey Connection named by the operation
     * @param ConnectionsGroupOperation $operation Addressed effect and original generation
     * @param ?Closure(?ConnectionOrderResult, ?string): void $complete Outcome and accepted join identity
     * @param ?Closure(): bool $current Original application attempt guard
     * @param ?DeferredGroupSocketReplies $socketReplies Replies explicitly produced for this family change
     * @throws InvalidArgumentException When the dispatch name is empty
     */
    public function __construct(
        SignalSourceInterface $source,
        public readonly string $acceptKey,
        public readonly ConnectionsGroupOperation $operation,
        public readonly ?Closure $complete = null,
        public readonly ?Closure $current = null,
        public readonly ?DeferredGroupSocketReplies $socketReplies = null,
    ) {
        $type = SignalTypeConstants::GROUP_OPERATION;
        parent::__construct($source, new SignalType($type), new SignalName($type), new SignalData([]));
    }
}
