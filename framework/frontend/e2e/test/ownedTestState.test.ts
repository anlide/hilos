import { setImmediate } from 'node:timers/promises'
import { afterEach, expect, it, vi } from 'vitest'
import type { Expect, Page } from '@playwright/test'

const { send, commandRoutes } = vi.hoisted(() => ({
  send: vi.fn(),
  commandRoutes: vi.fn(),
}))
vi.mock('node:crypto', async (original) => {
  const crypto = await original<typeof import('node:crypto')>()
  return { ...crypto, randomBytes: vi.fn(crypto.randomBytes) }
})
vi.mock('../../scripts/standCommand.mjs', async (original) => ({
  ...(await original<typeof import('../../scripts/standCommand.mjs')>()),
  createStandCommandChannel:
    ({ host }: { host?: string } = {}) =>
    (command: string, payload: unknown) => {
      commandRoutes(command, host)
      return send(command, payload)
    },
}))
import { randomBytes } from 'node:crypto'
import { cleanupFixtures, type TestCleanup } from '../cleanupFixtures.js'
import {
  borrowSetting,
  borrowSettingForWrites,
  borrowOAuthProvider,
  emitOwnedNotification,
  leaveMonthInArchive,
  ownNotificationSubject,
} from '../ownedTestState.js'
import { StandCommandEndpointError } from '../../scripts/standCommand.mjs'

// The caller supplies its runner; this deterministic stand-in never advances real time.
const pollExpect = {
  poll: (read: () => Promise<unknown>) => ({
    toBe: async (expected: unknown) => {
      for (let attempt = 0; attempt < 3; attempt++) {
        if ((await read()) === expected) return
      }
      throw new Error('Subject remained absent or nonterminal')
    },
  }),
} as unknown as Expect

const page = {} as Page
const original = {
  key: 'example_integer',
  exists: true,
  type: 'integer',
  rawValue: '0007',
  valueSource: 'override' as const,
}
const emitted = { notificationId: 7, queuedChannels: ['email'] }
const absent = { notificationId: null, queuedChannels: [], deliveries: [] }
const terminal = {
  ...emitted,
  deliveries: [{ deliveryId: 8, channel: 'email', status: 'sent' }],
}

function traceCleanup(cleanup: TestCleanup, events: string[]): TestCleanup {
  return {
    defer(operation) {
      events.push('defer')
      cleanup.defer(operation)
    },
  }
}

afterEach(() => {
  send.mockReset()
  commandRoutes.mockClear()
  vi.useRealTimers()
})

it('captures then defers restoration before mutation, including a failed setup and a lost snapshot', async () => {
  const events: string[] = []
  const primary = new Error('setup failed after mutation')
  send.mockImplementation(async (command: string) => {
    events.push(command)
    if (command === 'test:settings:snapshot') return { snapshot: original }
    return { restored: true }
  })
  await expect(
    cleanupFixtures({ page }, async (cleanup) => {
      await borrowSetting(traceCleanup(cleanup, events), original.key)
      events.push('mutation')
      throw primary
    }),
  ).rejects.toBe(primary)
  expect(events).toEqual([
    'test:settings:snapshot',
    'defer',
    'mutation',
    'test:settings:restore',
  ])
  expect(send).toHaveBeenLastCalledWith('test:settings:restore', {
    snapshot: original,
  })

  send.mockReset().mockRejectedValueOnce(primary)
  const defer = vi.fn()
  await expect(borrowSetting({ defer }, original.key)).rejects.toBe(primary)
  expect(defer).not.toHaveBeenCalled()
  expect(send).toHaveBeenCalledTimes(1)
})

