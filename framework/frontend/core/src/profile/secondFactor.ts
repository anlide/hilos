// The profile's second-factor section (HIL-494): the reactive store the three
// HilosProfileSecurityPage views render, and the profile actions they dispatch.
// Framework-agnostic, so the views stay thin (multiframework-core.md).
//
// The section arrives whole, twice over: as the `secondFactor` data of the
// /profile/security subscription for the first render, and as
// `hilos_second_factor_state` to the person's group after every write to their
// factor, from whichever tab or browser made it. Whole rather than a diff, so a
// tab that missed one change never draws the next on top of a picture that is no
// longer true. The administrator's policy frame is the one thing that changes the
// section without a new copy of it, and it is read here as news newer than the
// copy (sessionSecondFactorPolicy) — turning the factor off for everyone among
// it (HIL-1303), which the section then only says.
//
// Every action but the first enrolment, the wait and the removal request starts
// with a code — from an app or a backup code — because a stolen live session must
// not strip or copy the factor. The server judges the code; the store carries it.
import { z } from 'zod'

import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../conflict/rowDelete.js'
import {
  hilosSignalRowEditSource,
  type HilosActionRun,
} from '../conflict/rowEditSession.js'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../connection/actionLifecycle.js'
import { type HilosConnection } from '../connection/HilosConnection.js'
import { type ProjectSignal } from '../protocol/parseSignal.js'
import {
  sessionSecondFactorPolicy,
  type SecondFactorPolicy,
} from '../session/sessionScope.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
} from '../state/signal.js'

/**
 * Server→client (WS_GROUP): one person's second-factor section, whole (PHP
 * `HilosSignalConstants::HILOS_SECOND_FACTOR_STATE`).
 */
export const SIGNAL_SECOND_FACTOR_STATE = 'hilos_second_factor_state'

/**
 * The data key the /profile/security subscription carries the section under
 * (PHP `AbstractHilosProfileSecurityPage::SECOND_FACTOR_SECTION`).
 */
export const PROFILE_SECOND_FACTOR_SECTION = 'secondFactor'

/** The step-up operation connecting an app belongs to (PHP `StepUpOperationKey::ADD_AUTHENTICATOR_APP`). */
export const ADD_AUTHENTICATOR_APP_OPERATION = 'add_authenticator_app'

// Client→server profile actions (PHP `HilosSignalConstants::PROFILE_SECOND_FACTOR_*`).
const ACTION_ENROLL_START = 'profile_second_factor_enroll_start'
const ACTION_ENROLL_CONFIRM = 'profile_second_factor_enroll_confirm'
const ACTION_REMOVE = 'profile_second_factor_remove'
const ACTION_CODES_SHOW = 'profile_second_factor_codes_show'
const ACTION_CODES_RENEW = 'profile_second_factor_codes_renew'
const ACTION_RESET_WAIT_SET = 'profile_second_factor_reset_wait_set'
const ACTION_RESET_REQUEST = 'profile_second_factor_reset_request'
const ACTION_RESET_CANCEL = 'profile_second_factor_reset_cancel'

/**
 * The section payload (PHP `SecondFactorStateSignalData`). Moments are SERVER
 * epoch ms here and in {@link HilosSecondFactorState}.
 */
export const secondFactorStateSchema = z.looseObject({
  enabled: z.boolean(),
  authenticators: z.array(
    z.looseObject({
      id: z.number(),
      label: z.string(),
      createdAt: z.number(),
      lastUsedAt: z.number().nullable(),
    }),
  ),
  backupCodesLeft: z.number(),
  backupCodesTotal: z.number(),
  required: z.boolean(),
  resetWait: z.looseObject({
    days: z.number(),
    pendingDays: z.number().nullable(),
    pendingFrom: z.number().nullable(),
    defaultDays: z.number(),
    minDays: z.number(),
    maxDays: z.number(),
  }),
  reset: z
    .looseObject({ requestedAt: z.number(), effectiveAt: z.number() })
    .nullable(),
})

