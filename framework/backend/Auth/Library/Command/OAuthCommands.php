<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\Command;

use Hilos\Auth\AccountOperation\AccountMergeAccess;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Library\DTO\LinkOAuthAfterReauthActionDTO;
use Hilos\Auth\Library\DTO\OAuthCallbackActionDTO;
use Hilos\Auth\Library\DTO\OAuthCreateAccountActionDTO;
use Hilos\Auth\Library\DTO\OAuthLoginReadySignalData;
use Hilos\Auth\Library\DTO\OAuthReturnTargetActionDTO;
use Hilos\Auth\Library\DTO\OAuthReturnTargetReplyDTO;
use Hilos\Auth\Library\DTO\OAuthStartActionDTO;
use Hilos\Auth\Method\AuthMethodGate;
use Hilos\Auth\OAuth\Agent\AbstractOAuthAgent;
use Hilos\Auth\OAuth\DTO\OAuthAuthorizeSignalData;
use Hilos\Auth\OAuth\DTO\OAuthPendingLoginSignalData;
use Hilos\Auth\OAuth\DTO\OAuthResultSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripEndedSignalData;
use Hilos\Auth\OAuth\DTO\OAuthTripOpenedSignalData;
use Hilos\Auth\OAuth\Exception\OAuthLinkStateExpiredException;
use Hilos\Auth\OAuth\Exception\OAuthStateException;
use Hilos\Auth\OAuth\Exception\OAuthUnknownProviderException;
use Hilos\Auth\OAuth\OAuthService;
use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Auth\Registration\RegistrationConsent;
use Hilos\Auth\StepUp\StepUpGate;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\DuplicateValueException;
use Hilos\Core\Exception\EmptyValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\View\Item\Identity;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosOAuthTrip;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Users\DTO\OAuthIdentityAddData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Hilos\Users\DTO\UserIdentityProviderNameWriteSignalData;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use JsonException;
use Random\RandomException;
use Throwable;

/**
 * Signing in through a provider, and the account that ends up behind it (HIL-281, HIL-622).
 *
 * The ceremony is split across two processes and this group holds both ends of it while
 * owning the provider round-trip. It mints the authorize URL, checks the signed `state`
 * and the current session for a profile link, and decides which account the provider's
 * answer belongs to after the network is done. The exchange itself lives in
 * {@see AbstractOAuthAgent}, because talking to a provider takes seconds and this process
 * answers every sign-in of the deployment.
 *
 * The account decision is deliberately keyed on (provider, subject) and never on the
 * address: a provider that reports an email nobody proved to it would otherwise be a way
 * into somebody else's account. The address is consulted for exactly one thing, and it
 * stops the login rather than completing it ({@see completeLogin()}).
 */
final class OAuthCommands extends AbstractLibraryCommands
{
    /**
     * Begins an OAuth login: mints the authorize URL and hands it to the browser.
     *
     * The redirect-start entry (HIL-281). It does no outbound HTTP — it builds the
     * provider authorize URL and a signed, session-bound `state` synchronously — but
     * the framework `action_success` cannot carry a domain payload, so the URL is
     * delivered on the OAUTH_AUTHORIZE signal (WS_USER) to the initiating connection;
     * the SPA navigates there. An unknown provider is a synchronous rejection.
     *
     * The trip id is echoed back with the provider and never read here: which trip
     * the browser is still running is the browser's own question (HIL-707).
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param OAuthStartActionDTO $dto Parsed start payload (provider, trip id, opener origin)
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValidationException When the provider is unavailable or the opener origin is invalid
     * @throws InvalidArgumentException When the authorize signal cannot be named or queued
     * @throws RandomException When the platform CSPRNG cannot produce a state nonce
     * @throws HilosException When the provider registry, sign-in method setting or installation origins cannot be read
     */
    public function startOAuth(string $acceptKey, OAuthStartActionDTO $dto): void
    {
        $acting = $this->acting($acceptKey);
        AuthMethodGate::assertProviderOpen($dto->provider);

        try {
            $authorizeUrl = $this->oauthService()->beginAuthorization(
                $dto->provider,
                $acting->sessionToken,
                openerOrigin: $dto->openerOrigin,
            );
        } catch (OAuthUnknownProviderException) {
            throw new ValidationException(AuthMessages::UNKNOWN_PROVIDER);
        } catch (OAuthStateException) {
            throw new ValidationException(AuthMessages::OAUTH_VERIFICATION_FAILED);
        }

        $this->library->sendToUser(
            HilosSignalConstants::HILOS_OAUTH_AUTHORIZE,
            $acting->acceptKey,
            new OAuthAuthorizeSignalData($acting->acceptKey, $authorizeUrl, $dto->tripId, $dto->provider),
        );
    }

