import { z } from 'zod'

import {
  CODE_SEND_PURPOSE_STEP_UP,
  codeSendReplySchema,
  hilosCodeSendProgressFor,
  type CodeSendProgress,
  type HilosCodeSendReply,
} from './authSendProgress.js'
import {
  ActionError,
  type ActionHandle,
  type ActionLifecycle,
} from '../connection/actionLifecycle.js'
import { hilosPageTurn } from '../routing/pageTurn.js'
import { toLocal } from '../session/serverClock.js'
import { getPasskey, type PasskeyRequestOptions } from './passkey.js'
import { hilosStepUpConfirmed } from './stepUpConfirmed.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
  type WritableSignal,
} from '../state/signal.js'
import { hilosToasts } from '../state/toasts.js'

export const HILOS_STEP_UP_START_ACTION = 'hilos_step_up_start'
export const HILOS_STEP_UP_CONFIRM_ACTION = 'hilos_step_up_confirm'

export type HilosStepUpMethod =
  'second_factor' | 'password' | 'email_code' | 'sms_code' | 'passkey'

export interface HilosStepUpOpening {
  readonly required: boolean
  readonly purpose: string
  readonly method?: HilosStepUpMethod
  readonly destination?: string
  readonly signedChallenge?: string
  readonly publicKeyOptions?: PasskeyRequestOptions
  readonly send?: HilosCodeSendReply
}

const openingSchema = z.object({
  required: z.boolean(),
  purpose: z.string(),
  method: z
    .enum(['second_factor', 'password', 'email_code', 'sms_code', 'passkey'])
    .optional(),
  destination: z.string().optional(),
  signedChallenge: z.string().optional(),
  publicKeyOptions: z.custom<PasskeyRequestOptions>().optional(),
  send: codeSendReplySchema.optional(),
})

export interface HilosStepUpAnswer {
  readonly method: HilosStepUpMethod
  readonly code: string
  readonly backupCode: boolean
  readonly password: string
  readonly passkey: Record<string, unknown> | null
}

export interface HilosStepUpActions {
  start(operation: string): ActionHandle<HilosStepUpOpening>
  confirm(
    operation: string,
    answer: HilosStepUpAnswer,
  ): ReturnType<ActionLifecycle['dispatch']>
}

export function createHilosStepUpActions(
  actions: ActionLifecycle,
): HilosStepUpActions {
  return {
    start(operation) {
      return actions.dispatch(
        HILOS_STEP_UP_START_ACTION,
        { operation },
        { replySchema: openingSchema },
      )
    },
    confirm(operation, answer) {
      return actions.dispatch(HILOS_STEP_UP_CONFIRM_ACTION, {
        operation,
        ...answer,
      })
    },
  }
}

/**
 * What opening a step answers: no step is needed, the step asks, or the
 * operation is refused before its own form begins.
 */
export type HilosStepUpOpenOutcome = 'skip' | 'ask' | 'refused'

export interface HilosStepUpStep {
  readonly opening: ReadonlySignal<HilosStepUpOpening | null>
  readonly code: WritableSignal<string>
  readonly password: WritableSignal<string>
  readonly backupCode: WritableSignal<boolean>
  readonly busy: ReadonlySignal<boolean>
  readonly refusal: ReadonlySignal<string | null>
  /** The session line of this identity confirmation, hidden while another code is ordered. */
  readonly sendProgress: ReadonlySignal<CodeSendProgress | null>
  /** Local-scale moment another code may be requested. */
  readonly resendAt: ReadonlySignal<number | null>
  open(operation: string): Promise<HilosStepUpOpenOutcome>
  /** Request the same operation's code again without resetting the confirmation step. */
  sendAgain(): Promise<void>
  confirm(): Promise<boolean>
}

