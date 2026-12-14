import { expect, vi } from 'vitest'

import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../../src/protocol/constants.js'
import { SESSION_SIGNAL_SCHEMAS } from '../../../src/session/sessionScope.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import {
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

/** Open the page and capture the SDK's real socket messages. */
export function openChangeLogWireSocket(
  page: string,
  params: Record<string, unknown> = {},
) {
  const sockets: Socket[] = []
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => {
      const socket = new Socket()
      sockets.push(socket)
      return socket
    },
    projectSchemas: { ...PAGE_SIGNAL_SCHEMAS, ...SESSION_SIGNAL_SCHEMAS },
  })
  const scopes = new ScopeManager()
  const actions = new ActionLifecycle(connection)
  const pages = bindPageScope(connection, scopes)
  const stopSession = connection.on('projectSignal', ({ type }) => {
    if (type === SIGNAL_HANDSHAKE_RESPONSE) pages.releaseOnSession()
  })

  function answerSession(socket: Socket): void {
    socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
      data: { accessLossReason: null },
    })
  }

  connection.connect()
  const socket = sockets[0]!
  socket.emit('open')
  pages.subscribe(page, params)
  answerSession(socket)

  function lastRequest(): string {
    const text = socket.send.mock.lastCall?.[0]
    expect(typeof text).toBe('string')
    expect(JSON.parse(String(text))).toMatchObject({ type: 'action' })

    return String(text)
  }

  return {
    socket,
    pages,
    context: { connection, scopes, actions },
    reconnect() {
      const previous = sockets.at(-1)!
      previous.emit('close')
      expect(connection.state).toBe('reconnecting')
      vi.advanceTimersToNextTimer()
      const resumed = sockets.at(-1)!
      expect(resumed).not.toBe(previous)
      resumed.emit('open')
      expect(resumed.send).not.toHaveBeenCalled()
      answerSession(resumed)
      return resumed
    },
    lastRequest,
    receive(wire: WireContractCase, outcome: 'success' | 'fail') {
      const request = JSON.parse(lastRequest()) as WireJsonObject
      const data = wire.frame.data as WireJsonObject
      expect(wire.frame.outcome).toBe(outcome)
      expect(wire.frame.requestId).toBe(request.requestId)
      expect(data.requestId).toBe(request.requestId)
      const received = vi.fn()
      const stop = connection.on(
        outcome === 'success' ? 'actionSuccess' : 'actionError',
        received,
      )
      try {
        socket.emit('message', { data: wire.text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({
            action: request.action,
            requestId: request.requestId,
            envelope: wire.frame,
          }),
        )
      } finally {
        stop()
      }
    },
    close() {
      stopSession()
      connection.close()
      pages.unsubscribe()
    },
  }
}
