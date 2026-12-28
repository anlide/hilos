import crypto from 'node:crypto'
import { EventEmitter } from 'node:events'
import http, { type ClientRequest } from 'node:http'
import net from 'node:net'
import { afterEach, expect, it, vi } from 'vitest'

import {
  countAnalyticsSettingChanges,
  readAnalyticsSessionlessRequest,
  sendAnalyticsSessionlessRequest,
} from './analyticsCluster.mjs'
import { createCommandChannel } from './commandChannel.mjs'

const NODE_IP = '192.0.2.40'
const LOCAL_IP = '192.0.2.23'
const ENTRY_HOST = 'entry.test:8443'
const PROBE = {
  probeId: '0123456789abcdef0123456789abcdef',
  expectedIpSha256:
    '0779c688f4d14106e7520d8ae3a60ff5be277a1240390c963457f070e8678942',
}
const HTTP_OPTIONS = {
  nodeIp: NODE_IP,
  host: ENTRY_HOST,
  port: 8090,
  timeoutMs: 100,
}

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

function mockHttpRequest() {
  const request = Object.assign(new EventEmitter(), {
    end: vi.fn(),
    destroy: vi.fn(),
  })
  const open = vi
    .spyOn(http, 'request')
    .mockReturnValue(request as unknown as ClientRequest)
  return { request, open }
}

/** Drive the shared command channel with one in-memory reply. */
function exchange<T>(
  read: (sendCommand: ReturnType<typeof createCommandChannel>) => Promise<T>,
  reply: { status: 'ok' | 'error'; payload: unknown },
) {
  const socket = new net.Socket()
  const write = vi.spyOn(socket, 'write').mockReturnValue(true)
  const connect = vi.spyOn(net, 'connect').mockReturnValueOnce(socket)
  const result = read(
    createCommandChannel({ host: 'command.test', port: 9000, timeoutMs: 1000 }),
  )
  socket.emit('connect')
  const request: unknown = JSON.parse(String(write.mock.calls[0]?.[0]))
  socket.emit('data', Buffer.from(JSON.stringify(reply) + '\n'))
  expect(connect).toHaveBeenCalledTimes(1)
  expect(write).toHaveBeenCalledTimes(1)
  connect.mockRestore()
  return { result, request }
}

it('sends one direct guest GET and hashes the local IPv4 bytes from its socket', async () => {
  const randomBytes = vi
    .spyOn(crypto, 'randomBytes')
    .mockImplementation(() => Buffer.from(PROBE.probeId, 'hex'))
  const { request, open } = mockHttpRequest()

  const result = sendAnalyticsSessionlessRequest(HTTP_OPTIONS)
  request.emit('response', {
    statusCode: 404,
    socket: { remoteAddress: NODE_IP, localAddress: LOCAL_IP },
  })

  await expect(result).resolves.toEqual(PROBE)
  expect(randomBytes).toHaveBeenCalledExactlyOnceWith(16)
  expect(open).toHaveBeenCalledExactlyOnceWith({
    host: NODE_IP,
    port: 8090,
    path: `/_hilos-test/analytics/${PROBE.probeId}`,
    method: 'GET',
    agent: false,
    headers: {
      Host: ENTRY_HOST,
      'User-Agent': 'HilosTest/1.0',
      'Accept-Language': 'en-US,en;q=0.8',
    },
  })
  expect(request.end).toHaveBeenCalledExactlyOnceWith()
  expect(request.destroy).toHaveBeenCalledTimes(1)
})

