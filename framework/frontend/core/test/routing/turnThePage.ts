// Turn the page of the test's tab once, the way the shell's binding does: a
// leave of the navigator, a session answer naming another person than the one
// before it, or a session key rotated on the connection with the person
// unchanged. For tests of a window that closes on the page turn; the binding
// itself is covered in pageTurn.test.ts.
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../src/protocol/constants.js'
import { type HilosRouter } from '../../src/routing/HilosRouter.js'
import {
  bindPageTurn,
  type HilosPageTurnReason,
} from '../../src/routing/pageTurn.js'
import { bindSessionScope } from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'

/**
 * Turn the page once.
 *
 * @param reason `'leave'` for a leave of the navigator, `'person'` for an
 *   answer naming another person, `'session'` for a rotation.
 */
export function turnThePage(reason: HilosPageTurnReason = 'leave'): void {
  const listeners = new Map<string, Array<(payload: unknown) => void>>()
  const listen = (event: string, listener: (payload: never) => void) => {
    listeners.set(event, [
      ...(listeners.get(event) ?? []),
      listener as (payload: unknown) => void,
    ])

    return () => {}
  }
  const hear = (event: string, payload?: unknown): void => {
    for (const listener of listeners.get(event) ?? []) listener(payload)
  }
  const router = {
    onLeave: (listener: () => void) => listen('leave', listener),
  }
  const connection = { on: listen }
  const scopes = new ScopeManager()
  bindSessionScope(connection as unknown as HilosConnection, scopes)
  const release = bindPageTurn(
    router as unknown as HilosRouter,
    scopes,
    connection as unknown as HilosConnection,
  )
  const answer = (id: number): void => {
    hear('projectSignal', {
      kind: 'project',
      type: SIGNAL_HANDSHAKE_RESPONSE,
      data: {
        data: { accountStanding: null },
        entities: { currentUser: { id, name: 'Ada' } },
      },
      envelope: {},
    })
  }
  if (reason === 'person') {
    answer(1)
    answer(2)
  } else {
    hear(reason === 'leave' ? 'leave' : 'sessionRotate')
  }
  release()
}
