import net from 'node:net'
import { afterEach, expect, it, vi } from 'vitest'

import {
  readAnalyticsVisit,
  type AnalyticsVisitExpectedAction,
  type AnalyticsVisitProbe,
} from './analyticsVisit.mjs'
import { createCommandChannel } from './commandChannel.mjs'

const FIRST_KEY = '0123456789abcdef0123456789abcdef'
const SECOND_KEY = 'fedcba9876543210fedcba9876543210'
const FIRST_ACTION: AnalyticsVisitExpectedAction = {
  entryKey: FIRST_KEY,
  actionName: 'Save_Item: v2',
  occurrence: 1,
}
const SECOND_ACTION: AnalyticsVisitExpectedAction = {
  entryKey: SECOND_KEY,
  actionName: ' Confirm_Item ',
  occurrence: 2,
}
const PROBE: AnalyticsVisitProbe = {
  afterGeneration: 7,
  actions: [FIRST_ACTION, SECOND_ACTION],
}
const WAITING_REPLY = {
  state: 'waiting',
  browserSessionId: null,
  visitNo: null,
  publishedGeneration: null,
  matchedActionCount: 0,
}
const READY_REPLY = {
  state: 'ready',
  browserSessionId: 12,
  visitNo: 4,
  publishedGeneration: 8,
  matchedActionCount: 2,
}

afterEach(() => {
  vi.restoreAllMocks()
})

/** Ask through the real shared command transport with an in-memory socket. */
function exchange(
  probe: AnalyticsVisitProbe,
  reply: { status: 'ok' | 'error'; payload: unknown },
) {
  const socket = new net.Socket()
  const write = vi.spyOn(socket, 'write').mockReturnValue(true)
  const connect = vi.spyOn(net, 'connect').mockReturnValueOnce(socket)
  const result = readAnalyticsVisit(
    createCommandChannel({ host: 'command.test', port: 9000, timeoutMs: 1000 }),
    probe,
  )
  socket.emit('connect')
  const request: unknown = JSON.parse(String(write.mock.calls[0]?.[0]))
  socket.emit('data', Buffer.from(JSON.stringify(reply) + '\n'))
  expect(connect).toHaveBeenCalledTimes(1)
  expect(write).toHaveBeenCalledTimes(1)
  connect.mockRestore()
  return { result, request }
}

function expectNoLeak(message: string, forbidden: readonly string[]) {
  for (const snippet of forbidden) {
    expect(message).not.toContain(snippet)
  }
}

it('sends the exact probe over the command channel and returns ready or waiting results', async () => {
  const ready = exchange(PROBE, { status: 'ok', payload: READY_REPLY })
  expect(ready.request).toEqual({
    correlationId: expect.any(String),
    command: 'test:analytics:visit',
    payload: PROBE,
  })
  await expect(ready.result).resolves.toEqual(READY_REPLY)

  const waiting = exchange(PROBE, { status: 'ok', payload: WAITING_REPLY })
  expect(waiting.request).toEqual({
    correlationId: expect.any(String),
    command: 'test:analytics:visit',
    payload: PROBE,
  })
  await expect(waiting.result).resolves.toEqual(WAITING_REPLY)

  const minProbe: AnalyticsVisitProbe = {
    afterGeneration: 0,
    actions: [{ entryKey: FIRST_KEY, actionName: 'a', occurrence: 1 }],
  }
  const minReady = {
    state: 'ready',
    browserSessionId: 1,
    visitNo: 1,
    publishedGeneration: 1,
    matchedActionCount: 1,
  }
  const minExchange = exchange(minProbe, { status: 'ok', payload: minReady })
  await expect(minExchange.result).resolves.toEqual(minReady)

  const maxActions: AnalyticsVisitExpectedAction[] = [
    { entryKey: FIRST_KEY, actionName: 'é'.repeat(100), occurrence: 500 },
    { entryKey: SECOND_KEY, actionName: '😀'.repeat(100), occurrence: 500 },
    ...Array.from({ length: 14 }, (_, index) => ({
      entryKey: FIRST_KEY,
      actionName: `Action_${index + 1}`,
      occurrence: index + 1,
    })),
  ]
  const maxWaiting = exchange(
    { afterGeneration: Number.MAX_SAFE_INTEGER, actions: maxActions },
    { status: 'ok', payload: WAITING_REPLY },
  )
  await expect(maxWaiting.result).resolves.toEqual(WAITING_REPLY)

  const maxReadyReply = {
    state: 'ready',
    browserSessionId: Number.MAX_SAFE_INTEGER,
    visitNo: Number.MAX_SAFE_INTEGER,
    publishedGeneration: Number.MAX_SAFE_INTEGER,
    matchedActionCount: 16,
  }
  const maxReady = exchange(
    { afterGeneration: Number.MAX_SAFE_INTEGER - 1, actions: maxActions },
    { status: 'ok', payload: maxReadyReply },
  )
  await expect(maxReady.result).resolves.toEqual(maxReadyReply)

  const nullProtoAction = Object.assign(Object.create(null), FIRST_ACTION)
  const nullProtoProbe = Object.assign(Object.create(null), {
    afterGeneration: 0,
    actions: [nullProtoAction],
  }) as AnalyticsVisitProbe
  const nullProtoExchange = exchange(nullProtoProbe, {
    status: 'ok',
    payload: minReady,
  })
  await expect(nullProtoExchange.result).resolves.toEqual(minReady)
})

