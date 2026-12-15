import { expect, vi } from 'vitest'

import {
  type WireContractProof,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import { type ActionHandle } from '../../../src/connection/actionLifecycle.js'
import {
  sessionActionProof,
  type SessionActionSender,
} from '../../wireContract/sessionActionProof.js'

/** Capture the handle passed by a form and let its save follow the real reply. */
export function submitCountryForm(
  submit: (run: HilosActionRun) => Promise<void>,
): ActionHandle {
  const run = vi.fn((handle: ActionHandle) =>
    handle.done.then(
      () => true,
      () => false,
    ),
  )
  void submit(run)
  expect(run).toHaveBeenCalledOnce()
  return run.mock.calls[0]![0]
}

interface ActionReplies {
  action: string
  message: string
  reason: string
  reply?: unknown
  errorCode?: string
}

/** Exercise the same pending action in each of the sample's three cases. */
export function countryActionProofs(
  send: SessionActionSender,
  prefix = '',
  expected?: ActionReplies,
) {
  const answered =
    (success: boolean): WireContractProof =>
    async (sample) => {
      const frame = sample.frame
      const data = frame.data as WireJsonObject
      const replies = expected ?? {
        action: data.action as string,
        message: data.message as string,
        reason: data.reason as string,
        reply: data.reply,
        errorCode: data.errorCode as string | undefined,
      }
      const received = vi.fn()
      let requestId: string | undefined
      const proof = sessionActionProof(
        async (context) => {
          context.connection.on(
            success ? 'actionSuccess' : 'actionError',
            received,
          )
          const handle = await send(context)
          requestId = handle.requestId
          return handle
        },
        success
          ? { message: replies.message, reply: replies.reply }
          : {
              action: replies.action,
              reason: replies.reason,
              errorCode: replies.errorCode,
            },
      )

      await proof(sample)
      expect(requestId).toBe(frame.requestId)
      expect(received).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({ action: replies.action, requestId }),
      )
    }
  return {
    [`${prefix}request`]: sessionActionProof(send),
    [`${prefix}saved`]: answered(true),
    [`${prefix}refused`]: answered(false),
  }
}
