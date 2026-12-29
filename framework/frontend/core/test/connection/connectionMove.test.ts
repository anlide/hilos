import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_CONNECTION_MOVE,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_SESSION_ROTATE,
  SIGNAL_TYPE_SIGNAL_BATCH,
} from '../../src/protocol/constants.js'
import { parseSignal } from '../../src/protocol/parseSignal.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

/** Half of the first retry's second: the delay every move of these tests draws. */
const DELAY_MS = 500
/** Unlike the ten seconds a rotation waits, so the two limits cannot be confused. */
const WAIT_MS = 3000
/** How long a rotation waits for outstanding replies. */
const ROTATION_WAIT_MS = 10000
/** Past every delay and limit here, so a second reconnect would have shown. */
const LONG_AFTER_MS = 60000

/** A connection already open and welcomed, with every socket it opened. */
function connected() {
  const sockets: Socket[] = []
  const urls: string[] = []
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: (url) => {
      const socket = new Socket()
      sockets.push(socket)
      urls.push(url)

      return socket
    },
    random: () => 0.5,
  })
  connection.connect()
  sockets[0].emit('open')
  sockets[0].push(SIGNAL_TYPE_HANDSHAKE, {
    build: 'dev',
    sessionCookieName: 'hilos_session_token',
  })

  return { connection, sockets, urls }
}

function requestMove(socket: Socket): void {
  socket.push(SIGNAL_TYPE_CONNECTION_MOVE, { waitMs: WAIT_MS })
}

function rotate(socket: Socket): void {
  socket.push(SIGNAL_TYPE_SESSION_ROTATE, { ticket: 'a1b2c3d4e5f60718' })
}

/** One delivery: a rotation, then a frame of the project the test may listen to. */
function rotateWithTail(socket: Socket): void {
  socket.push(SIGNAL_TYPE_SIGNAL_BATCH, {
    frames: [
      {
        type: SIGNAL_TYPE_SESSION_ROTATE,
        data: { ticket: 'a1b2c3d4e5f60718' },
      },
      { type: 'project_tail', data: {} },
    ],
  })
}

function answer(socket: Socket, requestId: string): void {
  socket.emit('message', {
    data: JSON.stringify({
      type: SIGNAL_TYPE_ACTION_SUCCESS,
      data: { action: 'save' },
      requestId,
    }),
  })
}

