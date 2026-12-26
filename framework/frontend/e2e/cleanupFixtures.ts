import type { Page } from '@playwright/test'

/** Register roots before dependents; each operation is awaited in LIFO order. */
export interface TestCleanup {
  defer(cleanup: () => unknown | Promise<unknown>): void
}

export interface TestCleanupScope extends TestCleanup {
  /** Run a bounded command that must settle before teardown can restore state. */
  run<T>(operation: () => Promise<T>): Promise<T>
}

/**
 * Test-scoped teardown while the runner's page and browser are still alive.
 * Playwright keeps a failed or timed-out test's error when it releases use;
 * teardown errors are reported separately. A rejecting use is preserved too.
 */
export async function cleanupFixtures(
  // eslint-disable-next-line @typescript-eslint/no-unused-vars -- Playwright reads this dependency to keep the page alive until cleanup ends.
  { page: _page }: { page: Page },
  use: (cleanup: TestCleanupScope) => Promise<void>,
): Promise<void> {
  const pending: (() => unknown | Promise<unknown>)[] = []
  const inFlight = new Set<Promise<unknown>>()
  const errors: unknown[] = []
  let useFailed = false
  let closed = false
  try {
    await use({
      defer(cleanup) {
        pending.push(cleanup)
      },
      async run(operation) {
        if (closed) throw new Error('Test fixture teardown has started')
        const command = operation()
        inFlight.add(command)
        try {
          const result = await command
          if (closed) throw new Error('Test fixture teardown has started')
          return result
        } finally {
          inFlight.delete(command)
        }
      },
    })
  } catch (error) {
    useFailed = true
    errors.push(error)
  } finally {
    closed = true
    // The test body owns command failures. Drain the commands before undoing their effects.
    if (inFlight.size > 0) await Promise.allSettled(inFlight)
    for (const cleanup of pending.reverse()) {
      try {
        await cleanup()
      } catch (error) {
        errors.push(error)
      }
    }
  }
  if (useFailed && errors.length === 1) throw errors[0]
  if (errors.length > 0)
    throw new AggregateError(
      errors,
      `Test fixture cleanup failed:\n${errors
        .map((error) =>
          error instanceof Error
            ? (error.stack ?? error.message)
            : String(error),
        )
        .join('\n\n')}`,
      { cause: errors[0] },
    )
}
