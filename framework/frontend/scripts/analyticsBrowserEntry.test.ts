import net from 'node:net'
import { afterEach, expect, it, vi } from 'vitest'

import { countAnalyticsBrowserEntries } from './analyticsBrowserEntry.mjs'
import { createCommandChannel } from './commandChannel.mjs'

const FIRST_KEY = '0123456789abcdef0123456789abcdef'
const SECOND_KEY = 'fedcba9876543210fedcba9876543210'
const source = {
  referrerDomain: 'news.example',
  utmSource: 'Letter',
  utmMedium: 'email',
  utmCampaign: 'Spring Preview',
  utmTerm: null,
  utmContent: 'Feature',
}

afterEach(() => {
  vi.restoreAllMocks()
})

/** Ask through the real shared command transport with an in-memory socket. */
function exchange(
  entryKeys: readonly string[],
  reply: { status: string; payload: unknown },
) {
  const socket = new net.Socket()
  const write = vi.spyOn(socket, 'write').mockReturnValue(true)
  vi.spyOn(net, 'connect').mockReturnValueOnce(socket)
  const result = countAnalyticsBrowserEntries(
    createCommandChannel({ host: 'command.test', port: 9000, timeoutMs: 1000 }),
    entryKeys,
    source,
  )
  socket.emit('connect')
  const request = JSON.parse(String(write.mock.calls[0]?.[0]))
  socket.emit('data', Buffer.from(JSON.stringify(reply) + '\n'))
  return { result, request }
}

it('asks for every observed key and the whole source, and returns the count', async () => {
  const { result, request } = exchange([FIRST_KEY, SECOND_KEY, FIRST_KEY], {
    status: 'ok',
    payload: { count: 2 },
  })

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:analytics:browser-entry',
    payload: {
      entryKeys: [FIRST_KEY, SECOND_KEY, FIRST_KEY],
      referrerDomain: 'news.example',
      utmSource: 'Letter',
      utmMedium: 'email',
      utmCampaign: 'Spring Preview',
      utmTerm: null,
      utmContent: 'Feature',
    },
  })
  await expect(result).resolves.toBe(2)

  const none = exchange([FIRST_KEY], { status: 'ok', payload: { count: 0 } })
  await expect(none.result).resolves.toBe(0)
  const full = exchange(Array<string>(16).fill(FIRST_KEY), {
    status: 'ok',
    payload: { count: 1 },
  })
  await expect(full.result).resolves.toBe(1)
})

it('takes neither a refusal, an impossible reply nor an unaskable list for a count', async () => {
  const refused = exchange([FIRST_KEY], {
    status: 'error',
    payload: { message: 'Cannot read analytics browser entry' },
  })
  await expect(refused.result).rejects.toThrow(
    'test:analytics:browser-entry failed: Cannot read analytics browser entry',
  )

  for (const payload of [
    {},
    [],
    { count: null },
    { count: '1' },
    { count: 0.5 },
    { count: -1 },
    // Three keys were asked about, two of them different.
    { count: 3 },
    { count: 1, message: 'partial' },
  ]) {
    const { result } = exchange([FIRST_KEY, SECOND_KEY, FIRST_KEY], {
      status: 'ok',
      payload,
    })
    await expect(result, JSON.stringify(payload)).rejects.toThrow(
      'Invalid analytics browser-entry probe reply',
    )
  }

  const sendCommand = vi.fn()
  const ask = (entryKeys: readonly string[]) =>
    countAnalyticsBrowserEntries(sendCommand, entryKeys, source)
  await expect(ask([])).rejects.toThrow('takes 1–16 keys, not 0')
  await expect(ask(Array<string>(17).fill(FIRST_KEY))).rejects.toThrow(
    'takes 1–16 keys, not 17',
  )
  await expect(ask([FIRST_KEY, FIRST_KEY.toUpperCase()])).rejects.toThrow(
    'got a malformed key',
  )
  expect(sendCommand).not.toHaveBeenCalled()
})
