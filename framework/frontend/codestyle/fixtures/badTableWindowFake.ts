// Deliberately broken sample: every `sendTableViewport` below is a window
// server of its own or is written in a form the rule does not read, so
// TEST-TABLE-WINDOW-FAKE must report each one — the handler that answers from
// a method, from an arrow with the id copied by hand, from a mock, from a const
// and from a declared function, the one that puts the answer off, the one that
// calls a listener directly, the class member, the assigned member, the four
// replaced spies, the mock whose chain answers, the mock replaced before it is
// handed over, and the two values the rule cannot read.
//
// This file sits outside every scanned root, so only the fixture test reads it.
// The checker reads only how the file is written and resolves nothing.
import { vi } from 'vitest'

/** A window listener, as a fake connection keeps it. */
type Listener = (signal: { data: unknown }) => void

/** The part of a window request these fakes read. */
interface Descriptor {
  requestId?: string
}

/** The request handler of a connection. */
type Handler = (
  page: string,
  tableKey: string,
  descriptor: Descriptor,
) => boolean

/** A connection whose handler a test replaces. */
interface Connection {
  sendTableViewport: Handler
}

/** A handler built somewhere the checker does not follow. */
declare function makeHandler(): Handler

const windowListeners = new Set<Listener>()
const later: (() => void)[] = []

/** A local window server: rows for whoever listens. */
const serveWindow = (tableKey: string, requestId?: string): void => {
  for (const listener of windowListeners) {
    listener({ data: { tableKey, requestId, rows: [] } })
  }
}

/** The method form: the fake answers from inside its request handler. */
export const answersFromAMethod = {
  sendTableViewport(_page: string, tableKey: string): boolean {
    serveWindow(tableKey)

    return true
  },
}

/** The same with the id of the request copied into the answer by hand. */
export const copiesTheIdByHand = {
  sendTableViewport: (
    _page: string,
    tableKey: string,
    descriptor: Descriptor,
  ): boolean => {
    serveWindow(tableKey, descriptor.requestId)

    return true
  },
}

/** A mock is judged by the function it is handed. */
export const answersFromAMock = {
  sendTableViewport: vi.fn((_page: string, tableKey: string) => {
    serveWindow(tableKey)

    return true
  }),
}

const sendTableViewport = vi.fn<Handler>((_page, tableKey) => {
  serveWindow(tableKey)

  return true
})

/** A const of the file is judged by what it holds. */
export const answersFromAConst = { sendTableViewport }

/**
 * A declared function is found by its name.
 *
 * @param _page The page of the request
 * @param tableKey The table of the request
 * @returns Always true
 */
function serve(_page: string, tableKey: string): boolean {
  serveWindow(tableKey)

  return true
}

/** The declared function, handed over by name. */
export const answersFromADeclaration = { sendTableViewport: serve }

/** An answer put off is still an answer: nested functions are read. */
export const answersLater = {
  sendTableViewport(_page: string, tableKey: string): boolean {
    later.push(() => serveWindow(tableKey))

    return true
  },
}

/** A listener called where it stands has no name to report. */
export const callsAListener = {
  sendTableViewport(_page: string, tableKey: string): boolean {
    ;[...windowListeners][0]?.({ data: { tableKey, rows: [] } })

    return true
  },
}

/** A class body is read like an object literal. */
export class AnsweringConnection {
  sendTableViewport = (_page: string, tableKey: string): boolean => {
    serveWindow(tableKey)

    return true
  }
}

/**
 * Handlers replaced after the connection was built.
 *
 * @param connection The connection whose handler is replaced
 */
export function replacesTheHandler(connection: Connection): void {
  connection.sendTableViewport = (_page, tableKey) => {
    serveWindow(tableKey)

    return true
  }
  vi.spyOn(connection, 'sendTableViewport').mockImplementation(
    (_page, tableKey) => {
      serveWindow(tableKey)

      return true
    },
  )
  vi.mocked(connection).sendTableViewport.mockImplementationOnce(
    (_page, tableKey) => {
      serveWindow(tableKey)

      return true
    },
  )
  vi.mocked(connection.sendTableViewport).mockImplementation(serve)
  const spy = vi.spyOn(connection, 'sendTableViewport')
  spy.mockImplementation(serve)
}

/** A function a chain puts in place answers like one handed to the mock. */
export const answersFromAChain = {
  sendTableViewport: vi
    .fn()
    .mockReturnValueOnce(true)
    .mockImplementation(serve),
}

/**
 * A bare mock taught to answer, then handed over: the replacement is reported.
 *
 * @returns The fake connection
 */
export function teachesTheMock(): { sendTableViewport: unknown } {
  const send = vi.fn()
  send.mockImplementation(serve)

  return { sendTableViewport: send }
}

/** A handler behind a call is not read. */
export const builtByACall = { sendTableViewport: makeHandler() }

/**
 * A parameter holds whatever its caller passed.
 *
 * @param handler The handler the caller chose
 * @returns The fake connection
 */
export function takesAHandler(handler: Handler): Connection {
  return { sendTableViewport: handler }
}