it.each([
  ['endpoint refusal', 'No command endpoint'],
  ['receipt', 'Test fixture teardown has started'],
  ['lost reply', 'Local response was lost'],
  ['invalid receipt', 'Invalid test:settings:write reply'],
])(
  'restores after a settings write with %s and preserves the test failure',
  async (outcome, writeError) => {
    const firstError = new Error(
      'Test failed while a settings write was pending',
    )
    const releaseUse = Promise.withResolvers<void>()
    const writeStarted = Promise.withResolvers<void>()
    const writeReply = Promise.withResolvers<unknown>()
    const restoreStarted = Promise.withResolvers<void>()
    const restoreReply = Promise.withResolvers<{ restored: true }>()
    const value = '8'
    send.mockImplementation(async (command: string) => {
      switch (command) {
        case 'test:settings:snapshot':
          return { snapshot: original }
        case 'test:settings:write':
          writeStarted.resolve()
          return writeReply.promise
        case 'test:settings:restore':
          restoreStarted.resolve()
          return restoreReply.promise
        default:
          throw new Error('Unexpected settings command')
      }
    })

    let write!: Promise<void>
    const result = cleanupFixtures({ page }, async (cleanup) => {
      const borrowed = await borrowSettingForWrites(cleanup, original.key)
      write = borrowed.write(value, 'settings-owner.test')
      await releaseUse.promise
    })
    const failure = result.catch((error: unknown) => error)
    await writeStarted.promise
    releaseUse.reject(firstError)
    await setImmediate()
    expect(send.mock.calls.map(([command]) => command)).toEqual([
      'test:settings:snapshot',
      'test:settings:write',
    ])

    const writeResult = expect(write).rejects.toThrow(writeError)
    if (outcome === 'receipt') {
      writeReply.resolve({
        writes: [{ key: original.key, value, acceptedAt: 123 }],
      })
    } else if (outcome === 'endpoint refusal') {
      writeReply.reject(new StandCommandEndpointError(writeError))
    } else if (outcome === 'lost reply') {
      writeReply.reject(new Error(writeError))
    } else {
      writeReply.resolve({ writes: [] })
    }

    await writeResult
    await restoreStarted.promise
    expect(send).toHaveBeenLastCalledWith('test:settings:restore', {
      snapshot: original,
    })
    restoreReply.resolve({ restored: true })
    if (outcome === 'lost reply' || outcome === 'invalid receipt') {
      expect(await failure).toMatchObject({
        cause: firstError,
        errors: [
          firstError,
          expect.objectContaining({
            message:
              'Test setting cleanup could not establish whether the write finished before restoration',
          }),
        ],
      })
    } else {
      expect(await failure).toBe(firstError)
    }
    expect(send).toHaveBeenCalledTimes(3)
  },
)

it('reserves UI subjects and unique command titles before sending and waits for their own terminal deliveries', async () => {
  const events: string[] = []
  const subjects = new Map<string, number>()
  let pendingReads = 0
  send.mockImplementation(
    async (command: string, payload: { title: string }) => {
      events.push(command)
      if (command === 'test:notification:emit') {
        subjects.set(payload.title, emitted.notificationId)
        return emitted
      }
      if (command === 'test:notification:inspect') {
        expect(subjects.has(payload.title)).toBe(true)
        pendingReads++
        return {
          ...terminal,
          deliveries: [
            {
              ...terminal.deliveries[0],
              status: pendingReads < 3 ? 'pending' : 'sent',
            },
          ],
        }
      }
      expect(command).toBe('test:notification:cleanup')
      return { deleted: subjects.delete(payload.title) }
    },
  )
  let ownedTitle = ''
  await cleanupFixtures({ page }, async (cleanup) => {
    const traced = traceCleanup(cleanup, events)
    ownNotificationSubject(traced, 3, 'Test notification: Email', pollExpect)
    events.push('UI send')
    subjects.set('Test notification: Email', emitted.notificationId)
    const result = await emitOwnedNotification(
      traced,
      3,
      {
        type: 'test.owned',
        title: 'Owned',
      },
      pollExpect,
    )
    expect(result).toMatchObject(emitted)
    expect(result.title).toMatch(/^Owned [0-9a-f]{16}$/)
    ownedTitle = result.title
    expect(send).toHaveBeenCalledWith('test:notification:emit', {
      userId: 3,
      type: 'test.owned',
      title: ownedTitle,
    })
  })
  expect(events.slice(0, 4)).toEqual([
    'defer',
    'UI send',
    'defer',
    'test:notification:emit',
  ])
  expect(subjects.size).toBe(0)
  expect(
    send.mock.calls
      .filter(([command]) => command === 'test:notification:cleanup')
      .map(([, payload]) => payload),
  ).toEqual([
    { userId: 3, title: ownedTitle },
    { userId: 3, title: 'Test notification: Email' },
  ])
})

