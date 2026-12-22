// The identifier-first auth flow state machine (HIL-413): the framework-agnostic
// "one identifier field, live account lookup, then the right next step" controller
// behind the redesigned sign-in surface (HIL-412, mockup framework/guest). It
// replaced the mode-first controller this module retired (HIL-423) — instead of
// a login/register/recovery switcher, the user types a SINGLE identifier (email or
// phone), the machine looks the account up live, and what happens next is a
// function of the axes {@link AuthStep} × {@link AuthIntent} plus the chosen
// method and code channel, NEVER a branch on mode names (hleb's defect: flow
// logic scattered across a store's mutations). It lives in @hilos/core so the
// Vue default surface (HIL-423) and the React/Angular demos (424/425) bind the
// same one small machine.
//
// A STEP IS A SCREEN CHANGE. There is no password step: the password reveals
// INSIDE the identifier step as a function of the detection reply (the mockup's
// known_email/new_email nodes are one screen with two fields). If the machine
// switched steps on a network reply the views would have to know that two steps
// share one layout — exactly the knowledge that must not spread. The one decided
// exception is a `pending` reservation, which parks the user on the code screen.
//
// THE REVEAL GROWS DOWNWARD, AND IT IS NOT TAKEN AWAY TO ASK AGAIN (HIL-646).
// Inside the identifier step the reveal is never removed for the duration of a
// new lookup: `pending` keeps the previous resolved reply, so editing a
// character across the "account exists ↔ free" border changes the composition
// ONCE, when the new reply lands, instead of twice. Everything that depends on
// the detection reply lives BELOW the identifier field; above it lives only the
// empty-field zone (the icon row, which leaves with the first character). An
// author adding a method keeps to that rule — a third place above the field
// brings the jump back the moment the next method is added. A lookup asked under
// different delivery availability is re-asked with the same holding (HIL-1102).
//
// The agnostic machine owns no DOM and delegates transport to four seams:
// `onDetect` looks an identifier up (HIL-414), `onSubmit` sends the active form,
// `onMethodAction` runs an icon method's ceremony (HIL-418/419), and
// `onConsentTerms` loads the current legal documents. Consent failures share
// their wording with the legal module (HIL-499). There is NO degraded detection
// state: transport fails as a whole and the connection gate owns that
// (rules-and-violations §A); an unanswered lookup simply reveals nothing.
//
// Method descriptors are pure serializable DATA (no closures): HIL-427 phase 3
// ships the enabled set from backend settings over the wire, so a closure could
// never arrive — behavior is keyed by `key` and registered separately
// (onMethodAction). Code channels (HIL-492) mirror that: a channel is a
// descriptor plus a setting, never a surface edit. Change detection is
// `Object.is` (signal.ts): replace objects on update, never mutate them.

import { ActionError } from '../connection/actionLifecycle.js'
import { toLocal } from '../session/serverClock.js'
import {
  hilosLegalConsentAcceptance,
  LEGAL_CONSENT_LOAD_FAILED_MESSAGE,
  type HilosLegalConsentTerms,
} from '../legal/legalConsent.js'
import {
  type AuthMethodEntry,
  type CodeDelivery,
  type PendingAuthStep,
  type SecondFactorPolicy,
} from '../session/sessionScope.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../state/signal.js'
import { hilosToasts } from '../state/toasts.js'
import { type CodeSendProgress } from './authSendProgress.js'
import { dropOAuthAccount } from './oauthLogin.js'

/**
 * What the surface shows for a refusal that names nothing; the three views say
 * the same in their plate.
 */
const AUTH_FLOW_REFUSED_MESSAGE = 'That did not work. Please try again.'

/**
 * What an identifier looks like. Drives which icon methods and code channels
 * apply (an email-only magic link never shows for a phone) and whether a lookup
 * is meaningful. `unknown` is an empty or unrecognized field — no lookup fires
 * for it and the icon row hides while typing one.
 */
export type IdentifierKind = 'email' | 'phone' | 'unknown'

/**
 * The active step of the flow — one axis of the state, where a step means a
 * CHANGE OF SCREEN. `identifier` is the single entry field (password and all
 * reveal live inside it); `consent` is the registration terms screen; `code`
 * collects a one-time code (identifier confirmation, phone sign-in, recovery);
 * `code_expired` is that same screen after its countdown ran out — the field is
 * gone and one button offers a new code (HIL-828), a step of its own rather
 * than a flag because a step IS a screen here; `set_password` chooses a new
 * password (recovery); `external` parks while an icon method's ceremony runs
 * (HIL-418/419); `done` is a real terminal screen with a Continue action.
 *
 * The five `second_factor*` steps are the sign-in held on its second factor
 * after the credential proved the person (HIL-494). `second_factor` asks the
 * code from an authenticator app or a backup code; `second_factor_reset` is the
 * screen that asks the delayed removal of the factor from there, and
 * `second_factor_reset_requested` the one that names its date afterwards.
 * `second_factor_setup` is the enrolment an administrator requires on the way
 * in, and `second_factor_codes` the backup codes it ends on.
 */
export type AuthStep =
  | 'identifier'
  | 'consent'
  | 'code'
  | 'code_expired'
  | 'second_factor'
  | 'second_factor_setup'
  | 'second_factor_codes'
  | 'second_factor_reset'
  | 'second_factor_reset_requested'
  | 'set_password'
  | 'external'
  | 'done'

/**
 * The other axis of the state: what the flow is trying to do. `login` and
 * `recovery` act on an existing account; `register` creates one. The intent
 * derives from the detection reply (none → register, pending → register at the
 * code step, active → login) and the backend confirms it on submit.
 */
export type AuthIntent = 'login' | 'register' | 'recovery'

/**
 * The whole flow state as ONE object, so a transition is atomic (a view never
 * observes a half-applied pair of axes). `methodKey` is the icon method a
 * ceremony is running for; `channelKey` is the chosen code delivery channel
 * (HIL-492), named on the code screen; both are `null` outside their paths.
 */
export interface AuthFlowState {
  /** The active step (screen). */
  readonly step: AuthStep
  /** What the flow is trying to do. */
  readonly intent: AuthIntent
  /** The icon method being handed off to, or `null` on the identifier path. */
  readonly methodKey: string | null
  /** The classification of the current identifier field. */
  readonly identifierKind: IdentifierKind
  /** The chosen code delivery channel, or `null` before one is picked. */
  readonly channelKey: string | null
  /**
   * Where the code this screen is waiting for has got to, or `null` when there
   * is nothing to say (HIL-826).
   *
   * The server's own line, reported by whoever is carrying the code and
   * addressed to the browser SESSION — so it reads the same after a reload and
   * in a second tab, and nobody else sees it at all. The machine does not act on
   * it, for the reason it does not act on {@link AuthFlow.expiresAt}: what a
   * send is doing is the server's answer, and the screen only says it.
   *
   * `null` is the state and not an absence to paper over: a code screen with no
   * line is legal and reads as "nothing to say", never as an error.
   */
  readonly sendProgress: CodeSendProgress | null
}

/**
 * The flow's form fields. A single flat shape; each step reads only what it
 * needs. There is ONE `identifier` field (email or phone) — that unification is
 * the point of the redesign — and NO password confirmation (the mockup dropped
 * it). Replace the object to update, never mutate in place (signal.ts).
 */
export interface AuthFlowForm {
  /** The single identifier — an email or a phone number. */
  readonly identifier: string
  /** Password — revealed inside the `identifier` step by the detection reply. */
  readonly password: string
  /** One-time code — the `code`, `second_factor` and `second_factor_setup` steps. */
  readonly code: string
  /** New password — the `set_password` step. */
  readonly newPassword: string
  /** Whether the registration terms are accepted — the `consent` step. */
  readonly consentAccepted: boolean
  /** Exact revisions the current checkbox or confirmation line accepts. */
  readonly acceptedRevisions: Readonly<Record<string, string>> | null
  /** Whether the `second_factor` code is a backup code, not a generated one. */
  readonly usingBackupCode: boolean
  /** "Don't ask again on this device" on the `second_factor` step. */
  readonly trustDevice: boolean
  /**
   * The name the person gives the authenticator app they connect on the
   * `second_factor_setup` step; empty leaves the naming to the server.
   */
  readonly secondFactorLabel: string
  /**
   * "I have saved these codes" on the `second_factor_codes` step — the one gate
   * of its Continue, so the codes cannot be flashed past once and lost.
   */
  readonly backupCodesSaved: boolean
}

/** A form field name, for the view's per-field update calls. */
export type AuthFlowField = keyof AuthFlowForm

/**
 * Where an icon method renders relative to the identifier/password inputs. The
 * list is CLOSED, and that is what anchors the layout (HIL-646): `icon_row`
 * stands above the field and lives only while the field is empty,
 * `password_adjacent` stands inside the reveal, below the field. Do not add a
 * third place above the field — anything above it that depends on the detection
 * reply appears and disappears as the person types, and the jump this leaf
 * removed comes back with the next method added.
 */
export type AuthMethodPlacement = 'icon_row' | 'password_adjacent'

/**
 * When an icon method is visible against the state of the identifier field. An
 * icon shows when the field is empty and `whenEmpty`, or non-empty and
 * `whenTyping` (and, if `identifierKinds` is set, the typed kind is in that
 * list). An unrecognized non-empty value hides ALL icons regardless. Pure data
 * so it can round-trip from HIL-427 backend settings.
 */
export interface AuthMethodVisibility {
  /** Show while the identifier field is empty (e.g. a discoverable passkey). */
  readonly whenEmpty?: boolean
  /** Show while the user is typing an identifier (e.g. a magic link). */
  readonly whenTyping?: boolean
  /** When typing, restrict to these identifier kinds (e.g. email-only). */
  readonly identifierKinds?: readonly IdentifierKind[]
}

/**
 * One enabled auth method as pure serializable DATA — the descriptor contract
 * that gates compatibility with HIL-427 (backend-declared method sets), which is
 * why it holds no closure. No behavior lives here: an icon
 * method's ceremony is registered by `key` via
 * {@link AuthFlowOptions.onMethodAction}.
 */
export interface AuthFlowMethodDescriptor {
  /** Stable method key, e.g. `password`, `oauth:github`, `passkey`. */
  readonly key: string
  /** Human-facing label. */
  readonly label: string
  /**
   * `identifier` takes the shared identifier field (the password path); `icon`
   * is a button (OAuth, passkey, magic link) rendered per {@link placement} and
   * gated by {@link visibility}.
   */
  readonly kind: 'identifier' | 'icon'
  /** Identifier kinds this method serves at all, e.g. a magic link serves `[email]`. */
  readonly identifierKinds?: readonly IdentifierKind[]
  /** Intents this method offers, if constrained (e.g. OAuth is login-only). */
  readonly intents?: readonly AuthIntent[]
  /** Icon visibility against the identifier field; absent means always visible. */
  readonly visibility?: AuthMethodVisibility
  /** Where an icon method renders; defaults to `icon_row`. */
  readonly placement?: AuthMethodPlacement
}

/**
 * One code delivery channel as pure serializable DATA — the registry the code
 * screens offer (HIL-492: a new channel is a descriptor plus a setting, never a
 * surface edit). Choosing a channel IS sending the code
 * ({@link AuthFlow.chooseChannel}).
 */
export interface CodeChannelDescriptor {
  /** Stable channel key, e.g. `sms`, `telegram`. */
  readonly key: string
  /** Human-facing label. */
  readonly label: string
  /** Identifier kinds this channel serves; absent means all. */
  readonly identifierKinds?: readonly IdentifierKind[]
  /** Whether this channel is the default (drives the primary action). */
  readonly primary?: boolean
}

/**
 * The result of looking an identifier up — the contract with HIL-414. The
 * detection is FOUR-VALUED: `none` (no account — registration if `registerable`
 * offers it), `pending` (a reserved registration awaiting its code — the flow
 * parks on the code screen WITHOUT re-sending), `proven` (a reservation this
 * browser has already answered the code for — the flow goes to the password
 * screen that creates the account, HIL-825), `active` (sign in). `methods`
 * carries the account's available method keys — a passwordless account must
 * land on its passwordless method as the primary action, and only `methods` can
 * decide that.
 */
export interface IdentifierDetection {
  /**
   * The identifier EXACTLY as the lookup was asked (the request echo). Replies
   * are matched to the field by this value — never by `normalized`, so a
   * backend-normalized phone does not orphan its own reply.
   */
  readonly identifier: string
  /** The identifier as normalized by the backend (e.g. E.164 phone). */
  readonly normalized: string
  /** How the backend classified it. */
  readonly kind: 'email' | 'phone'
  /** The account status behind the identifier. */
  readonly status: 'none' | 'pending' | 'proven' | 'active'
  /** The method keys available to this account (empty for `none`). */
  readonly methods: readonly string[]
  /** The method keys registration is open with (consulted for `none`). */
  readonly registerable: readonly string[]
  /**
   * Why registration is not offered, or `null` when it is (HIL-830). Read only
   * for `none`, and only ever alongside an empty `registerable`: `closed` is a
   * decision somebody made, `no_channel` is this installation having nothing to
   * send a code with. The surface says a different sentence for each, and
   * resolving which is the backend's — never a comparison of flags here.
   */
  readonly registrationBlock: 'closed' | 'no_channel' | null
  /**
   * Why an existing account is offered no way to sign in, or `null` when it is
   * (HIL-973) — the `active` twin of {@link registrationBlock}. Non-null only
   * beside an empty `methods`: `no_channel` is this installation having nothing
   * to send the account's link or code with. An empty `methods` with `null`
   * here names no cause, and the surface says nothing new about it.
   */
  readonly signInBlock: 'no_channel' | null
  /** The server's refusal sentence, or null when no refusal is named. */
  readonly message: string | null
}

/**
 * The lifecycle of the live identifier lookup. There is deliberately NO
 * `unavailable` state: transport fails as a whole and the connection gate owns
 * that — an unanswered lookup leaves the flow at `idle` with nothing revealed.
 */
export type DetectionStatus = 'idle' | 'pending' | 'resolved'

/** The detection signal a view renders the reveal from. */
export interface DetectionState {
  /** The lookup lifecycle status. */
  readonly status: DetectionStatus
  /**
   * The lookup reply the reveal is drawn from. `null` in `idle`; in `pending`
   * it carries the PREVIOUS resolved reply when there was one, so the reveal is
   * not taken away for the duration of a new lookup (HIL-646) — the composition
   * changes exactly once, when the new reply lands.
   */
  readonly result: IdentifierDetection | null
}

/**
 * The inline error of the active step. Both parts are backend-supplied: the
 * machine never invents human-facing text (a dispatch that fails without a
 * message surfaces `code` alone and the view maps it).
 */
export interface AuthFlowError {
  /** The backend's human-facing message, or `null` when it sent none. */
  readonly message: string | null
  /**
   * The semantic error code, or `null`. Known codes include `rate_limited` and
   * `challenge_required` (HIL-420).
   */
  readonly code: string | null
}

/**
 * The secret of an enrolment just started on the way in, answered exactly once
 * (HIL-494): the QR code is drawn from `otpauthUri`, and `secret` is printed
 * under it for the app that cannot scan.
 */
export interface SecondFactorSetup {
  /** The base32 secret, for typing into the app by hand. */
  readonly secret: string
  /** The `otpauth://` address the QR code carries. */
  readonly otpauthUri: string
}

/**
 * What the second-factor screens need beyond their step (PHP
 * `SecondFactorStepData`, HIL-494). The code step reads the first two members;
 * the enrolment on the way in reads the other two, each answered once and kept
 * nowhere a reload reads — the codes stay reachable from the profile.
 */
