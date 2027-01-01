<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\DTO;

use Hilos\DataExport\DTO\DataExportStateSignalData;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Flow\DTO\AuthConvergeSignalData;
use Hilos\Auth\Impersonation\DTO\ImpersonationPolicySignalData;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionAccessLossReason;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\BaseDTO;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\I18n\DTO\LanguageChoice;
use Hilos\I18n\DTO\TabLanguage;
use Hilos\I18n\DTO\TabLanguageAddresses;
use Hilos\Theme\DTO\ThemeSettingsSignalData;
use Hilos\Users\AccountStanding;
use Hilos\Users\AccountStandingResolver;

/**
 * HandshakeResponseSignalData - Signal data for the session handshake response.
 *
 * Framework-owned (HIL-361): the payload is entirely session-generic, so every
 * project reuses it, and who the session is comes built by the framework
 * ({@see AbstractAgent::handshakeIdentity()}). Carries the session-scope payload in the
 * `{entities: {currentUser: {...}, impersonatedBy: null|{...}}}` wire form: the
 * frontend normalizer upserts the current-user (and, when impersonating, the
 * impersonating admin) entity fragment into the session entity store and places
 * the references in the session data store. The `impersonatedBy` slot is the
 * single source the frontend derives `impersonating` from (non-null ⇒ the
 * session is being impersonated), symmetric with `currentUser`: null clears it.
 * Display name updates, page snapshots, and session fields are sent through
 * browser rows after page subscription.
 *
 * Target client ID is handled by WebSocketSignalData wrapper for routing.
 *
 * Alongside the entities travels the plain `{data: {pendingAck: ...}}` section
 * (HIL-422): the ack the receiving CONNECTION still owes its person, or null when it
 * owes none. The key is written on every response rather than only when set, because
 * the frontend derives the surface from it — an omitted key would read as "unchanged"
 * where the clearing is the whole message. It is per-connection, so one broadcast of
 * the same identity carries a different value to each socket of the session.
 *
 * The same section carries the session context every socket is told (HIL-486):
 * `serverTimeMs`, the server's own "now", and `pendingAuthStep`, the authentication
 * step this session stands on and has not finished. The step node names its own flow
 * (HIL-648): `intent` says whether the session is registering or recovering a
 * password, `step` says which screen of that flow it stands on, and the remaining
 * members describe the address the flow runs against. One node covers both flows
 * because a session cannot stand in two of them at once, so a fresh tab reads its
 * screen from a single key instead of guessing which of several was written.
 *
 * The node names a REASON as well (HIL-833): `code` says why the session stands where
 * it does, in the same vocabulary {@see AuthConvergeSignalData} pushes to a connection
 * that is on the wire. The two doors then carry one triple — step, intent, reason — and
 * the surface takes them apart on one path instead of two that resemble each other. It
 * is what lets the handshake tell a browser something it MISSED rather than only where
 * it left off: a session whose address was registered by somebody else while it was
 * asleep comes back to the identifier field knowing the address is taken, instead of to
 * a code screen for a registration that has quietly stopped being winnable. `expiresAt`
 * is nullable for the same reason — that step counts down to nothing, and there is no
 * moment to promise.
 * Server time rides the handshake because the browser clock is not evidence — a
 * countdown drawn against it runs out early or never — so the client measures the
 * offset once per handshake and reads every absolute moment the backend sends
 * against that. Both keys are written for an anonymous session too: an anonymous
 * session is exactly the one that may be halfway through such a flow, and it needs
 * the clock to draw that step's expiry.
 *
 * `codeDelivery` joins them (HIL-830): whether this installation can deliver a
 * one-time code to an email address and whether it can deliver one to a phone number.
 * It rides the handshake because the surface has to know it BEFORE anything is typed
 * — a deployment with nothing to send with should decline to offer registration
 * rather than walk somebody to a code screen for a letter that cannot be sent — and
 * gives each new connection the current answer. A channel may read settings that change
 * under a live process; the settings library sends those changes to existing connections
 * on hilos_code_delivery (HIL-1102). It reaches an anonymous session, which is
 * the only one it concerns, for the same reason the auth step does. A response that
 * carries it as null is one that never passed the framework's stamp; the surface reads
 * that as "everything is deliverable", which is what every deployment did before the
 * key existed.
 *
 * `authMethods` is the installation's enabled sign-in methods (HIL-427), in the order
 * the surface draws them, each with the name a provider's button shows. It rides the
 * handshake for the reason `codeDelivery` does - the surface has to know it before
 * anything is typed. The set also changes under a live process: an
 * administrator switches a method, and the settings library sends the new set to every
 * connection on its own frame. The handshake gives a new connection the set as it is
 * now; the frame keeps the old ones in step. Null means the stamp never ran.
 *
 * `passkeyAllowsUnproven` rides beside it (HIL-1105): whether a passkey may start an account
 * on an unconfirmed address. It is read together with the set and travels on the same frame
 * after a change, so a new connection gets the two as they stand together. Null means the
 * stamp never ran; the surface reads that, and an absent key, as no.
 *
 * The step node also describes a sign-in held on its SECOND FACTOR (HIL-494): step
 * `second_factor` or `second_factor_setup` under the sign-in intent, `expiresAt` the moment
 * the held sign-in runs out, and a `secondFactor` member with what the code screen needs -
 * how many days the device checkbox promises and when an already asked removal takes effect.
 * Such a step names no address - the person proved one on the way in and the screen does
 * not repeat it - so `identifier` and `kind` are null on it and only on it; every other
 * step still names both.
 *
 * `accountBlocked` is the "Access closed" card (HIL-289): the blocked account this browser lost
 * or was refused, named by its confirmed address (null when it has none) and carrying its
 * nullable dataExport state. The whole node is null when the session holds no card. It rides every response, the anonymous one above all,
 * because the browser that lost an account is anonymous by then; a response carrying null takes
 * the card down, so a stamp that forgot it would too, which is why the framework stamps it
 * ({@see withAccountBlocked()}) rather than the project.
 *
 * `accountStanding` is the standing of the person the session acts as (HIL-945) - under
 * impersonation the represented one: the three facts and the one shown, in the shape
 * {@see AccountStanding::toArray()} writes. Null for an anonymous session. The shell draws the
 * deletion strip, the impersonation strip's tone and the avatar ring from it, and the freeze
 * screen reads it; the framework stamps it ({@see withAccountStanding()}) for the same reason it
 * stamps the card.
 *
 * `adminViewMode` is the node's admin view mode (HIL-1253): whether a non-admin may open the admin
 * section on this node to look. It is the node's fact, not the session's, and rides every response,
 * the anonymous one included, because the browser derives what the admin section is to it from this
 * and the admin flag together, from one frame. Null means the stamp never ran; the surface reads
 * null, an absent key and anything but true as off - the same fail-closed default the admin flag
 * takes. The framework stamps it ({@see withAdminViewMode()}) on every send path.
 *
 * `impersonationPolicy` is the set of impersonation settings an open tab draws a takeover and card
 * by (HIL-1170, HIL-1307, {@see ImpersonationPolicySignalData}): allowed, scope/view-only, carried
 * rights, account access, and whether blocked, frozen or equal accounts may be taken over. Like the
 * view mode it is the installation's fact and rides every response; a change between handshakes
 * arrives on {@see HilosSignalConstants::HILOS_IMPERSONATION_POLICY}. Null means the stamp never
 * ran; the surface reads it as the defaults. The framework stamps it
 * ({@see withImpersonationPolicy()}) on every send path.
 *
 * `themeSettings` is the installation's switching flag and default theme (HIL-1428,
 * {@see ThemeSettingsSignalData}). The framework stamps it on the anonymous and authenticated
 * response alike; later changes reach every connection on
 * {@see HilosSignalConstants::HILOS_THEME_SETTINGS}. Null means the stamp has not run.
 *
 * `tabLanguage` is the language and the region the receiving tab shows (HIL-109): the language's
 * id, code and direction, the locale's id and code, and its display formats. The key is always present.
 * The framework stamps the decision for each tab in {@see AbstractAgent::sendHandshakeResponse()}.
 * The optional translationRevision belongs to that decision on the connection row. A numbered null
 * clears the language while the default language has no row. Without I18N or on a failed read or
 * write the tab receives an unnumbered null. A decision calculated without a row has no revision.
 *
 * `languageChoice` is the person's own choice that `tabLanguage` was built from (HIL-2299), in the
 * shape {@see LanguageChoice::toArray()} writes: a guest's from the browser session, a signed-in
 * person's from the account. It is handed over
 * as stored, even when it is not available now and the tab shows another language. The key is
 * written on every response; null means nothing was chosen or the project lacks the I18N feature.
 *
 * `languageAddresses` is what the door of the language choice leads by (HIL-2314), in the shape
 * {@see TabLanguageAddresses::toArray()} writes: every declared language host keyed by its language
 * code, and the main host. Only a tab whose language is set by the address of its page receives it -
 * the language of the address is the language `tabLanguage` names; it is per connection, like that
 * language. The key is written on every response; null means the tab is on the main address, the
 * language of its address is not available now, or the project lacks the I18N feature.
 */