export const HILOS_STEP_UP_COPY = {
  title: "Confirm it's you",
  secondFactor: 'To {purpose}, enter the code from your authenticator app.',
  codeHint: 'Six digits, they change every 30 seconds.',
  useBackup: 'Use a backup code',
  useApp: 'Use the app code',
  password: 'To {purpose}, enter your password.',
  code: 'To {purpose}, we sent a code to {destination}.',
  passkey: 'To {purpose}, confirm with your device key.',
  passkeyNotConfirmed: 'The device key was not confirmed',
  confirm: 'Confirm',
  cancel: 'Cancel',
} as const

function actionMessage(error: unknown): string {
  return error instanceof ActionError ? error.message : 'The action failed.'
}

/**
 * Create the "Confirm it's you" step a window stands on before its protected
 * operation.
 *
 * The step passes in three ways: its own Confirm succeeds; Send again finds the
 * operation already confirmed; or another tab of the same browser session
 * confirms it while this step is asking (HIL-1330). The last two go through
 * `onPassed`, and the third one silently — the step clears none of its fields.
 * It listens for the session's confirmation frame only while it asks: from an
 * opening answered "required" until it passes, or until the next open. While
 * the step's own request is in flight — the opening, Send again, Confirm — a
 * frame is ignored and the request's answer decides.
 *
 * The step follows the page its window stands on (HIL-2657): from an open until
 * the page turns or the step is disposed, a turn ends the opening as the next
 * open does — the request in flight no longer marks the step busy and the step
 * stops listening. The answer of an opening that has ended — by a turn, the
 * next open or disposal — writes nothing into the step; its refusal reaches the
 * person as a toast with the words the step would have shown.
 *
 * @param actions The step-up actions of the application's connection.
 * @param onPassed The window's continuation when the operation turns out
 *   confirmed without its own Confirm — by Send again finding it confirmed, or
 *   by another tab of the session confirming it. A window that has closed
 *   meanwhile must make it a no-op.
 * @param canContinue Whether the target of the current opening still permits
 *   sending proof or applying a successful Send again reply.
 */
