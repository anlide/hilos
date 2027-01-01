<?php

declare(strict_types=1);

namespace Hilos\Core\Group;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\Exception\GroupSubscriptionException;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\HilosException;
use Throwable;

/**
 * Base class for WebSocket group subscription ownership declarations.
 *
 * The group's twin of {@see AbstractPage}: concrete groups declare their name, the kind of
 * address they answer to, and the agent type that owns their subscription signals, then
 * override two hooks - who may join, and what a join is answered with. Register group
 * classes in the project Hilos facade GROUPS registry.
 *
 * A join has exactly three outcomes - content, no content, a refusal - and the frame is sent
 * by the framework in all three ({@see self::onSubscribe()} is final). A hook never sends
 * anything itself, which is what makes silence structurally impossible rather than a matter
 * of every group author remembering to answer.
 *
 * Membership is recorded only after admission passes, and the content is built only after
 * membership is recorded. That order is deliberate: a default of DENY means nothing if the
 * connection is already on the fan-out list while the verdict is being taken, and an event
 * that reaches the group between the two lands in the durable store the content is read
 * from - a duplicate the client dedupes, rather than a loss no one can see.
 */
abstract class AbstractGroup
{
    /** Group name WITHOUT a param, overridden by concrete groups; the param travels after a colon. */
    public const string GROUP = '';

    /** Agent type that owns subscription signals for this group. */
    public const string SUBSCRIPTION_AGENT_TYPE = '';

    /** What names the entity this group belongs to, and therefore who may name it. */
    public const GroupAddressSource ADDRESS = GroupAddressSource::SINGLETON;

    /** Agent instance that owns this group handler. */
    protected PageAgentInterface $agent;

    /** Decision read during content assembly, retained even if the read fails. */
    protected ?int $translationRevision = null;

    /**
     * Full group name this instance was resolved for, once a join has reached it.
     *
     * Empty until {@see self::onSubscribe()} runs, because a group instance is built for one
     * join and the name is what that join resolved to. It is the verdict of the address rules
     * ({@see GroupAddressSource}) written down, which is why the hooks read the entity they
     * answer for off it rather than asking the identity seam a second time: two reads of a
     * live seam can disagree between the admission and the answer, and the name cannot.
     */
    private string $fullGroupName = '';

    /**
     * Creates a group bound to its owning agent.
     *
     * @param PageAgentInterface $agent Agent instance
     */
    public function __construct(PageAgentInterface $agent)
    {
        $this->agent = $agent;
    }

    /**
     * Admits a connection into this group and answers it with one frame.
     *
     * Final, and the only path a join takes: admission, then membership, then content, then
     * the answer. The full group name is passed in rather than read off the class, because
     * for a group the server addresses itself ({@see GroupAddressSource::SESSION_USER}) the
     * name the client sent and the name it joins are different, and the client opens its
     * group scope under the latter.
     *
     * @param string $group Full group name the framework resolved for this connection
     * @param string $acceptKey WebSocket accept key of the joining connection
     * @param array<string, string> $params Subscription params carried by the join frame
     * @param int $generation Confirmed connection generation at admission
     * @param Closure(): bool $current Whether the original worker and connection still own the attempt
     * @param Closure(?ConnectionOrderResult, ?string, ?GroupResponseSignalData, ?Throwable, ?int): void $complete End of this join
     * @param ?string $groupJoinAttemptId Original browser attempt on the socket master
     * @throws InvalidArgumentException When the order signal cannot be named
     * @throws PeerTransportException When the admitted group cannot be addressed
     * @throws HilosException Whatever else this group's admission raises
     */
    final public function onSubscribe(
        string $group, string $acceptKey, array $params, int $generation, Closure $current, Closure $complete,
        ?string $groupJoinAttemptId = null,
    ): void {
        $this->fullGroupName = $group;
        $this->assertSubscribable($acceptKey, $params);
        GroupMembership::request(
            $acceptKey, $this->agent->getAgentSignalSource(),
            new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, $generation, $group, $params, groupJoinAttemptId: $groupJoinAttemptId),
            function (?ConnectionOrderResult $result, ?string $groupOperationId) use ($group, $params, $complete): void {
                $response = $failure = null;
                if ($result === ConnectionOrderResult::Applied && $groupOperationId !== null) {
                    try {
                        $payload = $this->buildGroupPayload($params);
                        $response = new GroupResponseSignalData($group, $payload, $this->translationRevision);
                    } catch (Throwable $failure) {
                        // The dispatcher sends the group's normal refusal even if its content fails after admission.
                    }
                }
                $complete($result, $groupOperationId, $response, $failure, $this->translationRevision);
            },
            $current,
        );
    }

    /**
     * Judges a change of params on a membership this connection already holds.
     *
     * Final, and answers with no frame: an update is not a join, and the client is not
     * waiting on anything - the same shape as {@see AbstractPage::onUpdateSubscription()},
     * whose default body is empty too. What it does carry over from the join is the
     * admission: without it, a connection that would be refused at the door could re-aim a
     * membership it holds at something the group would not have let it into.
     *
     * @param string $group Full group name the membership is held under
     * @param string $acceptKey WebSocket accept key of the connection
     * @param array<string, string> $params Params the update carries
     * @throws GroupSubscriptionException When this group refuses the connection
     * @throws HilosException Whatever else this group's admission raises
     */
    final public function onUpdateSubscription(string $group, string $acceptKey, array $params): void
    {
        $this->fullGroupName = $group;
        $this->assertSubscribable($acceptKey, $params);
    }

    /**
     * Returns the full group name the join being served resolved to.
     *
     * @return string Full group name, empty outside a join
     */
    final protected function fullGroupName(): string
    {
        return $this->fullGroupName;
    }

    /**
     * Decides whether this connection may join.
     *
     * The default REFUSES, which is the framework's standing answer to a group that has not
     * said otherwise: a group is a fan-out channel, and one that admits by default leaks the
     * moment somebody registers it and forgets this method. Override to admit - a group
     * addressed by "my" entity may admit unconditionally, because the address itself already
     * says the connection is asking about its own.
     *
     * Not a bool: a refusal carries a reason, and the reason is what the client reads off the
     * error frame.
     *
     * @param string $acceptKey WebSocket accept key of the joining connection
     * @param array<string, string> $params Subscription params carried by the join frame
     * @throws GroupSubscriptionException When this group refuses the connection
     * @throws HilosException Whatever else the override's own read of domain state raises
     */
    protected function assertSubscribable(string $acceptKey, array $params): void
    {
        throw new GroupSubscriptionException('Group declares no admission');
    }

    /**
     * Builds what the join is answered with.
     *
     * Default returns null: a group that carries no content is a legitimate outcome, and the
     * frame goes out either way. Override to answer with a snapshot; an override that reads
     * domain state should raise a {@see GroupSubscriptionException} on failure so the client
     * is told rather than left holding an empty answer.
     *
     * @param array<string, string> $params Subscription params carried by the join frame
     * @return ?SignalDataInterface Content of the answer, or null when the group carries none
     * @throws GroupSubscriptionException When the override refuses the join on its own terms
     * @throws HilosException Whatever else the override's read of domain state raises
     */
    protected function buildGroupPayload(array $params): ?SignalDataInterface
    {
        return null;
    }
}
