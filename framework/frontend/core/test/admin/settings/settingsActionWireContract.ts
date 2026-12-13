import { expect } from 'vitest'

import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import {
  FIELD_DATA,
  FIELD_REQUEST_ID,
} from '../../../src/protocol/constants.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { Socket } from '../../status/fixtures.js'
import {
  type WireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

interface SettingsActionScenario {
  readonly send: (context: {
    connection: HilosConnection
    actions: ActionLifecycle
    scopes: ScopeManager
  }) => ActionHandle
  readonly outcome:
    { readonly message: string | undefined } | { readonly refusal: string }
}

export async function proveSettingsAction(
  contract: WireContract,
  action: string,
  scenarios: Record<string, SettingsActionScenario>,
): Promise<void> {
  const proofs: Record<string, (sample: WireContractCase) => Promise<void>> = {}

  for (const [name, { send, outcome }] of Object.entries(scenarios)) {
    const run = async (sample: WireContractCase, receiveReply: boolean) => {
      const socket = new Socket()
      const connection = new HilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const actions = new ActionLifecycle(connection)
      connection.connect()
      socket.emit('open')

      const handle = send({ connection, actions, scopes: new ScopeManager() })
      const done = handle.done.then(
        (result) => ({ result }),
        (error: unknown) => ({ error }),
      )
      try {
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

        // A reply the connection did not accept will settle as disconnected here.
        connection.close()
        if ('refusal' in outcome) {
          const settled = await done
          expect(settled).toHaveProperty('error', expect.any(ActionError))
          expect(settled).toMatchObject({
            error: {
              action,
              outcome: 'fail',
              message: outcome.refusal,
              errorType: undefined,
              errorDetail: undefined,
              errorCode: undefined,
            },
          })
        } else {
          expect(await done).toEqual({
            result: { message: outcome.message, reply: undefined },
          })
        }
      } finally {
        connection.close()
      }
    }

    proofs[`${name}-request`] = (sample) => run(sample, false)
    proofs[name] = (sample) => run(sample, true)
  }

  await contract.prove(proofs)
}