    /**
     * Accepts an OAuth callback: verifies the state and records the exchange op.
     *
     * The callback arm of mechanism B (HIL-281). Provider resolution and state
     * verification are I/O-free, so an unknown provider or a bad/expired/foreign
     * state fails synchronously (CSRF guard) before anything is recorded. On a valid
     * state it records a short-lived in-flight op keyed by the initiating accept key
     * for the framework OAuth agent to exchange across ticks, then returns: the
     * auto-sent `action_success` means only "accepted, working", not "logged in" —
     * the FE keeps its spinner and resolves on the currentUser update (success) or
     * the OAuthResult failure signal.
     *
     * The session holder hears about the trip FIRST (HIL-1044): every ending of the exchange
     * is reported to it, so it has to have the trip on record before the agent can end it.
     * Both frames leave this library in one tick through one master, and that queue is what
     * keeps them in this order. Only the hash of the tab's key goes along; the key stays with
     * the tab, for the one presentation after a reconnect.
     *
     * A link-mode return asks the add-a-way-in confirmation again (HIL-1138): the return is the
     * second step of that operation, and the confirmation may have run out while the person was at
     * the provider. A login-mode return has no account to add to and asks nothing.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param OAuthCallbackActionDTO $dto Parsed callback payload (provider, code, state)
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws ValidationException When the provider is switched off, the project has no OAuth wiring, the provider is unknown,
     *     the state is invalid, or a link-mode return is no longer authorized by the stored session or confirmation
     * @throws InvalidArgumentException When the hand-off to the OAuth agent cannot be named or queued
     * @throws HilosException When the OAuth configuration, stored session or confirmation cannot be read
     * @throws JsonException When a saved merge reservation is malformed
     */
    public function callbackOAuth(string $acceptKey, OAuthCallbackActionDTO $dto): void
    {
        $acting = $this->acting($acceptKey);
        // A login begun before the provider was switched off comes back to a closed door.
        AuthMethodGate::assertProviderOpen($dto->provider);

        $service = $this->oauthService();
        try {
            $mode = $service->verifyState($dto->state, $acting->sessionToken, $dto->provider, $acting->userId);
        } catch (OAuthUnknownProviderException | OAuthStateException) {
            throw new ValidationException(AuthMessages::OAUTH_VERIFICATION_FAILED);
        }

        // Verification binds a link to this person even if the session changed hands without rotating.
        $linkUserId = 0;
        if ($mode === OAuthStateSigner::MODE_LINK) {
            // The stored binding can change before the connection update reaches this worker.
            if ($acting->sessionId === null || $acting->userId === null
                || !Hilos::$db->sessions->isStoredActiveForUser($acting->sessionId, $acting->userId, $acting->sessionToken)
            ) {
                throw new ValidationException(AuthMessages::OAUTH_VERIFICATION_FAILED);
            }

            $linkUserId = $acting->userId;
            AccountMergeAccess::requireProtectionChange($linkUserId);
            new StepUpGate()->require($acting->sessionToken, $linkUserId, StepUpOperationKey::ADD_SIGN_IN_METHOD);
        }

        $tripKeyHash = HilosOAuthTrip::hashKey($dto->tripKey);
        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED,
            new OAuthTripOpenedSignalData(
                $tripKeyHash,
                ProtectedModeRuntime::hashSessionToken($acting->sessionToken),
                $acting->acceptKey,
                $mode,
                $dto->provider,
            ),
        );