final class HandshakeResponseSignalData extends BaseDTO implements SignalDataInterface
{
    public const string entities = 'entities';
    public const string currentUser = 'currentUser';
    public const string impersonatedBy = 'impersonatedBy';
    public const string id = 'id';
    public const string name = 'name';
    public const string admin = 'admin';
    public const string photo = 'photo';
    public const string themePick = 'themePick';
    public const string themePickInitialized = 'themePickInitialized';
    public const string timeZone = 'timeZone';
    public const string data = 'data';
    public const string pendingAck = 'pendingAck';
    public const string serverTimeMs = 'serverTimeMs';
    public const string pendingAuthStep = 'pendingAuthStep';
    public const string codeDelivery = 'codeDelivery';
    public const string authMethods = 'authMethods';
    public const string passkeyAllowsUnproven = 'passkeyAllowsUnproven';
    public const string email = 'email';
    public const string phone = 'phone';
    public const string identifier = 'identifier';
    public const string kind = 'kind';
    public const string intent = 'intent';
    public const string step = 'step';
    public const string channel = 'channel';
    public const string expiresAt = 'expiresAt';
    public const string resendAt = 'resendAt';
    public const string code = 'code';
    public const string message = 'message';
    public const string secondFactor = 'secondFactor';
    public const string acceptedRevisions = 'acceptedRevisions';
    public const string trustDeviceDays = 'trustDeviceDays';
    public const string resetEffectiveAt = 'resetEffectiveAt';
    public const string accountBlocked = 'accountBlocked';
    public const string accountStanding = 'accountStanding';
    public const string accessLossReason = 'accessLossReason';
    public const string adminViewMode = 'adminViewMode';
    public const string impersonationPolicy = 'impersonationPolicy';
    public const string themeSettings = 'themeSettings';
    public const string tabLanguage = 'tabLanguage';
    public const string translationRevision = 'translationRevision';
    public const string languageChoice = 'languageChoice';
    public const string languageAddresses = 'languageAddresses';