/**
 * The section signal schema keyed for a connection's `projectSchemas`, so the
 * parse boundary validates the frame before {@link HilosSecondFactorStore}
 * reads it. {@link createHilosConnection} merges it in.
 */
export const SECOND_FACTOR_SIGNAL_SCHEMAS = {
  [SIGNAL_SECOND_FACTOR_STATE]: secondFactorStateSchema,
}

/** One connected authenticator app, as the section lists it. */
export interface HilosSecondFactorAuthenticator {
  /** The authenticator id the remove action names. */
  readonly id: number
  /** The name the person gave the app when connecting it. */
  readonly label: string
  /** The absolute server moment it was connected, in epoch ms. */
  readonly createdAt: number
  /** The absolute server moment a code from it last passed, or `null` when none has. */
  readonly lastUsedAt: number | null
}

/**
 * The person's removal wait and the administrator's bounds on it. A shorter
 * wait waits itself: until `pendingFrom` the wait in force stays `days`, and
 * `pendingDays` is what it becomes then.
 */
export interface HilosSecondFactorResetWait {
  /** The wait in force, in days. */
  readonly days: number
  /** A shorter wait the person chose that is not in force yet, or `null`. */
  readonly pendingDays: number | null
  /** The absolute server moment that shorter wait takes over, or `null`. */
  readonly pendingFrom: number | null
  /** The wait a person starts on. */
  readonly defaultDays: number
  /** The shortest wait a person may choose. */
  readonly minDays: number
  /** The longest wait a person may choose. */
  readonly maxDays: number
}

/** A removal of the factor that stands, waiting for its date. */
export interface HilosSecondFactorReset {
  /** The absolute server moment it was asked for. */
  readonly requestedAt: number
  /** The absolute server moment it takes effect. */
  readonly effectiveAt: number
}

/** The profile's second-factor section, as the page draws it. */
export interface HilosSecondFactorState {
  /**
   * Whether the second factor exists in the installation (HIL-1303). Off, the
   * administrator turned it off for everyone: the person's apps and codes are
   * kept but sleep, and the section only says so.
   */
  readonly enabled: boolean
  /** The connected apps; empty means the factor is off. */
  readonly authenticators: readonly HilosSecondFactorAuthenticator[]
  /** Unused codes of the person's backup set. */
  readonly backupCodesLeft: number
  /** Codes in that set. */
  readonly backupCodesTotal: number
  /**
   * Whether the administrator requires a second factor of this person — the
   * last app cannot be removed then, and the line says why.
   */
  readonly required: boolean
  /** The removal wait and its bounds. */
  readonly resetWait: HilosSecondFactorResetWait
  /** The removal that stands, or `null` when none does. */
  readonly reset: HilosSecondFactorReset | null
}

/**
 * Read a section frame or page slot into the state the page draws, or `null`
 * when what arrived is not a section — a half section would draw a factor that
 * is not there.
 *
 * @param raw The section as the wire carried it.
 */
export function readHilosSecondFactorState(
  raw: unknown,
): HilosSecondFactorState | null {
  const parsed = secondFactorStateSchema.safeParse(raw)
  if (!parsed.success) {
    return null
  }
  const data = parsed.data
  const wait = data.resetWait

  return {
    enabled: data.enabled,
    authenticators: data.authenticators.map((entry) => ({
      id: entry.id,
      label: entry.label,
      createdAt: entry.createdAt,
      lastUsedAt: entry.lastUsedAt,
    })),
    backupCodesLeft: data.backupCodesLeft,
    backupCodesTotal: data.backupCodesTotal,
    required: data.required,
    resetWait: {
      days: wait.days,
      pendingDays: wait.pendingDays,
      pendingFrom: wait.pendingFrom,
      defaultDays: wait.defaultDays,
      minDays: wait.minDays,
      maxDays: wait.maxDays,
    },
    reset:
      data.reset === null
        ? null
        : {
            requestedAt: data.reset.requestedAt,
            effectiveAt: data.reset.effectiveAt,
          },
  }
}

