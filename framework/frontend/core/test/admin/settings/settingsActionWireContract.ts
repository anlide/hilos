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
  type WireContractProof,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

/** One opening of a scenario: the socket it records and the handle it sent. */
interface ActionScenarioRun {
  readonly socket: Socket
  readonly handle: ActionHandle
  readonly close: () => void
  readonly finished?: Promise<unknown>
}

type ActionScenarioOutcome =
  { readonly message: string | undefined } | { readonly refusal: string }

interface ActionScenario {
  readonly open: () => ActionScenarioRun
  readonly outcome: ActionScenarioOutcome
}

/**
 * Prove each scenario's request as `<name>-request` and settle its real
 * handle with the sample's `<name>` answer, each on a fresh opening.
 *
 * @param contract Wire sample for the action.
 * @param action Name the refusal must report.
 * @param scenarios Openings and their expected outcomes by case name.
 */
export async function proveActionScenarios(
  contract: WireContract,
  action: string,
  scenarios: Record<string, ActionScenario>,
): Promise<void> {
  const proofs: Record<string, WireContractProof> = {}

  for (const [name, { open, outcome }] of Object.entries(scenarios)) {
    const runCase =
      (receiveReply: boolean): WireContractProof =>
      async (sample) => {
        const { socket, handle, close, finished } = open()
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
          close()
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
          close()
          await finished
        }
      }
    proofs[`${name}-request`] = runCase(false)
    proofs[name] = runCase(true)
  }

  await contract.prove(proofs)
}

interface SettingsActionScenario {
  readonly send: (context: {
    connection: HilosConnection
    actions: ActionLifecycle
    scopes: ScopeManager
  }) => ActionHandle
  readonly outcome: ActionScenarioOutcome
}

export async function proveSettingsAction(
  contract: WireContract,
  action: string,
  scenarios: Record<string, SettingsActionScenario>,
): Promise<void> {
  const openings: Record<string, ActionScenario> = {}
  for (const [name, { send, outcome }] of Object.entries(scenarios)) {
    const open = (): ActionScenarioRun => {
      const socket = new Socket()
      const connection = new HilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const actions = new ActionLifecycle(connection)
      connection.connect()
      socket.emit('open')
      const handle = send({ connection, actions, scopes: new ScopeManager() })

      return { socket, handle, close: () => connection.close() }
    }
    openings[name] = { open, outcome }
  }

  await proveActionScenarios(contract, action, openings)
}