    /**
     * Creates handshake response signal data.
     *
     * The current-user fields are null for an anonymous session, which clears the
     * frontend current user; an authenticated session carries the durable user id
     * and name. The impersonator fields are null unless the session is being
     * impersonated, in which case they carry the admin behind the impersonation.
     *
     * The admin flag travels with the identity because the shell decides what to
     * show from it — the admin entry is drawn for an admin and for nobody else.
     * It is false for an anonymous session and for a project that answers no
     * admin identity, so a shell that was told nothing shows no admin entry:
     * the same fail-closed default the page access gate takes.
     *
     * @param ?int $selfId Authenticated user id, or null when the session is anonymous
     * @param ?string $selfName Authenticated user display name, or null when anonymous
     * @param bool $selfAdmin Whether the authenticated user holds the admin privilege
     * @param ?int $impersonatorId Impersonating admin's user id, or null when not impersonating
     * @param ?string $impersonatorName Impersonating admin's display name, or null when not impersonating
     * @param ?string $pendingAck Ack the receiving connection still owes (a {@see SessionAck} value), or null
     * @param ?int $serverTimeMs Server "now" in epoch milliseconds, or null before the session context is stamped
     * @param ?array{identifier: ?string, kind: ?string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string, resendAt?: int,
     *     acceptedRevisions?: array<string, string>,
     *     secondFactor?: array{trustDeviceDays: ?int, resetEffectiveAt: ?int}} $pendingAuthStep
     *     Authentication step the session stands on, or null when it stands on none
     * @param ?array{email: bool, phone: bool} $codeDelivery What this installation can deliver a one-time
     *     code to, or null before the session context is stamped
     * @param ?list<array{key: string, name: ?string, ready: bool}> $authMethods Enabled sign-in methods in button order,
     *     or null before the session context is stamped
     * @param ?bool $passkeyAllowsUnproven Whether a passkey may start an account on an unconfirmed address,
     *     or null before the session context is stamped
     * @param ?array{identifier: ?string, dataExport: ?array<string, mixed>} $accountBlocked
     *     Blocked account the session lost, or null when it holds no card
     * @param ?array{shown: string, blocked: bool, frozen: bool, deletionEffectiveAt: ?int, deletionGraceDays: ?int,
     *     lapsed: list<array{document: string, deadline: ?string}>,
     *     window: list<array{document: string, deadline: ?string}>,
     *     mergedInto: ?int, mergedIntoName: ?string} $accountStanding
     *     Standing of the person the session acts as ({@see AccountStanding}), or null when it is anonymous
     * @param ?bool $adminViewMode Whether this node is in the admin view mode, or null before the framework stamp
     * @param ?array{viewOnly: bool, carryAdmin: bool, allowed: bool, accountAccess: bool,
     *     blocked: bool, frozen: bool, equal: bool} $impersonationPolicy Impersonation policy of the installation,
     *     or null before the framework stamp
     * @param ?array{switchingEnabled: bool, defaultTheme: string} $themeSettings Theme settings of the installation,
     *     or null before the framework stamp
     * @param ?array<string, mixed> $tabLanguage Language and region of the tab as {@see TabLanguage::toArray()} writes them,
     *     or null without the I18N feature, before the default language has a row, or before the framework stamp
     * @param ?array{languageId: int, localeId: ?int} $languageChoice Choice the tab's language was built from as
     *     {@see LanguageChoice::toArray()} writes it, or null when nothing was chosen, without the I18N feature,
     *     or before the framework stamp
     * @param ?array{hosts: array<string, string>, mainHost: string} $languageAddresses Language addresses the tab's
     *     language choice leads by as {@see TabLanguageAddresses::toArray()} writes them, or null when the tab's
     *     language is not set by its address, without the I18N feature, or before the framework stamp
     * @param ?string $selfPhoto Variant URL of the person's published photo, or null for initials
     * @param ?string $selfThemePick Stored theme choice, or null when there is no personal position
     * @param bool $selfThemePickInitialized Whether an account choice was ever saved, including a reset
     * @param ?string $selfTimeZone Stored personal IANA time zone, or null for automatic selection
     * @param ?string $accessLossReason Live reason access was lost, or null when this frame reports no loss
     * @param ?int $translationRevision Revision accepted for this tab's language, or null without confirmation
     * @throws InvalidArgumentException When the revision is nonpositive or the access-loss reason or its identity is invalid
     */
    public function __construct(
        public readonly ?int $selfId = null,
        public readonly ?string $selfName = null,
        public readonly bool $selfAdmin = false,
        public readonly ?string $selfPhoto = null,
        public readonly ?int $impersonatorId = null,
        public readonly ?string $impersonatorName = null,
        public readonly ?string $pendingAck = null,
        public readonly ?int $serverTimeMs = null,
        public readonly ?array $pendingAuthStep = null,
        public readonly ?array $codeDelivery = null,
        public readonly ?array $authMethods = null,
        public readonly ?bool $passkeyAllowsUnproven = null,
        public readonly ?array $accountBlocked = null,
        public readonly ?array $accountStanding = null,
        public readonly ?bool $adminViewMode = null,
        public readonly ?array $impersonationPolicy = null,
        public readonly ?array $themeSettings = null,
        public readonly ?array $tabLanguage = null,
        public readonly ?array $languageChoice = null,
        public readonly ?array $languageAddresses = null,
        public readonly ?string $selfThemePick = null,
        public readonly bool $selfThemePickInitialized = false,
        public readonly ?string $selfTimeZone = null,
        public readonly ?string $accessLossReason = null,
        public readonly ?int $translationRevision = null,
    ) {
        if ($translationRevision !== null && $translationRevision < 1) {
            throw new InvalidArgumentException('Translation revision must be positive');
        }
        if ($accessLossReason !== null) {
            if (!in_array($accessLossReason, SessionAccessLossReason::ALL, true)) {
                throw new InvalidArgumentException('Unknown session access-loss reason');
            }
            if ($selfId !== null) {
                throw new InvalidArgumentException('An access-loss reason requires an anonymous identity');
            }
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
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same identity addressed to a connection that owes a different ack.
     *
     * The identity half of the response is built once per session — one user, one
     * name, one impersonator — while the ack half belongs to a single socket. A
     * broadcast therefore builds the response once and re-addresses it per connection
     * through this, instead of resolving the user again for every tab.
     *
     * @param ?string $pendingAck Ack the addressed connection owes (a {@see SessionAck} value), or null for none
     * @return self The same response carrying that ack
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withPendingAck(?string $pendingAck): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the "Access closed" card the session holds (HIL-289).
     *
     * The third axis beside {@see withPendingAck()} and {@see withSessionContext()}: the card is a
     * mark on the session row, which the project does not read, so it arrives on the state frame
     * and the framework stamps it here on every send path.
     *
     * @param ?array{identifier: ?string, dataExport: ?array<string, mixed>} $accountBlocked
     *     Blocked account the session lost, or null when it holds no card
     * @return self The same response carrying that card
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withAccountBlocked(?array $accountBlocked): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the standing of the person the session acts as (HIL-945).
     *
     * A fourth axis beside the card: the standing is composed by the framework in one place
     * ({@see AccountStandingResolver}) and arrives on the state frame, so the framework stamps it
     * on every send path and the project never builds it. Null for an anonymous session.
     *
     * @param ?array{shown: string, blocked: bool, frozen: bool, deletionEffectiveAt: ?int, deletionGraceDays: ?int,
     *     lapsed: list<array{document: string, deadline: ?string}>,
     *     window: list<array{document: string, deadline: ?string}>,
     *     mergedInto: ?int, mergedIntoName: ?string} $accountStanding
     *     Standing of the person the session acts as, or null when it is anonymous
     * @return self The same response carrying that standing
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withAccountStanding(?array $accountStanding): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the node's admin view mode (HIL-1253).
     *
     * Another axis of the stamp: the mode is the node's fact, read from its runtime row, which the
     * project does not read, so the framework stamps it on every send path - the anonymous response
     * included, since a guest is the viewer it concerns most - and the project never builds it.
     *
     * @param bool $adminViewMode Whether this node is in the admin view mode
     * @return self The same response carrying that mode
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withAdminViewMode(bool $adminViewMode): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the installation's impersonation policy (HIL-1170).
     *
     * The axis of the view mode's kind: the installation's fact, which the project does not read, so
     * the framework stamps it on every send path and the project never builds it.
     *
     * @param array{viewOnly: bool, carryAdmin: bool, allowed: bool, accountAccess: bool,
     *     blocked: bool, frozen: bool, equal: bool} $impersonationPolicy Impersonation policy in force
     * @return self The same response carrying that policy
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withImpersonationPolicy(array $impersonationPolicy): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * @param array{switchingEnabled: bool, defaultTheme: string} $themeSettings Theme settings in force
     * @return self The same response carrying the theme settings
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withThemeSettings(array $themeSettings): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the language and the region of the addressed tab (HIL-109).
     *
     * Per connection, like the ack: the framework decides it for each tab where it stamps the
     * response, so one broadcast of an identity carries each socket its own. Replace the revision
     * with the language, including when that language is null.
     *
     * @param ?array<string, mixed> $tabLanguage Language and region as {@see TabLanguage::toArray()} writes them, or null
     * @param ?int $translationRevision Revision of this decision, or null without confirmation
     * @return self The same response carrying that language and region
     * @throws InvalidArgumentException When the revision is nonpositive or the access-loss reason or its identity is invalid
     */
    public function withTabLanguage(?array $tabLanguage, ?int $translationRevision = null): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $tabLanguage,
            translationRevision: $translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the language choice the tab's language was built from (HIL-2299).
     *
     * A guest's is the pair on the browser session, a signed-in person's the pair on the account; it is
     * handed over as stored, even when it is not available now. Null is written as it is - nothing was
     * chosen, or the project lacks the I18N feature.
     *
     * @param ?array{languageId: int, localeId: ?int} $languageChoice Choice as {@see LanguageChoice::toArray()} writes it, or null
     * @return self The same response carrying that choice
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withLanguageChoice(?array $languageChoice): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $languageChoice,
            languageAddresses: $this->languageAddresses,
        );
    }