it('rejects invalid probes before calling the channel without echoing example values', async () => {
  const sendCommand = vi.fn()
  const seventeenActions = Array.from({ length: 17 }, (_, index) => ({
    entryKey: FIRST_KEY,
    actionName: `Save_Item_${index + 1}`,
    occurrence: 1,
  }))
  const sparseActions = new Array<AnalyticsVisitExpectedAction>(1)
  const nonEnumerableProbe = Object.defineProperty(
    { afterGeneration: 0, extraRoot: 'secret-root' },
    'actions',
    { value: [FIRST_ACTION], enumerable: false },
  )
  const nonEnumerableAction = Object.defineProperty(
    {
      entryKey: FIRST_KEY,
      actionName: 'Save_Item',
      extraAction: 'secret-action',
    },
    'occurrence',
    { value: 1, enumerable: false },
  )

  const invalidProbes: readonly unknown[] = [
    null,
    undefined,
    'Save_Item',
    [],
    new Date(),
    Object.create(PROBE),
    nonEnumerableProbe,
    { actions: [FIRST_ACTION] },
    { afterGeneration: 0 },
    { ...PROBE, extraRoot: 'secret-root' },
    { unexpectedRoot: 0, actions: [FIRST_ACTION] },
    { afterGeneration: -1, actions: [FIRST_ACTION] },
    { afterGeneration: 1.5, actions: [FIRST_ACTION] },
    { afterGeneration: Number.NaN, actions: [FIRST_ACTION] },
    { afterGeneration: Number.POSITIVE_INFINITY, actions: [FIRST_ACTION] },
    { afterGeneration: Number.MAX_SAFE_INTEGER + 1, actions: [FIRST_ACTION] },
    { afterGeneration: '0', actions: [FIRST_ACTION] },
    { afterGeneration: true, actions: [FIRST_ACTION] },
    { afterGeneration: null, actions: [FIRST_ACTION] },
    { afterGeneration: 0, actions: [] },
    { afterGeneration: 0, actions: seventeenActions },
    { afterGeneration: 0, actions: [FIRST_ACTION, { ...FIRST_ACTION }] },
    { afterGeneration: 0, actions: { 0: FIRST_ACTION } },
    { afterGeneration: 0, actions: 'Save_Item' },
    { afterGeneration: 0, actions: null },
    { afterGeneration: 0, actions: sparseActions },
    { afterGeneration: 0, actions: [null] },
    { afterGeneration: 0, actions: [[FIRST_KEY, 'Save_Item', 1]] },
    { afterGeneration: 0, actions: [Object.create(FIRST_ACTION)] },
    { afterGeneration: 0, actions: [nonEnumerableAction] },
    {
      afterGeneration: 0,
      actions: [{ actionName: 'Save_Item', occurrence: 1 }],
    },
    { afterGeneration: 0, actions: [{ entryKey: FIRST_KEY, occurrence: 1 }] },
    {
      afterGeneration: 0,
      actions: [{ entryKey: FIRST_KEY, actionName: 'Save_Item' }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, extraAction: 'secret-action' }],
    },
    {
      afterGeneration: 0,
      actions: [
        { entryKey: FIRST_KEY, actionName: 'Save_Item', unexpectedField: 1 },
      ],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, entryKey: FIRST_KEY.slice(1) }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, entryKey: `${FIRST_KEY}a` }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, entryKey: FIRST_KEY.toUpperCase() }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, entryKey: 'g'.repeat(32) }],
    },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, entryKey: 123 }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, actionName: '' }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, actionName: '   ' }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, actionName: '\t\n' }] },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: '\u00A0' }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: '\u0085' }],
    },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, actionName: '\0' }] },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: ' \0\u0085 ' }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: 'é'.repeat(101) }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: '😀'.repeat(101) }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: 'a\uD800b' }],
    },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, actionName: 'a\uDC00b' }],
    },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, actionName: 42 }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: 0 }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: -1 }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: 501 }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: 1.5 }] },
    {
      afterGeneration: 0,
      actions: [{ ...FIRST_ACTION, occurrence: Number.NaN }],
    },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: '1' }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: true }] },
    { afterGeneration: 0, actions: [{ ...FIRST_ACTION, occurrence: null }] },
  ]

  const forbidden = [
    FIRST_KEY,
    FIRST_KEY.toUpperCase(),
    SECOND_KEY,
    'Save_Item',
    'Confirm_Item',
    'secret-root',
    'secret-action',
    'extraRoot',
    'extraAction',
    'unexpectedRoot',
    'unexpectedField',
    'gggg',
  ]

  for (const invalid of invalidProbes) {
    let error: unknown
    try {
      await readAnalyticsVisit(sendCommand, invalid as AnalyticsVisitProbe)
    } catch (caught) {
      error = caught
    }
    expect(error).toBeInstanceOf(Error)
    const message = (error as Error).message
    expect(message).toBe('Invalid analytics visit probe')
    expectNoLeak(message, forbidden)
  }

  expect(sendCommand).not.toHaveBeenCalled()
})