export interface SecondFactorStepData {
  /**
   * How many days "don't ask again on this device" promises, or `null` when
   * the administrator offers no trust and the checkbox is not drawn.
   */
  readonly trustDeviceDays: number | null
  /**
   * The moment a removal of the factor that is already asked for takes effect,
   * or `null` when none is. The step says so instead of offering to ask again.
   * An absolute server epoch-ms moment on the wire, in
   * {@link AuthFlowSubmitOutcome} and in {@link AuthFlow.secondFactor}.
   */
  readonly resetEffectiveAt: number | null
  /** The secret of an enrolment just started; absent everywhere else. */
  readonly setup?: SecondFactorSetup
  /** The backup codes an enrolment just issued, in display form; absent everywhere else. */
  readonly backupCodes?: readonly string[]
}

/**
 * The outcome a delegated dispatch reports back. On failure `message`/`code`
 * surface inline (auth deliberately shows the backend reason). `next` is a
 * PARTIAL flow state merged over the current one whatever `ok` says — the
 * backend decides where the flow goes, and a refusal that knows where the person
 * belongs says so too (`AuthFlowOutcome::rejectTo()`, against the `refuse()` that
 * does not); omit it when a session upgrade closes the surface. `resendAt` arms
 * the resend gate ({@link AuthFlow.resend}).
 */
export interface AuthFlowSubmitOutcome {
  /** Whether the dispatch succeeded. */
  readonly ok: boolean
  /** The inline error message to show on failure. */
  readonly message?: string
  /** The semantic error code on failure, e.g. `rate_limited` (HIL-420). */
  readonly code?: string
  /** A partial next flow state to merge whatever `ok` says; omit to stay put. */
  readonly next?: Partial<AuthFlowState>
  /**
   * The SERVER moment a code re-send is allowed again, in epoch ms, when one was
   * just sent. A moment rather than a duration because a duration is spent by a
   * reload: nobody wrote down when the counting started (HIL-486).
   */
  readonly resendAt?: number
  /**
   * The SERVER moment the code or link the submit left on screen stops being
   * good, in epoch ms. Of the same nature as {@link resendAt} and absent for the
   * same reason — a submit that left nothing waiting has no moment to name
   * (HIL-486).
   */
  readonly expiresAt?: number
  /**
   * What the second-factor screen the outcome leaves on needs (HIL-494), or
   * absent when it leaves on none. It replaces what the surface held, whole:
   * each answer carries everything its screen reads.
   */
  readonly secondFactor?: SecondFactorStepData
}

/** A successful Continue accepted by this flow, with a live ownership check. */
export interface AuthFlowContinueCompletion {
  /**
   * Whether this dispatch and its accepted flow snapshot still belong to the
   * surface. Any flow replacement or newer dispatch invalidates it, even a
   * replacement with the same values. Check after awaiting submit, immediately
   * before acting; never cache the boolean across another await. This says
   * nothing about the accepted step: a view still checks `done` before closing.
   */
  isCurrent(): boolean
}

/**
 * The derived main control of the current screen: the submit button, an icon
 * method promoted to the primary button (a passwordless account's magic link),
 * a code channel (a phone signs in by code, so its channel IS the send), the way
 * back to a code this browser is already holding (`resume_code`, HIL-651), the
 * way on to the password of an address this browser has already proved
 * (`resume_password`, HIL-825), or nothing (`null` — e.g. an empty field or a
 * parked ceremony).
 */
export type AuthFlowPrimaryAction =
  | { readonly kind: 'submit' }
  | { readonly kind: 'method'; readonly key: string }
  | { readonly kind: 'channel'; readonly key: string }
  | { readonly kind: 'resume_code' }
  | { readonly kind: 'resume_password' }
  | null

/**
 * The derived semantic key of the active screen's HEADING — the mockup demands
 * the title come from the surface, not from the modal frame, and the machine is
 * the one place that knows which screen the axes add up to. The views map keys
 * to text; the core ships no UI strings.
 */
export type AuthFlowScreen =
  | 'sign_in'
  | 'create_account'
  | 'held_identifier'
  | 'proven_identifier'
  | 'terms'
  | 'confirm_identifier'
  | 'enter_code'
  | 'reset_code'
  | 'choose_password'
  | 'set_first_password'
  | 'two_step'
  | 'two_step_setup'
  | 'two_step_codes'
  | 'two_step_reset'
  | 'two_step_reset_requested'
  | 'waiting_external'
  | 'check_inbox'
  | 'done_registered'
  | 'done_password_changed'
  | 'done_signed_in'

/**
 * What a submit dispatch is: the step's form, a code re-send, one of the two
 * ways past the password - no password at all, or a passkey the device makes
 * now (HIL-1104) - or one of the two errands of a sign-in held on its second
 * factor (HIL-494) — asking the server for the secret of the enrolment on the
 * way in, and letting the held sign-in go when the person steps back from it.
 * What a second-factor screen SENDS is its submit, told apart by the step like
 * every other screen's.
 * `finish_with_passkey` also submits consent for an account without an address;
 * the step distinguishes that road from the password screen's ending (HIL-1106).
 */
export type AuthSubmitAction =
  | 'submit'
  | 'resend'
  | 'finish_without_password'
  | 'finish_with_passkey'
  | 'second_factor_setup_start'
  | 'second_factor_cancel'

/** Wiring for {@link createAuthFlow}. */
/** The server content of the consent step, independent of a submission in flight. */
export interface AuthConsentState {
  readonly status: 'loading' | 'ready' | 'failed'
  readonly terms: HilosLegalConsentTerms | null
}

export interface AuthFlowOptions {
  /** Load the current documents on each entrance into consent. */
  onConsentTerms: () => Promise<HilosLegalConsentTerms>
  /**
   * The sign-in methods the installation offers — enabled and ready (HIL-427,
   * HIL-1080) — live and in button order: what the handshake and the frame of
   * the settings library or the provider page deliver ({@link sessionAuthMethods}).
   * The machine builds its descriptors from it
   * ({@link authFlowMethodsFor}) and reads every lookup reply through it, so a
   * method switched off while the surface is open drops out of the field, the
   * icons and the reveal without the lookup being asked again.
   */
  authMethods: ReadonlySignal<readonly AuthMethodEntry[]>
  /** The project's ordered code delivery channels (HIL-492); may be empty. */
  channels: readonly CodeChannelDescriptor[]
  /**
   * Look an identifier up over the project's transport (HIL-414). Called
   * debounced, only for a recognized, complete email/phone. A rejection reveals
   * nothing (the machine returns to `idle`) — the connection gate owns broken
   * transport, and a limiter refusal is an ordinary action error, not a state.
   *
   * @param identifier The current identifier value (echoed back in the reply).
   * @param kind Its classification.
   */
  onDetect: (
    identifier: string,
    kind: IdentifierKind,
  ) => Promise<IdentifierDetection>
  /**
   * Dispatch the active step's form (`submit`) or a code re-send (`resend`)
   * over the project's transport, resolving the outcome. The machine guards
   * re-entry and owns pending/error; the backend decides the next step via
   * {@link AuthFlowSubmitOutcome.next}.
   *
   * @param action What is being dispatched.
   * @param flow The current flow state (step/intent/channel tell it what to do).
   * @param form The current form values.
   * @param signal Passed only to a dispatch the machine can call off - the
   *   passkey ending of a registration or a deferred Continue - and aborted
   *   when it does; a driver MUST hand it to the browser call or subscription
   *   wait it awaits, as with {@link AuthFlowOptions.onMethodAction}.
   */
  onSubmit: (
    action: AuthSubmitAction,
    flow: AuthFlowState,
    form: AuthFlowForm,
    signal?: AbortSignal,
  ) => Promise<AuthFlowSubmitOutcome>
  /**
   * Run an icon method's registered behavior — its OAuth redirect or WebAuthn
   * ceremony (HIL-418/419). The flow parks in `external` while it runs.
   *
   * The signal is aborted by {@link AuthFlow.cancelMethod}, and a driver MUST
   * pass it down to the browser call it awaits: cancelling has to END the
   * ceremony, not merely orphan its outcome — a still-open device dialog that
   * a late finger satisfies would raise a session the user just refused.
   *
   * @param key The chosen method key.
   * @param form The current form values (e.g. a typed identifier a ceremony reuses).
   * @param signal Aborted when the user cancels the parked external step.
   */
  onMethodAction: (
    key: string,
    form: AuthFlowForm,
    signal: AbortSignal,
  ) => Promise<AuthFlowSubmitOutcome>
  /**
   * The administrator's second-factor settings as the last policy frame said
   * them (HIL-494) — what {@link sessionSecondFactorPolicy} answers. A frame
   * newer than the answer that opened a second-factor screen wins over it, so
   * a change of the trust days reaches a code step already on show. Absent, the
   * screen keeps what its answer named.
   */
  secondFactorPolicy?: ReadonlySignal<SecondFactorPolicy | null>
  /**
   * Live installation delivery availability, as sessionCodeDelivery answers it.
   * Each lookup remembers the answer it was asked under; without this option,
   * delivery changes never re-ask a lookup (HIL-1102).
   */
  codeDelivery?: ReadonlySignal<CodeDelivery>
  /**
   * Live session pending auth step, as sessionPendingAuthStep answers it.
   * Read when entering a held registration's code screen locally (on a
   * `pending` detection or {@link AuthFlow.resumeHeldRegistration}) to carry
   * over the resend cooldown only when the session stands on `register` +
   * `code` for the same normalized identifier.
   */
  pendingAuthStep?: ReadonlySignal<PendingAuthStep | null>
  /** Detection debounce in ms; defaults to {@link DEFAULT_DETECT_DEBOUNCE_MS}. */
  detectDebounceMs?: number
  /**
   * How long a canceled LOGIN ceremony's late success is still applied, in ms;
   * defaults to {@link DEFAULT_EXTERNAL_CANCEL_GRACE_MS}. Only the number is a
   * project's to choose — which intents accept a late outcome is the machine's
   * rule, because it turns on the intent only the machine knows.
   */
  externalCancelGraceMs?: number
}