    /**
     * Returns the same response carrying the language addresses the tab's language choice leads by (HIL-2314).
     *
     * Per connection, like the tab's language: only a tab whose language is set by the address of its page
     * is handed them. Null is written as it is - the tab is on the main address, the language of its address
     * is not available now, or the project lacks the I18N feature.
     *
     * @param ?array{hosts: array<string, string>, mainHost: string} $languageAddresses Language addresses as
     *     {@see TabLanguageAddresses::toArray()} writes them, or null
     * @return self The same response carrying those addresses
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withLanguageAddresses(?array $languageAddresses): self
    {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $this->serverTimeMs,
            pendingAuthStep: $this->pendingAuthStep,
            codeDelivery: $this->codeDelivery,
            authMethods: $this->authMethods,
            passkeyAllowsUnproven: $this->passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $languageAddresses,
        );
    }

    /**
     * Returns the same response stamped with the session context (HIL-486).
     *
     * The twin of {@see withPendingAck()} on the other axis: the identity half is
     * built by the project hook, which knows the user store and nothing about the
     * clock or the auth flows, so the framework stamps those onto whatever
     * the project answered. Every send path goes through it — a response that left
     * either key out would silently keep the browser on the offset and the step it
     * happened to hold, which is exactly what a re-handshake exists to refresh.
     *
     * @param int $serverTimeMs Server "now" in epoch milliseconds
     * @param ?array{identifier: ?string, kind: ?string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string, resendAt?: int,
     *     acceptedRevisions?: array<string, string>,
     *     secondFactor?: array{trustDeviceDays: ?int, resetEffectiveAt: ?int}} $pendingAuthStep
     *     Authentication step the session stands on, or null when it stands on none
     * @param array{email: bool, phone: bool} $codeDelivery What this installation can deliver a one-time code to
     * @param list<array{key: string, name: ?string, ready: bool}> $authMethods Enabled sign-in methods in button order
     * @param bool $passkeyAllowsUnproven Whether a passkey may start an account on an unconfirmed address
     * @return self The same response carrying that session context
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public function withSessionContext(
        int $serverTimeMs,
        ?array $pendingAuthStep,
        array $codeDelivery,
        array $authMethods,
        bool $passkeyAllowsUnproven,
    ): self {
        return new self(
            accessLossReason: $this->accessLossReason,
            selfThemePick: $this->selfThemePick,
            selfThemePickInitialized: $this->selfThemePickInitialized,
            selfTimeZone: $this->selfTimeZone,
            selfId: $this->selfId,
            selfName: $this->selfName,
            selfAdmin: $this->selfAdmin,
            selfPhoto: $this->selfPhoto,
            impersonatorId: $this->impersonatorId,
            impersonatorName: $this->impersonatorName,
            pendingAck: $this->pendingAck,
            serverTimeMs: $serverTimeMs,
            pendingAuthStep: $pendingAuthStep,
            codeDelivery: $codeDelivery,
            authMethods: $authMethods,
            passkeyAllowsUnproven: $passkeyAllowsUnproven,
            accountBlocked: $this->accountBlocked,
            accountStanding: $this->accountStanding,
            adminViewMode: $this->adminViewMode,
            impersonationPolicy: $this->impersonationPolicy,
            themeSettings: $this->themeSettings,
            tabLanguage: $this->tabLanguage,
            translationRevision: $this->translationRevision,
            languageChoice: $this->languageChoice,
            languageAddresses: $this->languageAddresses,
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
            self::entities => [
                self::currentUser => $this->selfId === null
                    ? null
                    : [
                        self::id => $this->selfId,
                        self::name => $this->selfName,
                        self::admin => $this->selfAdmin,
                        self::photo => $this->selfPhoto,
                        self::themePick => $this->selfThemePick,
                        self::themePickInitialized => $this->selfThemePickInitialized,
                        self::timeZone => $this->selfTimeZone,
                    ],
                self::impersonatedBy => $this->impersonatorId === null
                    ? null
                    : [
                        self::id => $this->impersonatorId,
                        self::name => $this->impersonatorName,
                    ],
            ],
            self::data => [
                self::pendingAck => $this->pendingAck,
                self::serverTimeMs => $this->serverTimeMs,
                self::pendingAuthStep => $this->pendingAuthStep,
                self::codeDelivery => $this->codeDelivery,
                self::authMethods => $this->authMethods,
                self::passkeyAllowsUnproven => $this->passkeyAllowsUnproven,
                self::accountBlocked => $this->accountBlocked,
                self::accountStanding => $this->accountStanding,
                self::accessLossReason => $this->accessLossReason,
                self::adminViewMode => $this->adminViewMode,
                self::impersonationPolicy => $this->impersonationPolicy,
                self::themeSettings => $this->themeSettings,
                self::tabLanguage => $this->tabLanguage,
                ...($this->translationRevision === null ? [] : [self::translationRevision => $this->translationRevision]),
                self::languageChoice => $this->languageChoice,
                self::languageAddresses => $this->languageAddresses,
            ],
        ];
    }

    /**
     * Create DTO from wire payload.
     *
     * An anonymous session is written as a null current-user node, so a payload
     * without one still builds the empty response a guest gets - that absence is
     * the contract, not a gap. What a present node may not do is arrive without
     * the fields that make it an identity: the id and the admin flag are required
     * inside it, and the display name is the one field a project is allowed to
     * answer as null. The impersonator node is read the same way when it is there.
     *
     * The ack is read on both branches: a response can clear the current user and
     * still owe the socket a sentence, and dropping it on the anonymous branch would
     * make the round trip lossy for exactly the payload the logout path sends. The
     * session context is read on both for the stronger reason: the session halfway
     * through registration or password recovery is anonymous by definition, so the
     * anonymous branch is the one that carries it. The node's admin view mode is read on both too, and
     * the anonymous session needs it most: a guest is the viewer the mode opens the admin section to.
     *
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When data omits accessLossReason, a required field is missing, a type is wrong or a revision is invalid
     * @throws InvalidArgumentException When the access-loss reason is unknown or the identity is authenticated
     */
    public static function fromArray(array $data): static
    {
        $entities = self::optionalArray($data, self::entities) ?? [];
        $currentUser = self::optionalArray($entities, self::currentUser);
        $impersonatedBy = self::optionalArray($entities, self::impersonatedBy);
        $section = self::optionalArray($data, self::data) ?? [];
        $pendingAck = self::optionalString($section, self::pendingAck);
        $serverTimeMs = self::optionalInt($section, self::serverTimeMs);
        $pendingAuthStep = self::readPendingAuthStep($section);
        $codeDelivery = self::readCodeDelivery($section);
        $authMethods = self::readAuthMethods($section);
        $passkeyAllowsUnproven = self::optionalBool($section, self::passkeyAllowsUnproven);
        $accountBlocked = self::readAccountBlocked($section);
        $accountStanding = self::readAccountStanding($section);
        $adminViewMode = self::optionalBool($section, self::adminViewMode);
        $impersonationPolicy = self::optionalArray($section, self::impersonationPolicy);
        if ($impersonationPolicy !== null) {
            $impersonationPolicy = ImpersonationPolicySignalData::fromArray($impersonationPolicy)->toArray();
        }
        $themeSettings = self::optionalArray($section, self::themeSettings);
        if ($themeSettings !== null) {
            $themeSettings = ThemeSettingsSignalData::fromArray($themeSettings)->toArray();
        }
        $tabLanguage = self::optionalArray($section, self::tabLanguage);
        if ($tabLanguage !== null) {
            $tabLanguage = TabLanguage::fromArray($tabLanguage)->toArray();
        }
        $translationRevision = array_key_exists(self::translationRevision, $section) ? self::requireInt($section, self::translationRevision) : null;
        if ($translationRevision !== null && $translationRevision < 1) {
            throw new InvalidFormatException('A supplied translation revision must be a positive integer');
        }
        $languageChoice = self::optionalArray($section, self::languageChoice);
        if ($languageChoice !== null) {
            $languageChoice = LanguageChoice::fromArray($languageChoice)->toArray();
        }
        $languageAddresses = self::optionalArray($section, self::languageAddresses);
        if ($languageAddresses !== null) {
            $languageAddresses = TabLanguageAddresses::fromArray($languageAddresses)->toArray();
        }
        $accessLossReason = self::requireNullableString($section, self::accessLossReason);
        if ($currentUser === null) {
            return new static(
                pendingAck: $pendingAck,
                serverTimeMs: $serverTimeMs,
                pendingAuthStep: $pendingAuthStep,
                codeDelivery: $codeDelivery,
                authMethods: $authMethods,
                passkeyAllowsUnproven: $passkeyAllowsUnproven,
                accountBlocked: $accountBlocked,
                accountStanding: $accountStanding,
                accessLossReason: $accessLossReason,
                adminViewMode: $adminViewMode,
                impersonationPolicy: $impersonationPolicy,
                themeSettings: $themeSettings,
                tabLanguage: $tabLanguage,
                translationRevision: $translationRevision,
                languageChoice: $languageChoice,
                languageAddresses: $languageAddresses,
            );
        }

        return new static(
            selfId: self::requireInt($currentUser, self::id),
            selfName: self::optionalString($currentUser, self::name),
            selfAdmin: self::requireBool($currentUser, self::admin),
            selfPhoto: self::optionalString($currentUser, self::photo),
            selfThemePick: self::optionalString($currentUser, self::themePick),
            selfThemePickInitialized: self::requireBool($currentUser, self::themePickInitialized),
            selfTimeZone: self::optionalString($currentUser, self::timeZone),
            impersonatorId: $impersonatedBy === null ? null : self::requireInt($impersonatedBy, self::id),
            impersonatorName: $impersonatedBy === null ? null : self::optionalString($impersonatedBy, self::name),
            pendingAck: $pendingAck,
            serverTimeMs: $serverTimeMs,
            pendingAuthStep: $pendingAuthStep,
            codeDelivery: $codeDelivery,
            authMethods: $authMethods,
            passkeyAllowsUnproven: $passkeyAllowsUnproven,
            accountBlocked: $accountBlocked,
            accountStanding: $accountStanding,
            accessLossReason: $accessLossReason,
            adminViewMode: $adminViewMode,
            impersonationPolicy: $impersonationPolicy,
            themeSettings: $themeSettings,
            tabLanguage: $tabLanguage,
            translationRevision: $translationRevision,
            languageChoice: $languageChoice,
            languageAddresses: $languageAddresses,
        );
    }