it('closes the connection on status, address, network and timeout failures without retrying', async () => {
  vi.useFakeTimers()
  const { request, open } = mockHttpRequest()

  await expect(
    sendAnalyticsSessionlessRequest({ ...HTTP_OPTIONS, nodeIp: 'node.test' }),
  ).rejects.toThrow('Analytics HTTP probe requires a node IPv4 address')
  expect(open).not.toHaveBeenCalled()

  for (const [response, error] of [
    [
      {
        statusCode: 302,
        headers: { location: '/elsewhere' },
        socket: { remoteAddress: NODE_IP, localAddress: LOCAL_IP },
      },
      'Analytics HTTP probe expected status 404',
    ],
    [
      {
        statusCode: 404,
        socket: { remoteAddress: '192.0.2.41', localAddress: LOCAL_IP },
      },
      'Analytics HTTP probe reached a different node',
    ],
    [
      {
        statusCode: 404,
        socket: { remoteAddress: NODE_IP, localAddress: '::1' },
      },
      'Analytics HTTP probe has no local IPv4 address',
    ],
  ] as const) {
    const result = sendAnalyticsSessionlessRequest(HTTP_OPTIONS)
    request.emit('response', response)
    await expect(result).rejects.toThrow(error)
  }

  const disconnected = sendAnalyticsSessionlessRequest(HTTP_OPTIONS)
  request.emit('error', new Error('Socket details'))
  await expect(disconnected).rejects.toEqual(
    new Error('Analytics HTTP probe request failed'),
  )

  const timedOut = expect(
    sendAnalyticsSessionlessRequest(HTTP_OPTIONS),
  ).rejects.toThrow('Analytics HTTP probe timed out')
  await vi.advanceTimersByTimeAsync(HTTP_OPTIONS.timeoutMs)
  await timedOut
  expect(open).toHaveBeenCalledTimes(5)
  expect(request.end).toHaveBeenCalledTimes(5)
  expect(request.destroy).toHaveBeenCalledTimes(5)
  expect(vi.getTimerCount()).toBe(0)
})

it('reads a match or absence and rejects duplicate, mismatch, refusal and malformed replies', async () => {
  const read = (sendCommand: ReturnType<typeof createCommandChannel>) =>
    readAnalyticsSessionlessRequest(sendCommand, PROBE)

  for (const observation of ['match', 'absent']) {
    const { result, request } = exchange(read, {
      status: 'ok',
      payload: { result: observation },
    })
    expect(request).toEqual({
      correlationId: expect.any(String),
      command: 'test:analytics:sessionless-request',
      payload: PROBE,
    })
    await expect(result).resolves.toBe(observation)
  }
  for (const observation of ['duplicate', 'mismatch']) {
    const { result } = exchange(read, {
      status: 'ok',
      payload: { result: observation },
    })
    await expect(result).rejects.toThrow(
      `Analytics sessionless-request probe: ${observation}`,
    )
  }

  const refused = exchange(read, {
    status: 'error',
    payload: { message: 'Server details' },
  })
  await expect(refused.result).rejects.toEqual(
    new Error('Analytics command failed: test:analytics:sessionless-request'),
  )

  for (const payload of [
    [],
    'match',
    {},
    { count: 1 },
    { result: 'match', count: 1 },
  ]) {
    const { result } = exchange(read, { status: 'ok', payload })
    await expect(result).rejects.toThrow('Invalid analytics command reply')
  }
  for (const value of ['unknown', null]) {
    const { result } = exchange(read, {
      status: 'ok',
      payload: { result: value },
    })
    await expect(result).rejects.toThrow(
      'Invalid analytics sessionless-request result',
    )
  }
})

it('counts setting changes within the nonnegative safe integer range', async () => {
  const settingKey = 'demo.sample'
  const read = (sendCommand: ReturnType<typeof createCommandChannel>) =>
    countAnalyticsSettingChanges(sendCommand, settingKey)

  for (const count of [0, 1, Number.MAX_SAFE_INTEGER]) {
    const { result, request } = exchange(read, {
      status: 'ok',
      payload: { count },
    })
    expect(request).toEqual({
      correlationId: expect.any(String),
      command: 'test:analytics:setting-changes',
      payload: { settingKey },
    })
    await expect(result).resolves.toBe(count)
  }
  for (const count of [-1, 0.5, '1', null, Number.MAX_SAFE_INTEGER + 1]) {
    const { result } = exchange(read, { status: 'ok', payload: { count } })
    await expect(result).rejects.toThrow(
      'Invalid analytics setting-changes count',
    )
  }

  const extra = exchange(read, {
    status: 'ok',
    payload: { count: 1, extra: true },
  })
  await expect(extra.result).rejects.toThrow('Invalid analytics command reply')
  const refused = exchange(read, {
    status: 'error',
    payload: { message: 'Server details' },
  })
  await expect(refused.result).rejects.toEqual(
    new Error('Analytics command failed: test:analytics:setting-changes'),
  )
})