/**
 * How the section is drawn (HIL-1303): `full` — the apps, the codes, the wait and
 * their buttons; `turnedOff` — the administrator turned the factor off for
 * everyone, and the section is one line saying so, with a removal that stands
 * beside it.
 */
export type HilosSecondFactorView = 'full' | 'turnedOff'

/**
 * The section with a policy frame NEWER than it laid over it. Whether the factor
 * exists and the bounds are the administrator's and move with the frame. Whether
 * the factor is required of
 * THIS person moves only where the policy alone decides it: `none` and
 * `everyone` do, while `admins` turns on who the administrators are, which the
 * server knows and this tab does not — the next section it sends says it.
 *
 * @param state The section as it was sent.
 * @param policy The policy frame that arrived after it.
 */
function underPolicy(
  state: HilosSecondFactorState,
  policy: SecondFactorPolicy,
): HilosSecondFactorState {
  const required =
    policy.required === 'everyone'
      ? true
      : policy.required === 'none'
        ? false
        : state.required

  return {
    ...state,
    enabled: policy.enabled,
    required,
    resetWait: {
      ...state.resetWait,
      defaultDays: policy.resetWaitDefaultDays,
      minDays: policy.resetWaitMinDays,
      maxDays: policy.resetWaitMaxDays,
    },
  }
}

/** The project context the section reads from and dispatches over. */
export interface HilosSecondFactorContext {
  /** The connection the person's section frames arrive on. */
  readonly connection: HilosConnection
  /** The scope manager whose session scope holds the policy frame. */
  readonly scopes: ScopeManager
  /** The action lifecycle the profile actions dispatch over. */
  readonly actions: ActionLifecycle
}

/** The reactive section a profile security page renders. */
export interface HilosSecondFactorStore {
  /** The section as it stands, or `null` before the first copy arrives. */
  readonly state: ReadonlySignal<HilosSecondFactorState | null>
  /**
   * How the section is drawn, following `state` live, or `null` before the
   * first copy arrives.
   */
  readonly view: ReadonlySignal<HilosSecondFactorView | null>
  /**
   * Replace the section from a copy of it — the subscription's data slot or a
   * frame. A copy that is not a section is ignored rather than drawn.
   *
   * @param raw The section as the wire carried it.
   */
  applyState(raw: unknown): void
  /**
   * Start taking the section — from the page's data slot, where the
   * subscription answer puts it, and from the frames of the person's group —
   * call on mount.
   */
  start(): void
  /** Stop taking them and forget the section — call on unmount. */
  dispose(): void
}

/**
 * Create the section store of one profile page.
 *
 * @param context The project context (connection, scope stores, actions).
 */
export function createHilosSecondFactorStore(
  context: HilosSecondFactorContext,
): HilosSecondFactorStore {
  const policy = sessionSecondFactorPolicy(context.scopes)
  // The section, and the policy frame that stood when it came: a frame arriving
  // LATER is news the section was not computed under.
  const held = createSignal<{
    readonly state: HilosSecondFactorState
    readonly policy: SecondFactorPolicy | null
  } | null>(null)
  let stop: (() => void) | null = null

  function applyState(raw: unknown): void {
    const state = readHilosSecondFactorState(raw)
    if (state !== null) {
      held.set({ state, policy: policy.get() })
    }
  }

  const state = computedSignal(() => {
    const current = held.get()
    if (current === null) {
      return null
    }
    const latest = policy.get()

    return latest === null || latest === current.policy
      ? current.state
      : underPolicy(current.state, latest)
  })

  return {
    state,
    view: computedSignal(() => {
      const current = state.get()
      if (current === null) {
        return null
      }

      return current.enabled ? 'full' : 'turnedOff'
    }),
    applyState,
    start() {
      stop?.()
      const section = context.scopes.pageDataSignal(
        PROFILE_SECOND_FACTOR_SECTION,
      )
      applyState(section.get())
      const offSection = subscribeSignal(section, applyState)
      const offFrames = context.connection.on(
        'projectSignal',
        (signal: ProjectSignal) => {
          if (signal.type === SIGNAL_SECOND_FACTOR_STATE) {
            applyState(signal.data)
          }
        },
      )
      stop = () => {
        offSection()
        offFrames()
      }
    },
    dispose() {
      stop?.()
      stop = null
      held.set(null)
    },
  }
}