    /**
     * Reads the "Access closed" card back into its declared shape (HIL-289).
     *
     * Shared with {@see SessionStateSignalData}, which carries the same node under the same key, so
     * the two ends of the seam cannot read it differently. A present node always comes back with its
     * address and dataExport members, both nullable: an account with no confirmed address is still a card.
     *
     * @param array<string, mixed> $section Map holding the node under `accountBlocked`
     * @return ?array{identifier: ?string, dataExport: ?array<string, mixed>} Node, or null when the session holds no card
     * @throws InvalidFormatException When the node or its address is not of the declared type
     */
    public static function readAccountBlocked(array $section): ?array
    {
        $node = self::optionalArray($section, self::accountBlocked);
        if ($node === null) {
            return null;
        }

        return [
            self::identifier => self::optionalString($node, self::identifier),
            DataExportStateSignalData::dataExport => DataExportStateSignalData::fromArray($node)->dataExport,
        ];
    }

    /**
     * Reads the standing of the person the session acts as back into its declared shape (HIL-945).
     *
     * Shared with {@see SessionStateSignalData}, which carries the same node under the same key. A
     * present node comes back with every member: the verdict names every fact, not only the one
     * it shows, the documents still inside their window ride beside the lapsed ones (HIL-500), and
     * a merged account says where it went (HIL-1292) - both of those members null for anybody else.
     *
     * @param array<string, mixed> $section Map holding the node under `accountStanding`
     * @return ?array{shown: string, blocked: bool, frozen: bool, deletionEffectiveAt: ?int, deletionGraceDays: ?int,
     *     lapsed: list<array{document: string, deadline: ?string}>,
     *     window: list<array{document: string, deadline: ?string}>,
     *     mergedInto: ?int, mergedIntoName: ?string} Node, or null for an anonymous session
     * @throws InvalidFormatException When the node or one of its members is not of the declared type
     */
    public static function readAccountStanding(array $section): ?array
    {
        $node = self::optionalArray($section, self::accountStanding);
        if ($node === null) {
            return null;
        }

        $deletionGraceDays = self::optionalInt($node, AccountStanding::deletionGraceDays);
        if ($deletionGraceDays !== null && $deletionGraceDays < 1) {
            throw new InvalidFormatException('Deletion grace days must be a positive integer');
        }

        return [
            AccountStanding::shown => self::requireString($node, AccountStanding::shown),
            AccountStanding::blocked => self::requireBool($node, AccountStanding::blocked),
            AccountStanding::frozen => self::requireBool($node, AccountStanding::frozen),
            AccountStanding::deletionEffectiveAt => self::optionalInt($node, AccountStanding::deletionEffectiveAt),
            AccountStanding::deletionGraceDays => $deletionGraceDays,
            AccountStanding::lapsed => self::readStandingDocuments($node, AccountStanding::lapsed),
            AccountStanding::window => self::readStandingDocuments($node, AccountStanding::window),
            AccountStanding::mergedInto => self::optionalInt($node, AccountStanding::mergedInto),
            AccountStanding::mergedIntoName => self::optionalString($node, AccountStanding::mergedIntoName),
        ];
    }

