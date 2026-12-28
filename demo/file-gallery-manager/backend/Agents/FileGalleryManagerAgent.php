<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Agents;

use Demo\FileGalleryManager\Agents\Hilos\SessionsLibraryAgent;
use Demo\FileGalleryManager\Constants\AgentType;
use Demo\FileGalleryManager\Constants\FileGalleryManagerSignalConstants;
use Demo\FileGalleryManager\Runtime\View\Context\FileGalleryManagerRtContext;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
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
 * Monopolistic file-gallery-manager worker that serves the subscriptions of the main page,
 * the profile page and the profile notifications page, and owns the WebSocket lifecycle
 * signals.
 *
 * Session identity is the framework's, and a library's too: the cookie is resolved by
 * {@see SessionsLibraryAgent}, which says what the session is in one frame, and this agent
 * tracks the socket as a runtime connection of that session. A visitor without an account is
 * an anonymous session and stays nameless - the demo keeps no guest table and sends no guest
 * identity; an account is created by signing up or minted by {@see CliCommands::ADMIN_CREATE}.
 * The name the home page shows is the session's own, so this agent holds no person rows.
 *
 * The frame is applied by the framework's connection owner ({@see AbstractSessionConnectionsAgent}):
 * the row, the handshake and what follows it are its work, and this demo adds nothing of its own.
 */
final class FileGalleryManagerAgent extends AbstractSessionConnectionsAgent
{
    /** @var array<string, list<TruthSourceOperation>> Who is on the wire */
    public const array OWNS_RT = [FileGalleryManagerRtContext::connections => TruthSourceOperation::BY_KIND];

    public const string AGENT_TYPE = AgentType::FILE_GALLERY_MANAGER;

    // The session frame is declared HERE and not in the library, which is what routes it to
    // this agent: a destination is taken from whoever names a signal, and the library naming
    // its own outgoing frame would send it back to itself. The sweep frame is not declared:
    // nothing of this demo's own hangs on a session row, and a frame nobody routes is one the
    // library does not send.
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class,
    ];

    /**
     * Routes the session state frame this agent owns.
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

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /** @return string This demo's handshake response signal name */
    protected function sessionHandshakeSignalName(): string
    {
        return FileGalleryManagerSignalConstants::HANDSHAKE_RESPONSE;
    }
}