beforeEach(() => {
  vi.useFakeTimers()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('connection move (HIL-2781)', () => {
  it('reads the move frame of its wire contract sample', async () => {
    await readWireContract('frame/connection_move.json').prove({
      leave: (contractCase) => {
        const data = contractCase.frame.data as WireJsonObject
        expect(parseSignal(contractCase.text)).toEqual({
          ok: true,
          signal: {
            kind: 'connectionMove',
            waitMs: data.waitMs,
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('reconnects to the same address when the random delay ends and no reply is owed', () => {
    const { connection, sockets, urls } = connected()

    requestMove(sockets[0])
    vi.advanceTimersByTime(DELAY_MS - 1)
    expect(sockets).toHaveLength(1)
    expect(connection.state).toBe('connected')

    vi.advanceTimersByTime(1)
    expect(sockets).toHaveLength(2)
    expect(sockets[0].close).toHaveBeenCalledOnce()
    expect(urls[1]).toBe(urls[0])
    connection.close()
  })

  it('waits for the reply it is owed, delivers it and only then reconnects', () => {
    const { connection, sockets } = connected()
    const order: string[] = []
    connection.on('actionSuccess', (signal) => order.push(signal.action))
    connection.on('state', (state) => order.push(state))
    connection.sendAction('save', {}, 'req-1')

    requestMove(sockets[0])
    vi.advanceTimersByTime(DELAY_MS + WAIT_MS - 1)
    expect(sockets).toHaveLength(1)

    answer(sockets[0], 'req-1')
    expect(order).toEqual(['save', 'reconnecting'])
    expect(sockets).toHaveLength(2)
    connection.close()
  })

  it('leaves when the wait of the frame runs out, counted from the end of the delay', () => {
    const { connection, sockets } = connected()
    connection.sendAction('save', {}, 'req-1')

    requestMove(sockets[0])
    vi.advanceTimersByTime(DELAY_MS + WAIT_MS - 1)
    expect(sockets).toHaveLength(1)

    vi.advanceTimersByTime(1)
    expect(sockets).toHaveLength(2)
    connection.close()
  })

  it('waits for an action sent during the random delay as well', () => {
    const { connection, sockets } = connected()

    requestMove(sockets[0])
    vi.advanceTimersByTime(DELAY_MS - 1)
    expect(connection.sendAction('save', {}, 'req-1')).toBe(true)
    vi.advanceTimersByTime(1)
    expect(sockets).toHaveLength(1)

    answer(sockets[0], 'req-1')
    expect(sockets).toHaveLength(2)
    connection.close()
  })

  it.each([
    {
      label: 'a move after a rotation that already waits',
      steps: [
        { at: 0, ask: rotate },
        { at: 100, ask: requestMove },
      ],
      rotatedAt: 0,
    },
    {
      label: 'a rotation during the delay of a move',
      steps: [
        { at: 0, ask: requestMove },
        { at: 200, ask: rotate },
      ],
      rotatedAt: 200,
    },
    {
      label: 'a rotation while a move waits for replies',
      steps: [
        { at: 0, ask: requestMove },
        { at: 1500, ask: rotate },
      ],
      rotatedAt: 1500,
    },
    {
      label: 'a rotation after a repeated move',
      steps: [
        { at: 0, ask: requestMove },
        { at: 1500, ask: requestMove },
        { at: 1600, ask: rotate },
      ],
      rotatedAt: 1600,
    },
    {
      label: 'a second rotation, which keeps the limit of the first',
      steps: [
        { at: 0, ask: rotate },
        { at: 100, ask: requestMove },
        { at: 200, ask: rotate },
      ],
      rotatedAt: 0,
    },
  ])('reconnects once, at the limit of the rotation: $label', (scenario) => {
    const { connection, sockets } = connected()
    const rotations = vi.fn()
    connection.on('sessionRotate', rotations)
    connection.sendAction('save', {}, 'req-1')

    let now = 0
    for (const { at, ask } of scenario.steps) {
      vi.advanceTimersByTime(at - now)
      now = at
      ask(sockets[0])
    }
    vi.advanceTimersByTime(scenario.rotatedAt + ROTATION_WAIT_MS - now - 1)
    expect(sockets).toHaveLength(1)

    vi.advanceTimersByTime(1)
    expect(sockets).toHaveLength(2)
    expect(rotations).toHaveBeenCalledTimes(
      scenario.steps.filter(({ ask }) => ask === rotate).length,
    )

    sockets[1].emit('open')
    vi.advanceTimersByTime(LONG_AFTER_MS)
    expect(sockets).toHaveLength(2)
    connection.close()
  })

  it.each([
    [SIGNAL_TYPE_CONNECTION_MOVE, SIGNAL_TYPE_SESSION_ROTATE],
    [SIGNAL_TYPE_SESSION_ROTATE, SIGNAL_TYPE_CONNECTION_MOVE],
  ])('reconnects once when %s and %s share a delivery', (...types) => {
    const { connection, sockets } = connected()

    sockets[0].push(SIGNAL_TYPE_SIGNAL_BATCH, {
      frames: types.map((type) => ({
        type,
        data: { waitMs: WAIT_MS, ticket: 'a1b2c3d4e5f60718' },
      })),
    })
    expect(sockets).toHaveLength(2)

    sockets[1].emit('open')
    vi.advanceTimersByTime(LONG_AFTER_MS)
    expect(sockets).toHaveLength(2)
    connection.close()
  })

  it.each([
    {
      label: 'during the delay of a move',
      steps: [
        { at: 0, ask: requestMove },
        { at: 200, ask: rotateWithTail },
      ],
      rotatedAt: 200,
    },
    {
      label: 'before the move is requested',
      steps: [
        { at: 0, ask: rotateWithTail },
        { at: 100, ask: requestMove },
      ],
      rotatedAt: 0,
    },
  ])(
    'reconnects once, at the limit of a rotation whose delivery sent an unanswered action: $label',
    ({ steps, rotatedAt }) => {
      const { connection, sockets } = connected()
      connection.on('unknownSignal', () => {
        connection.sendAction('refresh', {}, 'req-1')
      })

      let now = 0
      for (const { at, ask } of steps) {
        vi.advanceTimersByTime(at - now)
        now = at
        ask(sockets[0])
      }
      vi.advanceTimersByTime(rotatedAt + ROTATION_WAIT_MS - now - 1)
      expect(sockets).toHaveLength(1)

      vi.advanceTimersByTime(1)
      expect(sockets).toHaveLength(2)

      sockets[1].emit('open')
      vi.advanceTimersByTime(LONG_AFTER_MS)
      expect(sockets).toHaveLength(2)
      connection.close()
    },
  )

  it('takes nothing from a repeated request, in the delay or in the wait', () => {
    const { connection, sockets } = connected()
    connection.sendAction('save', {}, 'req-1')

    requestMove(sockets[0])
    vi.advanceTimersByTime(DELAY_MS - 100)
    requestMove(sockets[0])
    vi.advanceTimersByTime(1000)
    requestMove(sockets[0])
    vi.advanceTimersByTime(WAIT_MS + 100 - 1000 - 1)
    expect(sockets).toHaveLength(1)

    vi.advanceTimersByTime(1)
    expect(sockets).toHaveLength(2)

    sockets[1].emit('open')
    vi.advanceTimersByTime(LONG_AFTER_MS)
    expect(sockets).toHaveLength(2)
    connection.close()
  })

  describe.each([
    { stage: 'delay', elapsed: DELAY_MS - 100 },
    { stage: 'wait', elapsed: DELAY_MS + 100 },
  ])('in the $stage of a move', ({ elapsed }) => {
    /** A connection whose requested move is that far along, with a reply still owed. */
    function moving() {
      const wire = connected()
      wire.connection.sendAction('save', {}, 'req-1')
      requestMove(wire.sockets[0])
      vi.advanceTimersByTime(elapsed)
      expect(wire.sockets).toHaveLength(1)

      return wire
    }

    it('leaves a dropped socket to the ordinary retry', () => {
      const { connection, sockets } = moving()

      sockets[0].emit('close')
      vi.advanceTimersByTime(DELAY_MS)
      expect(sockets).toHaveLength(2)

      sockets[1].emit('open')
      vi.advanceTimersByTime(LONG_AFTER_MS)
      expect(sockets).toHaveLength(2)
      connection.close()
    })

    it('leaves the socket another reconnect opened to its own requests', () => {
      const { connection, sockets } = moving()

      connection.presentProtectedModePass('code')
      expect(sockets).toHaveLength(2)

      sockets[1].emit('open')
      requestMove(sockets[1])
      vi.advanceTimersByTime(DELAY_MS - 1)
      expect(sockets).toHaveLength(2)

      vi.advanceTimersByTime(1)
      expect(sockets).toHaveLength(3)
      connection.close()
    })

    it('does not revive a closed connection', () => {
      const { connection, sockets } = moving()

      connection.close()
      vi.advanceTimersByTime(LONG_AFTER_MS)
      expect(sockets).toHaveLength(1)
      expect(connection.state).toBe('disconnected')
    })
  })

  it.each([{}, { waitMs: '3000' }, { waitMs: 1.5 }, { waitMs: -1 }])(
    'reports a move frame it cannot read and keeps the socket: %j',
    (data) => {
      const { connection, sockets } = connected()
      const failures: unknown[] = []
      connection.on('parseFailure', (failure) => failures.push(failure))

      sockets[0].push(SIGNAL_TYPE_CONNECTION_MOVE, data)
      vi.advanceTimersByTime(LONG_AFTER_MS)

      expect(failures).toEqual([
        expect.objectContaining({
          kind: 'invalid-signal-data',
          type: SIGNAL_TYPE_CONNECTION_MOVE,
        }),
      ])
      expect(sockets).toHaveLength(1)
      expect(connection.state).toBe('connected')
      connection.close()
    },
  )
})