    /**
     * Reads the unfinished authentication step back into its declared shape.
     *
     * Shared with {@see SessionStateSignalData}, which carries the same node under the same key, so
     * both ends of the seam enforce the same shape and key order. Rebuilt field by field rather than
     * handed through as the map that arrived: this is the parse boundary, and the node is the one
     * part of the response the surface navigates by — a member missing from it would surface as a
     * code screen with no identifier to name and no moment to count down to.
     *
     * Two of the seven are read as optional, and the pair is what the identifier step
     * is made of (HIL-833): a session told its address was taken while it was away
     * stands on no code and therefore on no expiry, so the moment is absent rather
     * than invented, and the reason is present rather than guessed from the step.
     *
     * Registration and recovery code steps also carry {@see self::resendAt} as a required
     * epoch-millisecond integer (HIL-2676), placed before {@see self::acceptedRevisions}; every
     * other step omits the key and refuses a payload carrying it.
     *
     * The address is optional since HIL-494: a sign-in held on its second factor names none,
     * and neither does the address field it is sent back to when the hold ends. The second-factor
     * member is read only where it came.
     *
     * @param array<string, mixed> $section Plain data section of the response
     * @return ?array{identifier: ?string, kind: ?string, intent: string, step: string,
     *     channel: ?string, expiresAt: ?int, code: ?string, message: ?string, resendAt?: int,
     *     acceptedRevisions?: array<string, string>,
     *     secondFactor?: array{trustDeviceDays: ?int, resetEffectiveAt: ?int}} Node, or null when absent
     * @throws InvalidFormatException When a present node lacks a required member or carries an unexpected resendAt
     */
    public static function readPendingAuthStep(array $section): ?array
    {
        $node = self::optionalArray($section, self::pendingAuthStep);
        if ($node === null) {
            return null;
        }

        $intent = self::requireString($node, self::intent);
        $stepName = self::requireString($node, self::step);
        $step = [
            self::identifier => self::optionalString($node, self::identifier),
            self::kind => self::optionalString($node, self::kind),
            self::intent => $intent,
            self::step => $stepName,
            self::channel => self::optionalString($node, self::channel),
            self::expiresAt => self::optionalInt($node, self::expiresAt),
            self::code => self::optionalString($node, self::code),
            self::message => self::requireNullableString($node, self::message),
        ];
        if (
            $stepName === AuthFlowStep::CODE
            && ($intent === AuthFlowIntent::REGISTER || $intent === AuthFlowIntent::RECOVERY)
        ) {
            $step[self::resendAt] = self::requireInt($node, self::resendAt);
        } elseif (array_key_exists(self::resendAt, $node)) {
            throw new InvalidFormatException('resendAt is only allowed on registration and recovery code steps');
        }
        $acceptedRevisions = self::optionalArray($node, self::acceptedRevisions);
        if ($acceptedRevisions !== null) {
            $step[self::acceptedRevisions] = $acceptedRevisions;
        }
        $secondFactor = self::optionalArray($node, self::secondFactor);
        if ($secondFactor !== null) {
            $step[self::secondFactor] = [
                self::trustDeviceDays => self::optionalInt($secondFactor, self::trustDeviceDays),
                self::resetEffectiveAt => self::optionalInt($secondFactor, self::resetEffectiveAt),
            ];
        }

        return $step;
    }

