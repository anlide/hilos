import { describe, expect, it } from 'vitest'

import { authConvergeSignalSchema } from '../../src/auth/authConvergeSignals.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { Socket } from '../status/fixtures.js'
import { readWireContract } from '../wireContract/wireContract.js'

const converge = {
  acceptKey: 'waiting-tab',
  identifier: 'ada@example.com',
  step: 'identifier',
  intent: 'login',
  code: 'identifier_taken',
}

describe('auth converge message', () => {
  it('preserves arbitrary server words beside the reason and target', () => {
    const frame = {
      ...converge,
      message: 'A server-authored notice with Unicode: déjà vu.',
    }
    expect(authConvergeSignalSchema.parse(frame)).toEqual(frame)
  })

  it('requires explicit null words while still allowing omitted code', () => {
    const quiet = {
      acceptKey: 'waiting-tab',
      identifier: 'ada@example.com',
      step: 'done',
      intent: 'register',
      message: null,
    }
    expect(authConvergeSignalSchema.parse(quiet)).toEqual({
      ...quiet,
      code: null,
    })
  })

  it('reads both converge notices through the connection', async () => {
    const socket = new Socket()
    const { connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const received: Pick<ProjectSignal, 'type' | 'data'>[] = []
    connection.on('projectSignal', ({ type, data }) => {
      received.push({ type, data })
    })
    connection.connect()
    socket.emit('open')

    try {
      await readWireContract('frame/hilos_auth_converge.json').prove({
        'with-message': (sample) => {
          socket.emit('message', { data: sample.text })
          expect(received.splice(0)).toEqual([
            {
              type: 'hilos_auth_converge',
              data: {
                ...converge,
                message:
                  'A notice chosen by the server, including Unicode: déjà vu.',
              },
            },
          ])
        },
        'quiet-move': (sample) => {
          socket.emit('message', { data: sample.text })
          expect(received.splice(0)).toEqual([
            {
              type: 'hilos_auth_converge',
              data: {
                acceptKey: 'waiting-tab',
                identifier: 'ada@example.com',
                step: 'done',
                intent: 'register',
                message: null,
                code: null,
              },
            },
          ])
        },
      })
    } finally {
      connection.close()
    }
  })

  it('rejects a missing message', () => {
    expect(authConvergeSignalSchema.safeParse(converge).success).toBe(false)
  })

  it.each([undefined, 42, false, [], {}])(
    'rejects a message of the wrong type: %j',
    (message) => {
      expect(
        authConvergeSignalSchema.safeParse({ ...converge, message }).success,
      ).toBe(false)
    },
  )
})