it('reconciles failed emits without a second emit, preserving primary and cleanup failures', async () => {
  for (const outcome of [
    'terminal',
    'late',
    'missing',
    'pending',
    'duplicate',
    'cleanup failure',
    'endpoint',
  ]) {
    send.mockReset()
    const primary =
      outcome === 'endpoint'
        ? new StandCommandEndpointError('No endpoint')
        : new Error('Emit reply lost or partial')
    let reads = 0
    send.mockImplementation(async (command: string) => {
      if (command === 'test:notification:emit') throw primary
      if (command === 'test:notification:inspect') {
        reads++
        if (outcome === 'duplicate') throw new Error('Duplicate subject')
        if (outcome === 'missing' || (outcome === 'late' && reads === 1))
          return absent
        if (outcome === 'pending')
          return {
            ...terminal,
            deliveries: [{ ...terminal.deliveries[0], status: 'pending' }],
          }
        return terminal
      }
      if (outcome === 'cleanup failure') throw new Error('Cleanup refused')
      return { deleted: true }
    })
    const run = cleanupFixtures({ page }, async (cleanup) => {
      await emitOwnedNotification(
        cleanup,
        3,
        {
          type: 'test.owned',
          title: 'Owned',
        },
        pollExpect,
      )
    })
    if (['terminal', 'late', 'endpoint'].includes(outcome)) {
      await expect(run).rejects.toBe(primary)
    } else {
      const failure = await run.catch((error: unknown) => error)
      expect(failure).toBeInstanceOf(AggregateError)
      const first = (failure as AggregateError).errors[0]
      expect(
        first === primary ||
          (first instanceof AggregateError && first.errors[0] === primary),
      ).toBe(true)
      expect((failure as AggregateError).errors.length).toBeGreaterThan(1)
    }
    expect(
      send.mock.calls.filter(
        ([command]) => command === 'test:notification:emit',
      ),
    ).toHaveLength(1)
    if (['missing', 'pending', 'duplicate', 'endpoint'].includes(outcome)) {
      expect(
        send.mock.calls.some(
          ([command]) => command === 'test:notification:cleanup',
        ),
      ).toBe(false)
    }
  }
})

it('checks successful emission identity and channels and still attempts settings restoration after cleanup fails', async () => {
  for (const mismatch of ['id', 'channels']) {
    send.mockReset()
    send.mockImplementation(async (command: string) => {
      if (command === 'test:notification:emit') return emitted
      if (command === 'test:notification:inspect')
        return mismatch === 'id'
          ? { ...terminal, notificationId: 9 }
          : { ...terminal, queuedChannels: [], deliveries: [] }
      return { deleted: true }
    })
    await expect(
      cleanupFixtures({ page }, async (cleanup) => {
        await emitOwnedNotification(
          cleanup,
          3,
          {
            type: 'test.owned',
            title: 'Owned',
          },
          pollExpect,
        )
      }),
    ).rejects.toThrow('cleanup failed')
    expect(
      send.mock.calls.some(
        ([command]) => command === 'test:notification:cleanup',
      ),
    ).toBe(true)
  }
  send.mockReset()
  const primary = new Error('UI setup failed')
  const cleanupFailure = new Error('Notification cleanup failed')
  send.mockImplementation(async (command: string) => {
    if (command === 'test:settings:snapshot') return { snapshot: original }
    if (command === 'test:settings:restore') return { restored: true }
    if (command === 'test:notification:inspect') return terminal
    throw cleanupFailure
  })
  const failure = await cleanupFixtures({ page }, async (cleanup) => {
    await borrowSetting(cleanup, original.key)
    ownNotificationSubject(cleanup, 3, 'Test notification: Email', pollExpect)
    throw primary
  }).catch((error: unknown) => error)
  expect(failure).toBeInstanceOf(AggregateError)
  expect((failure as AggregateError).errors).toEqual([primary, cleanupFailure])
  expect((failure as AggregateError).cause).toBe(primary)
  expect(send).toHaveBeenLastCalledWith('test:settings:restore', {
    snapshot: original,
  })
})

const providerSnapshot = {
  providerKey: 'oauth:github',
  row: {
    id: 11,
    clientId: '',
    clientSecret: 'synthetic-provider-secret',
    scope: null,
    createdAt: 123,
    updatedAt: 456,
  },
}

it('borrows provider state without returning secrets and defers cleanup before mutation', async () => {
  const events: string[] = []
  send.mockImplementation(async (command: string) => {
    events.push(command)
    return command === 'test:oauth-provider:snapshot'
      ? { snapshot: providerSnapshot }
      : { restored: true }
  })
  await cleanupFixtures({ page }, async (cleanup) => {
    const result = await borrowOAuthProvider(
      traceCleanup(cleanup, events),
      providerSnapshot.providerKey,
    )
    expect(result).toBeUndefined()
    events.push('mutation')
  })
  expect(events).toEqual([
    'test:oauth-provider:snapshot',
    'defer',
    'mutation',
    'test:oauth-provider:snapshot',
    'test:oauth-provider:restore',
    'test:oauth-provider:snapshot',
  ])
})

