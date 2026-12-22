// A person's own account deletion (HIL-302): the state the danger zone and its
// window draw, the four actions they dispatch, and the window's steps.
// Framework-agnostic, so the three HilosAccountDeletion views stay thin
// (multiframework-core.md).
//
// The state arrives whole, twice over: as the `accountDeletion` data of the
// profile page that draws the zone for the first render, and as
// `hilos_account_deletion_state` to the person's group after every start and
// cancel, from whichever tab made it. A scheduled deletion turns the zone into
// a warning. The window's code-sent step lives in the session (HIL-1183), so
// its tabs and a reloaded tab open on that step and follow it live. Cancel there
// ends the flow for the session. A change elsewhere leaves a notice in the
// open window; the tab that started deletion shows "Deletion in progress".
//
// Starting asks three things of the server in turn — the operation's own
// confirmation (delete_account, the step-up), the window's opening, the code —
// and the start itself spends the code. Calling it off asks for nothing:
// changing one's mind must be easier than deleting.
import { z } from 'zod'

import {
  codeSendReplySchema,
  hilosCodeSendProgressFor,
  type CodeSendProgress,
  type HilosCodeSendReply,
} from '../auth/authSendProgress.js'
import {
  ActionError,
  type ActionHandle,
  type ActionLifecycle,
} from '../connection/actionLifecycle.js'
import { type HilosConnection } from '../connection/HilosConnection.js'
import {
  createHilosStepUpActions,
  createHilosStepUpStep,
  type HilosStepUpStep,
} from '../auth/stepUp.js'
import {
  createHilosRowDelete,
  type HilosRowDeleteNotice,
} from '../conflict/rowDelete.js'
import { hilosSignalRowEditSource } from '../conflict/rowEditSession.js'
import { formatDurationInWords } from '../format/duration.js'
import { type ProjectSignal } from '../protocol/parseSignal.js'
import { hilosPageTurn } from '../routing/pageTurn.js'
import { toLocal } from '../session/serverClock.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
  type WritableSignal,
} from '../state/signal.js'
import { hilosToasts } from '../state/toasts.js'
import {
  hilosProfileFlowFor,
  PROFILE_FLOW_CANCEL_ACTION,
  PROFILE_FLOW_STEP_CODE_SENT,
  type HilosProfileFlowState,
} from './profileFlows.js'

/** Client→server: open the window (PHP `HILOS_ACCOUNT_DELETION_OPEN`). */
export const HILOS_ACCOUNT_DELETION_OPEN_ACTION = 'hilos_account_deletion_open'

/** Client→server: send the code (PHP `HILOS_ACCOUNT_DELETION_CODE`). */
export const HILOS_ACCOUNT_DELETION_CODE_ACTION = 'hilos_account_deletion_code'

/** Client→server: start the deletion (PHP `HILOS_ACCOUNT_DELETION_START`). */
export const HILOS_ACCOUNT_DELETION_START_ACTION =
  'hilos_account_deletion_start'

/** Client→server: call it off (PHP `HILOS_ACCOUNT_DELETION_CANCEL`). */
export const HILOS_ACCOUNT_DELETION_CANCEL_ACTION =
  'hilos_account_deletion_cancel'

/**
 * Server→client (WS_GROUP): one person's deletion state, whole (PHP
 * `HilosSignalConstants::HILOS_ACCOUNT_DELETION_STATE`).
 */
export const SIGNAL_ACCOUNT_DELETION_STATE = 'hilos_account_deletion_state'

/**
 * The data key the profile page carries the state under (PHP
 * `AccountDeletionStateProjector::SECTION`).
 */
export const PROFILE_ACCOUNT_DELETION_SECTION = 'accountDeletion'

/** The protected operation the window confirms first (PHP `StepUpOperationKey::DELETE_ACCOUNT`). */
export const ACCOUNT_DELETION_OPERATION = 'delete_account'

/** How often the days left are counted again while the zone is on screen. */
export const ACCOUNT_DELETION_TICK_MS = 60_000

/** One day, in ms — the unit the days left are counted in. */
const DAY_MS = 86_400_000

/** One day, in seconds — the unit the day phrases are spelled in. */
const DAY_SECONDS = 86_400