/** The reactive identifier-first flow a view binds and drives. */
export interface AuthFlow {
  /** Current consent content; an answer for an abandoned step is ignored. */
  readonly consent: ReadonlySignal<AuthConsentState>
  /** Reload while on consent, retaining the form setting until the next entrance. */
  refreshConsentTerms(): void
  /** The whole flow state (all axes), atomic. */
  readonly flow: ReadonlySignal<AuthFlowState>
  /** The current form values. */
  readonly form: ReadonlySignal<AuthFlowForm>
  /**
   * The live identifier lookup state, its reply read through the enabled set: a
   * method the installation switched off is named in neither list of it.
   */
  readonly detection: ReadonlySignal<DetectionState>
  /** The descriptors of the enabled methods, in button order (HIL-427). */
  readonly methods: ReadonlySignal<readonly AuthFlowMethodDescriptor[]>
  /** Whether a submit or ceremony is in flight (disables the controls). */
  readonly pending: ReadonlySignal<boolean>
  /**
   * Notice tied to the screen an external transition landed on, or `null` when
   * none is shown. Set or replaced atomically by {@link applyExternal} and
   * cleared in the same update when leaving that screen, editing the
   * identifier, or resetting the flow; inline form errors stay separate in
   * {@link error}.
   */
  readonly notice: ReadonlySignal<string | null>
  /** The active step's inline error, or `null` when clear. */
  readonly error: ReadonlySignal<AuthFlowError | null>
  /** Whether the active step's form is complete enough to submit. */
  readonly submittable: ReadonlySignal<boolean>
  /**
   * Whether the password screen may offer the way past it — creating the account
   * with no password and signing in by a mailed link instead (HIL-1008).
   *
   * Half of the gate and the half the machine owns: whether the project mounted a
   * passwordless way in that serves an address at all. The other half is whether
   * this installation can mail, which the handshake answers and the view reads
   * beside this signal. Both are needed, because the exit must never create an
   * account nobody can get back into.
   */
  readonly canFinishWithoutPassword: ReadonlySignal<boolean>
  /**
   * Whether the password screen may offer the passkey ending — creating the
   * account on a key the device makes now (HIL-1104).
   *
   * Half of the gate and the half the machine owns: a registration on the password
   * screen, with the passkey method in the live set. The other half is whether
   * this browser can run WebAuthn at all, which the view asks beside this signal.
   */
  readonly canFinishWithPasskey: ReadonlySignal<boolean>
  /**
   * The machine's half of offering an account without an address: the identifier
   * step, an empty field, passkeys in the live set, and nothing in flight.
   * The view adds the session policy and the platform authenticator check.
   */
  readonly canCreateWithPasskey: ReadonlySignal<boolean>
  /** The icon methods currently visible against the identifier field. */
  readonly icons: ReadonlySignal<readonly AuthFlowMethodDescriptor[]>
  /** The code channels applicable to the current identifier kind. */
  readonly channels: ReadonlySignal<readonly CodeChannelDescriptor[]>
  /** The derived main control of the current screen. */
  readonly primaryAction: ReadonlySignal<AuthFlowPrimaryAction>
  /** The derived semantic key of the active screen's heading. */
  readonly screenKey: ReadonlySignal<AuthFlowScreen>
  /**
   * The LOCAL epoch-ms moment a code re-send unblocks — the backend's `resendAt`
   * put on this browser's scale — or `null` when un-armed. The view draws the
   * countdown; the machine enforces the gate in {@link resend}.
   */
  readonly resendAvailableAt: ReadonlySignal<number | null>
  /**
   * The LOCAL epoch-ms moment the code on screen stops being good, or `null`
   * when nothing is counting down. Of the same nature as
   * {@link resendAvailableAt} and drawn the same way.
   *
   * The machine acts on it in exactly one way (HIL-828): when it passes, the
   * code step becomes `code_expired`. That is a statement about the SCREEN and
   * not about the code — what a code is worth stays the server's answer, and a
   * code typed a second before zero is still judged by the backend. The flip is
   * local because for a phone sign-in nothing on the server marks the moment at
   * all, and the one event that exists for a registration arrives on a cron rule
   * up to a minute late.
   */
  readonly expiresAt: ReadonlySignal<number | null>
  /**
   * What the second-factor screen on show needs (HIL-494), or `null` on every
   * other step. Filled by the answers that lead to such a screen and by a
   * restored or followed step, and emptied the moment the flow leaves them —
   * a backup code or a secret must not outlive the screen it was shown on.
   */
  readonly secondFactor: ReadonlySignal<SecondFactorStepData | null>
  /**
   * Restore the step a session left unfinished, as the handshake reports it
   * (HIL-486, HIL-648). Parks the flow on the screen the node NAMES, with the
   * identifier back in the form, so a reload, a second tab and another device
   * all come back to where the session stands - a registration on its code
   * screen, a recovery on its code or its new-password screen.
   *
   * The step is not always the one this browser left off on (HIL-833). A session
   * whose address was registered by somebody else while it was away stands on the
   * identifier step under the sign-in intent, and restoring it is how a tab that
   * missed the live converge is told at all. That step carries no moment, so
   * nothing is armed for it and any countdown standing from before is taken down.
   * On this step detection is asked immediately, otherwise the form stands
   * without a password field and without a button (HIL-1027).
   *
   * A `null` pending step does NOTHING, deliberately: a reconnect that lands
   * while somebody is halfway through typing an identifier must not wipe what
   * they are doing. A step is only ever taken AWAY by the server saying so
   * (the converge signal), never by a handshake that had nothing to say.
   *
   * This is the mount's move. A surface already OPEN is moved by
   * {@link followReportedStep}, and only when it has nothing to lose: an empty
   * field, an address the session wrote in, or the same address on a screen of
   * the flow (HIL-2563).
   *
   * A sign-in held on its second factor names no identifier (HIL-494): the
   * person is known to the server, and the screen asks for nothing about them.
   * The field keeps whatever it holds, and the step's own data comes along.
   *
   * @param pending The unfinished auth step, or `null` when the session stands
   *   on none.
   */
  resume(pending: PendingAuthStep | null): void
  /**
   * Follow a step the session was moved to while this surface is OPEN. The
   * session tells its tabs the step it stands on when it is moved to one, though
   * not on every move it makes: a registration or a recovery step with a reason
   * goes out as no step at all. A surface follows two kinds of steps.
   *
   * The second-factor wait (HIL-494): every tab of a browser stands where the
   * wait stands. A sign-in held on its factor takes all of them to the code
   * step, and a wait let go — another tab stepped back, the factor was switched
   * off, the attempts ran out — takes them all back to the field.
   *
   * A registration or a recovery on its code or its new password (HIL-2563):
   * a surface goes there only if it has nothing to lose, and then it shows what
   * a reload would show. Nothing to lose is the field standing empty, or
   * holding an address the session wrote in that the person has neither changed
   * nor pressed anything after; or the SAME address — typed or as the lookup
   * normalized it, whatever the case — on the field, the terms, a code or the
   * password screen; an address the person typed stays theirs after such a
   * move, so a later report of another address does not take it. Another
   * address typed, a ceremony still running, the magic-link wait and every
   * screen that ends a flow are left where they are. The owner's word of
   * 22.08.2026 (HIL-1065), that a tab without an address typed is not moved, is
   * revoked (HIL-2563).
   *
   * A report of the screen already on show, under the same flow, only brings
   * its data up to date — the deadline, the second factor's days — and the typed
   * code and the secret on screen stay. A code that already ran out here is not
   * brought back by a report naming a deadline that has passed. A report of the
   * step this surface called off itself ({@link backToIdentifier}) is not
   * followed either: the way out does not wait for the server, and the report
   * may still be on its way. The next report of no step, of another one or any
   * press of the person's ends that. The cancel itself brings one report of
   * the step the session stands on after the cancel has cleared. When
   * registration was the only wait, that step is none (`null`). A report of
   * no step releases the hold of its own cancel, so the next registration of
   * the same address may be taken as a new one. Until the report arrives the
   * window stays on the field.
   *
   * Nothing moves while a dispatch of this surface is in flight: the answer to
   * it is behind the report and names where to go, and following the report
   * first would flash the screen it is about to leave.
   *
   * @param pending The step the session reports, or `null` when it stands on none.
   */
  followReportedStep(pending: PendingAuthStep | null): void
  /**
   * Re-ask an existing identifier lookup when delivery for its kind changed.
   * Holds the old reply while asking immediately, without moving the step.
   * Nothing is asked during a send or after leaving the identifier step.
   *
   * The surface that holds the connection calls this on delivery changes:
   * the machine owns neither a subscription nor its teardown (HIL-1102).
   */
  followCodeDelivery(): void
  /**
   * Put the server's reported send step on the code screen, or take the line
   * away with `null` (HIL-826).
   *
   * A verb rather than an option, and for the reason {@link resume} is one: the
   * frame arrives on the project's connection, which the machine deliberately
   * knows nothing about, so the surface that holds the socket reads it and hands
   * it in. What the machine adds is the LIFETIME - the line belongs to the code
   * the person is waiting for, so a new submit, a step back to the field and a
   * canceled ceremony all end it here, in one place, rather than in each of the
   * three views.
   *
   * @param progress The reported step, or `null` when there is nothing to say.
   */
  reportSendProgress(progress: CodeSendProgress | null): void
  /**
   * Update one form field, typed by the field's name (the boolean flags take a
   * boolean, not a string). Editing `identifier` restarts the flow, clears the
   * rest of the form — the ONLY thing that does (input preservation) — and
   * (re)schedules the live lookup. Re-emitting the SAME identifier resets
   * nothing but retries a lookup that failed.
   *
   * @param field The field to set.
   * @param value The new value, of that field's type.
   */
  setField<F extends AuthFlowField>(field: F, value: AuthFlowForm[F]): void
  /**
   * Submit the active step. From the `identifier` step with a `register` intent
   * this is a LOCAL move to `consent` — nothing is created until the terms
   * screen submits. Everywhere else it dispatches. A no-op while pending.
   *
   * Only an accepted successful Continue from `done` returns a completion;
   * refused, orphaned, ignored and other submits return nothing. The completion
   * must still be current when the consumer acts on it after its own await.
   */
  submit(): Promise<AuthFlowContinueCompletion | void>
  /**
   * Finish a proved registration with no password, the exit that stands beside
   * this screen's submit (HIL-1008).
   *
   * A dispatch of the machine's own and not a button the surface wires itself,
   * because what comes back has to be APPLIED: the landing is announced over the
   * session, but a refusal - a hold that ran out, an address that became
   * somebody's meanwhile - is answered inline exactly as the password save's is,
   * and the error and the rollback are the machine's to set.
   */
  finishWithoutPassword(): Promise<void>
  /**
   * Finish a proved registration on a passkey the device makes now — the third
   * ending of the password screen (HIL-1104).
   *
   * The machine's own dispatch for the reason {@link finishWithoutPassword} is: a
   * refusal is applied inline, with its rollback. It is a CEREMONY as well - the
   * device prompt is open while it runs - so it is registered as one, and calling
   * the registration off ({@link backToIdentifier}) ends it at whatever stage it
   * is: a key made after that would create the account the person refused.
   */
  finishWithPasskey(): Promise<void>
  /** Enter consent for an account without an address, without sending anything. */
  createWithPasskey(): void
  /** Enter consent after a provider proved a new account, keeping its method key. */
  awaitProviderConsent(): void
  /**
   * Re-send the active code. Blocked (a silent no-op) until
   * {@link resendAvailableAt}; the backend re-arms the gate via
   * `resendAt`. An accepted send empties the code field — a code typed for the
   * previous challenge must not make the new screen submittable (HIL-1173); a
   * refusal leaves it. A no-op while pending.
   */
  resend(): Promise<void>
  /**
   * Order a new code from the `code_expired` screen (HIL-828).
   *
   * Not a re-send: the code ran out, and for a registration the hold on the
   * address died with it by design, so there is nothing left to top up and the
   * address is TAKEN AGAIN. What this dispatches is therefore the send that
   * STARTED the flow — a registration, a phone code, a magic link, a recovery
   * request. Registration carries the accepted revisions the tab knows from
   * consent or the pending registration step.
   *
   * An accepted send empties the code field — a code typed for the previous
   * challenge must not make the new screen submittable (HIL-1173); a refusal
   * leaves it.
   *
   * The send gate still rules it: it belongs to the address and outlives the
   * code, so this is a silent no-op inside the cooldown, exactly like
   * {@link resend}, and the screen draws that countdown instead of the button.
   * A no-op while pending.
   */
  renewCode(): Promise<void>
  /**
   * Hand off to an icon method's ceremony; parks the flow in `external` (a
   * magic link parks the same way — its screen differs by key). A no-op for an
   * unknown key, a non-icon method, or while pending.
   *
   * @param key The chosen icon method key.
   */
  chooseMethod(key: string): Promise<void>
  /**
   * Pick a code delivery channel — which IS sending the code (there is no
   * separate send control), except under a `register` intent on the identifier
   * step, where the choice is stored and the flow hops to consent locally:
   * registration dispatches nothing before the terms screen submits. The
   * chosen key lives in the state and the code screen names it. An accepted
   * send empties the code field — a code typed for the previous challenge must
   * not make the new screen submittable (HIL-1173); a refusal leaves it. A
   * no-op for an unknown key, while pending, or while the resend cooldown
   * blocks sending.
   *
   * @param key The chosen channel key.
   */
  chooseChannel(key: string): Promise<void>
  /**
   * Enter the recovery flow (the key icon next to the password; the view gates
   * it on an `active` detection whose methods include `password`). A local move
   * to the recovery code screen; the code email itself is the view's transport
   * concern.
   */
  startRecovery(): void
  /**
   * Return to the single identifier field, keeping everything typed. The only
   * way back there is a named one: the way out at the foot of every code screen
   * — "Cancel registration" under a registration, "Back" under anything else
   * (HIL-829) — and "Back" on the consent screen. There is NO general back().
   *
   * The field is re-looked-up on arrival, so the screen that greets them states
   * what the address is NOW rather than what it was before they left; the answer
   * never moves the step, because the return itself was the choice (HIL-651).
   *
   * From a sign-in held on its second factor this is "sign in another way"
   * (HIL-494), and the server is told to let the held sign-in go — otherwise the
   * next handshake would put the person back on its code. It is told and not
   * waited for: the person is already on the field, and a failure to forget the
   * wait is nothing they can act on.
   *
   * A ceremony still running under the screen - the passkey ending of a
   * registration (HIL-1104) - is ended first, device prompt included, and
   * whatever it would have answered is dropped.
   *
   * Any other dispatch of this tab still in flight - a code send, a resend, the
   * registration asked from the consent screen - is orphaned the same way: its
   * late answer neither moves the step nor sets an error, and the buttons are
   * free at once. Since HIL-826 the code screen opens before the send answers,
   * and that send's late "code sent" used to put the person back on the code
   * they had just left (HIL-1319).
   */
  backToIdentifier(): void
  /**
   * Open the screen that asks the delayed removal of the second factor — the
   * "I can't use the app or any backup code" way off the code step (HIL-494). A
   * purely LOCAL move: nothing is asked of the server until that screen
   * submits. A no-op anywhere but on the code step.
   */
  startSecondFactorReset(): void
  /**
   * Go back from the removal screen to the code step, asking nothing (HIL-494).
   * A no-op anywhere but on the removal screen.
   */
  backToSecondFactor(): void
  /**
   * Ask the server for the secret of the enrolment an administrator requires on
   * the way in (HIL-494). The answer fills {@link secondFactor} with the QR
   * address and the secret, and each call REPLACES the previous secret — an
   * enrolment has one secret at a time. A no-op anywhere but on the enrolment
   * step, and while pending.
   *
   * The machine does not call it on arrival: a tab that follows another tab
   * onto this step must not replace the secret the person is scanning there,
   * and only the surface knows which of the two is in front of them.
   */
  loadSecondFactorSetup(): Promise<void>
  /**
   * Go back to the code of a registration this browser already started — the
   * `resume_code` primary action of the `held_identifier` screen. A purely LOCAL
   * move to the code step under the register intent: nothing is sent, because a
   * code is already on its way, and no deadline is restored, because what a code
   * is worth is the server's answer; when `options.pendingAuthStep` stands on
   * `register` + `code` for the same normalized identifier, its resend cooldown
   * is carried over.
   *
   * A no-op nowhere: the screen that offers it is the only place it is drawn.
   */
  resumeHeldRegistration(): void
  /**
   * Go on to the password of a registration this browser has already proved —
   * the `resume_password` primary action of the `proven_identifier` screen. A
   * purely LOCAL move to the password step under the register intent: nothing is
   * sent, because the proof is already recorded on the hold and the account is
   * created by the save that comes next (HIL-825).
   *
   * A no-op nowhere: the screen that offers it is the only place it is drawn.
   */
  resumeProvenRegistration(): void
  /**
   * Cancel a running ceremony and return to the identifier field: aborts the
   * ceremony's signal and releases the pending guard (an abandoned ceremony may
   * never settle). It reaches wherever one runs — the `external` park a sign-in
   * waits on and the terms screen a registration sends from — and an `external`
   * step left without a ceremony (a reload, a converge) still returns to the
   * field. A late outcome that lands anyway is judged by intent — see
   * {@link AuthFlowOptions.externalCancelGraceMs}.
   */
  cancelMethod(): void
  /**
   * End a parked ceremony with a REFUSAL: everything {@link cancelMethod} does —
   * the ceremony is ended, pending released, the flow back at the identifier
   * field and the lookup asked again — and the field is left showing
   * `{ message, code: null }`. It serves whoever learns the ceremony's outcome
   * not from its own reply but later (the trip to a provider, HIL-633): a refusal
   * of the same click BEFORE the trip starts already lands on the refusal line
   * through the ceremony's outcome, and this brings both paths to one place.
   *
   * Wherever {@link cancelMethod} is a no-op (nothing parked and no send from the
   * terms screen), this is one too and sets no refusal. The text comes from the
   * caller: the machine still invents none (see {@link AuthFlowError}).
   *
   * @param message The human-facing refusal to leave on the field.
   */
  failMethod(message: string): void
  /**
   * Apply an EXTERNAL flow transition (a ceremony's redirect landing, a
   * cross-tab converge) with the same merge as a backend `next`: clears the
   * shown error, never touches the form, and updates {@link notice} in the same
   * atomic step as {@link flow}. Every step must survive being rebuilt under
   * the user's hands. An identifier step in next asks detection again, and the
   * reply does not move the step (HIL-1027).
   *
   * @param next The partial flow state to merge.
   * @param message Optional notice text for the target screen; omitting it or
   *   passing `null` clears any previous notice in the same update.
   */
  applyExternal(next: Partial<AuthFlowState>, message?: string | null): void
  /** Reset to the initial identifier step with an empty form — call on (re)mount. */
  reset(): void
}

/** Minimum password length; the mirror of HIL-164's server rule (length-only). */
export const PASSWORD_MIN_LENGTH = 8

/** Default detection debounce: quiet enough to skip mid-word lookups. */
export const DEFAULT_DETECT_DEBOUNCE_MS = 300

/**
 * Default window in which a canceled LOGIN ceremony's late success still counts.
 * "Pressed Cancel and put the finger down anyway" is an ordinary sequence, and
 * the worst it costs is a session the person can sign out of. A canceled
 * REGISTER ceremony's late success is dropped whatever this is set to: it would
 * create the very account the person just refused, and that is not undoable.
 */
export const DEFAULT_EXTERNAL_CANCEL_GRACE_MS = 30000

/** The `password` method key — the shared-identifier-field method (HIL-416). */
export const PASSWORD_METHOD_KEY = 'password'

/**
 * The `magic_link` method key. Core-known because the machine derives the
 * `check_inbox` screen (vs the generic `waiting_external`) from it.
 */
export const MAGIC_LINK_METHOD_KEY = 'magic_link'

/**
 * The `passkey` method key. Core-known because the sign-in methods screen draws
 * the passkey policy switch only where a passkey row stands (HIL-1105).
 */
export const PASSKEY_METHOD_KEY = 'passkey'

/**
 * The `sms` method key — sign-in by a code sent to a phone. Core-known because
 * the profile offers to add a phone only while this method is on (HIL-1166).
 */
export const SMS_METHOD_KEY = 'sms'

/** The key prefix every OAuth provider method carries, e.g. `oauth:github`. */
export const OAUTH_METHOD_PREFIX = 'oauth:'

/** A full-email shape — the gate for firing a lookup, not backend validation. */
const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

/**
 * Phone digit-count bounds mirroring the backend E.164 normalizer
 * ({@link \Hilos\Auth\PhoneNumber}); client-side gating only.
 */
const PHONE_MIN_DIGITS = 8
const PHONE_MAX_DIGITS = 15

/** Cosmetic phone separators stripped before counting digits. */
const PHONE_SEPARATORS = /[\s\-().]/g

/** The starting flow state — the single identifier field, no intent decided yet. */
const INITIAL_FLOW: AuthFlowState = {
  step: 'identifier',
  intent: 'login',
  methodKey: null,
  identifierKind: 'unknown',
  channelKey: null,
  sendProgress: null,
}

/** An empty form — the starting and identifier-change reset value. */
const EMPTY_FORM: AuthFlowForm = {
  identifier: '',
  password: '',
  code: '',
  newPassword: '',
  consentAccepted: false,
  acceptedRevisions: null,
  usingBackupCode: false,
  trustDevice: false,
  secondFactorLabel: '',
  backupCodesSaved: false,
}

/**
 * The steps of a sign-in held on its second factor (HIL-494) — every screen
 * {@link AuthFlow.secondFactor} is kept for, and the only ones it is.
 */
const SECOND_FACTOR_STEPS: readonly AuthStep[] = [
  'second_factor',
  'second_factor_setup',
  'second_factor_codes',
  'second_factor_reset',
  'second_factor_reset_requested',
]

/**
 * The screens an open window may be taken from onto the step its session
 * reports, when the window stands on the same address (HIL-2563): the field,
 * the terms and the code and password screens of a flow under way. The
 * ceremony park and the screens that end a flow are not among them.
 */
const SESSION_STEP_FOLLOWERS: readonly AuthStep[] = [
  'identifier',
  'consent',
  'code',
  'code_expired',
  'set_password',
]

