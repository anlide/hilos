import { expect, vi } from 'vitest'
import { HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
  type ActionResult,
} from '../../src/connection/actionLifecycle.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../src/protocol/constants.js'
import { type ProjectSignalSchemas } from '../../src/protocol/parseSignal.js'
import {
  bindSessionScope,
  SESSION_SIGNAL_SCHEMAS,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { type EntityFragment } from '../../src/state/normalizer.js'
import { Socket } from '../status/fixtures.js'
import { type WireContractProof } from './wireContract.js'

interface SessionActionHarness {
  readonly connection: HilosConnection
  readonly actions: ActionLifecycle
  readonly socket: Socket
  readonly scopes: ScopeManager
  handshake(currentUser: EntityFragment | null): void
  onClose(release: () => void): void
}

export type SessionActionSender = (
  harness: SessionActionHarness,
) => ActionHandle | Promise<ActionHandle>

type Reply =
  | 'accepted'
  | ActionResult
  | { action: string; reason: string; errorCode: string | undefined }

/**
 * Prove a request or settle its real handle with a sample reply on the same socket.
 *
 * @param send The feature's normal dispatch, in a fresh session for each case.
 * @param reply The result expected when the case is a server answer.
 * @param projectSchemas Additional signal schemas needed to prepare the feature.
 */
export function sessionActionProof(
  send: SessionActionSender,
  reply?: Reply,
  projectSchemas?: ProjectSignalSchemas,
): WireContractProof {
  return async (wireCase) => {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: { ...SESSION_SIGNAL_SCHEMAS, ...projectSchemas },
    })
    const scopes = new ScopeManager()
    bindSessionScope(connection, scopes)
    const actions = new ActionLifecycle(connection)
    const releases: (() => void)[] = []
    const resolved = vi.fn()
    const rejected = vi.fn()

    connection.connect()
    socket.emit('open')
    try {
      const handle = await send({
        connection,
        actions,
        socket,
        scopes,
        handshake: (currentUser) =>
          socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
            entities: { currentUser },
            data: { accessLossReason: null },
          }),
        onClose: (release) => releases.push(release),
      })
      void handle.done.then(resolved, rejected)
      expect(handle.sent).toBe(true)
      expect(socket.send).toHaveBeenCalledOnce()

      if (reply === undefined) {
        wireCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        return
      }

      await Promise.resolve()
      expect(resolved).not.toHaveBeenCalled()
      expect(rejected).not.toHaveBeenCalled()

      socket.emit('message', { data: wireCase.text })
      await Promise.resolve()
      if (reply === 'accepted' || !('action' in reply)) {
        expect(rejected).not.toHaveBeenCalled()
        expect(resolved).toHaveBeenCalledExactlyOnceWith({
          message: reply === 'accepted' ? undefined : reply.message,
          reply: reply === 'accepted' ? undefined : reply.reply,
        })
      } else {
        expect(resolved).not.toHaveBeenCalled()
        expect(rejected).toHaveBeenCalledOnce()
        const error: unknown = rejected.mock.lastCall?.[0]
        expect(error).toBeInstanceOf(ActionError)
        expect(error).toMatchObject({
          action: reply.action,
          outcome: 'fail',
          message: reply.reason,
          errorCode: reply.errorCode,
        })
      }
    } finally {
      for (const release of releases) release()
      connection.close()
    }
  }
}

/**
 * Prove a request, then that the action, left unanswered, fails with an
 * {@link ActionError} once its socket closes.
 *
 * @param send The feature's normal dispatch, in a fresh session.
 * @param projectSchemas Additional signal schemas needed to prepare the feature.
 */
export function unansweredRequestProof(
  send: SessionActionSender,
  projectSchemas?: ProjectSignalSchemas,
): WireContractProof {
  return async (wireCase) => {
    let closed: Promise<void> | undefined
    await sessionActionProof(
      async (harness) => {
        const handle = await send(harness)
        closed = expect(handle.done).rejects.toBeInstanceOf(ActionError)
        return handle
      },
      undefined,
      projectSchemas,
    )(wireCase)
    await closed
  }
}