        // Hand the verified op to the monopolistic OAuth agent point-to-point; the op has
        // exactly one consumer, so a synced agent signal — not a cross-process runtime
        // collection — is what carries it across the process boundary (HIL-281).
        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_OAUTH_PENDING,
            new OAuthPendingLoginSignalData(
                $acting->acceptKey,
                $acting->sessionToken,
                $dto->provider,
                $dto->code,
                $tripKeyHash,
                $mode,
                $linkUserId,
            ),
        );
    }

    /**
     * Reads the verified return target for the callback page, which may have its own session.
     *
     * @param string $acceptKey Connection requesting the return target
     * @param OAuthReturnTargetActionDTO $dto Provider state and origin of the callback page
     * @return OAuthReturnTargetReplyDTO Signed attempt details and the caller's session match
     * @throws ItemNotFoundForUpdateException When the acting connection has no session
     * @throws OAuthLinkStateExpiredException When a verified profile link passed the current checks and is too old to deliver
     * @throws ValidationException When OAuth is unavailable, the attempt or callback origin is invalid, or the method is closed
     * @throws HilosException When the installation origins or sign-in method setting cannot be read
     */
    public function returnTargetOAuth(string $acceptKey, OAuthReturnTargetActionDTO $dto): OAuthReturnTargetReplyDTO
    {
        $acting = $this->acting($acceptKey);
        if (!in_array($dto->callbackOrigin, InstallationOrigins::fromEnv()->origins(), true)) {
            throw new ValidationException(AuthMessages::OAUTH_VERIFICATION_FAILED);
        }

        try {
            $attempt = $this->oauthService()->readReturnTargetState($dto->state, AuthMethodGate::assertProviderOpen(...));
        } catch (OAuthLinkStateExpiredException $e) {
            throw $e;
        } catch (OAuthUnknownProviderException | OAuthStateException) {
            throw new ValidationException(AuthMessages::OAUTH_VERIFICATION_FAILED);
        }

        // The signed expiry second is still valid. The deadline is the start of the next second.
        $deadlineMs = ($attempt->expires + 1) * TimeConstants::MS_PER_SECOND;

        return new OAuthReturnTargetReplyDTO(
            mode: $attempt->mode,
            provider: $attempt->provider,
            openerOrigin: $attempt->openerOrigin,
            sameSession: $attempt->matchesSession($acting->sessionToken),
            validForMs: max(0, $deadlineMs - TimeHelper::nowMs()),
        );
    }

    /**
     * Links an OAuth account to the re-authenticated user after an email collision (HIL-282).
     *
     * The redemption arm of the collision flow. Authenticated (see AUTH_ACTIONS):
     * the signed link token minted by the collision branch is verified for HMAC and
     * expiry, then its email must resolve to the now-signed-in user — this is the
     * ownership proof that a full re-authentication provided, so a token minted for
     * one account can never link into another. The verified oauth identity is then
     * bound. A bad, expired, foreign-owned, or already-linked token all fail with
     * the same generic message; nothing about the matched account crosses the wire.
     *
     * @param string $acceptKey Accept key the action arrived on
     * @param LinkOAuthAfterReauthActionDTO $dto Parsed link payload (signed token)
     * @throws ItemNotFoundForUpdateException When the acting connection has no session or is anonymous
     * @throws ValidationException When the project has no OAuth wiring, the token is invalid, foreign-owned, or already linked,
     *     or its provider is switched off
     * @throws HilosException When the identity lookup or bind, or the sign-in method setting, fails
     * @throws JsonException When a saved merge reservation is malformed
     */
    public function linkAfterReauth(string $acceptKey, LinkOAuthAfterReauthActionDTO $dto): void
    {
        $acting = $this->actingUser($acceptKey);
        AccountMergeAccess::requireProtectionChange($acting->userId);

        $link = $this->oauthService()->verifyLinkToken($dto->token);
        if ($link === null) {
            throw new ValidationException(AuthMessages::INVALID_LINK);
        }
        // The provider rides the signed token, so it is known only once the token is read.
        AuthMethodGate::assertProviderOpen($link->provider);

        if (Hilos::$db->identities->findUserIdByVerifiedEmail($link->email) !== $acting->userId) {
            throw new ValidationException(AuthMessages::INVALID_LINK);
        }

        $session = Hilos::$db->sessions->findByToken($acting->sessionToken);
        if ($session === null) {
            throw new ItemNotFoundForUpdateException('User session not found');
        }
        $this->library->askPersonAgent($acting->userId, HilosSignalConstants::HILOS_USER_IDENTITY_ADD, new UserIdentityAddSignalData(
            userId: $acting->userId,
            sessionId: (int)$session->id,
            identity: new OAuthIdentityAddData($link->provider, $link->subject, $link->providerName),
            tripKeyHash: null,
            replySignal: HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE,
            acceptKey: $acceptKey,
            requestId: $this->library->currentActionRequestId(),
            action: $this->library->runningAction(),
            successMessage: null,
        ));
    }

    /**
     * Resolves, links, or creates the account the finished exchange belongs to (HIL-281, HIL-282).
     *
     * The half of an OAuth login that touches the user set, and therefore the half that
     * had to leave the OAuth agent: resolution keys on (provider, subject), so an existing
     * oauth identity simply names its user. Otherwise, before a first-login create, the
     * address the provider reported is checked against existing verified identities — a
     * match pauses for re-authentication instead of signing anybody in, so a shared email
     * cannot silently seize an account.
     *
     * No match pauses for consent (HIL-1235), carrying a signed first sign-in token to the
     * tab. The account and its identities are created only when the tab submits consent.
     *
     * @param OAuthLoginReadySignalData $data Provider facts the exchange settled on
     * @throws InvalidArgumentException When a frame this completion sends cannot be named or queued
     * @throws ValidationException When the project has no OAuth wiring to mint a token with
     * @throws HilosException When the identity lookup fails
     * @throws JsonException When provider facts cannot be encoded in the consent or link token
     */
    public function completeLogin(OAuthLoginReadySignalData $data): void
    {
        $acting = new ActingSession($data->acceptKey, $data->sessionToken, null);

        $identity = Hilos::$db->identities->findByIdentity(
            IdentityType::OAUTH,
            $data->provider . ':' . $data->subject,
        );
        if ($identity !== null && $identity->userId !== null) {
            AccountMergeAccess::requireSignIn($identity->userId);
            $this->reportProviderName($identity, $data->providerName);
            $this->library->grantSession($acting, $identity->userId, tripKeyHash: $data->tripKeyHash);

            return;
        }

        $email = $data->email;
        if ($email !== null && Hilos::$db->identities->findUserIdByVerifiedEmail($email) !== null) {
            $this->requireReauthToLink($data, $email);

            return;
        }

        $this->pauseForConsent($data, $email);
    }

    /**
     * Completes a first provider sign-in only after the current legal revisions are accepted.
     *
     * A provider account that belongs to no member yet, in a project that registers nobody
     * (HIL-2185), is refused where its account would be minted
     * ({@see AbstractLibraryCommands::landAccountWithoutHold()}); a member is still signed in.
     *
     * @param string $acceptKey Connection submitting consent
     * @param OAuthCreateAccountActionDTO $dto Signed provider proof and accepted revisions
     * @return ?AuthFlowOutcome Refusal, or null when the holder answers the sign-in
     * @throws ValidationException When the account is new and the project registers nobody, or the theme choice is
     *     outside the theme catalog
     * @throws HilosException When the identity, account, or acceptance write fails
     * @throws JsonException When a saved merge result cannot be decoded
     */
    public function createAccount(string $acceptKey, OAuthCreateAccountActionDTO $dto): ?AuthFlowOutcome
    {
        $acting = $this->acting($acceptKey);
        $pass = $this->oauthService()->verifyAccountToken($dto->accountToken, $acting->sessionToken);
        if ($pass === null) {
            $label = $dto->provider === null ? null : Hilos::oauthProviderDirectoryClass()::get($dto->provider)?->label;

            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_OAUTH_SIGN_IN_EXPIRED,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                $label === null ? null : "Your sign-in with {$label} has expired. Continue with {$label} again.",
            );
        }

        AuthMethodGate::assertProviderOpen($pass->provider);
        $identifier = $pass->provider . ':' . $pass->subject;
        $identity = Hilos::$db->identities->findByIdentity(IdentityType::OAUTH, $identifier);
        if ($identity !== null && $identity->userId !== null) {
            $this->reportProviderName($identity, $pass->providerName);
            $this->library->grantSession($acting, $identity->userId);

            return null;
        }

        if ($pass->email !== null && Hilos::$db->identities->findUserIdByVerifiedEmail($pass->email) !== null) {
            return AuthFlowOutcome::rejectTo(
                AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
                AuthFlowStep::IDENTIFIER,
                AuthFlowIntent::LOGIN,
                AuthMessages::IDENTIFIER_TAKEN,
            );
        }

        $refusal = RegistrationConsent::refusal($dto->acceptedRevisions);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $this->landAccountWithoutHold(
                $acting,
                $identifier,
                $pass->displayName,
                $dto->themePick,
                function (int $userId) use ($pass, $acceptKey): void {
                    Hilos::$db->identities->createOauthIdentity($userId, $pass->provider, $pass->subject, $pass->providerName);
                    if ($pass->email !== null) {
                        try {
                            Hilos::$db->identities->createMagicLinkIdentity($userId, $pass->email);
                        } catch (DuplicateValueException $e) {
                            Logger::logAgentWarning(
                                $this->library->getId(),
                                "OAuth email identity skipped for {$acceptKey} (race on {$pass->email}): "
                                    . $e->getMessage(),
                            );
                        }
                    }
                },
                $dto->acceptedRevisions,
            );
        } catch (DuplicateValueException $e) {
            $winner = Hilos::$db->identities->findByIdentity(IdentityType::OAUTH, $identifier);
            if ($winner === null || $winner->userId === null) {
                throw $e;
            }
            $this->reportProviderName($winner, $pass->providerName);
            $this->library->grantSession($acting, $winner->userId);
        }

        return null;
    }

    /**
     * Reports the last provider name without turning metadata queue failure into a refused sign-in.
     *
     * @param Identity $identity Persisted row captured by this exchange's account resolution
     * @param ?string $providerName Personal name reported by the provider, if supplied
     */
    private function reportProviderName(Identity $identity, ?string $providerName): void
    {
        if ($providerName === null || trim($providerName) === '') {
            return;
        }

        try {
            $this->library->sendToAgent(
                HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE,
                new UserIdentityProviderNameWriteSignalData($identity->userId, $identity->id, $providerName),
            );
        } catch (Throwable $e) {
            Logger::logAgentError($this->library->getId(), 'OAuth provider name report not queued: ' . $e->getMessage());
        }
    }

    /**
     * @param OAuthLoginReadySignalData $data Provider facts the exchange settled on
     * @param ?string $email Provider-reported address
     * @throws JsonException When provider facts cannot be encoded in the consent token
     */
    private function pauseForConsent(OAuthLoginReadySignalData $data, ?string $email): void
    {
        $token = $this->oauthService()->issueAccountToken(
            $data->provider,
            $data->subject,
            $email,
            $data->displayName,
            $data->sessionToken,
            $data->providerName,
        );
        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED,
            new OAuthTripEndedSignalData(
                $data->tripKeyHash,
                $data->acceptKey,
                $data->provider,
                OAuthResultSignalData::REASON_CONSENT_REQUIRED,
                $email,
                null,
                $token,
            ),
        );
    }

    /**
     * Pauses a colliding first login for re-authentication instead of signing in (HIL-282).
     *
     * The provider email matches an existing verified identity, so no user is
     * created and nobody is signed in: a stateless link token is minted and the
     * re-auth-required ending is reported to the session holder, which delivers it to
     * the tab wherever it is now (HIL-1044). The surface re-authenticates the owner
     * (email pre-filled) and redeems the token through the link action, which is where
     * the identity is finally bound.
     *
     * @param OAuthLoginReadySignalData $data Provider facts the exchange settled on
     * @param string $email Colliding address the caller already read off the identity
     * @throws ValidationException When the project has no OAuth wiring to mint the token with
     * @throws InvalidArgumentException When the ending frame cannot be named or queued
     * @throws HilosException When the provider registry cannot be built
     * @throws JsonException When the provider name cannot be encoded in the link token
     */
    private function requireReauthToLink(OAuthLoginReadySignalData $data, string $email): void
    {
        $linkToken = $this->oauthService()->issueLinkToken($data->provider, $data->subject, $email, $data->providerName);

        $this->library->sendToAgent(
            HilosSignalConstants::HILOS_OAUTH_TRIP_ENDED,
            new OAuthTripEndedSignalData(
                $data->tripKeyHash,
                $data->acceptKey,
                $data->provider,
                OAuthResultSignalData::REASON_REAUTH_REQUIRED,
                $email,
                $linkToken,
            ),
        );
    }

    /**
     * The project's OAuth wiring, refusing the command when it carries none.
     *
     * The seam is optional because signing in through a provider is: a project that
     * offers passwords and links alone builds no service, and the actions this group
     * owns are then refused rather than silently doing nothing. Reading it here and
     * not at start-up keeps a project without providers from paying for the wiring it
     * does not have.
     *
     * @return OAuthService The service the project's providers are configured on
     * @throws ValidationException When the project declares no OAuth wiring
     * @throws HilosException When the provider registry cannot be built
     */
    private function oauthService(): OAuthService
    {
        return $this->library->oauthService()
            ?? throw new ValidationException(AuthMessages::UNKNOWN_PROVIDER);
    }
}