/**
 * The state payload (PHP `AccountDeletionStateSignalData`). Moments are SERVER
 * epoch ms here and in {@link HilosAccountDeletionState}.
 */
export const accountDeletionStateSchema = z.looseObject({
  deletion: z
    .looseObject({ requestedAt: z.number(), effectiveAt: z.number() })
    .nullable(),
})

/**
 * The state signal schema keyed for a connection's `projectSchemas`, so the
 * parse boundary validates the frame before the store reads it.
 * {@link createHilosConnection} merges it in.
 */
export const ACCOUNT_DELETION_SIGNAL_SCHEMAS = {
  [SIGNAL_ACCOUNT_DELETION_STATE]: accountDeletionStateSchema,
}

/** A scheduled deletion, with absolute server epoch-ms moments. */
export interface HilosScheduledDeletion {
  /** The absolute server moment the deletion was asked for, in epoch ms. */
  readonly requestedAt: number
  /** The absolute server moment the account is erased, in epoch ms. */
  readonly effectiveAt: number
}

/** A person's deletion state: the deletion that stands, or `null`. */
export interface HilosAccountDeletionState {
  /** The scheduled deletion, or `null` when none stands. */
  readonly deletion: HilosScheduledDeletion | null
}

/**
 * Read a state frame or page slot into the state the zone draws, or `null` when
 * what arrived is not a state.
 *
 * @param raw The state as the wire carried it.
 */
export function readHilosAccountDeletionState(
  raw: unknown,
): HilosAccountDeletionState | null {
  const parsed = accountDeletionStateSchema.safeParse(raw)
  if (!parsed.success) {
    return null
  }
  const deletion = parsed.data.deletion

  return {
    deletion:
      deletion === null
        ? null
        : {
            requestedAt: deletion.requestedAt,
            effectiveAt: deletion.effectiveAt,
          },
  }
}

/**
 * Whole days left until the erasure, rounded up and never below one — "1 day
 * left" is said through the last day. A positive whole grace period caps the
 * result at the original duration; an absent or invalid bound leaves it uncapped.
 *
 * @param effectiveAt The absolute server moment of the erasure, in epoch ms.
 * @param now The LOCAL moment now, in epoch ms.
 * @param graceDays The original grace period in days, or no bound when absent or null.
 */
export function accountDeletionDaysLeft(
  effectiveAt: number,
  now: number,
  graceDays?: number | null,
): number {
  const daysLeft = Math.max(1, Math.ceil((toLocal(effectiveAt) - now) / DAY_MS))
  return graceDays != null && Number.isInteger(graceDays) && graceDays > 0
    ? Math.min(graceDays, daysLeft)
    : daysLeft
}

/**
 * The original grace period, rounded up and never below one. Both moments are
 * on the server's scale, so their difference needs no local clock correction.
 *
 * @param requestedAt The absolute server moment the deletion was requested, in epoch ms.
 * @param effectiveAt The absolute server moment of the erasure, in epoch ms.
 */
export function accountDeletionGraceDays(
  requestedAt: number,
  effectiveAt: number,
): number {
  return Math.max(1, Math.ceil((effectiveAt - requestedAt) / DAY_MS))
}

/**
 * A number of days in words: "1 day", "30 days".
 *
 * @param days Whole days.
 */
export function formatAccountDeletionDays(days: number): string {
  return formatDurationInWords(days * DAY_SECONDS)
}

/** The project context the zone reads from and dispatches over. */
export interface HilosAccountDeletionContext {
  /** The connection the person's state frames arrive on. */
  readonly connection: HilosConnection
  /** The scope manager whose page data carries the first copy. */
  readonly scopes: ScopeManager
  /** The action lifecycle the four actions dispatch over. */
  readonly actions: ActionLifecycle
}

/** The reactive state a profile page's danger zone renders. */
export interface HilosAccountDeletionStore {
  /** The state as it stands, or `null` before the first copy arrives. */
  readonly state: ReadonlySignal<HilosAccountDeletionState | null>
  /**
   * Replace the state from a copy of it; a copy that is not a state is ignored.
   *
   * @param raw The state as the wire carried it.
   */
  applyState(raw: unknown): void
  /** Start taking the state from the page slot and the group frames — call on mount. */
  start(): void
  /** Stop taking it and forget it — call on unmount. */
  dispose(): void
}