/**
 * The second-factor steps on which the server still holds the sign-in, so that
 * stepping back from one lets the hold go. The screen that names the date of a
 * requested removal is not one of them: asking the removal already let it go.
 */
const SECOND_FACTOR_WAIT_STEPS: readonly AuthStep[] = [
  'second_factor',
  'second_factor_setup',
  'second_factor_codes',
  'second_factor_reset',
]

/**
 * Whether a step is one of the second-factor screens.
 *
 * @param step The step to ask about.
 */
function isSecondFactorStep(step: AuthStep): boolean {
  return SECOND_FACTOR_STEPS.includes(step)
}

/**
 * Copy the step data for the machine, preserving its absolute server moment.
 *
 * @param data The step data off the wire.
 */
function copySecondFactor(data: SecondFactorStepData): SecondFactorStepData {
  return { ...data }
}

/** The detection signal before or without a lookup. */
const IDLE_DETECTION: DetectionState = { status: 'idle', result: null }

/**
 * The detection signal while a lookup is in flight, holding on to the reply the
 * reveal is currently drawn from (HIL-646).
 *
 * @param previous The last resolved reply to keep showing, or `null` to reveal
 *   nothing while the lookup runs.
 */
function pendingDetection(
  previous: IdentifierDetection | null,
): DetectionState {
  return { status: 'pending', result: previous }
}

/**
 * The default identifier (email/phone + password) method — the shared
 * identifier field. A project lists it first; icon methods are added around it.
 */
export const PASSWORD_FLOW_METHOD: AuthFlowMethodDescriptor = {
  key: PASSWORD_METHOD_KEY,
  label: 'Email or phone',
  kind: 'identifier',
}

/**
 * Builds one OAuth provider's icon method — shown only while the field is EMPTY
 * (HIL-419 revision: tapping a provider mid-address discards the typed
 * identifier, so once the user chose the long road the surface develops it),
 * login-only.
 *
 * A factory and not a constant per provider: the SHAPE of the descriptor is the
 * core's to keep identical across every provider and every view, while WHICH
 * providers exist and what their buttons say is the project's to declare — it is
 * the project that wired the credentials. A hard-coded provider here would also
 * be a name three view packages could drift apart on.
 *
 * @param providerKey The provider key as the backend registry stores it, e.g. `oauth:github`.
 * @param label The button caption, e.g. `Continue with GitHub`.
 * @returns The icon-row descriptor for that provider.
 */
export function oauthFlowMethod(
  providerKey: string,
  label: string,
): AuthFlowMethodDescriptor {
  return {
    key: providerKey,
    label,
    kind: 'icon',
    intents: ['login'],
    visibility: { whenEmpty: true, whenTyping: false },
    placement: 'icon_row',
  }
}

/**
 * The discoverable passkey icon method — shown only while the field is EMPTY (a
 * discoverable credential needs no identifier); it disappears as the user types.
 */
export const PASSKEY_FLOW_METHOD: AuthFlowMethodDescriptor = {
  key: PASSKEY_METHOD_KEY,
  label: 'Sign in with a passkey',
  kind: 'icon',
  visibility: { whenEmpty: true, whenTyping: false },
  placement: 'icon_row',
}

/**
 * The email magic-link icon method — shown only while typing an EMAIL, rendered
 * next to the password so it reads as a passwordless alternative for that
 * account.
 */
export const MAGIC_LINK_FLOW_METHOD: AuthFlowMethodDescriptor = {
  key: MAGIC_LINK_METHOD_KEY,
  label: 'Email me a sign-in link',
  kind: 'icon',
  identifierKinds: ['email'],
  visibility: {
    whenEmpty: false,
    whenTyping: true,
    identifierKinds: ['email'],
  },
  placement: 'password_adjacent',
}

/**
 * The descriptors of an enabled method set, in its order (HIL-427).
 *
 * The one place a method key turns into what the surface draws: a project no
 * longer lists descriptors, the installation's set arrives from the server and
 * the framework knows each key's shape. A provider is captioned with the name
 * the server sent. `sms` gets no descriptor on purpose — the phone road is
 * drawn from the lookup reply and the code channels, not from an icon — and a
 * key the framework does not know is left out rather than drawn as a button
 * nothing answers.
 *
 * @param entries The enabled methods, in button order.
 * @returns Their descriptors, in the same order.
 */
export function authFlowMethodsFor(
  entries: readonly AuthMethodEntry[],
): readonly AuthFlowMethodDescriptor[] {
  const methods: AuthFlowMethodDescriptor[] = []
  for (const entry of entries) {
    if (entry.key === PASSWORD_METHOD_KEY) {
      methods.push(PASSWORD_FLOW_METHOD)
    } else if (entry.key === PASSKEY_FLOW_METHOD.key) {
      methods.push(PASSKEY_FLOW_METHOD)
    } else if (entry.key === MAGIC_LINK_METHOD_KEY) {
      methods.push(MAGIC_LINK_FLOW_METHOD)
    } else if (entry.key.startsWith(OAUTH_METHOD_PREFIX)) {
      methods.push(
        oauthFlowMethod(entry.key, `Continue with ${entry.name ?? entry.key}`),
      )
    }
  }

  return methods
}

/**
 * A lookup state read through the enabled set: each list of its reply keeps
 * only the keys the installation offers now (HIL-427).
 *
 * By KEY and not by descriptor: `sms` has no descriptor and has to survive, or
 * a phone account would lose its only way in. The reason fields stay as the
 * backend wrote them — a list emptied here says nothing about why, which is
 * the answer HIL-973 settled on for a method the administrator took away.
 *
 * @param state The lookup state as the backend answered it.
 * @param keys The enabled method keys.
 * @returns The same state, its reply narrowed.
 */
function narrowDetection(
  state: DetectionState,
  keys: readonly string[],
): DetectionState {
  const result = state.result
  if (result === null) {
    return state
  }

  return {
    ...state,
    result: {
      ...result,
      methods: result.methods.filter((key) => keys.includes(key)),
      registerable: result.registerable.filter((key) => keys.includes(key)),
    },
  }
}

/**
 * The SMS code channel — the one every project has, and the default a phone
 * code goes over (HIL-492). Primary because SMS reaches a number with no prior
 * relationship, which is exactly what a stranger signing in has; a messenger
 * cannot promise that, so promoting one would default most people to a channel
 * that cannot reach them.
 *
 * The backend half is `SmsCodeChannel`; the two agree on key, label and
 * identifier kinds, and nothing else about a channel crosses to the browser.
 */
export const SMS_CODE_CHANNEL: CodeChannelDescriptor = {
  key: 'sms',
  label: 'SMS',
  identifierKinds: ['phone'],
  primary: true,
}

/**
 * The Telegram code channel (HIL-492), delivered through the Telegram Gateway.
 * Not primary: a number is on Telegram only if its owner put it there, so it is
 * offered beside SMS rather than in front of it — the surface dims it when the
 * backend reports the number unreachable.
 */
export const TELEGRAM_CODE_CHANNEL: CodeChannelDescriptor = {
  key: 'telegram',
  label: 'Telegram',
  identifierKinds: ['phone'],
}

/**
 * Classify an identifier as email, phone, or unknown — a pure core function so
 * the views never re-implement it. An `@` reads as an email; an otherwise
 * all-digit value (with cosmetic separators) reads as a phone; anything else is
 * unknown. This is lenient (it fires while typing, e.g. `a@` is already
 * `email`) — the stricter completeness gate for firing a lookup is separate.
 *
 * @param value The raw identifier field value.
 */
export function classifyIdentifier(value: string): IdentifierKind {
  const trimmed = value.trim()
  if (trimmed === '') {
    return 'unknown'
  }
  if (trimmed.includes('@')) {
    return 'email'
  }
  if (/^\+?\d+$/.test(trimmed.replace(PHONE_SEPARATORS, ''))) {
    return 'phone'
  }

  return 'unknown'
}

/**
 * Whether an identifier is complete enough to spend a lookup on: a full email,
 * or a phone whose digit count is within the backend's bounds. A
 * recognized-but-partial value (`a@`, a three-digit number) is not.
 *
 * @param value The raw identifier field value.
 * @param kind Its classification.
 */
function isIdentifierComplete(value: string, kind: IdentifierKind): boolean {
  const trimmed = value.trim()
  if (kind === 'email') {
    return EMAIL_PATTERN.test(trimmed)
  }
  if (kind === 'phone') {
    return new RegExp(
      `^\\+?\\d{${PHONE_MIN_DIGITS},${PHONE_MAX_DIGITS}}$`,
    ).test(trimmed.replace(PHONE_SEPARATORS, ''))
  }

  return false
}

/**
 * Whether one icon method is visible against the identifier field's state.
 * Absent visibility means always visible; otherwise it shows when empty and
 * `whenEmpty`, or when typing and `whenTyping` (and, when `identifierKinds` is
 * set, only for a kind in that list).
 *
 * @param descriptor The icon method descriptor.
 * @param empty Whether the identifier field is empty.
 * @param kind The current identifier classification (only consulted when typing).
 */
function isIconVisible(
  descriptor: AuthFlowMethodDescriptor,
  empty: boolean,
  kind: IdentifierKind,
): boolean {
  const visibility = descriptor.visibility
  if (visibility === undefined) {
    return true
  }
  if (empty) {
    return visibility.whenEmpty ?? false
  }
  if (!(visibility.whenTyping ?? false)) {
    return false
  }
  if (
    visibility.identifierKinds !== undefined &&
    !visibility.identifierKinds.includes(kind)
  ) {
    return false
  }

  return true
}

/**
 * The icon methods visible given the identifier field, its kind, and the
 * current intent, in registry order — a pure derivation the machine exposes as
 * a signal and the view only renders (splitting by
 * {@link AuthFlowMethodDescriptor.placement}). A non-empty UNRECOGNIZED value
 * hides the whole row: no icon serves an identifier that is neither an email
 * nor a phone, and a half-typed value must not flicker the row. The
 * descriptor-level constraints are honored here too: a method constrained by
 * `intents` hides outside them (OAuth is login-only), and one constrained by
 * its top-level `identifierKinds` hides while typing a kind it does not serve.
 *
 * Once a lookup has answered, a typed identifier also asks the ANSWER (HIL-973):
 * an icon method survives only when the reply named its key. The kind alone
 * says the envelope could serve an address; only the backend knows whether
 * this account has it and whether this installation can mail it.
 *
 * @param methods The project's ordered method descriptors.
 * @param identifier The current identifier field value.
 * @param kind The current identifier classification.
 * @param intent The current flow intent.
 * @param named The method keys the resolved lookup reply named for its status,
 *   or `null` while there is no reply to ask.
 */
export function visibleMethodIcons(
  methods: readonly AuthFlowMethodDescriptor[],
  identifier: string,
  kind: IdentifierKind,
  intent: AuthIntent,
  named: readonly string[] | null,
): readonly AuthFlowMethodDescriptor[] {
  const empty = identifier.trim() === ''
  if (!empty && kind === 'unknown') {
    return []
  }

  return methods.filter(
    (method) =>
      method.kind === 'icon' &&
      (method.intents === undefined || method.intents.includes(intent)) &&
      (empty ||
        method.identifierKinds === undefined ||
        method.identifierKinds.includes(kind)) &&
      (empty || named === null || named.includes(method.key)) &&
      isIconVisible(method, empty, kind),
  )
}

/**
 * The method keys a lookup reply offers the person, by the list its status
 * reads: an account names what it signs in with, a free identifier what it can
 * be registered with, and a hold names nothing — its way on is a resume, not a
 * method.
 *
 * @param result The lookup reply, or `null` when none has resolved.
 * @returns The named keys, or `null` when there is no reply.
 */
function namedMethodKeys(
  result: IdentifierDetection | null,
): readonly string[] | null {
  if (result === null) {
    return null
  }
  switch (result.status) {
    case 'active':
      return result.methods
    case 'none':
      return result.registerable
    case 'pending':
    case 'proven':
      return []
  }
}

/**
 * The code channels applicable to an identifier kind, in registry order — the
 * core-side selection HIL-492 requires (a new channel must never mean a surface
 * edit).
 *
 * @param channels The project's ordered channel descriptors.
 * @param kind The current identifier classification.
 */
export function applicableChannels(
  channels: readonly CodeChannelDescriptor[],
  kind: IdentifierKind,
): readonly CodeChannelDescriptor[] {
  return channels.filter(
    (channel) =>
      channel.identifierKinds === undefined ||
      channel.identifierKinds.includes(kind),
  )
}

/**
 * Whether an active step's form is complete enough to submit. Client-side
 * gating for the button state only — the backend stays the source of truth. On
 * the `identifier` step nothing is submittable until the detection resolved —
 * including while a re-ask is in flight over a held reply (HIL-646): a
 * login submits a non-empty password into the field its account reveals, a
 * password registration submits as soon as the lookup answers that the address
 * is free and registrable — there is no password there to measure since HIL-825,
 * because a registration asks for one only after the code. A phone never submits
 * from this step (its channel choice is the send), a passwordless registration
 * goes through its method's ceremony rather than submit, and a `proven` address
 * offers its primary action instead — all three mirrored by the primary action.
 * `external` and `code_expired` are never submittable (the second has no field
 * left to fill); `done` always is (its Continue), and so are the two removal
 * screens of the second factor, whose one control is their button. The backup
 * codes screen waits for "I have saved these codes".
 *
 * @param flow The current flow state.
 * @param form The current form values.
 * @param detection The current detection state (the identifier step's reveal).
 * @param consent The loaded registration terms, when the active step is consent.
 */
export function isFlowSubmittable(
  flow: AuthFlowState,
  form: AuthFlowForm,
  detection: DetectionState,
  consent?: AuthConsentState,
): boolean {
  switch (flow.step) {
    case 'identifier': {
      if (detection.status !== 'resolved') {
        // The reveal is held across a new lookup (HIL-646), so the held reply
        // would otherwise make the form submittable on a stale verdict. This is
        // the one price of the holding, and the only sign of it on screen.
        return false
      }
      const result = detection.result
      if (result === null || result.kind !== 'email') {
        return false
      }
      if (
        result.status === 'active' &&
        result.methods.includes(PASSWORD_METHOD_KEY)
      ) {
        return form.password !== ''
      }
      if (
        result.status === 'none' &&
        result.registerable.includes(PASSWORD_METHOD_KEY)
      ) {
        return true
      }

      return false
    }
    case 'consent':
      return (
        consent?.status === 'ready' &&
        consent.terms !== null &&
        consent.terms.documents.length > 0 &&
        (consent.terms.form === 'line' || form.consentAccepted)
      )
    case 'code':
    case 'second_factor':
    case 'second_factor_setup':
      return form.code.trim() !== ''
    case 'second_factor_codes':
      // The codes cannot be flashed past once and lost (HIL-494): Continue
      // waits for the person to say they are kept somewhere.
      return form.backupCodesSaved
    case 'second_factor_reset':
    case 'second_factor_reset_requested':
      return true
    case 'code_expired':
      // The screen has no field at all (HIL-828): its one control is the button
      // that orders a new code, and that is not a submit of this step.
      return false
    case 'set_password':
      return form.newPassword.length >= PASSWORD_MIN_LENGTH
    case 'external':
      return false
    case 'done':
      return true
  }
}

/**
 * The code screen per intent: the registration code proves the address, the
 * login code signs a phone in, the recovery code resets a password.
 */
const CODE_SCREENS: Record<AuthIntent, AuthFlowScreen> = {
  register: 'confirm_identifier',
  recovery: 'reset_code',
  login: 'enter_code',
}

/** The terminal screen per intent — each flow ends on its own done screen. */
const DONE_SCREENS: Record<AuthIntent, AuthFlowScreen> = {
  register: 'done_registered',
  recovery: 'done_password_changed',
  login: 'done_signed_in',
}