it('awaits provider cleanup after a scenario failure, using the fresh current primary id', async () => {
  const primary = new Error('UI failed')
  const absent = { providerKey: providerSnapshot.providerKey, row: null }
  let reads = 0
  let finishRestore: (() => void) | undefined
  let markRestoreStarted: () => void = () => {}
  const restoreStarted = new Promise<void>((resolve) => {
    markRestoreStarted = resolve
  })
  send.mockImplementation(async (command: string, payload) => {
    if (command === 'test:oauth-provider:snapshot') {
      return { snapshot: ++reads === 2 ? providerSnapshot : absent }
    }
    expect(payload.currentId).toBe(11)
    await new Promise<void>((resolve) => {
      finishRestore = resolve
      markRestoreStarted()
    })
    return { restored: true }
  })
  let settled = false
  const run = cleanupFixtures({ page }, async (cleanup) => {
    await borrowOAuthProvider(cleanup, providerSnapshot.providerKey)
    throw primary
  }).catch((failure: unknown) => {
    settled = true
    return failure
  })
  await restoreStarted
  expect(settled).toBe(false)
  finishRestore?.()
  expect(await run).toBe(primary)
  expect(reads).toBe(3)
})

const exampleText = {
  key: 'example_string',
  exists: true,
  type: 'string',
  rawValue: 'Archived month fixture ffffffff',
  valueSource: 'override',
}
const archiveInteger = {
  ...original,
  rawValue: '0001',
}
const retention = {
  key: 'change_log.retention_months',
  exists: false,
  type: 'integer',
  rawValue: null,
  valueSource: 'default',
}
const retentionOverride = {
  ...retention,
  exists: true,
  rawValue: '3',
  valueSource: 'override',
}
const archiveReceipt = { id: 21, createdAt: 1_767_225_599_999, entries: 2 }
const archiveAge = {
  month: '2025-12',
  changesMonth: '2026-01',
  receipts: [archiveReceipt],
}
const archivedBatch = {
  month: archiveAge.month,
  state: 'archived',
  protectedFromNight: false,
  file: '2025-12.v1.jsonl.gz',
}
const otherBatch = {
  ...archivedBatch,
  month: '2025-11',
  file: '2025-11.v1.jsonl.gz',
}
const ageRequest = {
  receiptIds: [archiveReceipt.id],
  monthsAgo: 4,
  split: true,
}
const cronRequest = {
  agentId: 'hilos_change_log_archiver',
  ruleName: 'hilos_change_log_transfer',
}
const cronReply = { firedAt: 1_777_000_000_000 }
const cronPause = { pauseId: 'archive-pause' }
const archiveHost = 'archive-node'
const archiveCleanupRoutes = [
  ['test:change-log:forget', archiveHost],
  ['test:change-log:batches', archiveHost],
  ['test:settings:restore', undefined],
  ['test:settings:restore', undefined],
  ['test:settings:restore', undefined],
  ['test:cron:cancel-pause', archiveHost],
]
const archiveRestorations = [
  ...[retention, archiveInteger, exampleText].map((snapshot) => [
    'test:settings:restore',
    { snapshot },
  ]),
  ['test:cron:cancel-pause', cronPause],
]

function mockArchiveSetup(
  receiptId: number | null = archiveReceipt.id,
  liveMonths: string[] = [],
) {
  send
    .mockResolvedValueOnce({ batches: [], liveMonths })
    .mockResolvedValueOnce(cronPause)
    .mockResolvedValueOnce({ snapshot: exampleText })
    .mockResolvedValueOnce({ snapshot: archiveInteger })
    .mockResolvedValueOnce({ snapshot: retention })
    .mockImplementationOnce(
      async (
        _command,
        {
          writes,
        }: {
          writes: { key: string; value: string }[]
        },
      ) => ({
        writes: writes.map((write) => ({
          ...write,
          acceptedAt: 1_776_000_000_000,
        })),
        receiptId,
      }),
    )
}

function mockArchiveCleanup(
  month: string,
  {
    batches = [],
    liveMonths = [],
  }: {
    batches?: (typeof archivedBatch)[]
    liveMonths?: string[]
  } = {},
) {
  send
    .mockResolvedValueOnce({ month, entries: 0, files: 1, batch: true })
    .mockResolvedValueOnce({ batches, liveMonths })
    .mockResolvedValue({ restored: true })
}