/**
 * Create the deletion state store of one profile page.
 *
 * @param context The project context (connection, scope stores).
 */
export function createHilosAccountDeletionStore(
  context: Pick<HilosAccountDeletionContext, 'connection' | 'scopes'>,
): HilosAccountDeletionStore {
  const state = createSignal<HilosAccountDeletionState | null>(null)
  let stop: (() => void) | null = null

  function applyState(raw: unknown): void {
    const next = readHilosAccountDeletionState(raw)
    if (next !== null) {
      state.set(next)
    }
  }

  return {
    state,
    applyState,
    start() {
      stop?.()
      const section = context.scopes.pageDataSignal(
        PROFILE_ACCOUNT_DELETION_SECTION,
      )
      applyState(section.get())
      const offSection = subscribeSignal(section, applyState)
      const offFrames = context.connection.on(
        'projectSignal',
        (signal: ProjectSignal) => {
          if (signal.type === SIGNAL_ACCOUNT_DELETION_STATE) {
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
      state.set(null)
    },
  }
}

/**
 * An empty reply arrives as an empty JSON array — a PHP array with nothing in
 * it — so the reply schema reads that as an object with nothing in it.
 *
 * @param shape The members of the reply.
 */
function replySchema<T extends z.ZodRawShape>(shape: T) {
  return z.preprocess(
    (value) => (Array.isArray(value) && value.length === 0 ? {} : value),
    z.object(shape),
  )
}

/** The window's opening: the grace period, and where the code goes. */
const openingReplySchema = replySchema({
  graceDays: z.number(),
  channel: z.enum(['email', 'phone']).nullable(),
  destination: z.string().nullable(),
})

/** The window's opening (PHP `AccountDeletionOpeningReplyDTO`). */
export type HilosAccountDeletionOpening = z.infer<typeof openingReplySchema>

/**
 * The four actions. Each is a tracked action: its `done` rejects with the
 * server's sentence on a refusal, which the window shows above its buttons.
 */
export interface HilosAccountDeletionActions {
  /** Open the window: the grace period and where the code goes. */
  open(): ActionHandle<HilosAccountDeletionOpening>
  /** Send the code to the account's address. */
  sendCode(): ActionHandle<HilosCodeSendReply>
  /**
   * Start the deletion.
   *
   * @param code The code the address received; empty when no code was sent.
   */
  start(code: string): ActionHandle
  /** Call the scheduled deletion off. */
  cancel(): ActionHandle
}

/**
 * The four actions, bound to one action lifecycle.
 *
 * @param context The project context (the action lifecycle they dispatch over).
 */
export function createHilosAccountDeletionActions(
  context: Pick<HilosAccountDeletionContext, 'actions'>,
): HilosAccountDeletionActions {
  const actions = context.actions

  return {
    open() {
      return actions.dispatch(
        HILOS_ACCOUNT_DELETION_OPEN_ACTION,
        {},
        { replySchema: openingReplySchema },
      )
    },
    sendCode() {
      return actions.dispatch(
        HILOS_ACCOUNT_DELETION_CODE_ACTION,
        {},
        { replySchema: codeSendReplySchema },
      )
    },
    start(code) {
      return actions.dispatch(HILOS_ACCOUNT_DELETION_START_ACTION, { code })
    },
    cancel() {
      return actions.dispatch(HILOS_ACCOUNT_DELETION_CANCEL_ACTION, {})
    },
  }
}

/**
 * Where the window stands. `closed` — no window; `opening` — the zone's button
 * waits for the server, the window not drawn yet; `step-up` — the operation's
 * confirmation; `explain` — step 1, what will happen; `code` — step 2, the
 * code; `in-progress` — the scheduled deletion and "Keep my account";
 * `refused` — the window could not open, its sentence and Cancel alone.
 */
export type HilosAccountDeletionStep =
  | 'closed'
  | 'opening'
  | 'step-up'
  | 'explain'
  | 'code'
  | 'in-progress'
  | 'refused'

/** The window's steps and what they submit. */
export interface HilosAccountDeletionFlow {
  /** Where the window stands. */
  readonly step: ReadonlySignal<HilosAccountDeletionStep>
  /** The operation's confirmation, drawn on the `step-up` step. */
  readonly stepUp: HilosStepUpStep
  /** The window's opening, once the server answered it. */
  readonly opening: ReadonlySignal<HilosAccountDeletionOpening | null>
  /** The code as typed on step 2. */
  readonly code: WritableSignal<string>
  /** Whether a submit is on its way — its button loads, a second press does not go. */
  readonly busy: ReadonlySignal<boolean>
  /** The server's sentence above the buttons, or `null`. */
  readonly refusal: ReadonlySignal<string | null>
  /** Why the current step can no longer be submitted. */
  readonly notice: ReadonlySignal<HilosRowDeleteNotice | null>
  /** Whether the current step still offers its action. */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** The scheduled deletion as shown in the window, with its dates held on open. */
  readonly scheduledDeletion: ReadonlySignal<HilosScheduledDeletion | null>
  /** This window's send line, hidden while another code is ordered. */
  readonly sendProgress: ReadonlySignal<CodeSendProgress | null>
  /** Local-scale moment another send is allowed. */
  readonly resendAt: ReadonlySignal<number | null>
  /** Open the window from the zone: "in progress" when a deletion stands, the steps otherwise. */
  open(): Promise<void>
  /** Submit the operation's confirmation, then open the steps. */
  confirmStepUp(): Promise<void>
  /** Leave step 1: send the code, or start at once when no code can reach the account. */
  next(): Promise<void>
  /** Clear the typed code and order another one on the same address. */
  sendAgain(): Promise<void>
  /** Start the deletion with the typed code. */
  start(): Promise<void>
  /** Call the scheduled deletion off. */
  cancel(): Promise<void>
  /** Close locally, or cancel the session's flow when the code step has a record. */
  close(): void
  /** Start following the state — call on mount. */
  follow(): void
  /** Stop following the state — call on unmount. */
  dispose(): void
}

/**
 * The sentence of a refused action, or the generic one.
 *
 * @param error What the action rejected with.
 */
function actionMessage(error: unknown): string {
  return error instanceof ActionError ? error.message : 'The action failed.'
}

/**
 * Create the window of one danger zone.
 *
 * The window follows the session's code-sent step while its own steps are open.
 * Changes elsewhere disable the affected step and leave its body and a notice.
 * The window shows the outcome of its own start or cancellation on the reply.
 * A late reply cannot reopen a closed window.
 *
 * @param context The project context (the action lifecycle the submits dispatch over).
 * @param store The state store of the same page.
 */
export function createHilosAccountDeletionFlow(
  context: Pick<HilosAccountDeletionContext, 'actions'> &
    Partial<Pick<HilosAccountDeletionContext, 'scopes'>>,
  store: Pick<HilosAccountDeletionStore, 'state'>,
): HilosAccountDeletionFlow {
  const actions = createHilosAccountDeletionActions(context)
  const stepUp = createHilosStepUpStep(
    createHilosStepUpActions(context.actions),
    async () => {
      if (step.get() === 'step-up' && submitAvailable.get()) {
        await openSteps(round)
      }
    },
  )
  const step = createSignal<HilosAccountDeletionStep>('closed')
  const opening = createSignal<HilosAccountDeletionOpening | null>(null)
  const code = createSignal('')
  const busy = createSignal(false)
  const refusal = createSignal<string | null>(null)
  const record = hilosProfileFlowFor(ACCOUNT_DELETION_OPERATION)
  const deletion = computedSignal(() => store.state.get()?.deletion ?? null)
  const awaitingScheduledEcho = createSignal(false)
  const page = computedSignal(() => context.scopes?.page())
  const pageIdentity = computedSignal(() => ({
    scope: page.get(),
    turn: hilosPageTurn.get().count,
  }))
  const words = HILOS_ACCOUNT_DELETION_COPY
  const startGuard = createHilosRowDelete({
    source: hilosSignalRowEditSource(
      computedSignal(() => ({ deletion: deletion.get() })),
    ),
    capture: () => true,
    offered: (live) => live.deletion === null,
    page,
    words: { deleted: words.alreadyScheduled },
  })
  const codeRecordGuard = createHilosRowDelete({
    source: hilosSignalRowEditSource(
      computedSignal(() => record.get() ?? undefined),
    ),
    capture: () => true,
    offered: (live) => stepOfRecord(live, opening.get()) === 'code',
    page,
    words: { deleted: words.stepCanceled },
  })
  const cancelGuard = createHilosRowDelete({
    source: hilosSignalRowEditSource(
      computedSignal(() => deletion.get() ?? undefined),
    ),
    capture: ({ requestedAt, effectiveAt }) => ({ requestedAt, effectiveAt }),
    sameTarget: (opened, live) =>
      opened.requestedAt === live.requestedAt &&
      opened.effectiveAt === live.effectiveAt,
    page,
    words: { deleted: words.alreadyCanceled },
  })
  const notice = computedSignal(() => {
    switch (step.get()) {
      case 'in-progress':
        return cancelGuard.notice.get()
      case 'step-up':
      case 'explain':
      case 'code':
        return startGuard.notice.get() ?? codeRecordGuard.notice.get()
      default:
        return null
    }
  })
  const submitAvailable = computedSignal(() => {
    switch (step.get()) {
      case 'in-progress':
        return cancelGuard.openState.get()
          ? cancelGuard.submitAvailable.get()
          : awaitingScheduledEcho.get()
      case 'step-up':
      case 'explain':
        return startGuard.submitAvailable.get()
      case 'code':
        return (
          startGuard.submitAvailable.get() &&
          codeRecordGuard.submitAvailable.get()
        )
      default:
        return false
    }
  })
  const scheduledDeletion = computedSignal(
    () => cancelGuard.target.get() ?? deletion.get(),
  )
  const reportedProgress = hilosCodeSendProgressFor(ACCOUNT_DELETION_OPERATION)
  const hiddenTicket = createSignal<string | null>(null)
  const replyResendAt = createSignal<number | null>(null)
  const sendProgress = computedSignal(() => {
    const progress = reportedProgress.get()
    return progress !== null && progress.ticket === hiddenTicket.get()
      ? null
      : progress
  })
  const resendAt = computedSignal(
    () => sendProgress.get()?.resendAt ?? replyResendAt.get(),
  )
  // Counts the closes: a submit remembers the round it was sent in, and its
  // reply moves the window only while that round is still the current one.
  let round = 0
  let openedPage = pageIdentity.get()
  let stop: Unsubscribe[] = []
  let following: Unsubscribe | null = null
  let earlyCancel: {
    handle: ActionHandle
    result: Promise<boolean>
    holding?: Promise<void>
  } | null = null

  function onState(): void {
    if (deletion.get() === null) return
    if (step.get() === 'opening') {
      finish()
    } else if (awaitingScheduledEcho.get() && cancelGuard.open()) {
      awaitingScheduledEcho.set(false)
      if (earlyCancel !== null) {
        // Capture the dates and hold them through the cancellation already sent.
        const { handle, result } = earlyCancel
        earlyCancel.holding = cancelGuard.submit(
          () => handle,
          () => result,
        )
      }
    }
  }

  /**
   * Run one submit: busy while it is out, its refusal above the buttons.
   *
   * @param submit The submit.
   * @param sendingCode Whether this action hid the earlier send line.
   * @returns Whether it went through.
   */
  async function run(
    submit: () => Promise<void>,
    sendingCode = false,
  ): Promise<boolean> {
    const started = round
    busy.set(true)
    refusal.set(null)
    try {
      await submit()
      return round === started
    } catch (error) {
      if (round === started) {
        if (sendingCode) hiddenTicket.set(null)
        refusal.set(actionMessage(error))
      } else {
        // The opening that sent it is gone: its refusal still reaches the person.
        hilosToasts.push(actionMessage(error), { severity: 'error' })
      }
      return false
    } finally {
      if (round === started) busy.set(false)
    }
  }

  /** The deletion code belongs to the account address named by this opening. */
  function stepOfRecord(
    flow: HilosProfileFlowState | null,
    opened: HilosAccountDeletionOpening | null,
  ): 'code' | 'explain' {
    return flow?.step === PROFILE_FLOW_STEP_CODE_SENT &&
      flow.address === opened?.destination
      ? 'code'
      : 'explain'
  }

  function showStartStep(next: 'step-up' | 'explain' | 'code'): void {
    if (!startGuard.openState.get()) startGuard.open()
    if (next === 'code') codeRecordGuard.open()
    step.set(next)
  }

  /** Follow a live session step without replacing code already typed on that step. */
  function follow(flow: HilosProfileFlowState | null): void {
    const current = step.get()
    if (
      opening.get()?.channel == null ||
      current !== 'explain' ||
      busy.get() ||
      !submitAvailable.get()
    )
      return
    if (stepOfRecord(flow, opening.get()) === 'code') {
      refusal.set(null)
      code.set('')
      showStartStep('code')
    }
  }

  /**
   * Ask the window's opening and land on step 1, or on the refusal.
   *
   * @param started The round the window was opened in.
   */
  async function openSteps(started: number): Promise<void> {
    const opened = await run(async () => {
      const result = await actions.open().done
      if (round === started)
        opening.set(result.reply as HilosAccountDeletionOpening)
    })
    if (
      round !== started ||
      (step.get() === 'step-up' && !submitAvailable.get())
    ) {
      return
    }
    if (!opened) {
      step.set('refused')
      return
    }
    if (opening.get()?.channel == null) {
      showStartStep('explain')
      return
    }
    showStartStep(stepOfRecord(record.get(), opening.get()))
    following ??= subscribeSignal(record, follow)
  }

  /** Close this tab's window without changing the session's flow. */
  function finish(): void {
    round += 1
    step.set('closed')
    busy.set(false)
    opening.set(null)
    code.set('')
    refusal.set(null)
    hiddenTicket.set(null)
    replyResendAt.set(null)
    awaitingScheduledEcho.set(false)
    earlyCancel = null
    stepUp.dispose()
    startGuard.dispose()
    codeRecordGuard.dispose()
    cancelGuard.dispose()
    following?.()
    following = null
  }

  /** End the session's flow, then close this window on the server's answer. */
  async function discard(): Promise<void> {
    await codeRecordGuard.submit(
      () =>
        context.actions.dispatch(PROFILE_FLOW_CANCEL_ACTION, {
          operation: ACCOUNT_DELETION_OPERATION,
        }),
      finishOnSuccess,
    )
  }

  function runAction(handle: ActionHandle): Promise<boolean> {
    return run(async () => {
      await handle.done
    })
  }

  async function finishOnSuccess(handle: ActionHandle): Promise<boolean> {
    const started = round
    const accepted = await runAction(handle)
    if (accepted && round === started) finish()
    return accepted
  }

  /** The same success path serves a code and an account with no reachable address. */
  async function startDeletion(value: string): Promise<void> {
    const started = round
    let scheduled = false
    const accept = async (handle: ActionHandle): Promise<boolean> => {
      scheduled = await runAction(handle)
      return scheduled
    }
    await startGuard.submit(
      () => actions.start(value),
      async (handle) => {
        if (step.get() !== 'code') return accept(handle)
        await codeRecordGuard.submit(() => handle, accept)
        return scheduled
      },
    )
    if (!scheduled || round !== started) return
    awaitingScheduledEcho.set(!cancelGuard.open())
    step.set('in-progress')
  }

  function sendCode(
    handle: ActionHandle<HilosCodeSendReply>,
  ): Promise<boolean> {
    const started = round
    return run(async () => {
      const { reply } = await handle.done
      if (round === started && reply !== undefined) {
        replyResendAt.set(toLocal(reply.resendAt))
      }
    }, true)
  }

  return {
    step,
    stepUp,
    opening,
    code,
    busy,
    refusal,
    notice,
    submitAvailable,
    scheduledDeletion,
    sendProgress,
    resendAt,
    async open() {
      if (step.get() !== 'closed') return
      openedPage = pageIdentity.get()
      startGuard.start()
      codeRecordGuard.start()
      cancelGuard.start()
      if (cancelGuard.open()) {
        step.set('in-progress')
        return
      }
      opening.set(null)
      code.set('')
      refusal.set(null)
      hiddenTicket.set(null)
      replyResendAt.set(null)
      step.set('opening')
      busy.set(true)
      const started = round
      const verdict = await stepUp.open(ACCOUNT_DELETION_OPERATION)
      if (round !== started) return
      busy.set(false)
      if (verdict === 'skip') {
        await openSteps(started)
      } else {
        showStartStep('step-up')
      }
    },
    async confirmStepUp() {
      if (busy.get() || step.get() !== 'step-up' || !submitAvailable.get()) {
        return
      }
      busy.set(true)
      const started = round
      const confirmed = await stepUp.confirm()
      if (round !== started) return
      busy.set(false)
      if (confirmed && submitAvailable.get()) {
        await openSteps(started)
      }
    },
    async next() {
      if (busy.get() || step.get() !== 'explain' || !submitAvailable.get()) {
        return
      }
      if (opening.get()?.channel == null) {
        await startDeletion('')
        return
      }
      const started = round
      // A line of an earlier deletion window stays hidden until this send's own replaces it.
      hiddenTicket.set(reportedProgress.get()?.ticket ?? null)
      await sendCode(actions.sendCode())
      if (round === started) follow(record.get())
    },
    async sendAgain() {
      if (busy.get() || step.get() !== 'code' || !submitAvailable.get()) return
      code.set('')
      refusal.set(null)
      hiddenTicket.set(reportedProgress.get()?.ticket ?? null)
      await codeRecordGuard.submit(
        () => actions.sendCode(),
        async (handle) => {
          await sendCode(handle as ActionHandle<HilosCodeSendReply>)
          return false
        },
      )
    },
    async start() {
      if (busy.get() || step.get() !== 'code' || !submitAvailable.get()) {
        return
      }
      await startDeletion(code.get())
    },
    async cancel() {
      if (
        busy.get() ||
        step.get() !== 'in-progress' ||
        openedPage !== pageIdentity.get()
      ) {
        return
      }
      if (!awaitingScheduledEcho.get()) {
        await cancelGuard.submit(() => actions.cancel(), finishOnSuccess)
        return
      }

      // An acknowledged start belongs to this opening before its dates arrive.
      const handle = actions.cancel()
      earlyCancel = { handle, result: finishOnSuccess(handle) }
      const pending = earlyCancel
      await pending.result
      if (earlyCancel === pending) {
        earlyCancel = null
        await pending.holding
      }
    },
    close() {
      if (step.get() === 'closed') return
      // The modal also calls close on a page turn. Its listener may run first.
      if (
        openedPage === pageIdentity.get() &&
        step.get() === 'code' &&
        record.get() !== null &&
        notice.get() === null
      ) {
        void discard()
      } else {
        finish()
      }
    },
    follow() {
      if (stop.length > 0) return
      stop = [
        subscribeSignal(pageIdentity, () => {
          if (step.get() !== 'closed') finish()
        }),
        subscribeSignal(deletion, onState),
      ]
      onState()
    },
    dispose() {
      for (const off of stop.splice(0)) off()
      finish()
    },
  }
}

/**
 * The copy of the zone and its window (HIL-302). `{graceDays}`, `{days}` are
 * day phrases ({@link formatAccountDeletionDays}); `{date}`, `{requestedDate}`
 * calendar dates; `{destination}` the address the code went to.
 */
export const HILOS_ACCOUNT_DELETION_COPY = {
  zoneTitle: 'Delete account',
  zoneText:
    'Starts a deletion with a grace period. You can stop it until the period is over; after that it cannot be undone.',
  zoneButton: 'Delete my account…',
  scheduledTitle: 'Account deletion scheduled',
  scheduledText: 'Your account will be deleted on {date} — {days} left.',
  scheduledButton: 'Keep my account…',
  title: 'Delete your account',
  steps: ['What will happen', 'Confirm with a code'],
  explainErase: 'After {graceDays} your account and data are erased for good',
  explainProviders: 'Sign-in through providers is revoked',
  explainSubscriptions: 'Active subscriptions have to be canceled separately',
  explainChangeMind: 'You can change your mind until the period is over.',
  continue: 'Continue',
  codeSent:
    'We sent a code to {destination}. The deletion starts only after you enter it.',
  codeLabel: 'Code',
  start: 'Start deletion',
  cancel: 'Cancel',
  progressTitle: 'Deletion in progress',
  progressLead: 'Your account will be deleted in {days}',
  progressText:
    'On {date}. Requested on {requestedDate}. Until then everything works as usual.',
  close: 'Close',
  keep: 'Keep my account',
  alreadyScheduled: 'Account deletion is already scheduled.',
  alreadyCanceled: 'Account deletion was already canceled.',
  stepCanceled: 'This confirmation step was canceled elsewhere.',
} as const
