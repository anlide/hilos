import { expect, vi } from 'vitest'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import {
  ActionError,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import {
  FIELD_DATA,
  FIELD_REQUEST_ID,
} from '../../../src/protocol/constants.js'
import { type Socket } from '../../status/fixtures.js'
import {
  type WireContract,
  type WireContractProof,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

interface RuleActionScenario {
  readonly send: (run: HilosActionRun) => {
    readonly socket: Socket
    readonly close: () => void
    readonly finished: Promise<unknown>
  }
  readonly outcome: { readonly message: string } | { readonly refusal: string }
}

export async function proveModerationRuleAction(
  contract: WireContract,
  action: string,
  scenarios: Record<'refused' | 'saved', RuleActionScenario>,
): Promise<void> {
  const proofs: Record<string, WireContractProof> = {}
  for (const [name, { send, outcome }] of Object.entries(scenarios)) {
    const runCase =
      (receiveReply: boolean): WireContractProof =>
      async (sample) => {
        const run = vi.fn(async (handle: ActionHandle) => {
          return handle.done.then(
            () => true,
            () => false,
          )
        })
        const { socket, close, finished } = send(run)
        try {
          expect(run).toHaveBeenCalledTimes(1)
          const handle = run.mock.calls[0][0]
          expect(handle.sent).toBe(true)
          const sent = String(socket.send.mock.lastCall?.[0])
          const request = JSON.parse(sent) as WireJsonObject
          expect(request[FIELD_REQUEST_ID]).toBe(handle.requestId)

          if (!receiveReply) {
            sample.expectSent(sent)
            return
          }

          expect(sample.frame[FIELD_REQUEST_ID]).toBe(handle.requestId)
          const data = sample.frame[FIELD_DATA] as WireJsonObject
          expect(data[FIELD_REQUEST_ID]).toBe(handle.requestId)
          socket.emit('message', { data: sample.text })
          // A dropped reply becomes a disconnect, giving a synchronous end to the case.
          close()
          if ('refusal' in outcome) {
            await expect(handle.done).rejects.toBeInstanceOf(ActionError)
            await expect(handle.done).rejects.toMatchObject({
              action,
              outcome: 'fail',
              message: outcome.refusal,
            })
          } else {
            await expect(handle.done).resolves.toEqual({
              message: outcome.message,
              reply: undefined,
            })
          }
        } finally {
          close()
          await finished
        }
      }
    proofs[`${name}-request`] = runCase(false)
    proofs[name] = runCase(true)
  }

  await contract.prove(proofs)
}
