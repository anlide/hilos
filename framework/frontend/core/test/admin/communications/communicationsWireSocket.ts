import { expect, vi } from 'vitest'

import { PAGE_SIGNAL_SCHEMAS } from '../../../src/subscription/bindPageScope.js'
import {
  sessionActionProof,
  unansweredRequestProof,
  type SessionActionSender,
} from '../../wireContract/sessionActionProof.js'
import {
  type WireContractProof,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

/**
 * Prove a request and that the action, left unanswered, fails once its socket closes.
 *
 * @param submit The SDK call under proof.
 */
export function sendsCommunicationsRequest(
  submit: SessionActionSender,
): WireContractProof {
  return unansweredRequestProof(submit, PAGE_SIGNAL_SCHEMAS)
}

/**
 * Settle the action with the sample and check the envelope its listener received.
 *
 * @param submit The SDK call under proof.
 * @param action The action the answer names.
 * @param success Whether the sample is a success or a refusal.
 * @param reply The result the caller is settled with.
 * @param data The answer's data beside its action and request id.
 */
function receivesCommunicationsAnswer(
  submit: SessionActionSender,
  action: string,
  success: boolean,
  reply: Parameters<typeof sessionActionProof>[1],
  data: WireJsonObject,
): WireContractProof {
  return async (wire) => {
    const received = vi.fn()
    let requestId: string | undefined
    await sessionActionProof(
      async (context) => {
        context.connection.on(
          success ? 'actionSuccess' : 'actionError',
          received,
        )
        const handle = await submit(context)
        requestId = handle.requestId
        return handle
      },
      reply,
      PAGE_SIGNAL_SCHEMAS,
    )(wire)
    expect(requestId).toBe('1')
    expect(received).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({
        action,
        requestId,
        envelope: {
          type: success ? 'action_success' : 'action_error',
          outcome: success ? 'success' : 'fail',
          requestId,
          data: { action, requestId, ...data },
        },
      }),
    )
  }
}

export function receivesCommunicationsSuccess(
  submit: SessionActionSender,
  action: string,
  message?: string,
): WireContractProof {
  return receivesCommunicationsAnswer(
    submit,
    action,
    true,
    { message, reply: undefined },
    message === undefined ? {} : { message },
  )
}

export function receivesCommunicationsRefusal(
  submit: SessionActionSender,
  action: string,
  reason: string,
): WireContractProof {
  return receivesCommunicationsAnswer(
    submit,
    action,
    false,
    { action, reason, errorCode: undefined },
    { reason },
  )
}
