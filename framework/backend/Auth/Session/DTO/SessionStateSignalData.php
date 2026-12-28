<?php

declare(strict_types=1);

namespace Hilos\Auth\Session\DTO;

use Hilos\Auth\Code\DTO\CodeSendReplyDTO;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionAccessLossReason;
use Hilos\BaseDTO;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\Country\IpCountryFile;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;

/**
 * Sessions library → project agent: this is what the session is now, tell its sockets.
 *
 * The library's whole half of the seam (HIL-710). It owns the session row and the parked
 * sign-in surfaces; the project owns the connection rows, and who the person on them is the
 * framework builds from this frame ({@see AbstractAgent::handshakeIdentity()}), so every
 * ending the library reaches - a handshake, a sign-in, a sign-out, an impersonation, an ack
 * raised or dismissed - is said in this one frame and finished by the project.
 *
 * It names a LIST of sockets rather than one, because the mechanics behind it are
 * per-session: signing out, marking an ack and clearing it bring every live socket of one
 * session to a single state. A handshake names its own socket. The library builds the
 * list for restatements from its copy of the project's connection rows and from the tabs
 * it accepted whose rows have not reached it yet, and may know none. Such a tab is always
 * named alone (HIL-3030): the shared connection owner ({@see AbstractSessionConnectionsAgent})
 * registers a row only from a frame that names one socket and answers no action. The project
 * also resolves sockets by the session token through its own register and returns immediately
 * when it finds none, having first answered the action, if any, of a frame that names neither a
 * session nor a person.
 *
 * A restatement sent after an admin grant or revoke carries {@see self::$reassessUserPages}.
 * The person's pages need a new verdict even when all connection identities stay the same.
 *
 * A frame that carries a {@see self::$rotationTicket} or an answer to an action names
 * exactly ONE socket - the one that acted. Both are addressed to it: a one-time rotation
 * ticket has a single rightful holder, and an action is answered to the connection that
 * submitted it. The constructor refuses a frame naming more than one socket with an answer
 * or ticket (HIL-1237).
 *
 * {@see self::$pendingAuthStep} travels here rather than being read again by the
 * project: the unfinished authentication step is the library's knowledge, and a project
 * asking for it would be a second reader of a table it does not own.
 *
 * {@see self::$accountBlocked} travels here for the same reason (HIL-289): the blocked account
 * this browser lost is a mark on the session row. No place that builds a frame passes it - the
 * library stamps it on every frame at the one door they all leave through, so a frame built
 * without it cannot take the "Access closed" card down by forgetting it.
 *
 * {@see self::$accountStanding} is stamped at the same door (HIL-945): the standing of the person
 * the session acts as, composed by the framework, so no place that builds a frame passes it.
 *
 * {@see self::$acceptLanguage} travels here (HIL-2309) because only the library sees the headers of a
 * connection - the handshake is addressed to it - while the language a tab shows is decided by the
 * project. It is sent raw: the project reads it. The header belongs to one socket, so a frame carrying
 * it names one socket, like a frame with a ticket. The handshake frame carries it, and so does every
 * later frame to that socket until its connection row reaches the library (HIL-3030): the shared
 * connection owner may register the row from any of them that answers no action. The two values below
 * travel the same way.
 *
 * {@see self::$connectionCountry} travels here (HIL-2311) as a code, not as an address: only the
 * library sees the address of a connection - the handshake is addressed to it - and it keeps that
 * address under the privacy rules, while the language a tab shows is decided by the project. The
 * country belongs to one socket, so a frame carrying it names one socket.
 *
 * {@see self::$pageOrigin} travels here (HIL-2313) because only the library sees the headers of a
 * connection, while the language a tab shows is decided by the project. It is the address of the page,
 * not of the socket - Host names the socket - and it is sent raw: the project reads the language of
 * that address out of it. The Origin belongs to one socket, so a frame carrying it names one socket.
 */
final class SessionStateSignalData extends BaseDTO implements SignalDataInterface
{
    public const string sessionId = 'sessionId';
    public const string accountBlocked = 'accountBlocked';
    public const string accountStanding = 'accountStanding';
    public const string accessLossReason = 'accessLossReason';
    public const string acceptLanguage = 'acceptLanguage';
    public const string connectionCountry = 'connectionCountry';
    public const string pageOrigin = 'pageOrigin';
    public const string reassessUserPages = 'reassessUserPages';