/**
 * A code the person shows to prove they still hold the factor: from an app, or a
 * backup code — the person says which, and the server burns a backup code.
 */
export interface HilosSecondFactorProof {
  /** The code as typed. */
  readonly code: string
  /** Whether it is a backup code rather than one from an app. */
  readonly backupCode: boolean
}

/** One backup code of the person's set, as the "Show" screen lists it. */
export interface HilosBackupCodeEntry {
  /** The code in display form. */
  readonly code: string
  /** Whether it was spent — the list strikes it through. */
  readonly used: boolean
}

/**
 * An empty reply arrives as an empty JSON array — a PHP array with nothing in it
 * — so the reply schemas read that as an object with nothing in it.
 *
 * @param shape The members of the reply.
 */
function replySchema<T extends z.ZodRawShape>(shape: T) {
  return z.preprocess(
    (value) => (Array.isArray(value) && value.length === 0 ? {} : value),
    z.object(shape),
  )
}

/** The reply of an enrolment started: the app being connected and its secret, once. */
const enrollStartReplySchema = replySchema({
  authenticatorId: z.number(),
  secret: z.string(),
  otpauthUri: z.string(),
})

/** The reply of an enrolment confirmed: the backup codes, for the first app only. */
const enrollConfirmReplySchema = replySchema({
  backupCodes: z.array(z.string()).optional(),
})

/** The reply of a new set of backup codes. */
const codesRenewReplySchema = replySchema({
  backupCodes: z.array(z.string()),
})

/** The reply of "Show": the set, the spent ones marked. */
const codesShowReplySchema = replySchema({
  codes: z.array(z.object({ code: z.string(), used: z.boolean() })),
})

/** An enrolment started from the profile. */
export type HilosSecondFactorEnrollment = z.infer<typeof enrollStartReplySchema>

/**
 * The profile actions of the section. Each is a tracked action: its `done`
 * resolves on the server's success with the reply parsed, and rejects with the
 * server's sentence on a refusal — the modal that sent it shows the sentence.
 * The section itself redraws from the frame every write sends, not from these
 * replies.
 */
export interface HilosSecondFactorActions {
  /**
   * Start connecting an app: the answer carries its secret, once. The first app
   * needs no proof; any further one does.
   *
   * @param proof A code from a connected app or a backup code, or `null` for the first app.
   */
  enrollStart(
    proof: HilosSecondFactorProof | null,
  ): ActionHandle<HilosSecondFactorEnrollment>
  /**
   * Finish connecting an app with its first code. The first app comes with a
   * set of backup codes, answered once here.
   *
   * @param authenticatorId The app the enrolment started.
   * @param code The first code the app shows.
   * @param label The name the person gives the app; empty leaves it to the server.
   */
  enrollConfirm(
    authenticatorId: number,
    code: string,
    label: string,
  ): ActionHandle<z.infer<typeof enrollConfirmReplySchema>>
  /**
   * Remove an app. The last one switches the factor off whole — codes, trusted
   * browsers and a standing removal go with it — and is refused while the
   * administrator requires a second factor.
   *
   * @param authenticatorId The app to remove.
   * @param proof A code from any connected app or a backup code.
   */
  remove(authenticatorId: number, proof: HilosSecondFactorProof): ActionHandle
  /**
   * List the backup codes, the spent ones marked.
   *
   * @param proof A code from a connected app or a backup code.
   */
  showCodes(
    proof: HilosSecondFactorProof,
  ): ActionHandle<z.infer<typeof codesShowReplySchema>>
  /**
   * Issue a new set of backup codes; the old set dies with it.
   *
   * @param proof A code from a connected app or a backup code — the NEXT code of
   *   an app, since the one that opened the list is spent.
   */
  renewCodes(
    proof: HilosSecondFactorProof,
  ): ActionHandle<z.infer<typeof codesRenewReplySchema>>
  /**
   * Set the removal wait. A longer wait holds at once; a shorter one waits out
   * the wait in force first; one outside the administrator's bounds is refused
   * with them.
   *
   * @param days The wait, in days.
   */
  setResetWait(days: number): ActionHandle
  /** Ask the delayed removal of the factor. */
  requestReset(): ActionHandle
  /** Cancel the removal that stands. */
  cancelReset(): ActionHandle
}

