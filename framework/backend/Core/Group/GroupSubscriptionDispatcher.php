<?php

declare(strict_types=1);

namespace Hilos\Core\Group;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\Exception\GroupSubscriptionException;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Utils\Logger;
use Throwable;

/**
 * GroupSubscriptionDispatcher - turns one group_subscribe frame into one answer.
 *
 * The worker-side entry of a join. It resolves which registered class answers the name,
 * checks the name was addressed the way that class declares, builds the full name for a
 * group the server addresses itself, and hands the rest to the class
 * ({@see AbstractGroup::onSubscribe()}). The original worker handles the receipt and
 * queues the corresponding browser answer while the connection generation still holds.
 *
 * The dispatcher and the group instance belong to one subscription attempt.
 */
final class GroupSubscriptionDispatcher
{
    /**
     * @param PageAgentInterface $agent Agent that owns the subscription signals of this group
     */
    public function __construct(
        private readonly PageAgentInterface $agent,
    ) {
    }

    /**
     * Judges one join and answers it.
     *
     * @param WebSocketGroupSubscribeSignalDTO $data Join frame as it arrived from the client
     * @param string $group Group name the client asked for
     * @param int $generation Confirmed generation at the socket master and this worker
     * @param Closure(): bool $current Whether this is still the original connection and agent
     * @param Closure(): void $after Existing agent hook at the end of the subscription handler
     * @param ?string $groupJoinAttemptId Original browser attempt at the socket master
     * @throws InvalidArgumentException When the answer or the refusal cannot be named
     */
    public function dispatchSubscribe(
        WebSocketGroupSubscribeSignalDTO $data, string $group, int $generation, Closure $current, Closure $after,
        ?string $groupJoinAttemptId = null,
    ): void {
        if (!$current()) {
            return;
        }
        try {
            $match = Hilos::$sr?->resolveGroupName($group);
            if ($match === null) {
                throw new GroupSubscriptionException(
                    "No group class serves '{$group}'",
                    HttpConstants::HTTP_NOT_FOUND,
                    GroupErrorCode::NOT_SERVED,
                );
            }
            $groupClass = $match->groupClass;
            $fullName = $this->resolveFullName($groupClass, $group, $match->param, $data->acceptKey);
            (new $groupClass($this->agent))->onSubscribe(
                $fullName, $data->acceptKey, $data->params, $generation, $current,
                function (
                    ?ConnectionOrderResult $result,
                    ?string $groupOperationId,
                    ?GroupResponseSignalData $response,
                    ?Throwable $failure,
                    ?int $translationRevision,
                ) use ($data, $group, $fullName, $generation, $current, $after, $groupJoinAttemptId): void {
                    if (!$current() || $result === ConnectionOrderResult::Stale) {
                        return;
                    }
                    if ($response !== null) {
                        Hilos::$sr?->queueGroupSubscriptionAnswer(
                            $this->agent->getAgentSignalSource(), $data->acceptKey, $response, $generation, $groupOperationId,
                        );
                    } elseif ($result === ConnectionOrderResult::Applied) {
                        $this->refuseFailure(
                            $group, $data->acceptKey, $generation, $failure, null, $groupOperationId, $fullName, $translationRevision,
                        );
                    } elseif ($result === ConnectionOrderResult::Absent) {
                        $this->refuse(
                            $group, $data->acceptKey, $generation, HttpConstants::HTTP_NOT_FOUND,
                            GroupErrorCode::NOT_SERVED, 'This connection could not join the group', groupJoinAttemptId: $groupJoinAttemptId,
                        );
                    } else {
                        $this->refuseFailure($group, $data->acceptKey, $generation, $failure, $groupJoinAttemptId);
                    }
                    $after();
                },
                $groupJoinAttemptId,
            );
        } catch (Throwable $failure) {
            if ($current()) {
                $this->refuseFailure($group, $data->acceptKey, $generation, $failure, $groupJoinAttemptId);
                $after();
            }
        }
    }

