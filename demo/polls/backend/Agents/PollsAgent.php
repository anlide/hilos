<?php

declare(strict_types=1);

namespace Demo\Polls\Agents;

use Demo\Polls\Agents\Hilos\SessionsLibraryAgent;
use Demo\Polls\Constants\AgentType;
use Demo\Polls\Constants\PollsSignalConstants;
use Demo\Polls\Core\Router\DTO\GuestIdentitySignalData;
use Demo\Polls\Database\PollsDbContext;
use Demo\Polls\Hilos;
use Demo\Polls\Runtime\View\Context\PollsRtContext;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\DTO\SessionsSweptSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\HilosException;
use LogicException as NativeLogicException;

/**
 * Monopolistic polls worker that owns the main page subscription and the
 * WebSocket lifecycle signals.
 *
 * Session identity is the framework's, and since HIL-710 it is a library's too: the cookie
 * is resolved by {@see SessionsLibraryAgent}, which says what the session is in one frame,
 * and this agent tracks the socket as a runtime connection of that session for presence.
 * This demo DOES carry anonymous sessions (HIL-611): a `user` row means an account, minted
 * only by {@see CliCommands::ADMIN_CREATE} - which moved to the library with the session
 * bind it ends in - and a visitor without one is remembered by name alone in this demo's own
 * `guest` table.
 *
 * The frame is applied by the framework's connection owner ({@see AbstractSessionConnectionsAgent}):
 * the row, the handshake and what follows it are its work, and this demo adds the name a
 * visitor without an account is known by.
 */
final class PollsAgent extends AbstractSessionConnectionsAgent
{
    /**
     * @var array<string, list<TruthSourceOperation>> The guest rows behind the visitors it serves,
     *     so their changes fan out to the browser. The guest table is this agent's own: it is the one
     *     process that mints a guest row for a session and drops it when that session signs in or its
     *     session row is swept (HIL-716, HIL-1075). The accounts are not here: every process reads
     *     them, and an edit of one is that person's agent's (HIL-1404).
     */
    public const array OWNS_DB = [
        PollsDbContext::guests => TruthSourceOperation::BY_KIND,
    ];

    /** @var array<string, list<TruthSourceOperation>> Who is on the wire */
    public const array OWNS_RT = [PollsRtContext::connections => TruthSourceOperation::BY_KIND];

    public const string AGENT_TYPE = AgentType::POLLS;

    // The two session frames are declared HERE and not in the library, which is what routes
    // them to this agent: a destination is taken from whoever names a signal, and the library
    // naming its own outgoing frame would send it back to itself.
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class,
        HilosSignalConstants::HILOS_SESSIONS_SWEPT => SessionsSweptSignalData::class,
    ];

    /**
     * Routes the session state and session-row cleanup frames this agent owns.
     *
     * @param AgentSignalData $data Agent signal wrapper with the inner payload to dispatch
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it (unused)
     * @param string $name Agent signal name
     * @throws AgentUnknownSignalException When signal name is not supported by this agent
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When a signal of the answer cannot be named
     * @throws NativeLogicException When the runtime item factory rejects a connection
     * @throws HilosException On database or runtime failure
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_SESSION_STATE:
                $state = $data->data;
                if (!$state instanceof SessionStateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SessionStateSignalData::class, $state);
                }

                $this->applySessionState($state);

                return;

            case HilosSignalConstants::HILOS_SESSIONS_SWEPT:
                $swept = $data->data;
                if (!$swept instanceof SessionsSweptSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SessionsSweptSignalData::class, $swept);
                }

                Hilos::$db->guests->actions->deleteForSessions($swept->sessionTokens);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /** @return string This demo's handshake response signal name */
    protected function sessionHandshakeSignalName(): string
    {
        return PollsSignalConstants::HANDSHAKE_RESPONSE;
    }

    /**
     * Names the visitor first: the connection owner queues the handshake response right behind this.
     *
     * @param string $acceptKey Address whose row now carries the frame's identity
     * @param SessionStateSignalData $frame Accepted session state the visit wrote
     * @throws HilosException On database failure while naming or dropping the guest
     * @throws InvalidArgumentException When the guest-identity signal cannot be named
     */
    protected function beforeSessionHandshake(string $acceptKey, SessionStateSignalData $frame): void
    {
        $this->nameTheVisitor($acceptKey, $frame);
    }

    /**
     * Gives an anonymous browser a name of its own, or takes back the one it outgrew (HIL-611).
     *
     * Sent BEFORE the identity response, so the line on the page is never drawn empty: a
     * visitor is the normal state of this demo, not a moment to be closed. A session that
     * does carry an account has its guest row dropped on the way past - that is how the row
     * minted before an operator claimed this browser goes, and doing it on the path that is
     * certain to run keeps the cleanup out of the command.
     *
     * @param string $acceptKey Accept key of the connection being told
     * @param SessionStateSignalData $frame What the session is now
     * @throws HilosException On database failure while naming or dropping the guest
     * @throws InvalidArgumentException When the guest-identity signal cannot be named
     */
    private function nameTheVisitor(string $acceptKey, SessionStateSignalData $frame): void
    {
        if ($frame->userId !== null) {
            Hilos::$db->guests->actions->deleteForSession($frame->sessionToken);

            return;
        }

        $guest = Hilos::$db->guests->actions->ensureForSession($frame->sessionToken);
        $this->sendToUser(
            PollsSignalConstants::GUEST_IDENTITY,
            $acceptKey,
            new GuestIdentitySignalData($guest->name),
        );
    }
}