/**
 * The payload keys a proof travels under.
 *
 * @param proof The proof to send.
 */
function proofPayload(proof: HilosSecondFactorProof): {
  proofCode: string
  proofBackup: boolean
} {
  return { proofCode: proof.code, proofBackup: proof.backupCode }
}

/**
 * The profile actions of the section, bound to one action lifecycle.
 *
 * @param context The project context (the action lifecycle they dispatch over).
 */
export function createHilosSecondFactorActions(
  context: Pick<HilosSecondFactorContext, 'actions'>,
): HilosSecondFactorActions {
  const actions = context.actions

  return {
    enrollStart(proof) {
      return actions.dispatch(
        ACTION_ENROLL_START,
        proof === null
          ? { proofCode: null, proofBackup: false }
          : proofPayload(proof),
        { replySchema: enrollStartReplySchema },
      )
    },
    enrollConfirm(authenticatorId, code, label) {
      return actions.dispatch(
        ACTION_ENROLL_CONFIRM,
        { authenticatorId, code, label },
        { replySchema: enrollConfirmReplySchema },
      )
    },
    remove(authenticatorId, proof) {
      return actions.dispatch(ACTION_REMOVE, {
        authenticatorId,
        ...proofPayload(proof),
      })
    },
    showCodes(proof) {
      return actions.dispatch(ACTION_CODES_SHOW, proofPayload(proof), {
        replySchema: codesShowReplySchema,
      })
    },
    renewCodes(proof) {
      return actions.dispatch(ACTION_CODES_RENEW, proofPayload(proof), {
        replySchema: codesRenewReplySchema,
      })
    },
    setResetWait(days) {
      return actions.dispatch(ACTION_RESET_WAIT_SET, { days })
    },
    requestReset() {
      return actions.dispatch(ACTION_RESET_REQUEST, {})
    },
    cancelReset() {
      return actions.dispatch(ACTION_RESET_CANCEL, {})
    },
  }
}

/** Notices for changes that invalidate a second-factor deletion confirmation. */
export const HILOS_SECOND_FACTOR_DELETE_COPY = {
  removeDeleted: 'This authenticator app can no longer be removed.',
  removeChanged:
    'Your authenticator apps changed. Close this window and confirm again.',
  resetDeleted: 'Two-step verification removal can no longer be requested.',
  resetChanged:
    'The wait before removal changed. Close this window and confirm again.',
} as const

/** The app named at opening and whether removing it would turn the factor off. */
export interface HilosSecondFactorRemoveTarget {
  readonly id: number
  readonly label: string
  readonly removingLast: boolean
}

/** The section and its current view feed the app removal confirmation. */
export type HilosSecondFactorRemoveWindowOptions = Pick<
  HilosSecondFactorStore,
  'state' | 'view'
>

/** The delete window for an authenticator app. */
export interface HilosSecondFactorRemoveWindow extends Omit<
  HilosRowDelete<HilosSecondFactorRemoveTarget>,
  'open' | 'submit'
> {
  open(authenticatorId: number): boolean
  submit(proof: HilosSecondFactorProof, run: HilosActionRun): Promise<void>
}

/** The wait named at opening and the time it is measured from. */
export interface HilosSecondFactorResetRequestTarget {
  readonly waitDays: number
  readonly openedAt: number
}

/** The section and its current view feed the delayed removal confirmation. */
export type HilosSecondFactorResetRequestWindowOptions = Pick<
  HilosSecondFactorStore,
  'state' | 'view'