it('rejects malformed replies, broken state bounds and channel failures without leaking data', async () => {
  const forbidden = [
    FIRST_KEY,
    SECOND_KEY,
    'Save_Item',
    'Confirm_Item',
    'server-secret',
    'socket-secret',
    'reply-secret',
    '10.0.0.1',
  ]

  const refused = exchange(PROBE, {
    status: 'error',
    payload: {
      message: `Cannot read analytics visit: server-secret ${FIRST_KEY} Save_Item`,
    },
  })
  await expect(refused.result).rejects.toEqual(
    new Error('Analytics command failed: test:analytics:visit'),
  )

  const brokenSocket = new net.Socket()
  const brokenConnect = vi
    .spyOn(net, 'connect')
    .mockReturnValueOnce(brokenSocket)
  const socketFailure = readAnalyticsVisit(
    createCommandChannel({ host: 'command.test', port: 9000, timeoutMs: 1000 }),
    PROBE,
  )
  brokenSocket.emit(
    'error',
    new Error(`ECONNREFUSED 10.0.0.1:9000 socket-secret ${FIRST_KEY}`),
  )
  expect(brokenConnect).toHaveBeenCalledTimes(1)
  brokenConnect.mockRestore()
  await expect(socketFailure).rejects.toEqual(
    new Error('Analytics command failed: test:analytics:visit'),
  )

  const channelFailure = readAnalyticsVisit(async () => {
    throw new Error(`server-secret ${SECOND_KEY} Confirm_Item`)
  }, PROBE)
  await expect(channelFailure).rejects.toEqual(
    new Error('Analytics command failed: test:analytics:visit'),
  )

  const malformedPayloads: readonly unknown[] = [
    [],
    'ready',
    null,
    {},
    {
      browserSessionId: 12,
      visitNo: 4,
      publishedGeneration: 8,
      matchedActionCount: 2,
    },
    {
      state: 'ready',
      visitNo: 4,
      publishedGeneration: 8,
      matchedActionCount: 2,
    },
    { ...WAITING_REPLY, detail: 'reply-secret' },
    { ...READY_REPLY, detail: 'reply-secret' },
    { ...WAITING_REPLY, state: 'partial' },
    { ...WAITING_REPLY, state: null },
    { ...WAITING_REPLY, browserSessionId: 12 },
    { ...WAITING_REPLY, visitNo: 4 },
    { ...WAITING_REPLY, publishedGeneration: 8 },
    { ...WAITING_REPLY, matchedActionCount: 1 },
    { ...WAITING_REPLY, matchedActionCount: '0' },
    { ...READY_REPLY, browserSessionId: null },
    { ...READY_REPLY, browserSessionId: 0 },
    { ...READY_REPLY, browserSessionId: -1 },
    { ...READY_REPLY, browserSessionId: 1.5 },
    { ...READY_REPLY, browserSessionId: '12' },
    { ...READY_REPLY, browserSessionId: Number.MAX_SAFE_INTEGER + 1 },
    { ...READY_REPLY, visitNo: null },
    { ...READY_REPLY, visitNo: 0 },
    { ...READY_REPLY, visitNo: -1 },
    { ...READY_REPLY, visitNo: 1.5 },
    { ...READY_REPLY, visitNo: '4' },
    { ...READY_REPLY, visitNo: Number.MAX_SAFE_INTEGER + 1 },
    { ...READY_REPLY, publishedGeneration: null },
    { ...READY_REPLY, publishedGeneration: 0 },
    { ...READY_REPLY, publishedGeneration: -1 },
    { ...READY_REPLY, publishedGeneration: 1.5 },
    { ...READY_REPLY, publishedGeneration: '8' },
    { ...READY_REPLY, publishedGeneration: Number.MAX_SAFE_INTEGER + 1 },
    { ...READY_REPLY, publishedGeneration: 7 },
    { ...READY_REPLY, publishedGeneration: 6 },
    { ...READY_REPLY, matchedActionCount: null },
    { ...READY_REPLY, matchedActionCount: 0 },
    { ...READY_REPLY, matchedActionCount: 1 },
    { ...READY_REPLY, matchedActionCount: 3 },
    { ...READY_REPLY, matchedActionCount: 2.5 },
    { ...READY_REPLY, matchedActionCount: '2' },
  ]

  for (const payload of malformedPayloads) {
    const { result } = exchange(PROBE, { status: 'ok', payload })
    let error: unknown
    try {
      await result
    } catch (caught) {
      error = caught
    }
    expect(error, JSON.stringify(payload)).toBeInstanceOf(Error)
    const message = (error as Error).message
    expect(message).toBe('Invalid analytics visit probe reply')
    expectNoLeak(message, forbidden)
  }

  const maxBoundaryReady = exchange(
    { afterGeneration: Number.MAX_SAFE_INTEGER, actions: [FIRST_ACTION] },
    {
      status: 'ok',
      payload: {
        state: 'ready',
        browserSessionId: 1,
        visitNo: 1,
        publishedGeneration: Number.MAX_SAFE_INTEGER,
        matchedActionCount: 1,
      },
    },
  )
  await expect(maxBoundaryReady.result).rejects.toEqual(
    new Error('Invalid analytics visit probe reply'),
  )

  const nonEnumerableReply = Object.defineProperty(
    {
      state: 'ready',
      browserSessionId: 12,
      visitNo: 4,
      publishedGeneration: 8,
      detail: 'reply-secret',
    },
    'matchedActionCount',
    { value: 2, enumerable: false },
  )
  for (const stubReply of [
    Object.create(READY_REPLY),
    nonEnumerableReply,
    { ...WAITING_REPLY, matchedActionCount: -0 },
  ]) {
    const stubResult = readAnalyticsVisit(
      async () => stubReply as Record<string, unknown>,
      PROBE,
    )
    await expect(stubResult).rejects.toEqual(
      new Error('Invalid analytics visit probe reply'),
    )
  }
})