function runArchiveWithTransferTimeout(commandSent: Promise<void>) {
  const timeout = new Error('Transfer poll timed out')
  const callbackFinished = Promise.withResolvers<void>()
  const cleanupStarted = Promise.withResolvers<void>()
  let polls = 0
  const timedOutPoll = {
    poll(read: () => Promise<unknown>) {
      if (++polls === 1) return pollExpect.poll(read)
      return {
        // The outstanding callback can finish after the poll rejects.
        toBe: () =>
          Promise.race([
            read().finally(callbackFinished.resolve),
            commandSent.then(() => {
              throw timeout
            }),
          ]),
      }
    },
  } as unknown as Expect
  const run = cleanupFixtures({ page }, async (cleanup) => {
    await leaveMonthInArchive(
      {
        defer(operation) {
          cleanup.defer(() => {
            cleanupStarted.resolve()
            return operation()
          })
        },
      },
      timedOutPoll,
    )
  })
  return {
    outcome: expect(run).rejects.toBe(timeout),
    callbackFinished: callbackFinished.promise,
    cleanupStarted: cleanupStarted.promise,
  }
}

it('refuses a populated archive before borrowing or writing any settings', async () => {
  send.mockResolvedValueOnce({
    batches: [otherBatch, archivedBatch],
    liveMonths: [],
  })
  const defer = vi.fn()
  await expect(leaveMonthInArchive({ defer }, pollExpect)).rejects.toThrow(
    'The journal archive must be empty before the archived-month fixture; it holds 2025-11, 2025-12',
  )
  expect(send.mock.calls).toEqual([['test:change-log:batches', {}]])
  expect(defer).not.toHaveBeenCalled()
})

it('refuses occupied journal months through the next UTC month before pausing or writing', async () => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-03-31T23:59:59Z'))
  send.mockResolvedValueOnce({
    batches: [],
    liveMonths: ['2025-11', '2025-12', '2026-01'],
  })
  const defer = vi.fn()
  await expect(leaveMonthInArchive({ defer }, pollExpect)).rejects.toThrow(
    'The journal must hold no operations in 2025-12 or earlier before the archived-month fixture; it holds 2025-11, 2025-12',
  )
  expect(send.mock.calls).toEqual([['test:change-log:batches', {}]])
  expect(defer).not.toHaveBeenCalled()
})

it('archives one split receipt, repeating only an open receipt or an empty transfer', async () => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-04-15T12:00:00Z'))
  vi.mocked(randomBytes).mockImplementationOnce(() =>
    Buffer.from('ffffffff', 'hex'),
  )
  mockArchiveSetup(archiveReceipt.id, ['2026-02'])
  send
    .mockRejectedValueOnce(
      new Error('test:change-log:age failed: Journal receipt 21 is still open'),
    )
    .mockResolvedValueOnce(archiveAge)
    .mockResolvedValueOnce({ restored: true })
    .mockResolvedValueOnce(cronReply)
    .mockResolvedValueOnce({ batches: [], liveMonths: ['2025-12'] })
    .mockResolvedValueOnce(cronReply)
    .mockResolvedValueOnce({
      batches: [{ ...archivedBatch, state: 'transferring' }],
      liveMonths: [],
    })
    .mockResolvedValueOnce({ batches: [archivedBatch], liveMonths: [] })
  mockArchiveCleanup(archivedBatch.month, { liveMonths: ['2026-02'] })

  await cleanupFixtures({ page }, async (cleanup) => {
    const defer = vi.fn(cleanup.defer)
    await expect(leaveMonthInArchive({ defer }, pollExpect)).resolves.toEqual({
      month: '2025-12',
      changesMonth: '2026-01',
      receiptId: 21,
      entries: 2,
    })
    const calls = send.mock.invocationCallOrder
    expect(defer).toHaveBeenCalledTimes(5)
    for (const [index, call] of defer.mock.invocationCallOrder.entries()) {
      expect(call).toBeGreaterThan(calls[index + 1])
      expect(call).toBeLessThan(calls[index + 2])
    }
  })

  expect(send.mock.calls).toEqual([
    ['test:change-log:batches', {}],
    ['test:cron:pause', cronRequest],
    ['test:settings:snapshot', { key: exampleText.key }],
    ['test:settings:snapshot', { key: archiveInteger.key }],
    ['test:settings:snapshot', { key: retention.key }],
    [
      'test:settings:write',
      {
        writes: [
          {
            key: exampleText.key,
            value: 'Archived month fixture fffffff0',
          },
          { key: archiveInteger.key, value: '2' },
        ],
      },
    ],
    ['test:change-log:age', ageRequest],
    ['test:change-log:age', ageRequest],
    ['test:settings:restore', { snapshot: retentionOverride }],
    ['test:cron:fire', cronRequest],
    ['test:change-log:batches', {}],
    ['test:cron:fire', cronRequest],
    ['test:change-log:batches', {}],
    ['test:change-log:batches', {}],
    ['test:change-log:forget', { month: archivedBatch.month }],
    ['test:change-log:batches', {}],
    ...archiveRestorations,
  ])
})

