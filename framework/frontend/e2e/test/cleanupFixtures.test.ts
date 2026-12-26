import type { Page } from '@playwright/test'
import { expect, it, vi } from 'vitest'
import { cleanupFixtures } from '../cleanupFixtures.js'

const fixtures = { page: {} as Page }

it('awaits dependents before parents and preserves setup and every cleanup failure', async () => {
  const original = new Error('Setup failed after acquiring resources')
  const dispose = new Error('Document disposal failed')
  const restore = new Error('View mode restoration failed')
  const events: string[] = []
  const result = cleanupFixtures(fixtures, async (cleanup) => {
    cleanup.defer(() => events.push('parent closed'))
    cleanup.defer(() => {
      events.push('restore attempted')
      throw restore
    })
    cleanup.defer(async () => {
      events.push('document start')
      await Promise.resolve()
      events.push('document end')
      throw dispose
    })
    throw original
  })
  await expect(result).rejects.toMatchObject({
    cause: original,
    errors: [original, dispose, restore],
    message: expect.stringContaining('View mode restoration failed'),
  })
  expect(events).toEqual([
    'document start',
    'document end',
    'restore attempted',
    'parent closed',
  ])
})

it('reports teardown failure after the runner releases a failed or timed-out test', async () => {
  const failure = new Error('Model key cleanup failed')
  const close = vi.fn()
  let release!: () => void
  const finished = new Promise<void>((resolve) => {
    release = resolve
  })
  const result = cleanupFixtures(fixtures, async (cleanup) => {
    cleanup.defer(close)
    cleanup.defer(() => {
      throw failure
    })
    // Playwright records the test error, then resolves use to run teardown.
    await finished
  })
  expect(close).not.toHaveBeenCalled()
  release()
  await expect(result).rejects.toMatchObject({ errors: [failure] })
  expect(close).toHaveBeenCalledTimes(1)
})

it('keeps the original failure identity when cleanup succeeds', async () => {
  const failure = new Error('Assertion failed')
  const close = vi.fn()
  const result = cleanupFixtures(fixtures, async (cleanup) => {
    cleanup.defer(close)
    throw failure
  })
  await expect(result).rejects.toBe(failure)
  expect(close).toHaveBeenCalledTimes(1)
})

it.each(['first', 'repeat'])(
  'refuses a late %s write during teardown',
  async (phase) => {
    const counts = Promise.withResolvers<void>()
    const releaseUse = Promise.withResolvers<void>()
    const closing = Promise.withResolvers<void>()
    const releaseClose = Promise.withResolvers<void>()
    const started = Promise.withResolvers<void>()
    const restore = vi.fn()
    const write = vi.fn(async () => {})
    let late: Promise<void> | undefined
    const result = cleanupFixtures(fixtures, async (cleanup) => {
      cleanup.defer(restore)
      cleanup.defer(() => {
        closing.resolve()
        return releaseClose.promise
      })
      if (phase === 'repeat') await cleanup.run(write)
      late = counts.promise.then(() => cleanup.run(write))
      started.resolve()
      await releaseUse.promise
    })

    await started.promise
    releaseUse.resolve()
    await closing.promise
    try {
      counts.resolve()
      await expect(late).rejects.toThrow('Test fixture teardown has started')
      expect(write).toHaveBeenCalledTimes(phase === 'first' ? 0 : 1)
      expect(restore).not.toHaveBeenCalled()
    } finally {
      releaseClose.resolve()
    }
    await result
    expect(restore).toHaveBeenCalledTimes(1)
  },
)

it('drains a late snapshot and restores it without allowing a write', async () => {
  const releaseUse = Promise.withResolvers<void>()
  const snapshot = Promise.withResolvers<void>()
  const write = vi.fn(async () => {})
  const restore = vi.fn()
  let body: Promise<void> | undefined
  const result = cleanupFixtures(fixtures, (cleanup) => {
    body = cleanup
      .run(async () => {
        await snapshot.promise
        cleanup.defer(restore)
      })
      .then(() => cleanup.run(write))
    return releaseUse.promise
  })

  releaseUse.resolve()
  snapshot.resolve()
  await expect(body).rejects.toThrow('Test fixture teardown has started')
  await result
  expect(write).not.toHaveBeenCalled()
  expect(restore).toHaveBeenCalledTimes(1)
})

it('waits for a rejected in-flight write and reports restore failure separately', async () => {
  const original = new Error('Test failed while a write was pending')
  const writeFailure = new Error('Write rejected')
  const restoreFailure = new Error('Restore rejected')
  const write = Promise.withResolvers<void>()
  const releaseUse = Promise.withResolvers<void>()
  const events: string[] = []
  let body: Promise<void> | undefined
  const result = cleanupFixtures(fixtures, (cleanup) => {
    cleanup.defer(() => {
      events.push('restore')
      throw restoreFailure
    })
    cleanup.defer(() => events.push('close'))
    body = cleanup.run(async () => {
      try {
        await write.promise
      } finally {
        events.push('write settled')
      }
    })
    return releaseUse.promise
  })
  const observed = expect(result).rejects.toMatchObject({
    cause: original,
    errors: [original, restoreFailure],
  })
  releaseUse.reject(original)
  write.reject(writeFailure)
  await expect(body).rejects.toBe(writeFailure)
  await observed
  expect(events).toEqual(['write settled', 'close', 'restore'])
})