    /**
     * @param string $sessionToken Session cookie token the named sockets belong to now
     * @param ?int $sessionId Database session row id, or null when no session row exists
     * @param ?int $userId User the session is bound to, or null when it is anonymous
     * @param list<string> $acceptKeys Known sockets, possibly empty on restatement; the project also resolves the session's sockets
     * @param ?string $pendingAck Ack the session owes (a {@see SessionAck} value), or null for none
     * @param ?array{identifier: ?string, kind: ?string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string, resendAt?: int,
     *     acceptedRevisions?: array<string, string>,
     *     secondFactor?: array{trustDeviceDays: ?int, resetEffectiveAt: ?int}} $pendingAuthStep
     *     Authentication step the session has not finished ({@see HandshakeResponseSignalData}), or null
     * @param ?string $rotationTicket Ticket the named socket trades for the rotated cookie, or null when nothing rotated
     * @param ?string $requestId Request id of the action waiting on this ending, or null when nobody waits
     * @param ?string $action Action name to answer, or null when this ending finished none
     * @param ?array<string, mixed> $outcome Reply the answer carries in its wire form - a sign-in outcome
     *     ({@see AuthFlowOutcome::toArray()}) or a profile window's code-send reply ({@see CodeSendReplyDTO::toArray()}) -
     *     or null
     * @param ?array{identifier: ?string, dataExport: ?array<string, mixed>} $accountBlocked Blocked account the session lost, named by its confirmed
     *     address or not at all, or null when the session holds no such card
     * @param ?array{shown: string, blocked: bool, frozen: bool, deletionEffectiveAt: ?int, deletionGraceDays: ?int,
     *     lapsed: list<array{document: string, deadline: ?string}>,
     *     window: list<array{document: string, deadline: ?string}>,
     *     mergedInto: ?int, mergedIntoName: ?string} $accountStanding Standing of the person
     *     the session acts as, or null when it is anonymous
     * @param ?string $accessLossReason Live reason access was lost, or null when this frame reports no loss
     * @param ?string $acceptLanguage Accept-Language header of the socket that connected, as its browser sent it;
     *     on its handshake frame and the frames sent before its row arrives, null on every other
     * @param ?string $connectionCountry Country of the socket that connected, ISO 3166-1 alpha-2 in upper case ('UA');
     *     on the same frames, null on every other and when the country is unknown
     * @param ?string $pageOrigin Origin header of the socket that connected - the address of its page - as its
     *     browser sent it; on the same frames, null on every other
     * @param bool $reassessUserPages Whether this restatement follows a write to the user's admin rights
     * @throws InvalidArgumentException When a frame that answers, hands over a ticket or carries a browser header, a
     *     connection country or a page address names multiple sockets, the connection country is not two uppercase
     *     letters, or the access-loss reason is invalid for the identity
     */
    public function __construct(
        public readonly string $sessionToken,
        public readonly ?int $sessionId,
        public readonly ?int $userId,
        public readonly array $acceptKeys,
        public readonly ?string $pendingAck = null,
        public readonly ?array $pendingAuthStep = null,
        public readonly ?string $rotationTicket = null,
        public readonly ?string $requestId = null,
        public readonly ?string $action = null,
        public readonly ?array $outcome = null,
        public readonly ?array $accountBlocked = null,
        public readonly ?array $accountStanding = null,
        public readonly ?string $accessLossReason = null,
        public readonly ?string $acceptLanguage = null,
        public readonly ?string $connectionCountry = null,
        public readonly ?string $pageOrigin = null,
        public readonly bool $reassessUserPages = false,
    ) {
        if ($accessLossReason !== null) {
            if (!in_array($accessLossReason, SessionAccessLossReason::ALL, true)) {
                throw new InvalidArgumentException('Unknown session access-loss reason');
            }
            if ($userId !== null) {
                throw new InvalidArgumentException('An access-loss reason requires an anonymous identity');
            }
        }

        if ($connectionCountry !== null && !IpCountryFile::isCountryCode($connectionCountry)) {
            throw new InvalidArgumentException('A connection country is two uppercase letters');
        }

        if (
            count($acceptKeys) > 1
            && (
                $rotationTicket !== null
                || $requestId !== null
                || $action !== null
                || $outcome !== null
                || $acceptLanguage !== null
                || $connectionCountry !== null
                || $pageOrigin !== null
            )
        ) {
            throw new InvalidArgumentException(
                'A session state frame that answers an action, hands over a rotation ticket, carries the browser\'s Accept-Language,'
                . ' the country of its connection or the address of its page names one socket at most, this one names '
                . count($acceptKeys)
            );
        }
    }