it('routes archive setup and cleanup through the selected node', async () => {
  mockArchiveSetup()
  send
    .mockResolvedValueOnce(archiveAge)
    .mockResolvedValueOnce({ restored: true })
    .mockResolvedValueOnce(cronReply)
    .mockResolvedValueOnce({ batches: [], liveMonths: [archiveAge.month] })
    .mockResolvedValueOnce(cronReply)
    .mockResolvedValueOnce({ batches: [archivedBatch], liveMonths: [] })
  mockArchiveCleanup(archivedBatch.month)

  await cleanupFixtures({ page }, async (cleanup) => {
    await leaveMonthInArchive(cleanup, pollExpect, { host: archiveHost })
  })

  expect(commandRoutes.mock.calls).toEqual([
    ['test:change-log:batches', archiveHost],
    ['test:cron:pause', archiveHost],
    ['test:settings:snapshot', undefined],
    ['test:settings:snapshot', undefined],
    ['test:settings:snapshot', undefined],
    ['test:settings:write', archiveHost],
    ['test:change-log:age', archiveHost],
    ['test:settings:restore', undefined],
    ['test:cron:fire', archiveHost],
    ['test:change-log:batches', archiveHost],
    ['test:cron:fire', archiveHost],
    ['test:change-log:batches', archiveHost],
    ...archiveCleanupRoutes,
  ])
})

it.each([
  { receiptId: null, message: 'The journal is not enabled on this stand' },
  { receiptId: 0, message: 'Invalid test:settings:write receiptId' },
])(
  'restores settings when their write returns receipt id $receiptId',
  async ({ receiptId, message }) => {
    mockArchiveSetup(receiptId)
    send.mockResolvedValue({ restored: true })

    await expect(
      cleanupFixtures({ page }, async (cleanup) => {
        await leaveMonthInArchive(cleanup, pollExpect)
      }),
    ).rejects.toThrow(message)
    expect(send.mock.calls.slice(6)).toEqual(archiveRestorations)
  },
)

it.each([
  'test:change-log:age failed: Journal receipt 22 is still open',
  'Command reply lost',
])(
  'fails immediately on %s and recovers the server month for cleanup',
  async (message) => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-03-31T23:59:59Z'))
    const refusal = new Error(message)
    mockArchiveSetup()
    send.mockRejectedValueOnce(refusal).mockResolvedValueOnce(archiveAge)
    mockArchiveCleanup(archiveAge.month)

    await expect(
      cleanupFixtures({ page }, async (cleanup) => {
        await leaveMonthInArchive(cleanup, pollExpect, { host: archiveHost })
      }),
    ).rejects.toBe(refusal)
    expect(send.mock.calls.slice(6)).toEqual([
      ['test:change-log:age', ageRequest],
      ['test:change-log:age', ageRequest],
      ['test:change-log:forget', { month: '2025-12' }],
      ['test:change-log:batches', {}],
      ...archiveRestorations,
    ])
    expect(commandRoutes.mock.calls.slice(6)).toEqual([
      ['test:change-log:age', archiveHost],
      ['test:change-log:age', archiveHost],
      ...archiveCleanupRoutes,
    ])
  },
)

