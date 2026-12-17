import { describe, expect, it, vi } from 'vitest'
import {
  ActionError,
  type ActionHandle,
  type HilosConnectionBundle,
} from '@hilos/core/base'

import {
  readWireContract,
  type WireContractCase,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import {
  expectSettledAsCase,
  openWireSocket,
  type WireAnswer,
} from '../../../../../../framework/frontend/core/test/wireContract/wireSocket.js'
import {
  sendBotCreate,
  sendBotDelete,
  sendBotUpdate,
  type BotInput,
} from '../../../src/views/AdminBots/adminBotsActions.js'

// The chat's connection singleton, swapped for a fresh real connection per case: a
// tracked action mints its request id per connection, and every sample answers "1".
const wire = vi.hoisted(() => ({
  bundle: undefined as Pick<HilosConnectionBundle, 'actions'> | undefined,
}))
vi.mock('../../../src/bootstrap/connection.js', () => ({
  get actions() {
    return wire.bundle?.actions
  },
}))

// The test's own address goes through a local: under a DOM environment Vite rewrites
// `new URL('<literal>', import.meta.url)` into the address its server serves the file
// at, and the sample reader opens file URLs only.
const testFile = import.meta.url

/** Home of the chat's wire contract samples. */
const SAMPLES = new URL('../../../../tests/wire-contracts/', testFile)

/** The bot every create and update case sends. */
const helperBot: BotInput = {
  name: 'Helper Bot',
  description: 'Answers questions about the chat',
  style: 'friendly',
  topics: 'help',
  personality: 'patient',
  active: true,
}

/**
 * Open a fresh real connection behind the chat's singleton over a test socket.
 *
 * @returns The socket the connection writes to and a way to close it.
 */
function connect(): Pick<
  ReturnType<typeof openWireSocket>,
  'socket' | 'close'
> {
  const opened = openWireSocket()
  wire.bundle = opened

  return opened
}

/**
 * Send one action and check its frame against the request case.
 *
 * @param contractCase Browser case of the sample.
 * @param send The chat's own sender of the action.
 */
async function sends(
  contractCase: WireContractCase,
  send: () => ActionHandle,
): Promise<void> {
  const { socket, close } = connect()
  const { done } = send()
  try {
    contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
  } finally {
    close()
  }
  // Closing the connection settles the request no answer followed.
  await expect(done).rejects.toBeInstanceOf(ActionError)
}

/**
 * Send one action, answer it with the case's frame, and check how it settled.
 *
 * @param contractCase Answer case of the sample.
 * @param answer The answer the case stands for.
 * @param send The chat's own sender of the action.
 */
async function settles(
  contractCase: WireContractCase,
  answer: WireAnswer,
  send: () => ActionHandle,
): Promise<void> {
  const { socket, close } = connect()
  try {
    const handle = send()
    socket.emit('message', { data: contractCase.text })
    await expectSettledAsCase(handle.done, contractCase, answer)
  } finally {
    close()
  }
}

describe('bots admin actions', () => {
  it('sends a bot create and settles its answers by their wire contract sample', async () => {
    const create = () => sendBotCreate(helperBot)

    await readWireContract('action/bot_create.json', SAMPLES).prove({
      request: (contractCase) => sends(contractCase, create),
      created: (contractCase) => settles(contractCase, 'success', create),
      refused: (contractCase) => settles(contractCase, 'refused', create),
    })
  })

  it('sends a bot update, an empty field as an empty string, and settles its answers by their wire contract sample', async () => {
    const update = () =>
      sendBotUpdate(7, { ...helperBot, description: null, active: false })

    await readWireContract('action/bot_update.json', SAMPLES).prove({
      request: (contractCase) => sends(contractCase, update),
      saved: (contractCase) => settles(contractCase, 'success', update),
      refused: (contractCase) => settles(contractCase, 'refused', update),
    })
  })

  it('sends a bot delete and settles its answers by their wire contract sample', async () => {
    const remove = () => sendBotDelete(7)

    await readWireContract('action/bot_delete.json', SAMPLES).prove({
      request: (contractCase) => sends(contractCase, remove),
      deleted: (contractCase) => settles(contractCase, 'success', remove),
      refused: (contractCase) => settles(contractCase, 'refused', remove),
    })
  })
})
