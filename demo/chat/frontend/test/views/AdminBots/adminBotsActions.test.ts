import { describe, expect, it, vi } from 'vitest'
import {
  ActionError,
  createHilosConnection,
  type ActionHandle,
  type HilosConnectionBundle,
} from '@hilos/core/base'

import { Socket } from '../../../../../../framework/frontend/core/test/status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import {
  sendBotCreate,
  sendBotDelete,
  sendBotUpdate,
  type BotInput,
} from '../../../src/views/AdminBots/adminBotsActions.js'

// The chat's connection singleton, swapped for a fresh real connection per case: a
// tracked action mints its request id per connection, and every sample answers "1".
const wire = vi.hoisted(() => ({
  bundle: undefined as HilosConnectionBundle | undefined,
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
function connect(): { socket: Socket; close: () => void } {
  const socket = new Socket()
  const bundle = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  wire.bundle = bundle
  bundle.connection.connect()
  socket.emit('open')

  return { socket, close: () => bundle.connection.close() }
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
 * Send one action, answer it with the case's frame, and take how it settled.
 *
 * @param contractCase Server case of the sample.
 * @param send The chat's own sender of the action.
 * @returns The settled result, or the error it was rejected with.
 */
async function answer(
  contractCase: WireContractCase,
  send: () => ActionHandle,
): Promise<{ result?: unknown; error?: unknown }> {
  const { socket, close } = connect()
  try {
    const handle = send()
    socket.emit('message', { data: contractCase.text })

    return await handle.done.then(
      (result) => ({ result }),
      (error: unknown) => ({ error }),
    )
  } finally {
    close()
  }
}

/**
 * Check that an answer settles the action with the case's success sentence.
 *
 * @param contractCase Success case of the sample.
 * @param send The chat's own sender of the action.
 */
async function succeeds(
  contractCase: WireContractCase,
  send: () => ActionHandle,
): Promise<void> {
  const data = contractCase.frame.data as WireJsonObject
  expect(await answer(contractCase, send)).toEqual({
    result: { message: data.message, reply: data.reply },
  })
}

/**
 * Check that an answer rejects the action with the case's reason.
 *
 * @param contractCase Refusal case of the sample.
 * @param send The chat's own sender of the action.
 */
async function isRefused(
  contractCase: WireContractCase,
  send: () => ActionHandle,
): Promise<void> {
  const data = contractCase.frame.data as WireJsonObject
  const { error } = await answer(contractCase, send)
  expect(error).toBeInstanceOf(ActionError)
  const { action, outcome, message, errorType, errorDetail, errorCode } =
    error as ActionError
  expect({
    action,
    outcome,
    message,
    errorType,
    errorDetail,
    errorCode,
  }).toEqual({
    action: data.action,
    outcome: contractCase.frame.outcome,
    message: data.reason,
    errorType: data.errorType,
    errorDetail: data.errorDetail,
    errorCode: data.errorCode,
  })
}

describe('bots admin actions', () => {
  it('sends a bot create and settles its answers by their wire contract sample', async () => {
    const create = () => sendBotCreate(helperBot)

    await readWireContract('action/bot_create.json', SAMPLES).prove({
      request: (contractCase) => sends(contractCase, create),
      created: (contractCase) => succeeds(contractCase, create),
      refused: (contractCase) => isRefused(contractCase, create),
    })
  })

  it('sends a bot update, an empty field as an empty string, and settles its answers by their wire contract sample', async () => {
    const update = () =>
      sendBotUpdate(7, { ...helperBot, description: null, active: false })

    await readWireContract('action/bot_update.json', SAMPLES).prove({
      request: (contractCase) => sends(contractCase, update),
      saved: (contractCase) => succeeds(contractCase, update),
      refused: (contractCase) => isRefused(contractCase, update),
    })
  })

  it('sends a bot delete and settles its answers by their wire contract sample', async () => {
    const remove = () => sendBotDelete(7)

    await readWireContract('action/bot_delete.json', SAMPLES).prove({
      request: (contractCase) => sends(contractCase, remove),
      deleted: (contractCase) => succeeds(contractCase, remove),
      refused: (contractCase) => isRefused(contractCase, remove),
    })
  })
})
