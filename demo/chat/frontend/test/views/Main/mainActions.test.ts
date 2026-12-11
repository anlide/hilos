import { beforeEach, describe, expect, it, vi } from 'vitest'

import {
  readWireContract,
  type WireJsonObject,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import {
  messageError,
  sendChatMessage,
} from '../../../src/views/Main/mainActions.js'

// The chat's connection singleton, built for real over a test socket: the message
// error the composer reads is bound to its action-error store when the module loads.
const wire = await vi.hoisted(async () => {
  const { createHilosConnection } =
    await vi.importActual<typeof import('@hilos/core/base')>('@hilos/core/base')
  const { Socket: TestSocket } = await vi.importActual<
    typeof import('../../../../../../framework/frontend/core/test/status/fixtures.js')
  >('../../../../../../framework/frontend/core/test/status/fixtures.js')
  const socket = new TestSocket()

  return {
    socket,
    bundle: createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    }),
  }
})
vi.mock('../../../src/bootstrap/connection.js', () => wire.bundle)

// The test's own address goes through a local: under a DOM environment Vite rewrites
// `new URL('<literal>', import.meta.url)` into the address its server serves the file
// at, and the sample reader opens file URLs only.
const testFile = import.meta.url

/** Home of the chat's wire contract samples. */
const SAMPLES = new URL('../../../../tests/wire-contracts/', testFile)

beforeEach(() => {
  wire.bundle.connection.connect()
  wire.socket.emit('open')

  return () => wire.bundle.connection.close()
})

describe('chat message action', () => {
  it('sends a message untracked and shows its refusal by their wire contract sample', async () => {
    await readWireContract('action/message.json', SAMPLES).prove({
      request: (contractCase) => {
        expect(sendChatMessage('Hello, chat', [])).toBe(true)
        contractCase.expectSent(String(wire.socket.send.mock.lastCall?.[0]))
      },
      refused: (contractCase) => {
        const data = contractCase.frame.data as WireJsonObject
        sendChatMessage('   ', [])
        expect(messageError.get()).toBeNull()

        wire.socket.emit('message', { data: contractCase.text })

        expect(messageError.get()).toBe(data.reason)
      },
    })
  })
})
