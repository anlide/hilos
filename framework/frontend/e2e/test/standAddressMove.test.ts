import type { Browser, Page } from '@playwright/test'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'

const { request, probeStatic, probeWebSocketUpgrade, openFirstPage } =
  vi.hoisted(() => ({
    request: vi.fn(),
    probeStatic: vi.fn(),
    probeWebSocketUpgrade: vi.fn(),
    openFirstPage: vi.fn(),
  }))
vi.mock('../../scripts/standAddressMove.mjs', () => ({
  standAddressMoveControl: () => ({ request }),
}))
vi.mock('../../scripts/standReady.mjs', async (original) => ({
  ...(await original<typeof import('../../scripts/standReady.mjs')>()),
  probeStatic,
  probeWebSocketUpgrade,
}))

vi.mock('../page.js', () => ({ openFirstPage }))

import { addressMoveFixtures, type AddressMove } from '../standAddressMove.js'

const OWN = 'https://own.example.test'
const OTHER = 'https://other.example.test'
const firstPage = {} as Page
const closeContext = vi.fn()
const fixtures = {
  browser: {
    newContext: async () => ({
      newPage: async () => firstPage,
      close: closeContext,
    }),
  } as unknown as Browser,
  page: {} as Page,
}

beforeEach(() => {
  vi.stubEnv('BASE_URL', OWN)
  probeStatic.mockResolvedValue(true)
  probeWebSocketUpgrade.mockResolvedValue(true)
  request.mockImplementation(async (operation: string) => ({
    origins: operation === 'move' ? [OTHER, OWN] : [OWN, OTHER],
  }))
})

afterEach(() => {
  vi.unstubAllEnvs()
  vi.resetAllMocks()
})

function operations(): unknown[] {
  return request.mock.calls.map(([operation]) => operation)
}

it('restores the stand before the test and after it, and moves it only when asked', async () => {
  await addressMoveFixtures(fixtures, async (addressMove) => {
    expect(operations()).toEqual(['restore'])
    await expect(addressMove.move()).resolves.toEqual({
      primary: OTHER,
      former: OWN,
    })
    expect(operations()).toEqual(['restore', 'move'])
  })

  expect(operations()).toEqual(['restore', 'move', 'restore'])
})

it('hands an address over only once it serves the frontend, a socket and a page', async () => {
  await addressMoveFixtures(fixtures, async (addressMove) => {
    await addressMove.move()
  })

  for (const probe of [probeStatic, probeWebSocketUpgrade]) {
    expect(probe.mock.calls.map(([address]) => address)).toEqual([OWN, OTHER])
  }
  expect(openFirstPage.mock.calls).toEqual([
    [firstPage, OWN],
    [firstPage, OTHER],
  ])
  expect(closeContext).toHaveBeenCalledTimes(2)
})

it('refuses an address whose first page is never answered, and closes that browser context', async () => {
  const unanswered = new Error('the page is still loading')
  openFirstPage.mockRejectedValueOnce(unanswered)
  const use = vi.fn<(addressMove: AddressMove) => Promise<void>>()

  await expect(addressMoveFixtures(fixtures, use)).rejects.toBe(unanswered)
  expect(use).not.toHaveBeenCalled()
  expect(closeContext).toHaveBeenCalledTimes(1)
})

it('restores the stand after a failed test and keeps its error', async () => {
  const failure = new Error('the letter named the former address')

  await expect(
    addressMoveFixtures(fixtures, async (addressMove) => {
      await addressMove.move()
      throw failure
    }),
  ).rejects.toBe(failure)
  expect(operations()).toEqual(['restore', 'move', 'restore'])
})

it.each([
  ['the same one', [OWN, OTHER]],
  ['none', []],
])(
  'refuses a move that left the primary address where it was: %s',
  async (_, origins) => {
    await addressMoveFixtures(fixtures, async (addressMove) => {
      request.mockResolvedValueOnce({ origins })

      await expect(addressMove.move()).rejects.toThrow(
        `the moved stand still has the primary address ${OWN}`,
      )
    })
  },
)

it('refuses a stand that did not come back, before the test and after it', async () => {
  const refusal = `the restored stand has the primary address ${OTHER} instead of ${OWN}`
  request.mockResolvedValueOnce({ origins: [OTHER, OWN] })
  const use = vi.fn<(addressMove: AddressMove) => Promise<void>>()
  await expect(addressMoveFixtures(fixtures, use)).rejects.toThrow(refusal)
  expect(use).not.toHaveBeenCalled()

  await expect(
    addressMoveFixtures(fixtures, async () => {
      request.mockResolvedValueOnce({ origins: [OTHER, OWN] })
    }),
  ).rejects.toThrow(refusal)
})
