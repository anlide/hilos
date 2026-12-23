<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\DTO;

use Hilos\Auth\Session\SessionRotationTicket;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\ProtectedMode\ProtectedModeStubCopy;

/**
 * HandshakeWelcomeSignalData - Payload of the framework handshake welcome frame.
 *
 * Outbound-only: sent by WebSocketClient as the first frame of every
 * connection, directly behind the 101 upgrade response. Carries the daemon
 * build timestamp (HILOS_BUILD_TIMESTAMP) that the frontend compares on every
 * (re)connect to force a refresh when the deployed build changed, and the
 * protected-mode block the master reads off the runtime row so a connection
 * caught by a cluster freeze learns at handshake that it is locked out — and,
 * with the copy resolved through {@see ProtectedModeStubCopy}, learns it in
 * words, so the maintenance surface is painted before any subscription is
 * attempted and no empty shell flashes. A connection the mode lets in learns the
 * mirror of that: not the words of the surface, which it does not render, but the
 * sentence of the banner it carries over the running application (HIL-736).
 *
 * It also names the session cookie (HIL-582). The frontend never reads that cookie —
 * it is HttpOnly — but on a token rotation it has to WRITE the auxiliary one beside it,
 * whose name is derived from it ({@see SessionRotationTicket::cookieName()}). The name is
 * a property of the deployment rather than of the rotation, so it rides the welcome every
 * connection already gets instead of the rotation signal almost none of them ever see.
 * Beside it rides the session cookie Domain attribute resolved for this handshake's Host,
 * or null when cookies stay host-only (HIL-2559), so a split-host tab writes the rotation
 * cookie with the same Domain that the server sets and clears.
 *
 * The same frame names the project time zone. The startup guard has already refused a
 * name that is not an IANA zone; this payload requires the field to be present and a
 * string, and the sender passes the installation's answer.
 */
class HandshakeWelcomeSignalData extends BaseDTO implements SignalDataInterface
{
    // Field name constants
    public const string BUILD = 'build';
    public const string SESSION_COOKIE_NAME = 'sessionCookieName';
    public const string SESSION_COOKIE_DOMAIN = 'sessionCookieDomain';
    public const string PROJECT_TIME_ZONE = 'projectTimeZone';
    public const string ANALYTICS_ENABLED = 'analyticsEnabled';
    public const string PROTECTED_MODE = 'protectedMode';
    public const string PROTECTED_MODE_ACTIVE = 'active';
    public const string PROTECTED_MODE_OPERATION = 'operation';
    public const string PROTECTED_MODE_TITLE = 'title';
    public const string PROTECTED_MODE_MESSAGE = 'message';
    public const string PROTECTED_MODE_BANNER_MESSAGE = 'bannerMessage';
    public const string PROTECTED_MODE_ACCEPTS_PASS = 'acceptsPass';
    public const string PROTECTED_MODE_PASS_ISSUED = 'passIssued';

    /**
     * @param string $build Daemon build timestamp ('dev' when not configured)
     * @param string $sessionCookieName Name of this deployment's session cookie
     * @param ?string $sessionCookieDomain Lowercase Domain attribute applied to the session cookie for this Host, or null for host-only
     * @param string $projectTimeZone Project time zone this welcome tells the client
     * @param bool $protectedModeActive Whether this connection is locked out by an active protected-mode freeze
     * @param ?string $protectedModeOperation Operation the freeze protects; null when no freeze holds
     * @param ?string $protectedModeTitle Heading of the maintenance surface; null when no freeze holds
     * @param ?string $protectedModeMessage Sentence under the heading; null when no freeze holds
     * @param bool $protectedModeAcceptsPass Whether the freeze is in its verification window; false
     *                                       whenever no freeze holds and whenever one holds but takes
     *                                       no code yet. A locked-out connection reads it as "the
     *                                       surface may offer a code field", an admitted verifier -
     *                                       whose $protectedModeActive is false, like everybody's
     *                                       once the mode is over - as "the window is still open"
     * @param bool $protectedModePassIssued Whether at least one pass is standing on the freeze row;
     *                                      false whenever no freeze holds and whenever the window is
     *                                      open but nothing has been minted yet. It tells a
     *                                      connection arriving mid-window whether the surface has a
     *                                      field to offer or only the sentence that says to wait
     * @param ?string $protectedModeBannerMessage Sentence of the banner this connection carries over
     *                                            the running application; null whenever no freeze
     *                                            holds and whenever one holds this connection out,
     *                                            which renders the surface instead
     * @param bool $analyticsEnabled Whether this deployment collects analytics
     */
    public function __construct(
        public readonly string $build,
        public readonly string $sessionCookieName,
        public readonly ?string $sessionCookieDomain,
        public readonly string $projectTimeZone,
        public readonly bool $protectedModeActive = false,
        public readonly ?string $protectedModeOperation = null,
        public readonly ?string $protectedModeTitle = null,
        public readonly ?string $protectedModeMessage = null,
        public readonly bool $protectedModeAcceptsPass = false,
        public readonly bool $protectedModePassIssued = false,
        public readonly ?string $protectedModeBannerMessage = null,
        public readonly bool $analyticsEnabled = false,
    ) {
    }

