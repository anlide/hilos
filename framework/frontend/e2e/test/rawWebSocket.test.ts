import http, { type IncomingMessage } from 'node:http'
import type { Duplex } from 'node:stream'

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createStandCommandChannel } from '../../scripts/standCommand.mjs'
import { STAND_MASTER_COOKIE } from '../cluster.js'
import { attemptUpgrade, bringLivenessMomentToNow } from '../rawWebSocket.js'

vi.mock('../../scripts/standCommand.mjs', () => ({
  createStandCommandChannel: vi.fn(),
}))

const TOKEN = 'fixture-session-token'

const send =
  vi.fn<
    (
      command: string,
      payload: Record<string, unknown>,
    ) => Promise<Record<string, unknown>>
  >()

beforeEach(() => {
  vi.mocked(createStandCommandChannel).mockReset().mockReturnValue(send)
})

afterEach(() => {
  vi.resetAllMocks()
})

describe('bringLivenessMomentToNow', () => {
  it.each(['probably-offline', 'close', 'check'] as const)(
    'sends %s of the token to the stand command endpoint',
    async (moment) => {
      send.mockResolvedValue({ sockets: 1 })

      await expect(bringLivenessMomentToNow(TOKEN, moment)).resolves.toBe(
        undefined,
      )

      expect(send).toHaveBeenCalledExactlyOnceWith('test:connection:liveness', {
        sessionToken: TOKEN,
        moment,
      })
      expect(createStandCommandChannel).toHaveBeenCalledExactlyOnceWith({
        timeoutMs: expect.any(Number),
      })
    },
  )

  it.each([0, 2, 3])(
    'fails at once naming the %i sockets the master reported',
    async (sockets) => {
      send.mockResolvedValue({ sockets })

      await expect(bringLivenessMomentToNow(TOKEN, 'check')).rejects.toThrow(
        `the master reported ${sockets}`,
      )
    },
  )

  it.each([
    {},
    { sockets: '1' },
    { sockets: null },
    { sockets: 1.5 },
    { sockets: Number.NaN },
  ])('refuses a reply without an integer socket count: %j', async (reply) => {
    send.mockResolvedValue(reply)

    await expect(bringLivenessMomentToNow(TOKEN, 'close')).rejects.toThrow(
      'Invalid test:connection:liveness reply',
    )
  })

  it('lets the channel error through as it came', async () => {
    const refusal = new Error(
      'test:connection:liveness failed: moment must be probably-offline, close or check',
    )
    send.mockRejectedValue(refusal)

    await expect(bringLivenessMomentToNow(TOKEN, 'close')).rejects.toBe(refusal)
  })
})

describe('attemptUpgrade', () => {
  const LOCAL_HOST = '127.0.0.1'
  const ADDRESS = {
    host: 'ws.example.test:8443',
    origin: 'https://example.test',
  }

  let server: http.Server | undefined

  afterEach(async () => {
    const listening = server
    server = undefined
    if (listening !== undefined) {
      await new Promise((resolve) => listening.close(resolve))
    }
  })

  /** Serves upgrades with the given answer and returns the stand's base URL. */
  async function serveUpgrades(
    answer: (request: IncomingMessage, socket: Duplex) => void,
  ): Promise<string> {
    const local = http.createServer()
    server = local
    local.on('upgrade', answer)
    await new Promise<void>((resolve) => local.listen(0, LOCAL_HOST, resolve))
    const address = local.address()
    if (address === null || typeof address === 'string') {
      throw new Error('the test server did not receive a TCP address')
    }

    return `http://${LOCAL_HOST}:${address.port}`
  }

  it('sends the given Host and Origin, reports the switch and closes the socket', async () => {
    const requests: IncomingMessage[] = []
    let closed: Promise<void> | undefined
    const baseURL = await serveUpgrades((request, socket) => {
      requests.push(request)
      closed = new Promise((resolve) => socket.on('close', () => resolve()))
      // Dropped without a farewell, the client may reset the connection.
      socket.on('error', () => undefined)
      // An http server keeps its half open after the client's end, so close it here.
      socket.on('end', () => socket.end())
      socket.resume()
      socket.write(
        'HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nX-Answer: switched\r\n\r\n',
      )
    })

    const answer = await attemptUpgrade({ baseURL }, ADDRESS)

    expect(answer.status).toBe(101)
    expect(answer.headers['x-answer']).toBe('switched')
    expect(requests).toHaveLength(1)
    expect(requests[0].url).toBe('/ws')
    expect(requests[0].headers).toMatchObject(ADDRESS)
    expect(requests[0].headers.cookie).toBeUndefined()
    await closed
  })

  it('reports the status and the headers of a refusal with one stand master cookie', async () => {
    const requests: IncomingMessage[] = []
    const baseURL = await serveUpgrades((request, socket) => {
      requests.push(request)
      socket.end(
        'HTTP/1.1 421 Misdirected Request\r\nConnection: close\r\nContent-Length: 2\r\nX-Answer: refused\r\n\r\n{}',
      )
    })

    const answer = await attemptUpgrade(
      { baseURL },
      { ...ADDRESS, standMaster: 'm2' },
    )

    expect(answer.status).toBe(421)
    expect(answer.headers['x-answer']).toBe('refused')
    expect(requests).toHaveLength(1)
    expect(requests[0].headers).toMatchObject(ADDRESS)
    expect(requests[0].headers.cookie).toBe(`${STAND_MASTER_COOKIE}=m2`)
  })

  it.each(['', ' ', 'm1; extra=1'])(
    'refuses an empty or malformed stand master without sending a request: %j',
    async (standMaster) => {
      const requests: IncomingMessage[] = []
      const baseURL = await serveUpgrades((request, socket) => {
        requests.push(request)
        socket.destroy()
      })

      await expect(
        attemptUpgrade({ baseURL }, { ...ADDRESS, standMaster }),
      ).rejects.toThrow(`Invalid stand master: ${standMaster}`)
      expect(requests).toHaveLength(0)
    },
  )

  it('lets a connection that broke before the answer through as an error', async () => {
    const baseURL = await serveUpgrades((_request, socket) => {
      socket.destroy()
    })

    await expect(attemptUpgrade({ baseURL }, ADDRESS)).rejects.toMatchObject({
      code: 'ECONNRESET',
    })
  })

  it('needs the base URL of the stand', async () => {
    await expect(attemptUpgrade({}, ADDRESS)).rejects.toThrow(
      'An upgrade needs the base URL of the stand',
    )
  })
})