    /**
     * Reads one list of documents of the account standing - the lapsed ones or those inside their window.
     *
     * @param array<string, mixed> $node The account standing node
     * @param string $key Member holding the list
     * @return list<array{document: string, deadline: ?string}> The documents, in the order they came
     * @throws InvalidFormatException When the list or one of its documents is not of the declared type
     */
    private static function readStandingDocuments(array $node, string $key): array
    {
        $documents = [];
        foreach (self::requireArray($node, $key) as $document) {
            if (!is_array($document)) {
                throw new InvalidFormatException('A document of the account standing is not an object');
            }
            $documents[] = [
                AccountStanding::document => self::requireString($document, AccountStanding::document),
                AccountStanding::deadline => self::optionalString($document, AccountStanding::deadline),
            ];
        }

        return $documents;
    }

    /**
     * Reads what this installation can deliver a one-time code to.
     *
     * An absent node stays absent rather than becoming a pair of flags: this is the
     * parse boundary and it reports what arrived. The reading that turns a missing
     * answer into "everything is deliverable" belongs to the surface, which is the
     * only place that knows what to do with not being told (HIL-830).
     *
     * @param array<string, mixed> $section Plain data section of the response
     * @return ?array{email: bool, phone: bool} Node, or null when absent
     * @throws InvalidFormatException When a present node lacks a flag or holds a non-boolean
     */
    private static function readCodeDelivery(array $section): ?array
    {
        $node = self::optionalArray($section, self::codeDelivery);
        if ($node === null) {
            return null;
        }

        return [
            self::email => self::requireBool($node, self::email),
            self::phone => self::requireBool($node, self::phone),
        ];
    }

    /**
     * Reads the enabled sign-in methods back into their declared shape.
     *
     * Absent stays absent, as {@see readCodeDelivery()} keeps it; a present list is read
     * entry by entry the way the frame that later replaces it is ({@see AuthMethodsSignalData}).
     *
     * @param array<string, mixed> $section Plain data section of the response
     * @return ?list<array{key: string, name: ?string, ready: bool}> Methods in button order, or null when absent
     * @throws InvalidFormatException When a present entry is not a map or lacks its key
     */
    private static function readAuthMethods(array $section): ?array
    {
        $node = self::optionalArray($section, self::authMethods);

        return $node === null ? null : AuthMethodsSignalData::entriesFrom($node);
    }
}
