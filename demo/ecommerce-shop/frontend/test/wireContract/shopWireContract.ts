import {
  ActionError,
  bindPageScope,
  type ActionHandle,
  type ActionResult,
  type HilosConnectionBundle,
  type ScopeManager,
} from '@hilos/core/base'
import { expect } from 'vitest'

import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../../../../framework/frontend/core/src/protocol/constants.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../../../../framework/frontend/core/test/wireContract/wireContract.js'
import { openWireSocket } from '../../../../../framework/frontend/core/test/wireContract/wireSocket.js'
import { pageEntityTypes } from '../../src/pages/entityTypes.js'

// Keep the sample home a file URL when Vite runs a case in a DOM environment.
const testFile = import.meta.url
const samples = new URL('../../../tests/wire-contracts/', testFile)

/** Open the shop's hand-written sample at the address named by the test. */
export function readShopWireContract(path: string) {
  return readWireContract(path, samples)
}

let activeBundle:
  Pick<HilosConnectionBundle, 'actions' | 'connection'> | undefined

/** Let the shop's own senders and tables use the connection backed by the test socket. */
export function shopWireConnectionExports(
  original: typeof import('../../src/bootstrap/connection.js'),
): typeof original {
  return {
    ...original,
    get actions() {
      return activeBundle?.actions ?? original.actions
    },
    get connection() {
      return activeBundle?.connection ?? original.connection
    },
  }
}

/** Open a fresh real connection over the fixture socket. */
export function openShopWireConnection() {
  const { socket, close, ...bundle } = openWireSocket()
  activeBundle = bundle

  return {
    socket,
    bundle,
    close() {
      activeBundle = undefined
      close()
    },
  }
}

/** Open the scope binder with the framework page schemas and shop entity types. */
export function openShopWirePage(
  scopes: ScopeManager,
  options?: Parameters<typeof bindPageScope>[2],
) {
  const wire = openShopWireConnection()
  const pages = bindPageScope(wire.bundle.connection, scopes, {
    ...options,
    entityTypes: pageEntityTypes,
  })
  pages.releaseOnSession()
  return {
    ...wire,
    pages,
    close() {
      pages.unsubscribe()
      wire.close()
    },
  }
}

/** Compare a real tracked sender's whole outgoing frame. */
export async function assertShopActionRequest(
  contractCase: WireContractCase,
  send: () => ActionHandle,
): Promise<void> {
  const { socket, close } = openShopWireConnection()
  let disconnected: Promise<unknown>
  let frame: unknown
  try {
    const { done } = send()
    disconnected = expect(done).rejects.toBeInstanceOf(ActionError)
    frame = socket.send.mock.lastCall?.[0]
  } finally {
    close()
  }
  await disconnected
  if (typeof frame !== 'string') throw new Error('Expected an action frame')
  contractCase.expectSent(frame)
}

/** Deliver the case's server frame and return the settlement of the real tracked action. */
export function settleShopAction(
  contractCase: WireContractCase,
  send: () => ActionHandle,
): Promise<{ result: ActionResult } | { error: unknown }> {
  const { socket, close } = openShopWireConnection()
  try {
    const settled = send().done.then(
      (result) => ({ result }),
      (error: unknown) => ({ error }),
    )
    socket.emit('message', { data: contractCase.text })
    return settled
  } finally {
    close()
  }
}

/** A success frame without the picture must fail the tracked action's reply schema. */
export async function assertShopRejectsIncompletePictureReply(
  action: string,
  send: () => ActionHandle,
): Promise<void> {
  const { socket, close } = openShopWireConnection()
  try {
    const { requestId, done } = send()
    const rejected = expect(done).rejects
    socket.emit('message', {
      data: JSON.stringify({
        type: SIGNAL_TYPE_ACTION_SUCCESS,
        data: { action, requestId, reply: { fileId: 21002 } },
        outcome: 'success',
        requestId,
      }),
    })
    await rejected.toBeInstanceOf(ActionError)
    await rejected.toMatchObject({ action, outcome: 'invalid-reply' })
  } finally {
    close()
  }
}

/**
 * Cover the request and both answers of a tracked shop action.
 *
 * @param action Name the refusal must report.
 * @param send The shop's own sender of the action.
 * @param accepted Name of the sample's successful case.
 * @param reason Refusal wording the sender is rejected with.
 * @param message Success sentence the sender is settled with.
 * @param reply Domain reply the sender is settled with.
 */
function shopActionProofs(
  action: string,
  send: () => ActionHandle,
  accepted: string,
  reason: string,
  message?: string,
  reply?: unknown,
) {
  return {
    request: (contractCase: WireContractCase) =>
      assertShopActionRequest(contractCase, send),
    [accepted]: async (contractCase: WireContractCase) => {
      expect(await settleShopAction(contractCase, send)).toStrictEqual({
        result: { message, reply },
      })
    },
    refused: async (contractCase: WireContractCase) => {
      const settled = await settleShopAction(contractCase, send)
      expect(settled).toHaveProperty('error', expect.any(ActionError))
      expect(settled).toMatchObject({
        error: {
          action,
          outcome: 'fail',
          message: reason,
          errorType: undefined,
          errorDetail: undefined,
          errorCode: undefined,
        },
      })
    },
  }
}

/** Read both outcomes through the tracked action and compare its full request. */
export function proveShopAdminAction({
  path,
  action,
  send,
  reason,
  message,
  reply,
}: {
  path: string
  action: string
  send: () => ActionHandle
  reason: string
  message?: string
  reply?: unknown
}) {
  return readShopWireContract(path).prove(
    shopActionProofs(action, send, 'success', reason, message, reply),
  )
}

/** Cover the request and both answers of a storefront add-to-cart action. */
export function addToCartWireProofs(action: string, send: () => ActionHandle) {
  return shopActionProofs(action, send, 'added', 'Only 18 in stock')
}