/**
 * The derived semantic heading key — the one place the axes add up to a screen.
 * A magic link waits on `check_inbox` through BOTH of its steps — the send in
 * flight (`external`) and the code screen that follows it — while every other
 * ceremony waits on `waiting_external`; the remaining code and done screens
 * split by intent ({@link CODE_SCREENS}, {@link DONE_SCREENS}).
 *
 * The identifier step is the one screen a LOOKUP has a say in: an address this
 * browser is already holding a code for earns `held_identifier` instead of the
 * registration offer, because offering to create an account there would deny a
 * reservation the same person just made (HIL-651), and one it has already proved
 * earns `proven_identifier` — the code is spent, so sending them back to it would
 * ask for something that no longer works (HIL-825).
 *
 * The password step is the other: one screen serves both the recovery that ends
 * on it and the registration that is CREATED by it, and the two differ in nothing
 * but what they say, so the intent names them apart the way it does the code and
 * done screens.
 *
 * @param flow The current flow state.
 * @param result The resolved lookup behind the field, or `null` when the
 *   identifier step has nothing resolved (and on every other step, which does
 *   not consult it).
 */
export function screenKeyOf(
  flow: AuthFlowState,
  result: IdentifierDetection | null = null,
): AuthFlowScreen {
  switch (flow.step) {
    case 'identifier':
      if (result?.status === 'pending') {
        return 'held_identifier'
      }
      if (result?.status === 'proven') {
        return 'proven_identifier'
      }

      return flow.intent === 'register' ? 'create_account' : 'sign_in'
    case 'consent':
      return 'terms'
    case 'code':
    case 'code_expired':
      // The heading must not change under the person when the letter goes out
      // (HIL-606): they asked for a letter and they are still waiting on it, so
      // the screen stays `check_inbox` and merely grows a field. Every other
      // code screen is named by its intent, which a magic link has no use for —
      // one letter serves both signing in and registering.
      //
      // A code running out changes the controls and not the errand (HIL-828), so
      // the expired screen keeps the heading its code screen had: the person is
      // still confirming the same address.
      return flow.methodKey === MAGIC_LINK_METHOD_KEY
        ? 'check_inbox'
        : CODE_SCREENS[flow.intent]
    case 'second_factor':
      return 'two_step'
    case 'second_factor_setup':
      return 'two_step_setup'
    case 'second_factor_codes':
      return 'two_step_codes'
    case 'second_factor_reset':
      return 'two_step_reset'
    case 'second_factor_reset_requested':
      return 'two_step_reset_requested'
    case 'set_password':
      return flow.intent === 'register'
        ? 'set_first_password'
        : 'choose_password'
    case 'external':
      return flow.methodKey === MAGIC_LINK_METHOD_KEY
        ? 'check_inbox'
        : 'waiting_external'
    case 'done':
      return DONE_SCREENS[flow.intent]
  }
}

/**
 * Where a successful method send leaves the surface.
 *
 * The core decides this, not the backend (HIL-606): the answer to a send says
 * only that a letter went out, and which screen that earns is a property of the
 * METHOD. A magic link earns the code step, because its letter can also be
 * answered by hand; every other method has nothing for the person to do but wait
 * on the ceremony it started.
 *
 * @param methodKey The icon method whose send just succeeded.
 * @returns The step to move to.
 */
function stepAfterMethodSend(methodKey: string): AuthStep {
  return methodKey === MAGIC_LINK_METHOD_KEY ? 'code' : 'external'
}

/**
 * One icon method's ceremony while it runs: the controller a cancel aborts, and
 * what that cancel was — the moment and the intent it happened under, which is
 * all the machine needs to judge an outcome that lands after it.
 */
interface CeremonyRun {
  /** The method key that started it. */
  readonly key: string
  /** Aborted by a cancel and handed to the driver as its {@link AbortSignal}. */
  readonly controller: AbortController
  /** The cancel, once it happens; `null` while the ceremony is still wanted. */
  canceled: { readonly at: number; readonly intent: AuthIntent } | null
}

/**
 * Create the identifier-first auth flow machine over the project's method and
 * channel registries and delegated transport callbacks.
 *
 * @param options The registries, the detect/submit/method-action dispatches,
 *   the detection debounce and the late-outcome window.
 */
