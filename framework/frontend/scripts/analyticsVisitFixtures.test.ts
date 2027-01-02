import net from 'node:net'
import { afterEach, expect, it, vi } from 'vitest'

import {
  AnalyticsVisitCommandRefusedError,
  dropWebSocketConnection,
  startImpersonation,
  stopImpersonation,
  type AnalyticsVisitFixtureCommandChannel,
  type StartImpersonationRequest,
  type StopImpersonationRequest,
} from './analyticsVisitFixtures.mjs'
import { createCommandChannel } from './commandChannel.mjs'
import { StandCommandEndpointError } from './standCommand.mjs'

const ACCEPT_KEY = 's3pPLMBiTxaQ9kYGzzhZRbK+xOo='
const OTHER_ACCEPT_KEY = 'x9kYGzzhZRbK+xOos3pPLMBiTxa='
const INITIAL_TOKEN = '0123456789abcdef0123456789abcdef'
const ROTATED_TOKEN = 'fedcba9876543210fedcba9876543210'
const RESTORED_TOKEN = 'abcdef0123456789abcdef0123456789'
const TARGET_USER_A = 41
const ADMIN_USER_B = 87

afterEach(() => {
  vi.restoreAllMocks()
})

/** Drive one request through the real command-channel transport over an in-memory socket. */
function exchange<T>(
  invoke: (sendCommand: AnalyticsVisitFixtureCommandChannel) => Promise<T>,
  reply: { status: 'ok' | 'error'; payload: unknown },
  useRefusalClass = false,
) {
  const socket = new net.Socket()
  const write = vi.spyOn(socket, 'write').mockReturnValue(true)
  const connect = vi.spyOn(net, 'connect').mockReturnValueOnce(socket)
  const channel = createCommandChannel({
    host: 'command.test',
    port: 9000,
    timeoutMs: 1000,
    refuse: useRefusalClass
      ? (message) => new AnalyticsVisitCommandRefusedError(message)
      : undefined,
  })
  const result = invoke(channel)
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

it('sends exact connection-drop and impersonation commands and accepts preserved or rotated tokens', async () => {
  const dropped = exchange(
    (send) => dropWebSocketConnection(send, ACCEPT_KEY),
    {
      status: 'ok',
      payload: { acceptKey: ACCEPT_KEY, dropped: true },
    },
  )
  expect(dropped.request).toEqual({
    correlationId: expect.any(String),
    command: 'test:connection:drop',
    payload: { acceptKey: ACCEPT_KEY },
  })
  await expect(dropped.result).resolves.toEqual({
    acceptKey: ACCEPT_KEY,
    dropped: true,
  })

  const startedSameToken = exchange(
    (send) =>
      startImpersonation(send, {
        sessionToken: INITIAL_TOKEN,
        targetUserId: TARGET_USER_A,
        adminUserId: ADMIN_USER_B,
      }),
    {
      status: 'ok',
      payload: {
        sessionToken: INITIAL_TOKEN,
        userId: TARGET_USER_A,
        impersonatorUserId: ADMIN_USER_B,
      },
    },
  )
  expect(startedSameToken.request).toEqual({
    correlationId: expect.any(String),
    command: 'impersonate:start',
    payload: {
      sessionToken: INITIAL_TOKEN,
      targetUserId: TARGET_USER_A,
    },
  })
  await expect(startedSameToken.result).resolves.toEqual({
    sessionToken: INITIAL_TOKEN,
    userId: TARGET_USER_A,
    impersonatorUserId: ADMIN_USER_B,
  })

  const nullProtoStart = Object.assign(Object.create(null), {
    sessionToken: INITIAL_TOKEN,
    targetUserId: TARGET_USER_A,
    adminUserId: ADMIN_USER_B,
  }) as StartImpersonationRequest
  const startedRotatedToken = exchange(
    (send) => startImpersonation(send, nullProtoStart),
    {
      status: 'ok',
      payload: Object.assign(Object.create(null), {
        sessionToken: ROTATED_TOKEN,
        userId: TARGET_USER_A,
        impersonatorUserId: ADMIN_USER_B,
      }),
    },
  )
  await expect(startedRotatedToken.result).resolves.toEqual({
    sessionToken: ROTATED_TOKEN,
    userId: TARGET_USER_A,
    impersonatorUserId: ADMIN_USER_B,
  })

  const stoppedSameToken = exchange(
    (send) =>
      stopImpersonation(send, {
        sessionToken: ROTATED_TOKEN,
        adminUserId: ADMIN_USER_B,
      }),
    {
      status: 'ok',
      payload: {
        sessionToken: ROTATED_TOKEN,
        userId: ADMIN_USER_B,
        impersonatorUserId: null,
      },
    },
  )
  expect(stoppedSameToken.request).toEqual({
    correlationId: expect.any(String),
    command: 'impersonate:stop',
    payload: { sessionToken: ROTATED_TOKEN },
  })
  await expect(stoppedSameToken.result).resolves.toEqual({
    sessionToken: ROTATED_TOKEN,
    userId: ADMIN_USER_B,
    impersonatorUserId: null,
  })

  const nullProtoStop = Object.assign(Object.create(null), {
    sessionToken: ROTATED_TOKEN,
    adminUserId: ADMIN_USER_B,
  }) as StopImpersonationRequest
  const stoppedRotatedToken = exchange(
    (send) => stopImpersonation(send, nullProtoStop),
    {
      status: 'ok',
      payload: {
        sessionToken: RESTORED_TOKEN,
        userId: ADMIN_USER_B,
        impersonatorUserId: null,
      },
    },
  )
  await expect(stoppedRotatedToken.result).resolves.toEqual({
    sessionToken: RESTORED_TOKEN,
    userId: ADMIN_USER_B,
    impersonatorUserId: null,
  })
})

it('rejects invalid requests before calling the command channel without leaking inputs', async () => {
  const sendCommand = vi.fn()
  const forbidden = [
    ACCEPT_KEY,
    OTHER_ACCEPT_KEY,
    INITIAL_TOKEN,
    ROTATED_TOKEN,
    String(TARGET_USER_A),
    String(ADMIN_USER_B),
    'secret-field',
    'secret-token',
    'secret-key',
  ]

  for (const invalidChannel of [null, undefined, 'send', {}]) {
    await expect(
      dropWebSocketConnection(
        invalidChannel as unknown as AnalyticsVisitFixtureCommandChannel,
        ACCEPT_KEY,
      ),
    ).rejects.toEqual(new Error('Invalid analytics command channel'))
    await expect(
      startImpersonation(
        invalidChannel as unknown as AnalyticsVisitFixtureCommandChannel,
        {
          sessionToken: INITIAL_TOKEN,
          targetUserId: TARGET_USER_A,
          adminUserId: ADMIN_USER_B,
        },
      ),
    ).rejects.toEqual(new Error('Invalid analytics command channel'))
    await expect(
      stopImpersonation(
        invalidChannel as unknown as AnalyticsVisitFixtureCommandChannel,
        {
          sessionToken: INITIAL_TOKEN,
          adminUserId: ADMIN_USER_B,
        },
      ),
    ).rejects.toEqual(new Error('Invalid analytics command channel'))
  }

  const invalidTokens: readonly unknown[] = [
    '',
    '   ',
    ` ${ACCEPT_KEY}`,
    `${INITIAL_TOKEN} `,
    'secret\0token',
    'secret\ntoken',
    'secret\u0085token',
    'secret\u00A0token',
    'secret\uD800token',
    'secret\uDC00token',
    null,
    undefined,
    42,
    {},
    [ACCEPT_KEY],
  ]

  for (const badAcceptKey of invalidTokens) {
    let error: unknown
    try {
      await dropWebSocketConnection(sendCommand, badAcceptKey as string)
    } catch (caught) {
      error = caught
    }
    expect(error).toBeInstanceOf(Error)
    const message = (error as Error).message
    expect(message).toBe('Invalid analytics connection-drop request')
    expectNoLeak(message, forbidden)
  }

  const validStart: StartImpersonationRequest = {
    sessionToken: INITIAL_TOKEN,
    targetUserId: TARGET_USER_A,
    adminUserId: ADMIN_USER_B,
  }
  const nonEnumerableStart = Object.defineProperty(
    {
      sessionToken: INITIAL_TOKEN,
      targetUserId: TARGET_USER_A,
      extra: 'secret-field',
    },
    'adminUserId',
    { value: ADMIN_USER_B, enumerable: false },
  )
  const invalidStartRequests: readonly unknown[] = [
    null,
    undefined,
    INITIAL_TOKEN,
    [],
    Object.create(validStart),
    nonEnumerableStart,
    { sessionToken: INITIAL_TOKEN, targetUserId: TARGET_USER_A },
    { sessionToken: INITIAL_TOKEN, adminUserId: ADMIN_USER_B },
    { targetUserId: TARGET_USER_A, adminUserId: ADMIN_USER_B },
    { ...validStart, extra: 'secret-field' },
    ...invalidTokens.map((sessionToken) => ({ ...validStart, sessionToken })),
    { ...validStart, targetUserId: 0 },
    { ...validStart, targetUserId: -1 },
    { ...validStart, targetUserId: 1.5 },
    { ...validStart, targetUserId: Number.NaN },
    { ...validStart, targetUserId: Number.MAX_SAFE_INTEGER + 1 },
    { ...validStart, targetUserId: String(TARGET_USER_A) },
    { ...validStart, targetUserId: null },
    { ...validStart, adminUserId: 0 },
    { ...validStart, adminUserId: -5 },
    { ...validStart, adminUserId: 2.5 },
    { ...validStart, adminUserId: Number.POSITIVE_INFINITY },
    { ...validStart, adminUserId: Number.MAX_SAFE_INTEGER + 1 },
    { ...validStart, adminUserId: String(ADMIN_USER_B) },
    { ...validStart, adminUserId: null },
    { ...validStart, targetUserId: ADMIN_USER_B, adminUserId: ADMIN_USER_B },
  ]

  for (const badStart of invalidStartRequests) {
    let error: unknown
    try {
      await startImpersonation(
        sendCommand,
        badStart as StartImpersonationRequest,
      )
    } catch (caught) {
      error = caught
    }
    expect(error).toBeInstanceOf(Error)
    const message = (error as Error).message
    expect(message).toBe('Invalid analytics impersonation start request')
    expectNoLeak(message, forbidden)
  }

  const validStop: StopImpersonationRequest = {
    sessionToken: ROTATED_TOKEN,
    adminUserId: ADMIN_USER_B,
  }
  const nonEnumerableStop = Object.defineProperty(
    { sessionToken: ROTATED_TOKEN, extra: 'secret-field' },
    'adminUserId',
    { value: ADMIN_USER_B, enumerable: false },
  )
  const invalidStopRequests: readonly unknown[] = [
    null,
    undefined,
    ROTATED_TOKEN,
    [],
    Object.create(validStop),
    nonEnumerableStop,
    { sessionToken: ROTATED_TOKEN },
    { adminUserId: ADMIN_USER_B },
    { ...validStop, targetUserId: TARGET_USER_A },
    { ...validStop, extra: 'secret-field' },
    ...invalidTokens.map((sessionToken) => ({ ...validStop, sessionToken })),
    { ...validStop, adminUserId: 0 },
    { ...validStop, adminUserId: -1 },
    { ...validStop, adminUserId: 1.25 },
    { ...validStop, adminUserId: Number.NaN },
    { ...validStop, adminUserId: Number.MAX_SAFE_INTEGER + 1 },
    { ...validStop, adminUserId: String(ADMIN_USER_B) },
    { ...validStop, adminUserId: null },
  ]

  for (const badStop of invalidStopRequests) {
    let error: unknown
    try {
      await stopImpersonation(sendCommand, badStop as StopImpersonationRequest)
    } catch (caught) {
      error = caught
    }
    expect(error).toBeInstanceOf(Error)
    const message = (error as Error).message
    expect(message).toBe('Invalid analytics impersonation stop request')
    expectNoLeak(message, forbidden)
  }

  expect(sendCommand).not.toHaveBeenCalled()
})

it('rejects channel failures, dropped:false, identity mismatches and malformed replies without leaking data', async () => {
  const forbidden = [
    ACCEPT_KEY,
    OTHER_ACCEPT_KEY,
    INITIAL_TOKEN,
    ROTATED_TOKEN,
    RESTORED_TOKEN,
    String(TARGET_USER_A),
    String(ADMIN_USER_B),
    'server-secret',
    'socket-secret',
    'reply-secret',
    '10.0.0.9',
  ]

  const dropRefused = exchange(
    (send) => dropWebSocketConnection(send, ACCEPT_KEY),
    {
      status: 'error',
      payload: { message: `Drop failed: server-secret ${ACCEPT_KEY}` },
    },
  )
  await expect(dropRefused.result).rejects.toEqual(
    new AnalyticsVisitCommandRefusedError(
      'Analytics command refused: test:connection:drop',
    ),
  )

  const dropUnknown = exchange(
    (send) => dropWebSocketConnection(send, ACCEPT_KEY),
    {
      status: 'error',
      payload: {},
    },
  )
  let dropUnknownError: unknown
  try {
    await dropUnknown.result
  } catch (caught) {
    dropUnknownError = caught
  }
  expect(dropUnknownError).toBeInstanceOf(Error)
  expect(dropUnknownError).not.toBeInstanceOf(AnalyticsVisitCommandRefusedError)
  expect((dropUnknownError as Error).message).toBe(
    'Analytics command failed: test:connection:drop',
  )

  for (const useRefusalClass of [false, true]) {
    const startExplicitRefusal = exchange(
      (send) =>
        startImpersonation(send, {
          sessionToken: INITIAL_TOKEN,
          targetUserId: TARGET_USER_A,
          adminUserId: ADMIN_USER_B,
        }),
      {
        status: 'error',
        payload: {
          message: `Session is not an admin session: server-secret ${INITIAL_TOKEN}`,
        },
      },
      useRefusalClass,
    )
    let explicitError: unknown
    try {
      await startExplicitRefusal.result
    } catch (caught) {
      explicitError = caught
    }
    expect(explicitError).toBeInstanceOf(AnalyticsVisitCommandRefusedError)
    expect((explicitError as Error).message).toBe(
      'Analytics command refused: impersonate:start',
    )
    expectNoLeak((explicitError as Error).message, forbidden)
  }

  const startPeerUnknown = exchange(
    (send) =>
      startImpersonation(send, {
        sessionToken: INITIAL_TOKEN,
        targetUserId: TARGET_USER_A,
        adminUserId: ADMIN_USER_B,
      }),
    {
      status: 'error',
      payload: {
        message: `Peer outcome unknown for ${INITIAL_TOKEN} on 10.0.0.9`,
      },
    },
    true,
  )
  let peerUnknownError: unknown
  try {
    await startPeerUnknown.result
  } catch (caught) {
    peerUnknownError = caught
  }
  expect(peerUnknownError).toBeInstanceOf(Error)
  expect(peerUnknownError).not.toBeInstanceOf(AnalyticsVisitCommandRefusedError)
  expect((peerUnknownError as Error).message).toBe(
    'Analytics command failed: impersonate:start',
  )

  await expect(
    startImpersonation(
      async () => {
        throw new StandCommandEndpointError(
          `COMMAND_HOST 10.0.0.9 server-secret ${INITIAL_TOKEN}`,
        )
      },
      {
        sessionToken: INITIAL_TOKEN,
        targetUserId: TARGET_USER_A,
        adminUserId: ADMIN_USER_B,
      },
    ),
  ).rejects.toEqual(
    new StandCommandEndpointError(
      'Analytics command endpoint is not configured',
    ),
  )

  const brokenSocket = new net.Socket()
  const brokenConnect = vi
    .spyOn(net, 'connect')
    .mockReturnValueOnce(brokenSocket)
  const stopSocketFailure = stopImpersonation(
    createCommandChannel({ host: 'command.test', port: 9000, timeoutMs: 1000 }),
    { sessionToken: ROTATED_TOKEN, adminUserId: ADMIN_USER_B },
  )
  brokenSocket.emit(
    'error',
    new Error(`ECONNREFUSED 10.0.0.9:9000 socket-secret ${ROTATED_TOKEN}`),
  )
  expect(brokenConnect).toHaveBeenCalledTimes(1)
  brokenConnect.mockRestore()
  await expect(stopSocketFailure).rejects.toEqual(
    new Error('Analytics command failed: impersonate:stop'),
  )

  const notDropped = exchange(
    (send) => dropWebSocketConnection(send, ACCEPT_KEY),
    {
      status: 'ok',
      payload: { acceptKey: ACCEPT_KEY, dropped: false },
    },
  )
  await expect(notDropped.result).rejects.toEqual(
    new Error('WebSocket connection was not dropped'),
  )

  for (const badDropPayload of [
    null,
    [],
    'dropped',
    {},
    { acceptKey: ACCEPT_KEY },
    { dropped: true },
    { acceptKey: ACCEPT_KEY, dropped: true, extra: 'reply-secret' },
    { acceptKey: OTHER_ACCEPT_KEY, dropped: true },
    { acceptKey: '', dropped: true },
    { acceptKey: ` ${ACCEPT_KEY}`, dropped: true },
    { acceptKey: ACCEPT_KEY, dropped: 1 },
    { acceptKey: ACCEPT_KEY, dropped: 'true' },
    { acceptKey: ACCEPT_KEY, dropped: null },
  ] as const) {
    const { result } = exchange(
      (send) => dropWebSocketConnection(send, ACCEPT_KEY),
      { status: 'ok', payload: badDropPayload },
    )
    let error: unknown
    try {
      await result
    } catch (caught) {
      error = caught
    }
    expect(error).toBeInstanceOf(Error)
    const message = (error as Error).message
    expect(message).toBe('Invalid analytics connection-drop reply')
    expectNoLeak(message, forbidden)
  }

  for (const mismatchedStart of [
    {
      sessionToken: ROTATED_TOKEN,
      userId: ADMIN_USER_B,
      impersonatorUserId: TARGET_USER_A,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: 999,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: 999,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: null,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: null,
      impersonatorUserId: ADMIN_USER_B,
    },
  ] as const) {
    const { result } = exchange(
      (send) =>
        startImpersonation(send, {
          sessionToken: INITIAL_TOKEN,
          targetUserId: TARGET_USER_A,
          adminUserId: ADMIN_USER_B,
        }),
      { status: 'ok', payload: mismatchedStart },
    )
    await expect(result).rejects.toEqual(
      new Error(
        'Analytics impersonation start reply did not match expected users',
      ),
    )
  }

  for (const mismatchedStop of [
    {
      sessionToken: RESTORED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: null,
    },
    {
      sessionToken: RESTORED_TOKEN,
      userId: ADMIN_USER_B,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: RESTORED_TOKEN,
      userId: ADMIN_USER_B,
      impersonatorUserId: TARGET_USER_A,
    },
    {
      sessionToken: RESTORED_TOKEN,
      userId: null,
      impersonatorUserId: null,
    },
  ] as const) {
    const { result } = exchange(
      (send) =>
        stopImpersonation(send, {
          sessionToken: ROTATED_TOKEN,
          adminUserId: ADMIN_USER_B,
        }),
      { status: 'ok', payload: mismatchedStop },
    )
    await expect(result).rejects.toEqual(
      new Error(
        'Analytics impersonation stop reply did not match expected admin',
      ),
    )
  }

  const nonEnumerableRebind = Object.defineProperty(
    {
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      detail: 'reply-secret',
    },
    'impersonatorUserId',
    { value: ADMIN_USER_B, enumerable: false },
  )
  for (const malformedRebind of [
    null,
    [],
    'ok',
    {},
    { sessionToken: ROTATED_TOKEN, userId: TARGET_USER_A },
    {
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: ADMIN_USER_B,
      detail: 'reply-secret',
    },
    {
      sessionToken: '',
      userId: TARGET_USER_A,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ` ${ROTATED_TOKEN}`,
      userId: TARGET_USER_A,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: 123,
      userId: TARGET_USER_A,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: 0,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: -1,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: 1.5,
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: String(TARGET_USER_A),
      impersonatorUserId: ADMIN_USER_B,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: 0,
    },
    {
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: String(ADMIN_USER_B),
    },
  ] as const) {
    const startBad = exchange(
      (send) =>
        startImpersonation(send, {
          sessionToken: INITIAL_TOKEN,
          targetUserId: TARGET_USER_A,
          adminUserId: ADMIN_USER_B,
        }),
      { status: 'ok', payload: malformedRebind },
    )
    await expect(startBad.result).rejects.toEqual(
      new Error('Invalid analytics impersonation start reply'),
    )

    const stopBad = exchange(
      (send) =>
        stopImpersonation(send, {
          sessionToken: ROTATED_TOKEN,
          adminUserId: ADMIN_USER_B,
        }),
      { status: 'ok', payload: malformedRebind },
    )
    await expect(stopBad.result).rejects.toEqual(
      new Error('Invalid analytics impersonation stop reply'),
    )
  }

  for (const stubMalformed of [
    Object.create({
      sessionToken: ROTATED_TOKEN,
      userId: TARGET_USER_A,
      impersonatorUserId: ADMIN_USER_B,
    }),
    nonEnumerableRebind,
  ]) {
    await expect(
      startImpersonation(async () => stubMalformed as Record<string, unknown>, {
        sessionToken: INITIAL_TOKEN,
        targetUserId: TARGET_USER_A,
        adminUserId: ADMIN_USER_B,
      }),
    ).rejects.toEqual(new Error('Invalid analytics impersonation start reply'))
    await expect(
      stopImpersonation(async () => stubMalformed as Record<string, unknown>, {
        sessionToken: ROTATED_TOKEN,
        adminUserId: ADMIN_USER_B,
      }),
    ).rejects.toEqual(new Error('Invalid analytics impersonation stop reply'))
  }
})