    /**
     * @param string $group Name the browser requested
     * @param string $acceptKey Original client connection
     * @param int $generation Original connection generation
     * @param ?Throwable $failure Group admission or content failure, absent for a transport failure
     * @param ?string $groupJoinAttemptId Unfinished browser attempt ended by this refusal
     * @param ?string $groupOperationId Exact join when the content failed after acceptance
     * @param ?string $acceptedGroup Full name of the accepted join
     * @param ?int $translationRevision Decision read by the accepted translated group
     * @throws InvalidArgumentException When the refusal signal cannot be named
     */
    private function refuseFailure(
        string $group, string $acceptKey, int $generation, ?Throwable $failure, ?string $groupJoinAttemptId,
        ?string $groupOperationId = null, ?string $acceptedGroup = null, ?int $translationRevision = null,
    ): void {
        if ($failure instanceof GroupSubscriptionException && $translationRevision === null) {
            $this->refuse(
                $group, $acceptKey, $generation, $failure->httpCode, $failure->errorCode, $failure->getMessage(),
                $groupOperationId, $groupJoinAttemptId, $acceptedGroup,
            );
            return;
        }
        if ($failure !== null) {
            Logger::error("Unexpected group subscription error: group={$group}, exception={$failure->getMessage()}");
        }
        $this->queueRefusal(
            $acceptKey, $generation, GroupSubscriptionErrorSignalData::internalError($group, $translationRevision),
            $groupOperationId, $groupJoinAttemptId, $acceptedGroup,
        );
    }

    /**
     * Judges a change of params on a membership a connection already holds.
     *
     * The gate the page twin has on its own update ({@see PageSignalRouter::dispatchPageUpdateSubscription()}):
     * a connection the group would refuse at the door must not be able to re-aim a membership
     * it holds. Nothing is answered when it passes - an update is not a join - and the refusal
     * frame goes out when it does not, the way a refused page update answers too.
     *
     * @param WebSocketGroupUpdateSubscriptionSignalDTO $data Update frame as it arrived from the client
     * @param string $group Group name the client asked for
     * @param ?string $held Full membership name resolved at the socket master
     * @param int $generation Original connection generation
     * @param ?string $operationId Pending operation at the socket master
     * @return ?string Full group name the update may be applied to, or null when it was refused
     * @throws InvalidArgumentException When the refusal cannot be named
     */
    public function dispatchUpdateSubscription(
        WebSocketGroupUpdateSubscriptionSignalDTO $data,
        string $group,
        ?string $held,
        int $generation,
        ?string $operationId,
    ): ?string {
        try {
            if ($held === null) {
                throw new GroupSubscriptionException(
                    "This connection holds no membership of '{$group}'",
                    HttpConstants::HTTP_NOT_FOUND,
                    GroupErrorCode::NOT_SERVED,
                );
            }

            $match = Hilos::$sr?->resolveGroupName($held);
            if ($match === null) {
                throw new GroupSubscriptionException(
                    "No group class serves '{$held}'",
                    HttpConstants::HTTP_NOT_FOUND,
                    GroupErrorCode::NOT_SERVED,
                );
            }

            $groupClass = $match->groupClass;
            (new $groupClass($this->agent))->onUpdateSubscription($held, $data->acceptKey, $data->params);

            return $held;
        } catch (GroupSubscriptionException $e) {
            $this->refuse($group, $data->acceptKey, $generation, $e->httpCode, $e->errorCode, $e->getMessage(), $operationId);
        } catch (Throwable $e) {
            Logger::error("Unexpected group subscription update error: group={$group}, exception={$e->getMessage()}");
            $this->refuse(
                $group,
                $data->acceptKey,
                $generation,
                HttpConstants::HTTP_INTERNAL_ERROR,
                GroupErrorCode::INTERNAL_ERROR,
                'Internal error during group subscription update',
                $operationId,
            );
        }

        return null;
    }

    /**
     * Builds the full group name this connection joins, refusing a name addressed wrongly.
     *
     * The address a group declares is what decides who may name it. A group of "my" entity is
     * named by the server out of the identity behind the connection, so a name that arrived
     * WITH a param is refused outright rather than checked against that identity: the client
     * has no business naming that entity at all, and refusing the shape of the frame closes
     * the hole for good rather than one id at a time. A group of a named foreign entity is
     * the mirror case - the param IS the address, and a name without one addresses nothing.
     *
     * @param class-string<AbstractGroup> $groupClass Registered class answering the name
     * @param string $group Group name the client asked for
     * @param ?string $param Param the name carried after the colon, or null when it carried none
     * @param string $acceptKey WebSocket accept key of the joining connection
     * @return string Full group name the connection is let into
     * @throws GroupSubscriptionException When the name is addressed the wrong way, or nobody is behind the connection
     */
    private function resolveFullName(string $groupClass, string $group, ?string $param, string $acceptKey): string
    {
        $declared = $groupClass::GROUP;

        return match ($groupClass::ADDRESS) {
            GroupAddressSource::SINGLETON => $param === null
                ? $declared
                : throw $this->addressMismatch($declared, $group),
            GroupAddressSource::PARAM => $param === null || $param === ''
                ? throw $this->addressMismatch($declared, $group)
                : $group,
            GroupAddressSource::SESSION_USER => $param === null
                ? $declared . ':' . $this->requireUserId($acceptKey, $declared)
                : throw $this->addressMismatch($declared, $group),
            // The first group to use the session address will define how the full name identifies
            // a session. Topology validation refuses the address until then, and this arm also
            // refuses it when that validation was skipped.
            GroupAddressSource::SESSION => throw new GroupSubscriptionException(
                "Group '{$declared}' is addressed by session, which no node serves yet",
                HttpConstants::HTTP_NOT_FOUND,
                GroupErrorCode::NOT_SERVED,
            ),
        };
    }