>

/** The confirmation window for a request to remove the second factor. */
export interface HilosSecondFactorResetRequestWindow extends Omit<
  HilosRowDelete<HilosSecondFactorResetRequestTarget>,
  'open' | 'submit'
> {
  open(): boolean
  submit(run: HilosActionRun): Promise<void>
}

/**
 * Confirm removal of one authenticator app from the live section.
 *
 * @param context The profile action lifecycle and page scope.
 * @param options The live section and its current view.
 */
export function createHilosSecondFactorRemoveWindow(
  context: Pick<HilosSecondFactorContext, 'actions' | 'scopes'>,
  { state, view }: HilosSecondFactorRemoveWindowOptions,
): HilosSecondFactorRemoveWindow {
  const actions = createHilosSecondFactorActions(context)
  const heldId = createSignal<number | null>(null)
  const find = (id: number | null) => {
    const section = state.get()
    const app = section?.authenticators.find((entry) => entry.id === id)
    if (section === null || app === undefined) return undefined
    return {
      app,
      required: section.required,
      removingLast: section.authenticators.length === 1,
      view: view.get(),
    }
  }
  const remove = createHilosRowDelete<
    NonNullable<ReturnType<typeof find>>,
    HilosSecondFactorRemoveTarget
  >({
    source: {
      open(key) {
        const fresh = find(Number(key))
        if (fresh === undefined) return null
        heldId.set(fresh.app.id)
        return fresh
      },
      live: computedSignal(() => find(heldId.get())),
      close: () => heldId.set(null),
    },
    capture: ({ app, removingLast }) => ({
      id: app.id,
      label: app.label,
      removingLast,
    }),
    ready: computedSignal(() => state.get() !== null),
    sameTarget: (opened, live) => live.app.id === opened.id,
    offered: (live) =>
      live.view === 'full' && !(live.required && live.removingLast),
    unchanged: (opened, live) =>
      live.app.label === opened.label &&
      live.removingLast === opened.removingLast,
    page: { get: () => context.scopes.page() },
    words: {
      deleted: HILOS_SECOND_FACTOR_DELETE_COPY.removeDeleted,
      changed: HILOS_SECOND_FACTOR_DELETE_COPY.removeChanged,
    },
  })

  return {
    ...remove,
    open: (id) => remove.open(String(id)),
    submit: (proof, run) =>
      remove.submit(({ id }) => actions.remove(id, proof), run),
  }
}

/**
 * Confirm requesting delayed removal of the second factor.
 *
 * @param context The profile action lifecycle and page scope.
 * @param options The live section and its current view.
 */
export function createHilosSecondFactorResetRequestWindow(
  context: Pick<HilosSecondFactorContext, 'actions' | 'scopes'>,
  { state, view }: HilosSecondFactorResetRequestWindowOptions,
): HilosSecondFactorResetRequestWindow {
  const actions = createHilosSecondFactorActions(context)
  const source = hilosSignalRowEditSource(
    computedSignal(() => {
      const section = state.get()
      return section === null ? undefined : { section, view: view.get() }
    }),
  )
  const remove = createHilosRowDelete({
    source,
    capture: ({ section }) => ({
      waitDays: section.resetWait.days,
      openedAt: Date.now(),
    }),
    ready: computedSignal(() => state.get() !== null),
    offered: ({ section, view: currentView }) =>
      currentView === 'full' &&
      section.authenticators.length > 0 &&
      section.reset === null,
    unchanged: (opened, live) =>
      live.section.resetWait.days === opened.waitDays,
    page: { get: () => context.scopes.page() },
    words: {
      deleted: HILOS_SECOND_FACTOR_DELETE_COPY.resetDeleted,
      changed: HILOS_SECOND_FACTOR_DELETE_COPY.resetChanged,
    },
  })

  return {
    ...remove,
    open: () => remove.open(),
    submit: (run) => remove.submit(() => actions.requestReset(), run),
  }
}