export function createAuthFlow(options: AuthFlowOptions): AuthFlow {
  const debounceMs = options.detectDebounceMs ?? DEFAULT_DETECT_DEBOUNCE_MS
  const cancelGraceMs =
    options.externalCancelGraceMs ?? DEFAULT_EXTERNAL_CANCEL_GRACE_MS
  // Screen state, its external notice, and its resend cooldown live in one
  // signal so every transition updates them atomically without intermediate
  // frames.
  const screen = createSignal<{
    readonly flow: AuthFlowState
    readonly notice: string | null
    readonly resendAvailableAt: number | null
  }>({
    flow: INITIAL_FLOW,
    notice: null,
    resendAvailableAt: null,
  })
  const flow = computedSignal(() => screen.get().flow)
  const notice = computedSignal(() => screen.get().notice)
  const resendAvailableAt = computedSignal(() => screen.get().resendAvailableAt)
  const form = createSignal<AuthFlowForm>(EMPTY_FORM)
  const consent = createSignal<AuthConsentState>({
    status: 'loading',
    terms: null,
  })
  let consentSeq = 0
  let consentFormForVisit: HilosLegalConsentTerms['form'] | null = null
  // What the backend answered, as it answered it; everything reads the narrowed
  // view below, so a switch of the set re-reads the held reply instead of asking
  // the lookup again (HIL-427).
  const detectionSource = createSignal<DetectionState>(IDLE_DETECTION)
  const methods = computedSignal(() =>
    authFlowMethodsFor(options.authMethods.get()),
  )
  const detection = computedSignal(() =>
    narrowDetection(
      detectionSource.get(),
      options.authMethods.get().map((entry) => entry.key),
    ),
  )
  const pending = createSignal(false)
  const error = createSignal<AuthFlowError | null>(null)
  const expiresAt = createSignal<number | null>(null)
  // What the second-factor screen was answered, with the policy frame that stood
  // when it was: a frame that arrives LATER is news the answer did not know.
  const heldSecondFactor = createSignal<{
    readonly data: SecondFactorStepData
    readonly policy: SecondFactorPolicy | null
  } | null>(null)
  const secondFactor = computedSignal<SecondFactorStepData | null>(() => {
    const held = heldSecondFactor.get()
    if (held === null) {
      return null
    }
    const policy = options.secondFactorPolicy?.get() ?? null
    if (policy === null || policy === held.policy) {
      return held.data
    }

    return {
      ...held.data,
      trustDeviceDays: policy.trustDays > 0 ? policy.trustDays : null,
    }
  })
  const submittable = computedSignal(() =>
    isFlowSubmittable(flow.get(), form.get(), detection.get(), consent.get()),
  )
  const icons = computedSignal(() =>
    visibleMethodIcons(
      methods.get(),
      form.get().identifier,
      flow.get().identifierKind,
      flow.get().intent,
      namedMethodKeys(detection.get().result),
    ),
  )
  const channels = computedSignal(() =>
    applicableChannels(options.channels, flow.get().identifierKind),
  )
  const screenKey = computedSignal(() =>
    screenKeyOf(flow.get(), detection.get().result),
  )
  // A device key and an external provider do not count, deliberately: an account
  // created a second ago has no key registered against it and no identity linked
  // to it, so neither is a way back into it. The magic link is named directly, the
  // way the password key is named directly throughout this file, rather than
  // through a new field on the descriptor nobody else would read.
  const canFinishWithoutPassword = computedSignal(() => {
    const state = flow.get()

    return (
      state.step === 'set_password' &&
      state.intent === 'register' &&
      methods
        .get()
        .some((descriptor) => descriptor.key === MAGIC_LINK_METHOD_KEY)
    )
  })
  // The key is not a way back in that has to exist beforehand, as the mailed link
  // is for the exit above: the key IS the way in the ending creates. So all the
  // machine asks is whether the installation offers passkeys right now.
  const canFinishWithPasskey = computedSignal(() => {
    const state = flow.get()

    return (
      state.step === 'set_password' &&
      state.intent === 'register' &&
      methods.get().some((descriptor) => descriptor.key === PASSKEY_METHOD_KEY)
    )
  })
  const canCreateWithPasskey = computedSignal(
    () =>
      flow.get().step === 'identifier' &&
      form.get().identifier.trim() === '' &&
      methods
        .get()
        .some((descriptor) => descriptor.key === PASSKEY_METHOD_KEY) &&
      !pending.get(),
  )
  const primaryAction = computedSignal<AuthFlowPrimaryAction>(() => {
    const state = flow.get()
    switch (state.step) {
      case 'external':
        return null
      case 'code_expired':
        // Not a submit and not a method: the one control of this screen orders a
        // new code through {@link AuthFlow.renewCode}, which no primary action
        // names (HIL-828).
        return null
      case 'identifier': {
        const result = detection.get().result
        if (result === null) {
          return null
        }
        if (result.status === 'pending') {
          // Judged BEFORE the kind splits: a held number is held exactly as a
          // held address is, and its channel choice would send a SECOND code
          // for a reservation that already has one (HIL-651).
          return { kind: 'resume_code' }
        }
        if (result.status === 'proven') {
          // Judged in the same place and for the same reason (HIL-825): the
          // address is proved whatever kind it is, and the one thing left to do
          // with it is choose the password that creates the account.
          return { kind: 'resume_password' }
        }
        if (result.kind === 'phone') {
          // A phone never reveals a password; its channel choice IS the send —
          // and only when the account signs in or registration is open. A found
          // number asks its methods too (HIL-973): with nothing to send its code
          // over, the choice would send nothing.
          if (result.status === 'none' && result.registerable.length === 0) {
            return null
          }
          if (result.status === 'active' && result.methods.length === 0) {
            return null
          }
          const applicable = channels.get()
          const primary =
            applicable.find((channel) => channel.primary === true) ??
            applicable[0]

          return primary === undefined
            ? null
            : { kind: 'channel', key: primary.key }
        }
        if (result.status === 'active') {
          if (result.methods.includes(PASSWORD_METHOD_KEY)) {
            return { kind: 'submit' }
          }
          // A passwordless account promotes its first enabled passwordless
          // method (registry order) to the primary button.
          const method = methods
            .get()
            .find(
              (descriptor) =>
                descriptor.kind === 'icon' &&
                result.methods.includes(descriptor.key),
            )

          return method === undefined
            ? null
            : { kind: 'method', key: method.key }
        }
        if (result.status === 'none' && result.registerable.length > 0) {
          if (result.registerable.includes(PASSWORD_METHOD_KEY)) {
            return { kind: 'submit' }
          }
          // A passwordless-only registration goes through its method's
          // ceremony — mirror of the active-account promotion above, kept in
          // step with isFlowSubmittable (which never enables submit here).
          const method = methods
            .get()
            .find(
              (descriptor) =>
                descriptor.kind === 'icon' &&
                result.registerable.includes(descriptor.key),
            )

          return method === undefined
            ? null
            : { kind: 'method', key: method.key }
        }

        return null
      }
      default:
        return { kind: 'submit' }
    }
  })

  let debounceTimer: ReturnType<typeof setTimeout> | null = null
  // The lookup sequence orders replies: the echo guard alone cannot tell two
  // in-flight lookups of the SAME text apart (type, edit away, retype), and
  // reset() must orphan in-flight replies, not only the debounce timer.
  let detectSeq = 0
  let detectAskedUnder: CodeDelivery | null = null
  // The dispatch generation orphans stale submit/ceremony outcomes: without it
  // a slow onSubmit resolution would merge its `next` into whatever flow exists
  // by then, and its pending-clear would release a NEWER dispatch's guard.
  let dispatchSeq = 0
  // The number of the surface's opening: reset() starts the next one. A
  // dispatch orphaned by it belongs to a surface that is gone, and its refusal
  // reaches the person as a toast; one orphaned inside the same opening — an
  // identifier edit, Back, a cancel — was left by the person and says nothing.
  let opening = 0
  // One Continue owns its subscription wait; leaving its scenario ends that wait.
  let continueController: AbortController | null = null
  // The icon ceremony currently owning the external step, so a cancel can reach
  // INTO it (abort its signal) instead of only forgetting it.
  let ceremony: CeremonyRun | null = null
  // The one timer that turns a code screen into the expired one (HIL-828). It
  // lives here rather than in the three views for the reason every rule does:
  // Vue, React and Angular would each hold a copy of it, and their clocks tick
  // for the m:ss text alone.
  let expiryTimer: ReturnType<typeof setTimeout> | null = null
  // The address in the field was written there by the session, and the person
  // has neither changed anything nor pressed anything in this window since
  // (HIL-2563): a field like that has nothing of theirs to lose, and a step the
  // session reports may take it as it would an empty one.
  let identifierFromSession = false
  // The step of the session this window walked away from itself, with the flow
  // it was under (HIL-2563); the address is the one the window still stands on.
  // The way out does not wait for the server, and the server tells the tab that
  // left nothing, so a report of that step still on its way would otherwise put
  // the window back on the code just called off.
  let leftSessionStep: {
    readonly step: 'code' | 'set_password'
    readonly intent: AuthIntent
  } | null = null

  function cancelDetect(): void {
    detectSeq += 1
    if (debounceTimer !== null) {
      clearTimeout(debounceTimer)
      debounceTimer = null
    }
  }

  /** Whether a lookup reply still matches the field — the ECHO race guard. */
  function isCurrentReply(identifier: string): boolean {
    return identifier === form.get().identifier
  }

  /**
   * Ask the lookup for an identifier the person just TYPED, after the debounce.
   *
   * @param identifier The field's current value.
   * @param kind Its classification.
   * @param moveOnPending Whether a `pending` reply may move to the code step.
   */
  function scheduleDetect(
    identifier: string,
    kind: IdentifierKind,
    moveOnPending: boolean,
  ): void {
    cancelDetect()
    detectAskedUnder = null
    // An empty or partial field rolls detection back to idle without spending a
    // lookup; a stale in-flight reply is dropped by the sequence+echo guards.
    if (!isIdentifierComplete(identifier, kind)) {
      detectionSource.set(IDLE_DETECTION)

      return
    }
    const seq = detectSeq
    // The reveal stays on the reply it was drawn from until the new one lands:
    // taking it away for the flight is the flicker this leaf removes (HIL-646).
    detectionSource.set(pendingDetection(detectionSource.get().result))
    debounceTimer = setTimeout(() => {
      debounceTimer = null
      void runDetect(seq, identifier, kind, moveOnPending)
    }, debounceMs)
  }

  /**
   * Ask the lookup for the field's CURRENT identifier the moment the flow comes
   * BACK to the identifier step, with no debounce: the person is looking at a
   * screen drawn from an answer that predates whatever they did in between, and
   * a stale answer is exactly the defect (HIL-651). The reply may not move the
   * step — returning to the field must not bounce them out of it again.
   */
  function refreshDetect(): void {
    cancelDetect()
    const identifier = form.get().identifier
    const kind = classifyIdentifier(identifier)
    // Same roll-back to idle an empty or partial field gets from
    // scheduleDetect: there is nothing to ask about and nothing to reveal.
    if (!isIdentifierComplete(identifier, kind)) {
      detectAskedUnder = null
      detectionSource.set(IDLE_DETECTION)

      return
    }
    const seq = detectSeq
    // No holding here (HIL-646): showing the verdict that predates leaving the
    // field is the very defect HIL-651 closed.
    detectionSource.set(pendingDetection(null))
    void runDetect(seq, identifier, kind, false)
  }

  /**
   * Run one lookup and apply its reply, unless a newer request or another field
   * value orphaned it.
   *
   * @param seq The request's sequence number, checked against the newest.
   * @param identifier The identifier asked about.
   * @param kind Its classification.
   * @param moveOnPending Whether a `pending` reply may move the flow to the code
   *   step — true for a typed identifier, false for a return to the field.
   */
  async function runDetect(
    seq: number,
    identifier: string,
    kind: IdentifierKind,
    moveOnPending: boolean,
  ): Promise<void> {
    detectAskedUnder = options.codeDelivery?.get() ?? null
    try {
      const result = await options.onDetect(identifier, kind)
      // Replies are matched by the request ECHO, not by `normalized` — a
      // backend-normalized phone must not orphan its own reply (the plan's
      // rule) — and ordered by the sequence, which alone can drop a stale
      // reply whose text matches the field again.
      if (seq !== detectSeq || !isCurrentReply(result.identifier)) {
        return
      }
      detectionSource.set({ status: 'resolved', result })
      // The intent is derived from the reply as this installation reads it: a
      // free address whose only registrable method is switched off is not a
      // registration.
      applyDetection(
        narrowDetection(
          { status: 'resolved', result },
          options.authMethods.get().map((entry) => entry.key),
        ).result ?? result,
        moveOnPending,
      )
    } catch {
      if (seq === detectSeq) {
        // NO degraded state: an unanswered lookup reveals nothing and the
        // connection gate owns broken transport (rules-and-violations §A).
        detectionSource.set(IDLE_DETECTION)
      }
    }
  }

  /**
   * Derive the intent from a resolved lookup: none → register (when
   * registration is open), pending → register parked on the code screen
   * WITHOUT re-sending (the reservation already sent one), active → login.
   *
   * What tells a return apart from an edit is the REQUEST, not any memory of the
   * address: a lookup asked because the field changed may park the flow on the
   * code step, a lookup asked because the flow came back to the field may not —
   * that would take the step away the person just chose (HIL-651). Either way
   * the reply lands in the detection signal, so the screen is drawn from it.
   *
   * @param result The resolved lookup.
   * @param moveOnPending Whether a `pending` reply may move to the code step.
   */
  function applyDetection(
    result: IdentifierDetection,
    moveOnPending: boolean,
  ): void {
    const state = flow.get()
    if (state.step !== 'identifier') {
      return
    }
    if (result.status === 'pending') {
      if (moveOnPending) {
        moveFlow(
          { ...state, step: 'code', intent: 'register' },
          { resendAvailableAt: heldRegistrationResendAt() },
        )
      }

      return
    }
    if (result.status === 'proven') {
      // The same rule one line up, one step further along: a lookup asked
      // because the field changed carries the person to where their own
      // registration stands, and one asked because they walked BACK to the
      // field may not take that choice away again (HIL-825).
      if (moveOnPending) {
        moveFlow({ ...state, step: 'set_password', intent: 'register' })
      }

      return
    }
    if (result.status === 'none' && result.registerable.length > 0) {
      moveFlow({ ...state, intent: 'register' })

      return
    }
    if (state.intent !== 'login') {
      moveFlow({ ...state, intent: 'login' })
    }
  }

  interface MoveFlowOptions {
    readonly notice?: string | null
    readonly resendAvailableAt?: number | null | 'keep'
  }

  /**
   * Normalize a banner notice string to non-empty text or `null`.
   *
   * @param message The candidate notice text.
   * @returns The non-empty notice text, or `null` when absent or blank.
   */
  function normalizeNotice(message: string | null | undefined): string | null {
    if (typeof message !== 'string') {
      return null
    }

    return message.trim() === '' ? null : message
  }

  /**
   * Extract the local resend cooldown carried by a pending session step, or
   * `null` for steps other than `code` or when the step carries none.
   *
   * @param pendingStep The reported session step.
   * @returns The local epoch-ms cooldown moment, or `null`.
   */
  function pendingResendAt(pendingStep: PendingAuthStep): number | null {
    return pendingStep.step === 'code' ? (pendingStep.resendAt ?? null) : null
  }

  /**
   * Update only the resend cooldown on the current screen, leaving `flow` and
   * `notice` untouched so their subscribers do not fire.
   *
   * @param value The new local epoch-ms cooldown moment, or `null`.
   */
  function setResendAvailableAt(value: number | null): void {
    const current = screen.get()
    if (Object.is(current.resendAvailableAt, value)) {
      return
    }
    screen.set({ ...current, resendAvailableAt: value })
  }

  /**
   * Read the resend cooldown from `options.pendingAuthStep` only when the
   * session stands on `register` + `code` for this window's normalized
   * identifier.
   */
  function heldRegistrationResendAt(): number | null {
    const current = options.pendingAuthStep?.get() ?? null
    if (
      current === null ||
      current.intent !== 'register' ||
      current.step !== 'code' ||
      current.identifier === null ||
      !namesThisWindow(current.identifier)
    ) {
      return null
    }

    return current.resendAt ?? null
  }

  /**
   * Whether moving from `leaving` to `next` stays on the same screen and
   * therefore keeps an active notice unless overridden. Switching `intent` on
   * the identifier step is same-field detection, not a screen change.
   *
   * @param leaving The flow state being left.
   * @param next The flow state being entered.
   * @returns Whether both states belong to the same screen.
   */
  function isSameScreen(leaving: AuthFlowState, next: AuthFlowState): boolean {
    return (
      next.step === leaving.step &&
      (next.step === 'identifier' || next.intent === leaving.intent)
    )
  }

  /**
   * Whether moving from `leaving` to `next` stays on the same code challenge
   * and therefore keeps an active resend cooldown (`code -> code` of the same
   * intent, or `code -> code_expired` of the same intent).
   *
   * @param leaving The flow state being left.
   * @param next The flow state being entered.
   * @returns Whether the resend cooldown survives this move.
   */
  function keepsResendCooldown(
    leaving: AuthFlowState,
    next: AuthFlowState,
  ): boolean {
    return (
      next.intent === leaving.intent &&
      (next.step === leaving.step ||
        (leaving.step === 'code' && next.step === 'code_expired'))
    )
  }

  /**
   * Move the screen, settling `notice`, `resendAvailableAt`, and consent read
   * in the same turn.
   *
   * @param next The next flow state.
   * @param move Optional explicit overrides for `notice` and `resendAvailableAt`.
   */
  function moveFlow(next: AuthFlowState, move?: MoveFlowOptions): void {
    const current = screen.get()
    const leaving = current.flow
    const previous = leaving.step
    if (
      continueController !== null &&
      (next.step !== 'done' ||
        next.intent !== leaving.intent ||
        next.methodKey !== leaving.methodKey ||
        next.identifierKind !== leaving.identifierKind ||
        next.channelKey !== leaving.channelKey)
    ) {
      const controller = continueController
      continueController = null
      dispatchSeq += 1
      controller.abort()
      pending.set(false)
    }
    if (previous === 'consent' && next.step !== 'consent') {
      if (leaving.methodKey?.startsWith(OAUTH_METHOD_PREFIX)) {
        dropOAuthAccount()
      }
      consentSeq += 1
      consent.set({ status: 'loading', terms: null })
      consentFormForVisit = null
    }
    const nextNotice =
      move !== undefined && move.notice !== undefined
        ? move.notice
        : isSameScreen(leaving, next)
          ? current.notice
          : null
    const nextResend =
      move !== undefined && move.resendAvailableAt !== undefined
        ? move.resendAvailableAt === 'keep'
          ? current.resendAvailableAt
          : move.resendAvailableAt
        : keepsResendCooldown(leaving, next)
          ? current.resendAvailableAt
          : null
    screen.set({
      flow: next,
      notice: nextNotice,
      resendAvailableAt: nextResend,
    })
    if (next.step === 'consent' && previous !== 'consent') {
      void loadConsentTerms(false)
    }
  }

  /** Read again on entry or reconnect; generations keep late replies out of a newer screen. */
  async function loadConsentTerms(preserveForm: boolean): Promise<void> {
    if (flow.get().step !== 'consent') return
    const sequence = ++consentSeq
    const previousForm = preserveForm ? consentFormForVisit : null
    consent.set({ status: 'loading', terms: null })
    try {
      const loaded = await options.onConsentTerms()
      if (sequence !== consentSeq || flow.get().step !== 'consent') return
      const terms =
        previousForm === null ? loaded : { ...loaded, form: previousForm }
      consentFormForVisit = terms.form
      const acceptedRevisions = hilosLegalConsentAcceptance(terms)
      const previous = form.get().acceptedRevisions
      const same =
        previous !== null &&
        Object.keys(previous).length ===
          Object.keys(acceptedRevisions).length &&
        Object.entries(acceptedRevisions).every(
          ([document, revision]) => previous[document] === revision,
        )
      form.set({
        ...form.get(),
        acceptedRevisions,
        consentAccepted: same && form.get().consentAccepted,
      })
      consent.set({ status: 'ready', terms })
      if (terms.documents.length === 0) {
        error.set({
          code: 'terms_unpublished',
          message: terms.unpublishedMessage,
        })
      } else if (previous !== null && !same) {
        error.set({
          code: 'consent_revised',
          message: terms.revisedMessage,
        })
      } else if (
        error.get()?.code === 'consent_load_failed' ||
        error.get()?.code === 'terms_unpublished'
      ) {
        error.set(null)
      }
    } catch (failure) {
      if (sequence !== consentSeq || flow.get().step !== 'consent') return
      consent.set({ status: 'failed', terms: null })
      error.set({
        code: 'consent_load_failed',
        message:
          failure instanceof ActionError && failure.outcome === 'fail'
            ? failure.message
            : LEGAL_CONSENT_LOAD_FAILED_MESSAGE,
      })
    }
  }

  /**
   * Merge the server's partial state onto the flow and, when it names the
   * identifier step, ask the lookup again (HIL-1027).
   *
   * The server putting the form back on the address field is news about the
   * address itself, so the lookup is asked immediately, without debounce and
   * without holding the previous verdict, and its reply never moves the step —
   * exactly what {@link endMethod} and {@link backToIdentifier} do (HIL-651).
   * The condition is `next.step === 'identifier'` rather than "the step moved":
   * a converge onto an already standing identifier (e.g. an aborted registration
   * in another tab) must take down the stale 'code is on its way' answer.
   *
   * @param next The partial flow state to merge.
   * @param externalNotice Explicit notice override from {@link AuthFlow.applyExternal};
   *   omitted for internal server outcomes.
   */
  function mergeNext(
    next: Partial<AuthFlowState>,
    externalNotice?: string | null,
  ): void {
    const from = flow.get().step
    const move: MoveFlowOptions | undefined =
      externalNotice === undefined ? undefined : { notice: externalNotice }
    moveFlow({ ...flow.get(), ...next }, move)
    if (next.step !== undefined) {
      arriveAt(next.step, from)
    }
    if (next.step === 'identifier') {
      refreshDetect()
    }
    if (next.step === 'consent' && from === 'consent') {
      void loadConsentTerms(false)
    }
  }

  /**
   * Keep what a second-factor screen was answered, beside the policy frame that
   * stood at that moment.
   *
   * @param data The step data with its absolute server moment, or `null` to drop it.
   */
  function holdSecondFactor(data: SecondFactorStepData | null): void {
    heldSecondFactor.set(
      data === null
        ? null
        : { data, policy: options.secondFactorPolicy?.get() ?? null },
    )
  }

  /**
   * Settle what the second factor's screens keep as the flow arrives on a step
   * (HIL-494).
   *
   * Leaving them drops their data: a secret or a backup code must not outlive
   * the screen it was shown on. Entering one from another step empties the code
   * field and the two checkboxes of the codes: a code typed for another
   * challenge — the phone code that proved the person a moment ago — would make
   * the new screen submittable before anything was typed, the reason
   * {@link AuthFlow.startRecovery} clears it too.
   *
   * @param step The step the flow arrives on.
   * @param from The step it leaves.
   */
  function arriveAt(step: AuthStep, from: AuthStep): void {
    if (!isSecondFactorStep(step)) {
      holdSecondFactor(null)

      return
    }
    if (step !== from) {
      form.set({
        ...form.get(),
        code: '',
        usingBackupCode: false,
        backupCodesSaved: false,
      })
    }
  }

  /**
   * Put the flow on the step a session reports, with the identifier and the
   * step's own data it names — the one body behind {@link AuthFlow.resume} and
   * the move {@link AuthFlow.followReportedStep} makes.
   *
   * @param pending The reported step.
   */
  function restore(pending: PendingAuthStep): void {
    const previous = flow.get()
    moveFlow(
      {
        ...previous,
        step: pending.step,
        intent: pending.intent,
        methodKey: null,
        // A second-factor step names nobody (HIL-494): the field keeps what it
        // holds, and so does the classification of it.
        identifierKind: pending.kind ?? previous.identifierKind,
        channelKey: pending.channel,
      },
      {
        notice: null,
        resendAvailableAt: pendingResendAt(pending),
      },
    )
    if (pending.identifier !== null) {
      form.set({ ...form.get(), identifier: pending.identifier })
    }
    if (pending.intent === 'register' && pending.acceptedRevisions !== null) {
      form.set({
        ...form.get(),
        acceptedRevisions: pending.acceptedRevisions,
        consentAccepted: true,
      })
    }
    arriveAt(pending.step, previous.step)
    if (isSecondFactorStep(pending.step)) {
      holdSecondFactor(pending.secondFactor)
    }
    expiresAt.set(pending.expiresAt)
    // A code that died while the tab was closed flips at once (HIL-828), which
    // is the whole of what a past moment means here. A step carrying NO moment
    // arms nothing and leaves no countdown behind it (HIL-833): the identifier
    // step a lost race sends a session back to stands on no code, and a timer
    // left running there would expire a screen that is not counting.
    armExpiry(pending.expiresAt)
    // The lost race and a let-go second factor are the handshake steps naming
    // the identifier field (lostRegistrationStepFor(), secondFactorGoneStep());
    // unlike an ordinary resume (code, set_password, recovery) which never
    // touches the wire, it asks detection immediately so the screen is not left
    // without password and button (HIL-1027).
    if (pending.step === 'identifier') {
      refreshDetect()
    }
    // The address is the session's now, until the person does anything here
    // (HIL-2563). followReportedStep() takes that back where the field was
    // already the person's.
    if (pending.identifier !== null) {
      identifierFromSession = true
    }
  }

  /**
   * Whether an address names the one this window stands on — typed in the
   * field or as the lookup normalized it, whatever the case and the spaces
   * around it (HIL-2563). The same comparison the surfaces make of a converge.
   * The lookup counts only by its reply about the field as it stands: the reply
   * about the address before stays on show while the new one is asked
   * (HIL-646), and it names an address the person has just typed away from.
   *
   * @param identifier The address a step names.
   * @returns Whether it is the one in this window.
   */
  function namesThisWindow(identifier: string): boolean {
    const named = identifier.trim().toLowerCase()
    const result = detection.get().result
    const normalized =
      result !== null && isCurrentReply(result.identifier)
        ? result.normalized.toLowerCase()
        : null

    return (
      named === form.get().identifier.trim().toLowerCase() ||
      named === normalized
    )
  }

  /**
   * The person did something in this window: whatever is in the field is
   * theirs from now on, and a step this window called off is no longer the
   * last word about it (HIL-2563). Called by every change of a value and by
   * every press that reaches the machine — never by what the server says.
   */
  function personActed(): void {
    identifierFromSession = false
    leftSessionStep = null
  }

  /**
   * Take the flow back to the identifier field with everything typed preserved
   * — the form is NOT cleared (only an identifier edit clears it) — and ask the
   * lookup about the field again.
   */
  function returnToIdentifier(): void {
    error.set(null)
    expiresAt.set(null)
    disarmExpiry()
    holdSecondFactor(null)
    moveFlow(
      {
        ...flow.get(),
        step: 'identifier',
        intent:
          form.get().identifier.trim() === '' ? 'login' : flow.get().intent,
        methodKey: null,
        channelKey: null,
        sendProgress: null,
      },
      { notice: null, resendAvailableAt: null },
    )
    refreshDetect()
  }

  /**
   * Apply one outcome — the single place a dispatch's answer reaches the surface.
   *
   * A REFUSAL moves the flow too (HIL-672): the backend answers 'this did not
   * work AND here is where you should be' with `rejectTo()`, and dropping the
   * second half stranded the person on a screen whose only way out was editing
   * the identifier. The error is set BEFORE the merge so the sentence and the
   * screen it belongs to land in one paint. An answer that sends the person to
   * the identifier field asks detection again (mergeNext). The two moments stay
   * success-only: a refusal sent no code, so arming a countdown off it would
   * time a letter nobody received — while countdowns ALREADY running are left
   * alone, the refusal having canceled nothing.
   */
  function applyOutcome(outcome: AuthFlowSubmitOutcome): void {
    if (outcome.code === 'consent_revised') {
      form.set({ ...form.get(), consentAccepted: false })
    }
    if (!outcome.ok) {
      error.set(
        outcome.code === 'consent_required'
          ? null
          : {
              message: outcome.message ?? null,
              code: outcome.code ?? null,
            },
      )
    }
    // The data before the move, for the reason the error is: the screen and what
    // it draws land in one paint. An answer that leaves the second factor's
    // screens carries none, and the move below drops what was held.
    if (outcome.secondFactor !== undefined) {
      holdSecondFactor(copySecondFactor(outcome.secondFactor))
    }
    if (outcome.next !== undefined) {
      mergeNext(outcome.next)
    }
    if (!outcome.ok) {
      return
    }
    if (outcome.resendAt !== undefined) {
      setResendAvailableAt(toLocal(outcome.resendAt))
    }
    if (outcome.expiresAt !== undefined) {
      const moment = toLocal(outcome.expiresAt)
      expiresAt.set(moment)
      armExpiry(moment)
    }
  }

  /**
   * Judge a ceremony outcome that landed AFTER the user canceled it. Only a
   * LOGIN success inside the grace window is still applied: it merely raises a
   * session, which can be left. A REGISTER success is dropped unconditionally —
   * it would create the account the person refused — and a late FAILURE is
   * dropped under either intent, being an error about an abandoned operation.
   *
   * @param run The ceremony the outcome belongs to.
   * @param outcome What it resolved to.
   */
  function applyLateOutcome(
    run: CeremonyRun,
    outcome: AuthFlowSubmitOutcome,
  ): void {
    const canceled = run.canceled
    // Superseded rather than canceled (a reset, an identifier edit, a newer
    // ceremony): nothing is late here, the outcome is simply orphaned.
    if (canceled === null || ceremony !== run) {
      return
    }
    if (!outcome.ok || canceled.intent !== 'login') {
      return
    }
    if (Date.now() - canceled.at > cancelGraceMs) {
      return
    }
    applyOutcome(outcome)
  }

  /**
   * Run one guarded dispatch: clear the error, hold pending, apply the outcome.
   * A dispatch orphaned by a newer generation (an identifier edit, a reset, a
   * canceled ceremony) applies nothing and releases nothing; one orphaned by a
   * reset — its surface gone — still tells its refusal as a toast.
   *
   * The applied outcome is returned for the caller that has a move of its own to
   * make on top of it (consent parking a started ceremony); `undefined` says the
   * dispatch was orphaned, so that move must not happen either.
   * Its ownership check captures the accepted snapshot here, before any caller's
   * await, so even a flow replaced between acceptance and that await is stale.
   * A Continue controller detaches in the same turn as acceptance, before its
   * own transition, and cannot detach a newer dispatch's controller.
   */
  async function dispatch(
    run: () => Promise<AuthFlowSubmitOutcome>,
    controller?: AbortController,
  ): Promise<(AuthFlowSubmitOutcome & AuthFlowContinueCompletion) | undefined> {
    error.set(null)
    // Every dispatch is a new ask, and the line on screen is about the old one
    // (HIL-826). Cleared HERE rather than in each caller so a submit, a resend
    // and a channel pick cannot drift apart on it; the server's own `queued`
    // lands a tick later and says the same thing with authority.
    moveFlow({ ...flow.get(), sendProgress: null })
    pending.set(true)
    const seq = ++dispatchSeq
    const openedAt = opening
    // What ends this dispatch's driver early: a Continue's own wait, or the
    // ceremony it runs under. An outcome after either is no server's refusal.
    const stops = [controller?.signal, ceremony?.controller.signal]
    try {
      const outcome = await run()
      if (seq !== dispatchSeq) {
        if (
          openedAt !== opening &&
          !outcome.ok &&
          outcome.code !== 'consent_required' &&
          !stops.some((stop) => stop?.aborted === true)
        ) {
          hilosToasts.push(outcome.message ?? AUTH_FLOW_REFUSED_MESSAGE, {
            severity: 'error',
          })
        }

        return undefined
      }
      if (controller !== undefined && continueController === controller) {
        continueController = null
      }
      applyOutcome(outcome)
      const acceptedFlow = flow.get()

      return {
        ...outcome,
        isCurrent: () => seq === dispatchSeq && flow.get() === acceptedFlow,
      }
    } finally {
      if (controller !== undefined && continueController === controller) {
        continueController = null
      }
      if (seq === dispatchSeq) {
        pending.set(false)
      }
    }
  }

  /**
   * Send a phone code with the code screen ALREADY open (HIL-826, Design D7).
   *
   * The screen used to wait for the transport to report success before opening,
   * and that was compensation for having no progress line: "enter the code we
   * sent via Telegram" was a promise the transport had not made. With the line
   * the screen promises nothing - it says queued, then sending - so it opens the
   * moment the send is ordered, exactly as the email path always has. One line,
   * one screen, one behavior for every channel.
   *
   * What is paid for it: a person can see the code field and be taken back a
   * second later, which is what this rollback is. A channel that cannot be
   * reached returns to the step the send was ordered from - the identifier field
   * for a sign-in, the terms screen for a registration - and the surface dims
   * that channel, exactly as it did when the screen had not opened yet. A server
   * that NAMES where to go is obeyed instead: its answer is later than ours.
   *
   * @param from The step to return to when the send is refused.
   */
  async function sendPhoneCodeFrom(from: AuthStep): Promise<void> {
    // The SENDING state is what the wire is given, and the moved one is what the
    // person sees. They part on purpose: which action a submit becomes is keyed
    // by the step it was ordered from, and handing the wire a state that has
    // already hopped forward would turn a send into a confirm of an empty code.
    const sending = flow.get()
    moveFlow({ ...sending, step: 'code' })
    form.set({ ...form.get(), code: '' })
    const outcome = await dispatch(() =>
      options.onSubmit('submit', sending, form.get()),
    )
    if (outcome === undefined || outcome.ok || outcome.next !== undefined) {
      return
    }

    moveFlow({ ...flow.get(), step: from })
  }

  /** Whether the backend-armed cooldown still blocks sending a code. */
  function isResendBlocked(): boolean {
    const availableAt = resendAvailableAt.get()

    return availableAt !== null && Date.now() < availableAt
  }

  /** Drop any standing expiry timer — the code it was counting is gone. */
  function disarmExpiry(): void {
    if (expiryTimer !== null) {
      clearTimeout(expiryTimer)
      expiryTimer = null
    }
  }

  /**
   * (Re)arm the flip for a code's deadline, replacing whatever stood before.
   *
   * A moment already in the past is not a special case: `setTimeout` treats a
   * non-positive delay as "as soon as possible", which is exactly right for a
   * tab restored onto a code that died while it was closed.
   *
   * @param moment The LOCAL epoch-ms deadline, or `null` to arm nothing.
   */
  function armExpiry(moment: number | null): void {
    disarmExpiry()
    if (moment === null) {
      return
    }
    expiryTimer = setTimeout(expireCode, moment - Date.now())
  }

  /**
   * Turn the code screen into the expired one (HIL-828).
   *
   * The typed code goes with it — a code typed for a challenge that is over must
   * not reappear in the next one — and so does the inline error, which was about
   * that same dead challenge. The cooldown and the deadline are left alone: the
   * send gate belongs to the ADDRESS and keeps running across the flip, and the
   * deadline is what the screen is standing on. Nothing is dispatched; expiry is
   * not news the backend needs.
   */
  function expireCode(): void {
    expiryTimer = null
    if (flow.get().step !== 'code') {
      // A flow that moved on does not own this timer. It fires anyway on the
      // paths that leave the code step without clearing the moment (an accepted
      // code opens the password screen on the SAME deadline), and there it must
      // do nothing at all.
      return
    }
    form.set({ ...form.get(), code: '' })
    error.set(null)
    moveFlow({ ...flow.get(), step: 'code_expired' })
  }

  /**
   * End a running ceremony and return to the identifier field — the one body
   * behind {@link AuthFlow.cancelMethod} and {@link AuthFlow.failMethod}, which
   * differ only in what the field shows afterwards.
   *
   * @param refusal The refusal to leave on the field, or `null` for a quiet return.
   */
  function endMethod(refusal: AuthFlowError | null): void {
    const state = flow.get()
    // A cancel reaches every screen that WAITS on a ceremony, not just the
    // external park: a registration sends from the terms screen (HIL-417), and
    // a send nobody can take back would leave the rule "a canceled REGISTER
    // applies no late success" (HIL-418) without a single path to reach it. An
    // `external` step with no ceremony left (a reload, a converge landing)
    // still returns to the field, exactly as it did when the step alone
    // decided; a ceremony merely ORPHANED elsewhere (an identifier edit) stays
    // orphaned rather than becoming a cancel whose late success would apply.
    const sending = state.step === 'consent' && ceremony !== null
    if (state.step !== 'external' && !sending) {
      return
    }
    // Abort FIRST: cancelling has to end the ceremony itself, so the device
    // dialog closes and a late finger cannot sign anything. Orphaning the
    // outcome alone (what this used to do) left the OS prompt up.
    if (ceremony !== null) {
      ceremony.controller.abort()
      ceremony.canceled = { at: Date.now(), intent: state.intent }
    }
    // The abandoned ceremony may never settle (a closed OAuth popup), so the
    // cancel itself releases pending and orphans the ceremony's outcome —
    // otherwise every control would stay dead behind the pending guard.
    dispatchSeq += 1
    pending.set(false)
    moveFlow({
      ...state,
      step: 'identifier',
      intent: form.get().identifier.trim() === '' ? 'login' : state.intent,
      methodKey: null,
      sendProgress: null,
    })
    // Whatever the parked step showed goes, and the refusal, if any, is set on
    // the step it belongs to; the lookup below never touches it.
    error.set(refusal)
    refreshDetect()
  }

  /** Register either passkey account road as a ceremony that Back can abort. */
  async function submitPasskeyAccount(): Promise<void> {
    const run: CeremonyRun = {
      key: PASSKEY_METHOD_KEY,
      controller: new AbortController(),
      canceled: null,
    }
    ceremony = run
    try {
      await dispatch(() =>
        options.onSubmit(
          'finish_with_passkey',
          flow.get(),
          form.get(),
          run.controller.signal,
        ),
      )
    } finally {
      if (ceremony === run) {
        ceremony = null
      }
    }
  }

  return {
    flow,
    form,
    consent,
    refreshConsentTerms(): void {
      void loadConsentTerms(true)
    },
    detection,
    methods,
    pending,
    notice,
    error,
    submittable,
    canFinishWithoutPassword,
    canFinishWithPasskey,
    canCreateWithPasskey,
    icons,
    channels,
    primaryAction,
    screenKey,
    resendAvailableAt,
    expiresAt,
    secondFactor,
    resume(pending: PendingAuthStep | null): void {
      if (pending === null) {
        return
      }
      restore(pending)
    },
    followCodeDelivery(): void {
      if (
        flow.get().step !== 'identifier' ||
        pending.get() ||
        detectAskedUnder === null ||
        options.codeDelivery === undefined
      ) {
        return
      }
      const identifier = form.get().identifier
      const kind = classifyIdentifier(identifier)
      if (
        kind === 'unknown' ||
        !isIdentifierComplete(identifier, kind) ||
        options.codeDelivery.get()[kind] === detectAskedUnder[kind]
      ) {
        return
      }
      cancelDetect()
      const seq = detectSeq
      detectionSource.set(pendingDetection(detectionSource.get().result))
      void runDetect(seq, identifier, kind, false)
    },
    followReportedStep(reported: PendingAuthStep | null): void {
      if (pending.get()) {
        return
      }
      if (reported === null) {
        // The session stands on nothing: whatever this window called off is
        // over on the server as well, and the next report is news again.
        leftSessionStep = null

        return
      }
      // Only the step this window called off itself, under the same flow and
      // address, is held off (HIL-2563); a report of any other ends the hold.
      const left = leftSessionStep
      const calledOff =
        left !== null &&
        reported.identifier !== null &&
        left.step === reported.step &&
        left.intent === reported.intent &&
        namesThisWindow(reported.identifier)
      if (!calledOff) {
        leftSessionStep = null
      }
      const state = flow.get()
      if (
        reported.step === 'second_factor' ||
        reported.step === 'second_factor_setup'
      ) {
        // The removal screen is a detour off the code step, taken locally; a
        // report of the code step finds the person still there.
        const standing =
          state.step === reported.step ||
          (reported.step === 'second_factor' &&
            state.step === 'second_factor_reset')
        if (!standing) {
          error.set(null)
          restore(reported)

          return
        }
        const data = reported.secondFactor
        if (data !== null) {
          holdSecondFactor({
            ...secondFactor.get(),
            trustDeviceDays: data.trustDeviceDays,
            resetEffectiveAt: data.resetEffectiveAt,
          })
        }
        expiresAt.set(reported.expiresAt)

        return
      }
      // A wait let go names the field and nobody on it; only a surface standing
      // on the wait has anything to leave.
      if (
        reported.step === 'identifier' &&
        reported.identifier === null &&
        SECOND_FACTOR_WAIT_STEPS.includes(state.step)
      ) {
        returnToIdentifier()
      }
      // A registration or a recovery under way (HIL-2563): a window with nothing
      // to lose shows the step a reload would show.
      if (
        (reported.step !== 'code' && reported.step !== 'set_password') ||
        reported.identifier === null
      ) {
        return
      }
      if (calledOff) {
        // The report of the step this window has just called off, still on its
        // way when the person left it.
        return
      }
      const typed = form.get().identifier.trim()
      const blank =
        state.step === 'identifier' && (typed === '' || identifierFromSession)
      const same =
        namesThisWindow(reported.identifier) &&
        SESSION_STEP_FOLLOWERS.includes(state.step) &&
        ceremony === null &&
        state.methodKey !== MAGIC_LINK_METHOD_KEY
      if (!blank && !same) {
        return
      }
      if (
        same &&
        state.step === reported.step &&
        state.intent === reported.intent
      ) {
        // Already there: only the moments are brought up to date, and the code
        // being typed stays.
        if (reported.step === 'code') {
          setResendAvailableAt(pendingResendAt(reported))
        }
        expiresAt.set(reported.expiresAt)
        armExpiry(reported.expiresAt)

        return
      }
      if (
        state.step === 'code_expired' &&
        reported.step === 'code' &&
        (reported.expiresAt === null || reported.expiresAt <= Date.now())
      ) {
        // The code ran out here first; a report still naming it would flash the
        // code screen until the server's sweep catches up.
        return
      }
      error.set(null)
      if (reported.step === 'code') {
        // A code typed for another challenge must not come back on this one —
        // a sign-in code moving on to the recovery code of the same address
        // included.
        form.set({ ...form.get(), code: '' })
      }
      const nothingOfTheirs = typed === '' || identifierFromSession
      restore(reported)
      // An address the person typed stays theirs after the window has followed
      // a report of it (HIL-2563).
      identifierFromSession = nothingOfTheirs
    },
    setField<F extends AuthFlowField>(field: F, value: AuthFlowForm[F]): void {
      if (field === 'identifier') {
        const identifier = value as string
        if (identifier === form.get().identifier) {
          // A same-value re-emit is not an edit — nothing resets — but it does
          // retry a lookup that failed (idle after a rejection): without this
          // the surface would stay dead until the text actually changed.
          if (detection.get().status === 'idle') {
            scheduleDetect(identifier, classifyIdentifier(identifier), true)
          }

          return
        }
        personActed()
        // Editing the identifier itself restarts the flow, clears the rest of
        // the form (input-preservation rule: ONLY an identifier change clears —
        // stepping forward never does), and orphans any in-flight dispatch (its
        // outcome belongs to the abandoned identifier); then (re)schedule the
        // lookup.
        const kind = classifyIdentifier(identifier)
        dispatchSeq += 1
        pending.set(false)
        moveFlow(
          { ...INITIAL_FLOW, identifierKind: kind },
          { notice: null, resendAvailableAt: null },
        )
        form.set({ ...EMPTY_FORM, identifier })
        error.set(null)
        expiresAt.set(null)
        disarmExpiry()
        holdSecondFactor(null)
        scheduleDetect(identifier, kind, true)

        return
      }
      if (value !== form.get()[field]) {
        personActed()
      }
      form.set({ ...form.get(), [field]: value })
    },
    async submit(): Promise<AuthFlowContinueCompletion | void> {
      personActed()
      if (
        pending.get() ||
        (flow.get().step === 'consent' && !submittable.get())
      ) {
        return
      }
      const state = flow.get()
      if (state.step === 'identifier' && state.intent === 'register') {
        // Registration does NOT create an account from the identifier step —
        // it moves locally to the terms screen; the real dispatch is consent's.
        error.set(null)
        moveFlow({ ...state, step: 'consent' })

        return
      }
      if (state.step === 'second_factor_reset_requested') {
        // Asking the removal let the held sign-in go (HIL-494), so Continue has
        // nothing left to send: the person goes back to the field, to sign in
        // another way or to wait out the date the screen named.
        returnToIdentifier()

        return
      }
      const methodKey = state.methodKey
      if (
        state.step === 'consent' &&
        state.intent === 'register' &&
        methodKey === PASSKEY_METHOD_KEY
      ) {
        await submitPasskeyAccount()

        return
      }
      if (
        state.step === 'consent' &&
        state.intent === 'register' &&
        methodKey?.startsWith(OAUTH_METHOD_PREFIX)
      ) {
        await dispatch(() => options.onSubmit('submit', flow.get(), form.get()))

        return
      }
      if (state.step === 'consent' && methodKey !== null) {
        // A method chosen BEFORE the terms starts here, not where it was picked
        // (HIL-417): accepting the terms is what sends the magic link. Parking in
        // `external` is the same move `chooseMethod` makes for a login, so the
        // check_inbox screen is derived the one way; a refusal that names
        // nowhere else leaves the person on the terms screen with the reason,
        // nothing having been sent.
        //
        // It is a ceremony like the one a login starts, so it is registered as
        // one (HIL-418): a reset has to END what it started, not merely orphan
        // the outcome, and a register outcome landing after that is dropped by
        // dispatch's generation guard — the same verdict {@link applyLateOutcome}
        // reaches for a register.
        const run: CeremonyRun = {
          key: methodKey,
          controller: new AbortController(),
          canceled: null,
        }
        ceremony = run
        try {
          const outcome = await dispatch(() =>
            options.onMethodAction(
              methodKey,
              form.get(),
              run.controller.signal,
            ),
          )
          if (outcome !== undefined && outcome.ok) {
            // A foreign challenge's code must not make this screen submittable
            // the moment it appears, which is what `startRecovery` clears it for.
            form.set({ ...form.get(), code: '' })
            moveFlow(
              {
                ...flow.get(),
                step: stepAfterMethodSend(methodKey),
              },
              {
                resendAvailableAt:
                  outcome.resendAt !== undefined ? 'keep' : null,
              },
            )
          }
        } finally {
          if (ceremony === run) {
            ceremony = null
          }
        }

        return
      }
      if (state.step === 'consent' && state.identifierKind === 'phone') {
        // A registration by phone sends from the terms screen, so the code
        // screen opens from HERE the same way it does for a sign-in - and a
        // refusal comes back to the terms, not to the field (HIL-826).
        await sendPhoneCodeFrom('consent')

        return
      }
      if (state.step === 'done') {
        const controller = new AbortController()
        continueController = controller
        const outcome = await dispatch(
          () =>
            options.onSubmit(
              'submit',
              flow.get(),
              form.get(),
              controller.signal,
            ),
          controller,
        )
        if (outcome?.ok) {
          return { isCurrent: outcome.isCurrent }
        }

        return
      }
      const outcome = await dispatch(() =>
        options.onSubmit('submit', flow.get(), form.get()),
      )
      if (state.step === 'consent' && outcome !== undefined && outcome.ok) {
        form.set({ ...form.get(), code: '' })
      }
    },
    async finishWithoutPassword(): Promise<void> {
      personActed()
      if (pending.get() || !canFinishWithoutPassword.get()) {
        return
      }
      await dispatch(() =>
        options.onSubmit('finish_without_password', flow.get(), form.get()),
      )
    },
    async finishWithPasskey(): Promise<void> {
      personActed()
      if (pending.get() || !canFinishWithPasskey.get()) {
        return
      }
      await submitPasskeyAccount()
    },
    createWithPasskey(): void {
      personActed()
      if (!canCreateWithPasskey.get()) {
        return
      }
      error.set(null)
      moveFlow({
        ...flow.get(),
        step: 'consent',
        intent: 'register',
        methodKey: PASSKEY_METHOD_KEY,
      })
    },
    awaitProviderConsent(): void {
      const state = flow.get()
      if (
        state.step !== 'external' ||
        !state.methodKey?.startsWith(OAUTH_METHOD_PREFIX)
      ) {
        return
      }
      ceremony?.controller.abort()
      ceremony = null
      dispatchSeq += 1
      pending.set(false)
      error.set(null)
      form.set({
        ...form.get(),
        identifier: '',
        consentAccepted: false,
        acceptedRevisions: null,
      })
      moveFlow({
        step: 'consent',
        intent: 'register',
        methodKey: state.methodKey,
        identifierKind: 'unknown',
        channelKey: null,
        sendProgress: null,
      })
    },
    async resend(): Promise<void> {
      personActed()
      if (pending.get() || isResendBlocked()) {
        return
      }
      const outcome = await dispatch(() =>
        options.onSubmit('resend', flow.get(), form.get()),
      )
      if (outcome !== undefined && outcome.ok) {
        form.set({ ...form.get(), code: '' })
      }
    },
    async renewCode(): Promise<void> {
      personActed()
      if (pending.get() || isResendBlocked()) {
        return
      }
      // The action name stays `resend` and no new wire string appears: the STEP
      // is what selects the branch, and from `code_expired` that branch is the
      // flow's FIRST send rather than a re-send into a hold that is gone.
      const outcome = await dispatch(() =>
        options.onSubmit('resend', flow.get(), form.get()),
      )
      if (outcome !== undefined && outcome.ok) {
        form.set({ ...form.get(), code: '' })
      }
      if (outcome === undefined || !outcome.ok || outcome.next !== undefined) {
        // Orphaned, refused, or already told where to go. A refusal that names
        // nowhere - the send cap - deliberately leaves the person here, with the
        // sentence and the button under the gate.
        return
      }
      if (flow.get().step !== 'code_expired') {
        return
      }
      // A send that named no step is not silence: a magic link and a recovery
      // both answer `sent()` with a life and a gate and nothing else, because
      // where their letter lands has always been the CORE's to decide (HIL-606)
      // - the method picks the screen on a first send, and this is that same
      // send again. A registration and a phone code name the step themselves and
      // were obeyed above.
      moveFlow(
        { ...flow.get(), step: 'code' },
        { resendAvailableAt: outcome.resendAt !== undefined ? 'keep' : null },
      )
    },
    async chooseMethod(key: string): Promise<void> {
      personActed()
      if (pending.get()) {
        return
      }
      const descriptor = methods.get().find((method) => method.key === key)
      if (descriptor === undefined || descriptor.kind !== 'icon') {
        return
      }
      error.set(null)
      const chosenFrom = flow.get()
      if (chosenFrom.intent === 'register') {
        // Registration dispatches NOTHING before the terms screen submits — the
        // method choice is stored and the flow hops to consent locally, exactly
        // as a channel choice does (HIL-417); consent's submit is the send. An
        // account cannot be made by a click that never showed the terms.
        moveFlow({ ...chosenFrom, step: 'consent', methodKey: key })

        return
      }
      // Park in `external` while the ceremony runs; on a failure that names
      // nowhere else fall back to the identifier field so the user can retry
      // another way. A superseded ceremony's late outcome is ignored (the
      // generation and park guards); a CANCELED one's is judged by intent
      // ({@link applyLateOutcome}).
      moveFlow({ ...chosenFrom, step: 'external', methodKey: key })
      pending.set(true)
      const seq = ++dispatchSeq
      const run: CeremonyRun = {
        key,
        controller: new AbortController(),
        canceled: null,
      }
      ceremony = run
      try {
        const outcome = await options.onMethodAction(
          key,
          form.get(),
          run.controller.signal,
        )
        if (seq !== dispatchSeq) {
          applyLateOutcome(run, outcome)

          return
        }
        const state = flow.get()
        if (state.step !== 'external' || state.methodKey !== key) {
          return
        }
        // One outcome application for ceremonies and submits alike — a
        // hand-rolled copy here already diverged once (it dropped the
        // resendAt a magic-link send replies with).
        applyOutcome(outcome)
        if (!outcome.ok) {
          // The fall-back is exactly that (HIL-672): a refusal that NAMED a step
          // has already been applied above and wins, and only one that named
          // nothing (`refuse()`, e.g. send_cap_reached) leaves the person here
          // with nowhere to be but the field. The state is re-read rather than
          // taken from the snapshot above, which predates the merge and would
          // roll the intent back along with the step.
          if (outcome.next === undefined) {
            moveFlow({ ...flow.get(), step: 'identifier', methodKey: null })
          }

          return
        }
        // The park in `external` held the flight, where a cancel can still end
        // the ceremony; the send having landed, the method says where the person
        // goes next. The code field is cleared first, for the same reason
        // `startRecovery` clears it: a code left over from another challenge
        // would make the screen submittable before anything was typed.
        form.set({ ...form.get(), code: '' })
        // A ceremony that proved the person can still be held on the second
        // factor (HIL-494), and then the server NAMED the step, already merged
        // above; its word is later than the method's.
        if (outcome.next === undefined) {
          moveFlow(
            { ...flow.get(), step: stepAfterMethodSend(key) },
            {
              resendAvailableAt: outcome.resendAt !== undefined ? 'keep' : null,
            },
          )
        }
      } finally {
        if (ceremony === run) {
          ceremony = null
        }
        if (seq === dispatchSeq) {
          pending.set(false)
        }
      }
    },
    async chooseChannel(key: string): Promise<void> {
      personActed()
      if (pending.get() || isResendBlocked()) {
        return
      }
      const channel = channels
        .get()
        .find((descriptor) => descriptor.key === key)
      if (channel === undefined) {
        return
      }
      const state = flow.get()
      if (state.step === 'identifier' && state.intent === 'register') {
        // Registration dispatches NOTHING before the terms screen submits —
        // the channel choice is stored and the flow hops to consent locally;
        // consent's submit is the send (channelKey rides in the state).
        error.set(null)
        moveFlow({ ...state, channelKey: key, step: 'consent' })

        return
      }
      // Choosing the channel IS sending the code: the key goes into the state
      // first (the code screen names it), then the send dispatches and the
      // backend replies with the resend gate. The screen itself opens now rather
      // than on the transport's word (HIL-826) - see sendPhoneCodeFrom().
      moveFlow({ ...state, channelKey: key })
      await sendPhoneCodeFrom(state.step)
    },
    startRecovery(): void {
      personActed()
      error.set(null)
      expiresAt.set(null)
      disarmExpiry()
      // The recovery challenge starts clean: a code or new password lingering
      // from another challenge must not pre-fill it as already-submittable
      // (input preservation protects the identifier and password, not a
      // foreign challenge's fields).
      form.set({ ...form.get(), code: '', newPassword: '' })
      moveFlow(
        {
          ...flow.get(),
          intent: 'recovery',
          step: 'code',
          methodKey: null,
          channelKey: null,
          sendProgress: null,
        },
        { notice: null, resendAvailableAt: null },
      )
    },
    backToIdentifier(): void {
      const leaving = flow.get()
      personActed()
      if (ceremony !== null) {
        // Calling a registration off while its passkey ending runs (HIL-1104) has
        // to END the ceremony, as a cancel and a reset do: an open device prompt a
        // late finger satisfies would create the account just refused.
        ceremony.controller.abort()
        ceremony.canceled = { at: Date.now(), intent: leaving.intent }
        ceremony = null
      }
      // Any dispatch still in flight is orphaned, as an identifier edit does: its
      // late "code sent" would put the screen back on the code just left (HIL-1319).
      dispatchSeq += 1
      pending.set(false)
      // Calling off a registration or a recovery is told to the server and not
      // waited for, so a report of the step left may still be on its way
      // (HIL-2563).
      if (
        (leaving.step === 'code' ||
          leaving.step === 'code_expired' ||
          leaving.step === 'set_password') &&
        leaving.intent !== 'login'
      ) {
        leftSessionStep = {
          step: leaving.step === 'set_password' ? 'set_password' : 'code',
          intent: leaving.intent,
        }
      }
      returnToIdentifier()
      if (SECOND_FACTOR_WAIT_STEPS.includes(leaving.step)) {
        // Told, not waited for: the person is on the field already, and the
        // answer carries nothing this surface does not know (HIL-494).
        void options.onSubmit('second_factor_cancel', leaving, form.get())
      }
    },
    startSecondFactorReset(): void {
      personActed()
      const state = flow.get()
      if (state.step !== 'second_factor') {
        return
      }
      error.set(null)
      moveFlow({ ...state, step: 'second_factor_reset' })
    },
    backToSecondFactor(): void {
      personActed()
      const state = flow.get()
      if (state.step !== 'second_factor_reset') {
        return
      }
      error.set(null)
      moveFlow({ ...state, step: 'second_factor' })
    },
    async loadSecondFactorSetup(): Promise<void> {
      if (pending.get() || flow.get().step !== 'second_factor_setup') {
        return
      }
      await dispatch(() =>
        options.onSubmit('second_factor_setup_start', flow.get(), form.get()),
      )
    },
    resumeHeldRegistration(): void {
      personActed()
      moveFlow(
        { ...flow.get(), step: 'code', intent: 'register' },
        { resendAvailableAt: heldRegistrationResendAt() },
      )
    },
    resumeProvenRegistration(): void {
      personActed()
      moveFlow({ ...flow.get(), step: 'set_password', intent: 'register' })
    },
    reportSendProgress(progress: CodeSendProgress | null): void {
      if (progress !== null && progress.purpose !== null) {
        return
      }
      moveFlow({ ...flow.get(), sendProgress: progress })
    },
    cancelMethod(): void {
      personActed()
      endMethod(null)
    },
    failMethod(message: string): void {
      endMethod({ message, code: null })
    },
    applyExternal(next: Partial<AuthFlowState>, message?: string | null): void {
      // The converge entry: an external transition lands with the same merge as
      // a backend `next` — clears the shown error, never touches the form, and
      // any step must survive being rebuilt under the user's hands. Just like a
      // server answer, the identifier step asks detection again (HIL-1027).
      error.set(null)
      mergeNext(next, normalizeNotice(message))
    },
    reset(): void {
      cancelDetect()
      detectAskedUnder = null
      // A (re)mount forgets everything, so a ceremony still running under the old
      // surface is ENDED, not merely orphaned: leaving the controller alone would
      // keep the device dialog up, and leaving `ceremony` set would let a canceled
      // ceremony's late success land on the flow this call just emptied.
      ceremony?.controller.abort()
      ceremony = null
      dispatchSeq += 1
      opening += 1
      moveFlow(INITIAL_FLOW, { notice: null, resendAvailableAt: null })
      form.set(EMPTY_FORM)
      detectionSource.set(IDLE_DETECTION)
      pending.set(false)
      error.set(null)
      expiresAt.set(null)
      disarmExpiry()
      holdSecondFactor(null)
      identifierFromSession = false
      leftSessionStep = null
    },
  }
}