    /**
     * @return array<string, mixed> Wire payload of this welcome
     */
    public function toArray(): array
    {
        return [
            self::BUILD => $this->build,
            self::SESSION_COOKIE_NAME => $this->sessionCookieName,
            self::SESSION_COOKIE_DOMAIN => $this->sessionCookieDomain,
            self::PROJECT_TIME_ZONE => $this->projectTimeZone,
            self::ANALYTICS_ENABLED => $this->analyticsEnabled,
            self::PROTECTED_MODE => [
                self::PROTECTED_MODE_ACTIVE => $this->protectedModeActive,
                self::PROTECTED_MODE_OPERATION => $this->protectedModeOperation,
                self::PROTECTED_MODE_TITLE => $this->protectedModeTitle,
                self::PROTECTED_MODE_MESSAGE => $this->protectedModeMessage,
                self::PROTECTED_MODE_ACCEPTS_PASS => $this->protectedModeAcceptsPass,
                self::PROTECTED_MODE_PASS_ISSUED => $this->protectedModePassIssued,
                self::PROTECTED_MODE_BANNER_MESSAGE => $this->protectedModeBannerMessage,
            ],
        ];
    }

    /**
     * Restores the welcome from its wire payload.
     *
     * The block and all three of its flags are required, and a lowered flag is read
     * as the answer it is: a welcome that does not say whether a freeze holds is not
     * a welcome saying none does. The copy fields are null whenever no
     * freeze holds - and each of the two audiences leaves the other's null even while one
     * does - so they are read as the optional text they are, and a value
     * of another type is refused rather than quietly dropped, which is what the
     * private reader this replaced used to do. The session cookie domain is null for
     * host-only cookies or a non-empty string; an empty string or a non-string is refused.
     * The project time zone is required the same way the build is: absent or not a string,
     * the frame is refused. An empty string is still a string; the startup guard is what
     * refuses a zone the installation cannot use.
     * An older welcome may omit the analytics flag, which defaults to false.
     *
     * @param array<string, mixed> $data Wire payload of one welcome
     * @return static Welcome restored from that payload
     * @throws InvalidFormatException When the welcome carries no build, session cookie name, project time zone,
     *                                or protected-mode block, an invalid session cookie domain, or a non-boolean analytics flag
     */
    public static function fromArray(array $data): static
    {
        $protectedMode = self::requireArray($data, self::PROTECTED_MODE);
        $sessionCookieDomain = self::optionalString($data, self::SESSION_COOKIE_DOMAIN);
        if ($sessionCookieDomain === '') {
            throw new InvalidFormatException(
                'Payload carries an empty string under key ' . self::SESSION_COOKIE_DOMAIN,
            );
        }

        return new static(
            build: self::requireString($data, self::BUILD),
            // Read without a fallback: a frame that does not name the session cookie is a
            // frame the frontend could not rotate on, and an empty name would produce an
            // auxiliary cookie called `_rotate` on every deployment that ever saw one.
            sessionCookieName: self::requireString($data, self::SESSION_COOKIE_NAME),
            sessionCookieDomain: $sessionCookieDomain,
            // Presence and type only. A name that is not an IANA zone never reaches a
            // live welcome: the startup guard refuses it before the process accepts work.
            projectTimeZone: self::requireString($data, self::PROJECT_TIME_ZONE),
            protectedModeActive: self::requireBool($protectedMode, self::PROTECTED_MODE_ACTIVE),
            protectedModeOperation: self::optionalString($protectedMode, self::PROTECTED_MODE_OPERATION),
            protectedModeTitle: self::optionalString($protectedMode, self::PROTECTED_MODE_TITLE),
            protectedModeMessage: self::optionalString($protectedMode, self::PROTECTED_MODE_MESSAGE),
            protectedModeAcceptsPass: self::requireBool($protectedMode, self::PROTECTED_MODE_ACCEPTS_PASS),
            protectedModePassIssued: self::requireBool($protectedMode, self::PROTECTED_MODE_PASS_ISSUED),
            protectedModeBannerMessage: self::optionalString($protectedMode, self::PROTECTED_MODE_BANNER_MESSAGE),
            analyticsEnabled: array_key_exists(self::ANALYTICS_ENABLED, $data) && self::requireBool($data, self::ANALYTICS_ENABLED),
        );
    }
}