    /**
     * @param ?string $accessLossReason Live reason access was lost, or null for no loss
     * @return self The same frame carrying that reason
     * @throws InvalidArgumentException When the reason is unknown or the identity is authenticated
     */
    public function withAccessLossReason(?string $accessLossReason): self
    {
        return new self(
            accessLossReason: $accessLossReason,
            sessionToken: $this->sessionToken,
            sessionId: $this->sessionId,
            userId: $this->userId,
            acceptKeys: $this->acceptKeys,
            pendingAck: $this->pendingAck,
            pendingAuthStep: $this->pendingAuthStep,
            rotationTicket: $this->rotationTicket,
            requestId: $this->requestId,
            action: $this->action,
            outcome: $this->outcome,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            acceptLanguage: $this->acceptLanguage,
            connectionCountry: $this->connectionCountry,
            pageOrigin: $this->pageOrigin,
            reassessUserPages: $this->reassessUserPages,
        );
    }

    /**
     * Returns the same frame stamped with the blocked account the session lost (HIL-289).
     *
     * @param ?array{identifier: ?string, dataExport: ?array<string, mixed>} $accountBlocked
     *     Blocked account the session lost, or null when it holds no card
     * @return self The same frame carrying that card
     * @throws InvalidArgumentException When a frame that answers, hands over a ticket or carries a browser header, a
     *     connection country or a page address names multiple sockets, or the access-loss reason is invalid for the identity
     */
    public function withAccountBlocked(?array $accountBlocked): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            sessionToken: $this->sessionToken,
            sessionId: $this->sessionId,
            userId: $this->userId,
            acceptKeys: $this->acceptKeys,
            pendingAck: $this->pendingAck,
            pendingAuthStep: $this->pendingAuthStep,
            rotationTicket: $this->rotationTicket,
            requestId: $this->requestId,
            action: $this->action,
            outcome: $this->outcome,
            accountBlocked: $accountBlocked,
            accountStanding: $this->accountStanding,
            acceptLanguage: $this->acceptLanguage,
            connectionCountry: $this->connectionCountry,
            pageOrigin: $this->pageOrigin,
            reassessUserPages: $this->reassessUserPages,
        );
    }

    /**
     * Returns the same frame stamped with the standing of the person the session acts as (HIL-945).
     *
     * @param ?array{shown: string, blocked: bool, frozen: bool, deletionEffectiveAt: ?int, deletionGraceDays: ?int,
     *     lapsed: list<array{document: string, deadline: ?string}>,
     *     window: list<array{document: string, deadline: ?string}>,
     *     mergedInto: ?int, mergedIntoName: ?string} $accountStanding
     *     Standing of the person the session acts as, or null when it is anonymous
     * @return self The same frame carrying that standing
     * @throws InvalidArgumentException When a frame that answers, hands over a ticket or carries a browser header, a
     *     connection country or a page address names multiple sockets, or the access-loss reason is invalid for the identity
     */
    public function withAccountStanding(?array $accountStanding): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            sessionToken: $this->sessionToken,
            sessionId: $this->sessionId,
            userId: $this->userId,
            acceptKeys: $this->acceptKeys,
            pendingAck: $this->pendingAck,
            pendingAuthStep: $this->pendingAuthStep,
            rotationTicket: $this->rotationTicket,
            requestId: $this->requestId,
            action: $this->action,
            outcome: $this->outcome,
            accountBlocked: $this->accountBlocked,
            accountStanding: $accountStanding,
            acceptLanguage: $this->acceptLanguage,
            connectionCountry: $this->connectionCountry,
            pageOrigin: $this->pageOrigin,
            reassessUserPages: $this->reassessUserPages,
        );
    }

    /**
     * Returns the same frame addressed to other sockets (HIL-3030).
     *
     * The three values describe one socket and fill only what the frame does not carry already.
     *
     * @param list<string> $acceptKeys Sockets the frame names instead of its own
     * @param ?string $acceptLanguage Accept-Language header of the one socket named, or null for none
     * @param ?string $connectionCountry Country of that socket's connection, ISO 3166-1 alpha-2, or null when it is unknown
     * @param ?string $pageOrigin Origin header of that socket, or null for none
     * @return self The same frame for those sockets
     * @throws InvalidArgumentException When a frame that answers, hands over a ticket or carries a browser header, a
     *     connection country or a page address names multiple sockets, or the connection country is not two uppercase letters
     */
    public function addressedTo(
        array $acceptKeys,
        ?string $acceptLanguage = null,
        ?string $connectionCountry = null,
        ?string $pageOrigin = null,
    ): self {
        return new self(
            accessLossReason: $this->accessLossReason,
            sessionToken: $this->sessionToken,
            sessionId: $this->sessionId,
            userId: $this->userId,
            acceptKeys: $acceptKeys,
            pendingAck: $this->pendingAck,
            pendingAuthStep: $this->pendingAuthStep,
            rotationTicket: $this->rotationTicket,
            requestId: $this->requestId,
            action: $this->action,
            outcome: $this->outcome,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            acceptLanguage: $this->acceptLanguage ?? $acceptLanguage,
            connectionCountry: $this->connectionCountry ?? $connectionCountry,
            pageOrigin: $this->pageOrigin ?? $pageOrigin,
            reassessUserPages: $this->reassessUserPages,
        );
    }

    /**
     * Convert DTO to array for transport.
     *
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            'sessionToken' => $this->sessionToken,
            self::sessionId => $this->sessionId,
            'userId' => $this->userId,
            'acceptKeys' => $this->acceptKeys,
            'pendingAck' => $this->pendingAck,
            'pendingAuthStep' => $this->pendingAuthStep,
            'rotationTicket' => $this->rotationTicket,
            'requestId' => $this->requestId,
            'action' => $this->action,
            'outcome' => $this->outcome,
            self::accountBlocked => $this->accountBlocked,
            self::accountStanding => $this->accountStanding,
            self::accessLossReason => $this->accessLossReason,
            self::acceptLanguage => $this->acceptLanguage,
            self::connectionCountry => $this->connectionCountry,
            self::pageOrigin => $this->pageOrigin,
            self::reassessUserPages => $this->reassessUserPages,
        ];
    }

    /**
     * Create DTO from array.
     *
     * The token is required and the socket list is not: a session whose every tab has gone
     * still has a state, and the frame that says so is what re-decides its pages. What the
     * frame cannot be read without is the session it is about.
     *
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When the payload names no session, omits accessLossReason, or a present field is not of its declared type
     * @throws InvalidArgumentException When a frame that answers, hands over a ticket or carries a browser header, a
     *     connection country or a page address names multiple sockets, the connection country is not two uppercase
     *     letters, or the access-loss reason is invalid for the identity
     */
    public static function fromArray(array $data): static
    {
        if (!array_key_exists(self::sessionId, $data)) {
            throw new InvalidFormatException('Payload carries no session id field');
        }

        return new static(
            sessionToken: self::requireString($data, 'sessionToken'),
            sessionId: self::optionalInt($data, self::sessionId),
            userId: self::optionalInt($data, 'userId'),
            acceptKeys: array_values(array_map(
                static fn(mixed $acceptKey): string => (string)$acceptKey,
                self::optionalArray($data, 'acceptKeys') ?? [],
            )),
            pendingAck: self::optionalString($data, 'pendingAck'),
            pendingAuthStep: HandshakeResponseSignalData::readPendingAuthStep($data),
            rotationTicket: self::optionalString($data, 'rotationTicket'),
            requestId: self::optionalString($data, 'requestId'),
            action: self::optionalString($data, 'action'),
            outcome: self::optionalArray($data, 'outcome'),
            accountBlocked: HandshakeResponseSignalData::readAccountBlocked($data),
            accountStanding: HandshakeResponseSignalData::readAccountStanding($data),
            accessLossReason: self::requireNullableString($data, self::accessLossReason),
            acceptLanguage: self::optionalString($data, self::acceptLanguage),
            connectionCountry: self::optionalString($data, self::connectionCountry),
            pageOrigin: self::optionalString($data, self::pageOrigin),
            reassessUserPages: self::optionalBool($data, self::reassessUserPages) ?? false,
        );
    }

    /**
     * Names the one socket a ticket or an answer is addressed to.
     *
     * A frame carrying either cannot be built with more than one accept key, so this
     * reads that key rather than choosing among several. A frame that somehow carries
     * none answers null, and the project sends nothing - which is the honest outcome
     * for an ending whose connection has gone.
     *
     * @return ?string Accept key of the connection that acted, or null when the frame names none
     */
    public function initiatorAcceptKey(): ?string
    {
        return $this->acceptKeys[0] ?? null;
    }
}
