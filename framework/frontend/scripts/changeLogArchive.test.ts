import { afterEach, expect, it, vi } from 'vitest'

const { channel, send } = vi.hoisted(() => {
  const send = vi.fn()
  return { channel: vi.fn(() => send), send }
})
vi.mock('./standCommand.mjs', () => ({
  createStandCommandChannel: channel,
}))

import {
  ageReceipts,
  forgetArchiveMonth,
  readArchiveState,
} from './changeLogArchive.mjs'

const month = '2026-08'
const age = { monthsAgo: 4, split: true }
const receipt = { id: 21, createdAt: 1_788_220_799_999, entries: 2 }
const aged = { month, changesMonth: '2026-09', receipts: [receipt] }
const batch = {
  month,
  state: 'archived',
  protectedFromNight: false,
  file: '2026-08.v1.jsonl.gz',
}
const forgotten = { month, entries: 2, files: 1, batch: true }

afterEach(() => {
  channel.mockClear()
  send.mockReset()
})

it('reads archive state, ages receipts and forgets a month through the selected stand', async () => {
  const options = { host: 'archive-node' }
  const batches = [
    batch,
    {
      month: '2026-09',
      state: 'transferring',
      protectedFromNight: false,
      file: null,
    },
  ]
  const state = { batches, liveMonths: ['2026-07', '2026-09'] }
  send
    .mockResolvedValueOnce(state)
    .mockResolvedValueOnce(aged)
    .mockResolvedValueOnce(forgotten)

  await expect(readArchiveState(options)).resolves.toEqual(state)
  await expect(ageReceipts([receipt.id], age, options)).resolves.toEqual(aged)
  await expect(forgetArchiveMonth(month, options)).resolves.toEqual(forgotten)
  expect(send.mock.calls).toEqual([
    ['test:change-log:batches', {}],
    ['test:change-log:age', { receiptIds: [receipt.id], ...age }],
    ['test:change-log:forget', { month }],
  ])
  expect(channel.mock.calls).toEqual([
    [{ timeoutMs: 10_000, ...options }],
    [{ timeoutMs: 10_000, ...options }],
    [{ timeoutMs: 10_000, ...options, refuse: expect.any(Function) }],
  ])
})

const held =
  'test:change-log:forget failed: Change log archive boundary is held; try again'

/** The refusal the forget's own channel builds for a held boundary. */
function heldRefusal(): Error {
  const [{ refuse }] = channel.mock.lastCall as unknown as [
    { refuse: (message: string) => Error },
  ]
  return refuse(held)
}

it('asks for the forget again while another process holds the archive boundary', async () => {
  vi.useFakeTimers()
  try {
    send
      .mockImplementationOnce(() => Promise.reject(heldRefusal()))
      .mockImplementationOnce(() => Promise.reject(heldRefusal()))
      .mockResolvedValueOnce(forgotten)

    const forgetting = forgetArchiveMonth(month)
    await vi.advanceTimersByTimeAsync(1_000)

    await expect(forgetting).resolves.toEqual(forgotten)
    expect(send.mock.calls).toEqual(
      Array.from({ length: 3 }, () => ['test:change-log:forget', { month }]),
    )
  } finally {
    vi.useRealTimers()
  }
})

it('gives up on a boundary that stays held past the wait', async () => {
  vi.useFakeTimers()
  try {
    send.mockImplementation(() => Promise.reject(heldRefusal()))

    const forgetting = forgetArchiveMonth(month)
    const refused = expect(forgetting).rejects.toThrow(held)
    await vi.advanceTimersByTimeAsync(11_000)

    await refused
    expect(send.mock.calls.length).toBeGreaterThan(1)
  } finally {
    vi.useRealTimers()
  }
})

it.each([
  {
    command: 'test:change-log:batches',
    request: () => readArchiveState(),
    replies: [
      null,
      { batches: {}, liveMonths: [] },
      { batches: [{ ...batch, state: 'unknown' }], liveMonths: [] },
      { batches: [{ ...batch, protectedFromNight: 0 }], liveMonths: [] },
      { batches: [{ ...batch, file: '2026-08.v0.jsonl.gz' }], liveMonths: [] },
      { batches: [] },
      { batches: [], liveMonths: '2026-08' },
      { batches: [], liveMonths: ['2026-13'] },
      { batches: [], liveMonths: [202608] },
    ],
  },
  {
    command: 'test:change-log:age',
    request: () => ageReceipts([receipt.id], age),
    replies: [
      { ...aged, changesMonth: '2026-13' },
      { ...aged, receipts: [{ ...receipt, id: '21' }] },
      { ...aged, receipts: [{ ...receipt, createdAt: '2026-08-31' }] },
      { ...aged, receipts: [{ ...receipt, entries: -1 }] },
    ],
  },
  {
    command: 'test:change-log:forget',
    request: () => forgetArchiveMonth(month),
    replies: [
      { ...forgotten, month: aged.changesMonth },
      { ...forgotten, entries: -1 },
      { ...forgotten, files: '1' },
      { ...forgotten, batch: 'true' },
    ],
  },
])(
  'names $command in malformed replies and preserves refusals',
  async ({ command, request, replies }) => {
    for (const reply of replies) {
      send.mockResolvedValueOnce(reply)
      await expect(request()).rejects.toThrow(`Invalid ${command} reply`)
    }

    const refusal = new Error(`${command} failed: Archive owner unavailable`)
    send.mockRejectedValueOnce(refusal)
    await expect(request()).rejects.toBe(refusal)
  },
)
