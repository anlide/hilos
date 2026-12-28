import type { Expect, Page } from '@playwright/test'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  expectPageReady,
  expectPageRefused,
  gotoPage,
  navigateByHistory,
  PAGE_READY,
  PAGE_REFUSED,
} from '../page.js'

interface PollOptions {
  timeout?: number
  intervals?: number[]
  message?: string
}

/** The budget the stand-in runner configures for a wait that names none. */
const RUNNER_BUDGET = 5_000

afterEach(() => vi.unstubAllGlobals())

/**
 * A page whose outlet changes state at given moments, and the runner's poll over
 * it. Time is a counter the poll advances, so no test waits. The poll keeps
 * Playwright's schedule: the last interval repeats until the budget runs out. A
 * check of the outlet through a locator assertion finds no such matcher here.
 *
 * @param timeline The state from each moment on, in milliseconds from the start.
 */
function outlet(timeline: [from: number, state: string][]) {
  let now = 0
  const reads: number[] = []
  const polls: PollOptions[] = []
  const urls: string[] = []
  const poll = (read: () => Promise<unknown>, options: PollOptions = {}) => {
    polls.push(options)
    const until = async (check: (value: unknown) => void) => {
      const pauses = [...(options.intervals ?? [100, 250, 500, 1_000])]
      const last = pauses.pop()!
      const deadline = now + (options.timeout ?? RUNNER_BUDGET)
      for (;;) {
        const value = await read()
        try {
          check(value)
          return
        } catch (error) {
          const pause = pauses.shift() ?? last
          if (now + pause >= deadline) throw error
          now += pause
        }
      }
    }
    return {
      toBe: (wanted: unknown) => until((value) => expect(value).toBe(wanted)),
      toMatch: (wanted: RegExp) =>
        until((value) => expect(value).toMatch(wanted)),
    }
  }
  const page = {
    goto: async (path: string) => {
      urls.push(path)
    },
    evaluate: async (run: (path: string) => void, path: string) => run(path),
    getByTestId: (id: string) => ({
      getAttribute: async (name: string) => {
        expect([id, name]).toEqual(['hilos-page-state', 'data-state'])
        reads.push(now)
        return timeline.findLast(([from]) => from <= now)?.[1] ?? null
      },
    }),
  } as unknown as Page
  const runner = Object.assign(
    () => ({
      toHaveURL: async (path: string) => {
        expect(urls.at(-1)).toBe(path)
      },
    }),
    { poll },
  ) as unknown as Expect
  return { page, runner, reads, polls, urls }
}

describe('waiting for an opened page to settle', () => {
  it('sees the page within 100 ms of its readiness', async () => {
    const { page, runner, reads } = outlet([
      [0, 'loading'],
      [300, 'ready'],
    ])

    await gotoPage(runner, page, '/rooms')

    expect(reads).toEqual([0, 20, 70, 170, 270, 370])
  })

  it.each(['ready', 'error'])(
    'takes %s for an answer when no outcome is named',
    async (state) => {
      const { page, runner, reads } = outlet([
        [0, 'loading'],
        [50, state],
      ])

      await gotoPage(runner, page, '/rooms')

      expect(reads).toEqual([0, 20, 70])
    },
  )

  it.each([
    [PAGE_READY, 'error'],
    [PAGE_REFUSED, 'ready'],
  ] as const)(
    'waits past the other answer when %s is named',
    async (expected, other) => {
      const { page, runner, reads } = outlet([
        [0, other],
        [100, expected],
      ])

      await gotoPage(runner, page, '/rooms', expected)

      expect(reads).toEqual([0, 20, 70, 170])
    },
  )

  it('gives a page that keeps loading the budget of the caller', async () => {
    const { page, runner, reads, polls } = outlet([[0, 'loading']])

    await expect(
      gotoPage(runner, page, '/rooms', undefined, 400),
    ).rejects.toThrow('loading')

    expect(reads).toEqual([0, 20, 70, 170, 270, 370])
    expect(polls[0]!.timeout).toBe(400)
  })

  it('leaves the budget to the runner when the caller names none', async () => {
    const { page, runner, polls } = outlet([[0, 'ready']])

    await gotoPage(runner, page, '/rooms')

    expect(polls).toHaveLength(1)
    expect(polls[0]!.timeout).toBeUndefined()
  })

  it.each([
    [undefined, 'hilos-page-state settled on ready or error'],
    [PAGE_REFUSED, 'hilos-page-state settled on error'],
  ] as const)(
    'names what it waited for when %s is required',
    async (expected, message) => {
      const { page, runner, polls } = outlet([[0, 'error']])

      await gotoPage(runner, page, '/rooms', expected)

      expect(polls[0]!.message).toBe(message)
    },
  )

  it.each([
    [expectPageReady, 'error', 'ready'],
    [expectPageRefused, 'ready', 'error'],
  ] as const)(
    'gives %o the same wait for its own outcome',
    async (wait, other, wanted) => {
      const { page, runner, reads } = outlet([
        [0, 'loading'],
        [50, other],
        [300, wanted],
      ])

      await wait(runner, page)

      expect(reads).toEqual([0, 20, 70, 170, 270, 370])
    },
  )

  it.each([
    [undefined, 370],
    [PAGE_READY, 470],
  ] as const)(
    'gives a history destination the same wait when %s is required',
    async (expected, settledAt) => {
      const { page, runner, reads, urls } = outlet([
        [0, 'loading'],
        [300, 'error'],
        [400, 'ready'],
      ])
      vi.stubGlobal('PopStateEvent', class extends Event {})
      vi.stubGlobal('window', {
        history: {
          pushState: (_state: null, _title: string, path: string) =>
            urls.push(path),
        },
        dispatchEvent: () => true,
      })

      await navigateByHistory(runner, page, '/rooms', expected)

      expect(reads.at(-1)).toBe(settledAt)
    },
  )
})