it('waits for the pending age reply before forgetting the month after a poll timeout', async () => {
  const ageSent = Promise.withResolvers<void>()
  const ageReply = Promise.withResolvers<typeof archiveAge>()
  const cleanupStarted = Promise.withResolvers<void>()
  const timeout = new Error('Age poll timed out')
  const timedOutPoll = {
    poll: (read: () => Promise<unknown>) => ({
      toBe: async () => {
        void read()
        await ageSent.promise
        throw timeout
      },
    }),
  } as unknown as Expect

  mockArchiveSetup()
  send.mockImplementationOnce(() => {
    ageSent.resolve()
    return ageReply.promise
  })
  mockArchiveCleanup(archiveAge.month)

  const run = cleanupFixtures({ page }, async (cleanup) => {
    await leaveMonthInArchive(
      {
        defer(operation) {
          cleanup.defer(() => {
            cleanupStarted.resolve()
            return operation()
          })
        },
      },
      timedOutPoll,
      { host: archiveHost },
    )
  })
  const outcome = expect(run).rejects.toBe(timeout)
  await cleanupStarted.promise
  try {
    expect(send.mock.calls.slice(6)).toEqual([
      ['test:change-log:age', ageRequest],
    ])
  } finally {
    ageReply.resolve(archiveAge)
    await outcome
  }
  expect(send.mock.calls.slice(6)).toEqual([
    ['test:change-log:age', ageRequest],
    ['test:change-log:forget', { month: archiveAge.month }],
    ['test:change-log:batches', {}],
    ...archiveRestorations,
  ])
  expect(commandRoutes.mock.calls.slice(6)).toEqual([
    ['test:change-log:age', archiveHost],
    ...archiveCleanupRoutes,
  ])
})

it('does not retry the transfer when an empty report arrives during cleanup', async () => {
  const reportSent = Promise.withResolvers<void>()
  const report = Promise.withResolvers<{ batches: []; liveMonths: [] }>()
  const forgetSent = Promise.withResolvers<void>()
  const forgottenMonth = {
    month: archiveAge.month,
    entries: 0,
    files: 0,
    batch: false,
  }
  const forgetReply = Promise.withResolvers<typeof forgottenMonth>()
  mockArchiveSetup()
  send
    .mockResolvedValueOnce(archiveAge)
    .mockResolvedValueOnce({ restored: true })
    .mockResolvedValueOnce(cronReply)
    .mockImplementationOnce(() => {
      reportSent.resolve()
      return report.promise
    })
    .mockImplementation(async (command: string) => {
      if (command === 'test:change-log:forget') {
        forgetSent.resolve()
        return forgetReply.promise
      }
      if (command === 'test:change-log:batches')
        return { batches: [], liveMonths: [] }
      if (command === 'test:cron:fire') return cronReply
      return { restored: true }
    })

  const { outcome, callbackFinished } = runArchiveWithTransferTimeout(
    reportSent.promise,
  )
  await forgetSent.promise
  try {
    report.resolve({ batches: [], liveMonths: [] })
    await callbackFinished
    expect(send.mock.calls.slice(8)).toEqual([
      ['test:cron:fire', cronRequest],
      ['test:change-log:batches', {}],
      ['test:change-log:forget', { month: archiveAge.month }],
    ])
  } finally {
    forgetReply.resolve(forgottenMonth)
    await outcome
  }
})

it.each([null, 'Transfer retry reply lost'])(
  'waits before forgetting the month until the sent retry settles (%s)',
  async (refusal) => {
    const retrySent = Promise.withResolvers<void>()
    const retryReply = Promise.withResolvers<typeof cronReply>()
    mockArchiveSetup()
    send
      .mockResolvedValueOnce(archiveAge)
      .mockResolvedValueOnce({ restored: true })
      .mockResolvedValueOnce(cronReply)
      .mockResolvedValueOnce({ batches: [], liveMonths: [] })
      .mockImplementationOnce(() => {
        retrySent.resolve()
        return retryReply.promise
      })
    mockArchiveCleanup(archiveAge.month)

    const { outcome, callbackFinished, cleanupStarted } =
      runArchiveWithTransferTimeout(retrySent.promise)
    const transferCalls = [
      ['test:cron:fire', cronRequest],
      ['test:change-log:batches', {}],
      ['test:cron:fire', cronRequest],
    ]
    await cleanupStarted
    try {
      // Let teardown run while the retry reply is still held by the test.
      await setImmediate()
      expect(send.mock.calls.slice(8)).toEqual(transferCalls)
    } finally {
      if (refusal) retryReply.reject(new Error(refusal))
      else retryReply.resolve(cronReply)
      await callbackFinished
      await outcome
    }
    expect(send.mock.calls.slice(8)).toEqual([
      ...transferCalls,
      ['test:change-log:forget', { month: archiveAge.month }],
      ['test:change-log:batches', {}],
      ...archiveRestorations,
    ])
  },
)