    /**
     * Builds the refusal of a name addressed the wrong way.
     *
     * @param string $declared Name the group class declares, without a param
     * @param string $group Group name the client asked for
     * @return GroupSubscriptionException Refusal carrying the address-mismatch code
     */
    private function addressMismatch(string $declared, string $group): GroupSubscriptionException
    {
        return new GroupSubscriptionException(
            "Group '{$declared}' does not answer to the name '{$group}'",
            HttpConstants::HTTP_BAD_REQUEST,
            GroupErrorCode::ADDRESS_MISMATCH,
        );
    }

    /**
     * Reads the durable user behind the connection, or refuses the join.
     *
     * Through the seam the access guards are judged with
     * ({@see BrowserContext::connectionIdentity}), and an answer that has not arrived yet is
     * refused like an absent one: a group join is not parked until identification the way a
     * page subscribe is, so "not yet known" has nowhere to wait here. The client holds its
     * join back until the handshake has answered and retries on its next connect.
     *
     * @param string $acceptKey WebSocket accept key of the joining connection
     * @param string $declared Name the group class declares, without a param
     * @return int Durable user id behind the connection
     * @throws GroupSubscriptionException When no settled user is behind the connection
     */
    private function requireUserId(string $acceptKey, string $declared): int
    {
        $userId = Hilos::$browser?->connectionIdentity($acceptKey)->userId;
        if ($userId === null) {
            throw new GroupSubscriptionException(
                "Group '{$declared}' belongs to the user behind the connection, and none is known",
                HttpConstants::HTTP_UNAUTHORIZED,
                GroupErrorCode::UNAUTHENTICATED,
            );
        }

        return $userId;
    }

    /**
     * Echoes the client name. A content refusal can also carry the accepted name for the socket master's guard.
     *
     * @param string $group Group name the client asked for
     * @param string $acceptKey WebSocket accept key of the joining connection
     * @param int $generation Original connection generation
     * @param int $httpCode HTTP status code for the refusal
     * @param string $errorCode Machine-readable refusal code
     * @param string $message Human-readable refusal message
     * @param ?string $operationId Pending update or accepted join whose content failed
     * @param ?string $groupJoinAttemptId Unfinished browser join to settle when the refusal arrives
     * @param ?string $acceptedGroup Full name of the accepted join whose content failed
     * @throws InvalidArgumentException When the refusal signal cannot be named
     */
    private function refuse(
        string $group, string $acceptKey, int $generation, int $httpCode, string $errorCode, string $message,
        ?string $operationId = null, ?string $groupJoinAttemptId = null, ?string $acceptedGroup = null,
    ): void {
        $this->queueRefusal(
            $acceptKey, $generation, new GroupSubscriptionErrorSignalData($group, $httpCode, $errorCode, $message),
            $operationId, $groupJoinAttemptId, $acceptedGroup,
        );
    }

    /**
     * @param string $acceptKey Original client connection
     * @param int $generation Original connection generation
     * @param GroupSubscriptionErrorSignalData $error Public refusal
     * @param ?string $operationId Pending update or accepted join
     * @param ?string $groupJoinAttemptId Pending join, absent after acceptance
     * @param ?string $acceptedGroup Full name of the accepted join
     * @throws InvalidArgumentException When the refusal cannot be named
     */
    private function queueRefusal(
        string $acceptKey, int $generation, GroupSubscriptionErrorSignalData $error,
        ?string $operationId, ?string $groupJoinAttemptId, ?string $acceptedGroup,
    ): void {
        Logger::info("Group subscription to '{$error->group}' refused for '{$acceptKey}': {$error->errorCode} - {$error->message}");
        Hilos::$sr?->queueGroupSubscriptionAnswer(
            $this->agent->getAgentSignalSource(), $acceptKey, $error, $generation, $operationId, $groupJoinAttemptId, $acceptedGroup,
        );
    }
}