export function createHilosStepUpStep(
  actions: HilosStepUpActions,
  onPassed?: () => void | Promise<void>,
  canContinue?: () => boolean,
): HilosStepUpStep & { dispose(): void } {
  const opening = createSignal<HilosStepUpOpening | null>(null)
  const code = createSignal('')
  const password = createSignal('')
  const backupCode = createSignal(false)
  const busy = createSignal(false)
  const refusal = createSignal<string | null>(null)
  const reportedProgress = hilosCodeSendProgressFor(CODE_SEND_PURPOSE_STEP_UP)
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
  let operation: string | null = null
  // Bumped by every open, by a page turn and by disposal: a repeated send whose
  // answer comes back after the step was opened again for another operation
  // must not write over it.
  let round = 0
  // The session's confirmation frame, heard only while the step asks. A frame
  // already held when listening starts is not one: it may have expired since.
  let listening: Unsubscribe | null = null
  const stopListening = (): void => {
    listening?.()
    listening = null
  }
  const listen = (): void => {
    stopListening()
    listening = subscribeSignal(hilosStepUpConfirmed, (frame) => {
      if (
        frame === null ||
        busy.get() ||
        operation === null ||
        !frame.operations.includes(operation)
      )
        return
      stopListening()
      void onPassed?.()
    })
  }
  // The page turn, heard from an open until it turns once or the step is
  // disposed: the window the step stands in has closed with the page.
  let turns: Unsubscribe | null = null
  const stopTurns = (): void => {
    turns?.()
    turns = null
  }
  const turnAway = (): void => {
    stopTurns()
    round += 1
    stopListening()
    busy.set(false)
  }
  /**
   * Tell the person the refusal of an opening that has ended: the window it was
   * sent from shows nothing any more.
   *
   * @param message The words the step would have shown.
   */
  const refuseLate = (message: string): void => {
    hilosToasts.push(message, { severity: 'error' })
  }

  return {
    opening,
    code,
    password,
    backupCode,
    busy,
    refusal,
    sendProgress,
    resendAt,
    async open(nextOperation) {
      stopListening()
      const started = ++round
      turns ??= subscribeSignal(hilosPageTurn, turnAway)
      operation = nextOperation
      code.set('')
      password.set('')
      backupCode.set(false)
      busy.set(true)
      refusal.set(null)
      // The line of an earlier confirmation stays hidden until this one's own
      // send replaces it; every operation shares the step-up purpose.
      hiddenTicket.set(reportedProgress.get()?.ticket ?? null)
      replyResendAt.set(null)
      try {
        const result = await actions.start(nextOperation).done
        if (round !== started) return 'refused'
        const next = result.reply as HilosStepUpOpening
        opening.set(next)
        if (next.send !== undefined)
          replyResendAt.set(toLocal(next.send.resendAt))
        if (next.required) listen()

        return next.required ? 'ask' : 'skip'
      } catch (error) {
        if (round !== started) {
          refuseLate(actionMessage(error))
          return 'refused'
        }
        hiddenTicket.set(null)
        opening.set(null)
        refusal.set(actionMessage(error))

        return 'refused'
      } finally {
        if (round === started) busy.set(false)
      }
    },
    async sendAgain() {
      const current = opening.get()
      if (
        operation === null ||
        busy.get() ||
        (current?.method !== 'email_code' && current?.method !== 'sms_code')
      )
        return
      const started = round
      code.set('')
      refusal.set(null)
      hiddenTicket.set(reportedProgress.get()?.ticket ?? null)
      busy.set(true)
      let passed = false
      try {
        const result = await actions.start(operation).done
        if (round !== started || canContinue?.() === false) return
        const next = result.reply as HilosStepUpOpening
        opening.set(next)
        if (next.send !== undefined)
          replyResendAt.set(toLocal(next.send.resendAt))
        passed = !next.required
      } catch (error) {
        if (round !== started) {
          refuseLate(actionMessage(error))
          return
        }
        hiddenTicket.set(null)
        refusal.set(actionMessage(error))
      } finally {
        if (round === started) busy.set(false)
      }
      if (!passed) return
      stopListening()
      await onPassed?.()
    },
    async confirm() {
      const current = opening.get()
      if (operation === null || current?.method === undefined || busy.get()) {
        return false
      }

      if (
        (current.method === 'password' && password.get() === '') ||
        ((current.method === 'second_factor' ||
          current.method === 'email_code' ||
          current.method === 'sms_code') &&
          code.get().trim() === '')
      ) {
        return false
      }

      const started = round
      busy.set(true)
      refusal.set(null)
      try {
        let passkey: Record<string, unknown> | null = null
        if (current.method === 'passkey') {
          if (
            current.publicKeyOptions === undefined ||
            current.signedChallenge === undefined
          ) {
            refusal.set(HILOS_STEP_UP_COPY.passkeyNotConfirmed)
            return false
          }
          try {
            passkey = {
              signedChallenge: current.signedChallenge,
              ...(await getPasskey(current.publicKeyOptions)),
            }
          } catch {
            if (round !== started) {
              refuseLate(HILOS_STEP_UP_COPY.passkeyNotConfirmed)
              return false
            }
            refusal.set(HILOS_STEP_UP_COPY.passkeyNotConfirmed)
            return false
          }
        }

        if (
          round !== started ||
          operation === null ||
          canContinue?.() === false
        ) {
          return false
        }
        await actions.confirm(operation, {
          method: current.method,
          code: code.get(),
          backupCode: backupCode.get(),
          password: password.get(),
          passkey,
        }).done
        if (round !== started) return false
        stopListening()

        return true
      } catch (error) {
        if (round !== started) {
          refuseLate(actionMessage(error))
          return false
        }
        refusal.set(actionMessage(error))
        return false
      } finally {
        if (round === started) busy.set(false)
      }
    },
    dispose() {
      round += 1
      stopListening()
      stopTurns()
      operation = null
      code.set('')
      password.set('')
      opening.set(null)
      busy.set(false)
    },
  }
}
