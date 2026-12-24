// Negative sample: no `sendTableViewport` here answers a window request. The
// window server takes it — spread into the fake, read off the server, wrapped
// in a mock, called from a wrapper, or put in place of a spy or a mock — or the
// handler answers nothing: an empty body, a constant, a bare mock, a record of
// the request. Below them stand the windows the rule does not judge: a window the
// test sends by itself, a frame chosen on purpose, the frames a `deliver`
// passes on, and a count of window subscriptions.
//
// This file sits outside every scanned root, so only the fixture test reads it.
// The checker reads only how the file is written and resolves nothing.
import { vi } from 'vitest'

/** A window listener, as a fake connection keeps it. */
type Listener = (signal: { data: unknown }) => void

/** The request handler of a connection. */
type Handler = (page: string, tableKey: string, descriptor: object) => boolean

/** A connection whose handler a test spies on. */
interface Connection {
  sendTableViewport: Handler
  sendAction(action: string): boolean
}

/** The window server, standing in for `createTableWindowServer()`. */
declare const windows: {
  connection: Connection
  snapshot(tableKey: string): void
}

/** A real connection a test spies on. */
declare const connection: Connection

const listeners = new Map<string, Set<Listener>>()
const sent: { page: string; tableKey: string }[] = []

/** The server's part spread into the fake: the handler is not written at all. */
export const spreadsTheServer = {
  ...windows.connection,
  sendTableRendered: () => true,
}

/** The server's handler read off the server. */
export const readsTheServer = {
  sendTableViewport: windows.connection.sendTableViewport,
}

const sendViewport = vi.fn(windows.connection.sendTableViewport)

/** The server's handler under a mock that counts the requests. */
export const countsTheRequests = { sendTableViewport: sendViewport }

/** A wrapper that hands the request on. */
export const handsTheRequestOn = {
  sendTableViewport(...request: Parameters<Handler>): boolean {
    return windows.connection.sendTableViewport(...request)
  },
}

/** Handlers that answer nothing. */
export const answersNothing = [
  { sendTableViewport() {} },
  { sendTableViewport: () => true },
  { sendTableViewport: vi.fn() },
  { sendTableViewport: vi.fn(() => true) },
  { sendTableViewport: vi.fn<Handler>(() => true) as Handler },
  { sendTableViewport: vi.fn().mockReturnValue(true) },
]

/** The server's handler put in place by the mock's own chain. */
export const chainsTheServer = {
  sendTableViewport: vi
    .fn()
    .mockImplementation(windows.connection.sendTableViewport),
}

/** A handler that records the request for the test to read. */
export const recordsTheRequest = {
  sendTableViewport(page: string, tableKey: string): boolean {
    sent.push({ page, tableKey })

    return true
  },
}

/** A class member declared without a value writes no handler. */
export class DeclaredConnection {
  sendTableViewport?: Handler
}

/**
 * A spy on a real connection, handed out for the test's assertions, and the
 * same spy with the server's handler in its place.
 *
 * @returns The spy
 */
export function spiesOnTheConnection(): { sendTableViewport: unknown } {
  const sendTableViewport = vi.spyOn(connection, 'sendTableViewport')
  vi.spyOn(connection, 'sendTableViewport').mockImplementation(
    windows.connection.sendTableViewport,
  )
  vi.mocked(connection).sendTableViewport.mockImplementation(
    windows.connection.sendTableViewport,
  )
  vi.mocked(connection.sendTableViewport).mockImplementation(
    windows.connection.sendTableViewport,
  )
  sendTableViewport.mockImplementation(windows.connection.sendTableViewport)

  return { sendTableViewport }
}

/**
 * A bare mock that hands the request on, and a mock beside it that answers
 * something else and stands for no request handler.
 *
 * @returns The fake connection
 */
export function teachesTheMock(): {
  sendTableViewport: unknown
  register: unknown
} {
  const send = vi.fn()
  send.mockImplementation(windows.connection.sendTableViewport)
  const register = vi.fn()
  register.mockImplementation((tableKey: string) => windows.snapshot(tableKey))

  return { sendTableViewport: send, register }
}

/**
 * A name is found by its scope: this `send` is not the handler below.
 *
 * @returns The bound action sender
 */
export function sendsAnAction(): (action: string) => boolean {
  const send = connection.sendAction.bind(connection)

  return send
}

/**
 * The nearer `send`, a bare mock.
 *
 * @returns The fake connection
 */
export function sendsNothing(): { sendTableViewport: unknown } {
  const send = vi.fn(() => true)

  return { sendTableViewport: send }
}

/**
 * A page that asks for no window: the test sends one by itself, and its
 * handler stays empty.
 *
 * @returns The fake connection and the test's window
 */
export function sendsAWindowItself(): {
  connection: object
  window(rows: unknown[]): void
} {
  return {
    connection: {
      on(event: string, listener: Listener): void {
        const group = listeners.get(event) ?? new Set()
        listeners.set(event, group)
        group.add(listener)
      },
      sendTableViewport(): void {},
    },
    window(rows: unknown[]): void {
      for (const listener of listeners.get('tableWindow') ?? []) {
        listener({ data: { tableKey: 'workers', rows } })
      }
    },
  }
}

/** A frame chosen on purpose: the answer to a request the table gave up. */
export const STALE_FRAME = {
  type: 'table_window',
  data: { tableKey: 'rules', requestId: 'stale', rows: [] },
}

/**
 * The frames of the server passed on to a registry of the test's own.
 *
 * @param frame The frame the server built
 */
export function deliver(frame: { type: string; data: unknown }): void {
  const event =
    frame.type === 'table_window' ? 'tableWindow' : 'tableWindowRefused'
  for (const listener of listeners.get(event) ?? []) {
    listener({ data: frame.data })
  }
}

/** A count of the window subscriptions, and a request the test sends itself. */
export const NOT_HANDLERS = [
  listeners.get('tableWindow')?.size ?? 0,
  connection.sendTableViewport('page', 'table', {}),
  'sendTableViewport is what this rule reads',
]
