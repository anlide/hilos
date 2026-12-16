import { afterEach, describe, expect, it } from 'vitest'
import {
  dispatchHilosContactsMove,
  HILOS_CONTACTS_BLOCK_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_MOVE_ACTION,
  hilosContactsMoveFocusTarget,
} from '../../../src/admin/contacts/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionResult,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

function setup() {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const rawSent: string[] = []
  const socket: WebSocketLike = {
    send: (text) => rawSent.push(String(text)),
    close: () => {},
    addEventListener: (name, listener) => listeners.set(name, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const actions = new ActionLifecycle(connection)
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.CONTACTS)
  const context = { scopes, actions }

  const outcomes: Array<{ result?: ActionResult; error?: unknown }> = []
  const run: HilosActionRun = async (handle) => {
    try {
      outcomes.push({ result: await handle.done })
      return true
    } catch (error) {
      outcomes.push({ error })
      return false
    }
  }

  connection.connect()
  listeners.get('open')?.({})
  cleanups.push(() => connection.close())

  return {
    connection,
    context,
    run,
    outcomes,
    rawSent,
    sent: () => rawSent.map((text) => JSON.parse(text) as WireJsonObject),
    emitMessage(text: string) {
      listeners.get('message')?.({ data: text })
    },
  }
}

describe('dispatchHilosContactsMove', () => {
  it('sends the block or contact step action with the row id and direction', async () => {
    const h = setup()

    const blockStep = dispatchHilosContactsMove(
      h.context,
      'block',
      4,
      'up',
      h.run,
    )
    const contactStep = dispatchHilosContactsMove(
      h.context,
      'contact',
      9,
      'down',
      h.run,
    )

    expect(h.sent().map(({ action, data }) => ({ action, data }))).toEqual([
      {
        action: HILOS_CONTACTS_BLOCK_MOVE_ACTION,
        data: { id: 4, direction: 'up' },
      },
      {
        action: HILOS_CONTACTS_CONTACT_MOVE_ACTION,
        data: { id: 9, direction: 'down' },
      },
    ])
    expect(HILOS_CONTACTS_BLOCK_MOVE_ACTION).toBe('hilos_contacts_block_move')
    expect(HILOS_CONTACTS_CONTACT_MOVE_ACTION).toBe(
      'hilos_contacts_contact_move',
    )

    for (const frame of h.sent()) {
      h.emitMessage(
        JSON.stringify({
          type: 'action_success',
          requestId: frame.requestId,
          outcome: 'success',
          data: { action: frame.action, requestId: frame.requestId },
        }),
      )
    }
    expect(await blockStep).toBe(true)
    expect(await contactStep).toBe(true)
  })

  it.each([
    ['up', false, false, 'up'],
    ['down', false, false, 'down'],
    ['up', true, false, 'down'],
    ['down', false, true, 'up'],
    ['up', true, true, null],
    ['down', true, true, null],
  ] as const)(
    'returns the focus after pressing %s (first %s, last %s) to %s',
    (pressed, isFirst, isLast, target) => {
      expect(hilosContactsMoveFocusTarget(pressed, isFirst, isLast)).toBe(
        target,
      )
    },
  )

  it.each([
    ['action/hilos_contacts_block_move.json', 'block', 1, 'down'],
    ['action/hilos_contacts_contact_move.json', 'contact', 1, 'up'],
  ] as const)(
    'matches every case of the wire contract sample %s',
    async (sample, kind, id, direction) => {
      const contract = readWireContract(sample)
      const send = () => {
        const h = setup()
        const step = dispatchHilosContactsMove(
          h.context,
          kind,
          id,
          direction,
          h.run,
        )

        return { h, step, sentText: h.rawSent.at(-1)! }
      }

      await contract.prove({
        request: async (contractCase) => {
          const { h, step, sentText } = send()
          try {
            contractCase.expectSent(sentText)
          } finally {
            h.connection.close()
          }
          expect(await step).toBe(false)
        },
        reply: async (contractCase) => {
          const { h, step, sentText } = send()
          const parsed = JSON.parse(sentText) as WireJsonObject
          expect(contractCase.frame.requestId).toBe(parsed.requestId)
          h.emitMessage(contractCase.text)
          expect(await step).toBe(true)
          expect(h.outcomes).toEqual([
            { result: { message: undefined, reply: undefined } },
          ])
        },
        refused: async (contractCase) => {
          const { h, step, sentText } = send()
          const parsed = JSON.parse(sentText) as WireJsonObject
          const reason = (contractCase.frame.data as WireJsonObject).reason
          expect(contractCase.frame.requestId).toBe(parsed.requestId)
          h.emitMessage(contractCase.text)
          expect(await step).toBe(false)
          expect(h.outcomes[0]?.error).toBeInstanceOf(ActionError)
          expect(h.outcomes[0]?.error).toMatchObject({
            action: parsed.action,
            outcome: 'fail',
            message: reason,
          })
        },
      })
    },
  )
})
