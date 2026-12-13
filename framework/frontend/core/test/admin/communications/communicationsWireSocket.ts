import { expect, vi } from 'vitest'

import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { PAGE_SIGNAL_SCHEMAS } from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import { type WireContractCase } from '../../wireContract/wireContract.js'

export function openCommunicationsWireSocket() {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const actions = new ActionLifecycle(connection)
  connection.connect()
  socket.emit('open')

  return { context: { connection, scopes, actions }, socket }
}

type Submit = (
  context: ReturnType<typeof openCommunicationsWireSocket>['context'],
) => ActionHandle

export function sendsCommunicationsRequest(submit: Submit) {
  return async (wire: WireContractCase): Promise<void> => {
    const { context, socket } = openCommunicationsWireSocket()
    const { done } = submit(context)
    const closed = expect(done).rejects.toBeInstanceOf(ActionError)
    try {
      wire.expectSent(String(socket.send.mock.lastCall?.[0]))
    } finally {
      context.connection.close()
      await closed
    }
  }
}

export function receivesCommunicationsSuccess(
  submit: Submit,
  action: string,
  message?: string,
) {
  return async (wire: WireContractCase): Promise<void> => {
    const { context, socket } = openCommunicationsWireSocket()
    const handle = submit(context)
    // Keep a rejected pending action observed even if an assertion fails first.
    void handle.done.catch(() => {})
    const received = vi.fn()
    context.connection.on('actionSuccess', received)
    try {
      socket.emit('message', { data: wire.text })
      expect(handle.requestId).toBe('1')
      expect(received).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({
          action,
          requestId: handle.requestId,
          envelope: {
            type: 'action_success',
            outcome: 'success',
            requestId: handle.requestId,
            data: {
              action,
              requestId: handle.requestId,
              ...(message === undefined ? {} : { message }),
            },
          },
        }),
      )
      await expect(handle.done).resolves.toEqual({ message, reply: undefined })
    } finally {
      context.connection.close()
    }
  }
}

export function receivesCommunicationsRefusal(
  submit: Submit,
  action: string,
  reason: string,
) {
  return async (wire: WireContractCase): Promise<void> => {
    const { context, socket } = openCommunicationsWireSocket()
    const handle = submit(context)
    void handle.done.catch(() => {})
    const received = vi.fn()
    context.connection.on('actionError', received)
    try {
      socket.emit('message', { data: wire.text })
      expect(handle.requestId).toBe('1')
      expect(received).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({
          action,
          requestId: handle.requestId,
          envelope: {
            type: 'action_error',
            outcome: 'fail',
            requestId: handle.requestId,
            data: { action, requestId: handle.requestId, reason },
          },
        }),
      )
      await expect(handle.done).rejects.toMatchObject({
        action,
        outcome: 'fail',
        message: reason,
      })
    } finally {
      context.connection.close()
    }
  }
}
