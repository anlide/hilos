// Turn the page of the test's tab once, the way the shell's binding does: a
// leave of the navigator, or a session key rotated on the connection with the
// person unchanged. For view tests of a window that a page turn closes or
// keeps; the binding itself is covered by the core's pageTurn tests.
import {
  bindPageTurn,
  ScopeManager,
  type HilosConnection,
  type HilosPageTurnReason,
  type HilosRouter,
} from '@hilos/core/base'

/**
 * Turn the page once. The binding is the tab's only one while it lasts, so
 * call it where no other binding of the counter is in force.
 *
 * @param reason `'leave'` for a leave of the navigator, `'session'` for a rotated key.
 */
export function turnThePage(
  reason: Exclude<HilosPageTurnReason, 'person'> = 'leave',
): void {
  const leaves: Array<() => void> = []
  const rotations: Array<() => void> = []
  const router = {
    onLeave(listener: () => void): () => void {
      leaves.push(listener)
      return () => {}
    },
  }
  const connection = {
    on(event: string, listener: () => void): () => void {
      if (event === 'sessionRotate') rotations.push(listener)
      return () => {}
    },
  }
  const release = bindPageTurn(
    router as unknown as HilosRouter,
    new ScopeManager(),
    connection as unknown as HilosConnection,
  )
  for (const turn of reason === 'leave' ? leaves : rotations) turn()
  release()
}