it.each([
  {
    reason: 'test:change-log:age failed: Journal receipt 21 is still open',
    cleanupFailure: null,
  },
  {
    reason: 'test:change-log:age failed: The receipt has no changes',
    cleanupFailure:
      "Cannot locate the archived-month fixture's receipt 21: test:change-log:age failed: The receipt has no changes",
  },
  {
    reason: 'test:change-log:age failed: Unknown command: test:change-log:age',
    cleanupFailure:
      "Cannot locate the archived-month fixture's receipt 21: test:change-log:age failed: Unknown command: test:change-log:age",
  },
])(
  'restores settings and the schedule when recovery replies $reason',
  async ({ reason, cleanupFailure }) => {
    const primary = new Error('Command reply lost')
    mockArchiveSetup()
    send
      .mockRejectedValueOnce(primary)
      .mockRejectedValueOnce(new Error(reason))
      .mockResolvedValue({ restored: true })

    const run = cleanupFixtures({ page }, async (cleanup) => {
      await leaveMonthInArchive(cleanup, pollExpect)
    })
    if (cleanupFailure) {
      await expect(run).rejects.toMatchObject({
        errors: [primary, new Error(cleanupFailure)],
      })
    } else {
      await expect(run).rejects.toBe(primary)
    }
    expect(send.mock.calls.slice(6)).toEqual([
      ['test:change-log:age', ageRequest],
      ['test:change-log:age', ageRequest],
      ...archiveRestorations,
    ])
  },
)

it('restores settings and the schedule when aging never sends a request', async () => {
  const timeout = new Error('Age poll timed out before it started')
  const unstartedPoll = {
    poll: () => ({
      toBe: async () => {
        throw timeout
      },
    }),
  } as unknown as Expect
  mockArchiveSetup()
  send.mockResolvedValue({ restored: true })

  await expect(
    cleanupFixtures({ page }, async (cleanup) => {
      await leaveMonthInArchive(cleanup, unstartedPoll)
    }),
  ).rejects.toBe(timeout)
  expect(send.mock.calls.slice(6)).toEqual(archiveRestorations)
})

it.each([
  { ...archiveAge, changesMonth: archiveAge.month },
  { ...archiveAge, receipts: [{ ...archiveReceipt, entries: 1 }] },
])(
  'rejects invalid split aging and forgets the month the command returned',
  async (result) => {
    mockArchiveSetup()
    send.mockResolvedValueOnce(result)
    mockArchiveCleanup(result.month)

    await expect(
      cleanupFixtures({ page }, async (cleanup) => {
        await leaveMonthInArchive(cleanup, pollExpect)
      }),
    ).rejects.toThrow(
      `Invalid split aging for journal receipt 21: ${JSON.stringify(result)}`,
    )
    expect(send.mock.calls.slice(6)).toEqual([
      ['test:change-log:age', ageRequest],
      ['test:change-log:forget', { month: result.month }],
      ['test:change-log:batches', {}],
      ...archiveRestorations,
    ])
  },
)

it.each([
  { batches: [otherBatch], liveMonths: [], cleanupFailure: null },
  {
    batches: [otherBatch, archivedBatch],
    liveMonths: [],
    cleanupFailure: 'The archived-month fixture left 2025-12 in the archive',
  },
  {
    batches: [otherBatch],
    liveMonths: ['2025-12'],
    cleanupFailure: 'The archived-month fixture left 2025-12 in the journal',
  },
])(
  'forgets only its month after an extra transfer and checks both lists ($cleanupFailure)',
  async ({ batches, liveMonths, cleanupFailure }) => {
    mockArchiveSetup()
    send
      .mockResolvedValueOnce(archiveAge)
      .mockResolvedValueOnce({ restored: true })
      .mockResolvedValueOnce(cronReply)
      .mockResolvedValueOnce({
        batches: [otherBatch, archivedBatch],
        liveMonths: [],
      })
    mockArchiveCleanup(archivedBatch.month, { batches, liveMonths })

    const run = cleanupFixtures({ page }, async (cleanup) => {
      await leaveMonthInArchive(cleanup, pollExpect)
    })
    const extraBatch = new Error(
      "The nightly transfer moved more than the fixture's month: 2025-11, 2025-12",
    )
    if (cleanupFailure) {
      await expect(run).rejects.toMatchObject({
        errors: [extraBatch, new Error(cleanupFailure)],
      })
    } else {
      await expect(run).rejects.toThrow(extraBatch.message)
    }
    expect(send.mock.calls.slice(10)).toEqual([
      ['test:change-log:forget', { month: archivedBatch.month }],
      ['test:change-log:batches', {}],
      ...archiveRestorations,
    ])
  },
)
