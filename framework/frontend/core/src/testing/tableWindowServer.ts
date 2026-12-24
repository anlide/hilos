// The server side of a table window, for tests of a page that holds a table.
//
// A table asks for its window with a `table_viewport` request and waits for the
// answer that carries the same `requestId`; until that answer lands the request
// stays open, and after the skeleton delay the rows give way to loading
// (table-subscription.md, "Correlating a requested window"). A fake that hands a
// window back without the id of the request it answers leaves the request open
// behind rows that look delivered. This module is the one place a test's window
// is built, so the id of a request is never written by hand: an answer carries
// the id of the request it answers, the first window and a snapshot carry none.
//
// It knows nothing of a test runner or of a view framework. A test wraps the
// explicit calls in whatever its view layer needs (`act`, `detectChanges`,
// `nextTick`), and hands out every other table signal — row deltas, progress,
// freezes, project signals, actions — through its own part of the fake connection.

import {
  type TableAnchor,
  type TableAnchorDirection,
  type TableViewportDescriptor,
  type TableWindowDescriptorSource,
} from '../connection/HilosConnection.js'
import {
  FIELD_ANCHOR,
  FIELD_ANCHOR_DIRECTION,
  FIELD_FILTER,
  FIELD_LIMIT,
  FIELD_PAGE,
  FIELD_PAGE_INDEX,
  FIELD_RENDERED,
  FIELD_REQUEST_ID,
  FIELD_SORT,
  FIELD_TABLE_KEY,
  FIELD_TYPE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_TABLE_VIEWPORT,
  SIGNAL_TYPE_TABLE_WINDOW,
  SIGNAL_TYPE_TABLE_WINDOW_REFUSED,
} from '../protocol/constants.js'
import {
  type TableWindowRefusedSignalData,
  type TableWindowSignalData,
} from '../protocol/envelope.js'
import {
  type ProjectSignal,
  type TableWindowRefusedSignal,
  type TableWindowSignal,
} from '../protocol/parseSignal.js'
import {
  type PageResponseWire,
  type TableProgressWire,
} from '../protocol/scopePayload.js'
import { type HilosTableProgressFrame } from '../table/tableProgress.js'

/** One row as a test declares it for the wire: its key and its raw slots. */
export interface TableWindowServerRow {
  readonly rowKey: string | number
  readonly slots: Readonly<Record<string, unknown>>
  /** Slot keys that stopped being kept up to date; absent on a current row. */
  readonly staleSources?: readonly string[]
}

/** An order as a test declares it: the components in the sequence they apply. */
export type TableWindowServerSort = readonly {
  readonly field: string
  readonly direction: 'asc' | 'desc'
}[]

/**
 * What the server holds for one table at this moment. A test changes any field
 * as it goes; every window is built from the values standing when it is sent.
 */
export interface TableWindowState {
  /** The page the table belongs to, when it is not the server's own page. */
  page?: string
  /** The rows of the window, in display order. */
  rows: readonly TableWindowServerRow[]
  /** The size every window of the table is served at. */
  limit: number
  /** Rows in the whole set; the number of `rows` when left out. */
  totalCount?: number
  /** Whether the total is the size of the set; true when left out. */
  totalExact?: boolean
  /**
   * The order the table opens in, named by the first window, and by a snapshot
   * until the table asks for a window. An answer names the order of its request.
   */
  sort?: TableWindowServerSort
  /** The filter the first window was built with; empty when left out. */
  filter?: Readonly<Record<string, unknown>>
  /** The work running on the table, as the first window names it. */
  progress?: readonly HilosTableProgressFrame[]
  /** The place the first row sits at; null when left out. */
  firstAnchor?: TableAnchor | null
  /** The place the last row sits at; null when left out. */
  lastAnchor?: TableAnchor | null
  /** Rows of the set standing before the window; not sent when left out. */
  rowsBefore?: number
  /** Whether rows stand before the window; false when left out. */
  hasRowsBefore?: boolean
  /** Whether rows stand after the window; false when left out. */
  hasRowsAfter?: boolean
}

/**
 * A table's state, or a function computing it for the window being built — for
 * a fake that filters or pages its rows by what was asked. The function receives
 * the request an answer is built for, and nothing for the first window and for
 * a snapshot.
 */
export type TableWindowSource =
  | TableWindowState
  | ((request: TableWindowRequest | undefined) => TableWindowState)

/** One window request the page sent, as the server remembers it. */
export interface TableWindowRequest {
  readonly page: string
  readonly tableKey: string
  /** The id the request carried; undefined when its sender keeps none. */
  readonly requestId: string | undefined
  readonly filter: Readonly<Record<string, unknown>>
  readonly sort: TableViewportDescriptor['sort']
  readonly limit: number
  /** The whole descriptor as it was sent: address and drawn fields included. */
  readonly descriptor: TableViewportDescriptor
  /** Whether the server has answered or refused this request. */
  readonly answered: boolean
}

/**
 * A table's first window, as a page answer carries it under the table's key in
 * `windows`: the window itself, the filter it was built with, and the work
 * running on the table when there is any.
 */
export interface TableWindowSection {
  rows: TableWindowSignalData['rows']
  sort: TableWindowSignalData['sort']
  filter: Record<string, unknown>
  limit: number
  totalCount: number
  totalExact: boolean
  hasRowsBefore: boolean
  hasRowsAfter: boolean
  firstAnchor: Record<string, unknown> | null
  lastAnchor: Record<string, unknown> | null
  rowsBefore?: number
  progress?: TableProgressWire[]
}

/** A `table_window` frame as it travels to the page. */
export interface TableWindowFrame {
  readonly type: typeof SIGNAL_TYPE_TABLE_WINDOW
  readonly data: TableWindowSignalData
}

/** A `table_window_refused` frame as it travels to the page. */
export interface TableWindowRefusedFrame {
  readonly type: typeof SIGNAL_TYPE_TABLE_WINDOW_REFUSED
  readonly data: TableWindowRefusedSignalData
}

/** Either frame the server sends in reply to a window request. */
export type TableWindowServerFrame = TableWindowFrame | TableWindowRefusedFrame

/**
 * The window part of a fake connection object: spread it into the object a test
 * hands to its page as the connection, and pass every `on` subscription of that
 * object through {@link TableWindowServerConnection.on} as well.
 */
export interface TableWindowServerConnection {
  /**
   * Remember the table's window holder. Its first window follows on the page
   * answer subscription the table binding makes next.
   *
   * @param tableKey The table key the window belongs to.
   * @param source The table's controller.
   */
  registerTableWindow(
    tableKey: string,
    source: TableWindowDescriptorSource,
  ): void
  /**
   * Forget the table's window holder.
   *
   * @param tableKey The table key to drop.
   * @param source The departing holder, when named; another holder stays.
   */
  unregisterTableWindow(
    tableKey: string,
    source?: TableWindowDescriptorSource,
  ): void
  /**
   * The windows the registered tables are holding, asked of each right now.
   *
   * @param opening Whether a new page mount will consume the answer.
   * @return One descriptor per table that holds a window, by table key.
   */
  tableWindowDescriptors(
    opening?: boolean,
  ): Record<string, TableViewportDescriptor>
  /**
   * Take a window request: remember it and, unless requests are held, answer it
   * before this call returns.
   *
   * @param page The page the table belongs to.
   * @param tableKey The table the window is asked for.
   * @param descriptor The window descriptor as the table sent it.
   * @return Always true: the request was taken.
   */
  sendTableViewport(
    page: string,
    tableKey: string,
    descriptor: TableViewportDescriptor,
  ): boolean
  /**
   * Subscribe to what the server sends: `tableWindow`, `tableWindowRefused`,
   * and the page answer that brings a table its first window. Any other event
   * is not this server's, and its subscription does nothing here.
   *
   * @param event The connection event name.
   * @param listener The listener of that event.
   * @return The unsubscribe.
   */
  on(event: string, listener: (signal: never) => void): () => void
}

/** The options of {@link createTableWindowServer}. */
export interface TableWindowServerOptions {
  /** The page the tables belong to, unless a table names its own. */
  readonly page: string
  /** The tables the server holds a window for, by table key. */
  readonly tables?: Record<string, TableWindowSource>
  /**
   * Where the frames go when the test delivers them itself: as a socket message
   * to a real connection over a fake socket, or to the listener registry of a
   * fixture that writes the page answer on its own. Left out, the frames go to
   * the listeners of {@link TableWindowServerConnection.on}.
   */
  readonly deliver?: (frame: TableWindowServerFrame) => void
}

/** The shared fake of the server side of a table window. */
export interface TableWindowServer {
  /** The window part of a fake connection object. */
  readonly connection: TableWindowServerConnection
  /** The tables by key, read at the moment each window is built. */
  readonly tables: Record<string, TableWindowSource>
  /** Every window request taken so far, oldest first. */
  readonly requests: readonly TableWindowRequest[]
  /**
   * The latest request taken, of one table or of any.
   *
   * @param tableKey The table to look for, or any table when left out.
   * @return The request, or undefined when none was taken.
   */
  lastRequest(tableKey?: string): TableWindowRequest | undefined
  /**
   * Take a frame a real connection wrote to its fake socket. A `table_viewport`
   * frame is remembered as a request and, unless requests are held, answered at
   * once; any other frame is left alone.
   *
   * @param frame The parsed frame.
   * @return The remembered request, or undefined when the frame is not one.
   */
  receive(frame: unknown): TableWindowRequest | undefined
  /**
   * Stop answering by itself: requests pile up until the test answers or
   * refuses, and the table waits meanwhile.
   *
   * @return A function that goes back to answering each request as it arrives.
   */
  hold(): () => void
  /**
   * Send the window that answers a request, carrying that request's id.
   *
   * @param request The request to answer; left out, the latest one, which must
   *   not have been answered yet.
   * @throws {Error} When there is no such request: the test answers a question
   *   the page did not ask.
   */
  answer(request?: TableWindowRequest): void
  /**
   * Send the refusal that answers a request, carrying that request's id.
   *
   * @param errorCode The machine-readable reason.
   * @param request The request to refuse; left out, the latest one, which must
   *   not have been answered yet.
   * @throws {Error} When there is no such request.
   */
  refuse(errorCode: string, request?: TableWindowRequest): void
  /**
   * Send a window nobody asked for, without an id. An open request stays open:
   * only the answer carrying its id closes it. Over the listeners of
   * {@link TableWindowServerConnection.on}, a table that has not been given its
   * first window receives this one as that first window; with
   * {@link TableWindowServerOptions.deliver} it is always a `table_window` frame.
   *
   * @param tableKey The table the window is for.
   */
  snapshot(tableKey: string): void
  /**
   * Build the answer to a request without sending it — for a test that delivers
   * frames itself, in a batch for one.
   *
   * @param request The request to answer; left out, the latest one, which must
   *   not have been answered yet.
   * @return The `table_window` frame carrying that request's id.
   * @throws {Error} When there is no such request.
   */
  answerFrame(request?: TableWindowRequest): TableWindowFrame
  /**
   * Build the refusal of a request without sending it.
   *
   * @param errorCode The machine-readable reason.
   * @param request The request to refuse; left out, the latest one, which must
   *   not have been answered yet.
   * @return The `table_window_refused` frame carrying that request's id.
   * @throws {Error} When there is no such request.
   */
  refusalFrame(
    errorCode: string,
    request?: TableWindowRequest,
  ): TableWindowRefusedFrame
  /**
   * Build a window without an id and without sending it.
   *
   * @param tableKey The table the window is for.
   * @return The `table_window` frame.
   */
  snapshotFrame(tableKey: string): TableWindowFrame
  /**
   * Build the table's section of a page answer — its first window — for a test
   * that writes the page answer itself.
   *
   * @param tableKey The table the section is for.
   * @return The section standing under the table's key in `windows`.
   */
  subscriptionWindow(tableKey: string): TableWindowSection
}

interface RecordedRequest extends TableWindowRequest {
  answered: boolean
}

interface Registration {
  readonly tableKey: string
  readonly source: TableWindowDescriptorSource
  /** The page-answer listener of the binding that registered the table. */
  listener?: (signal: ProjectSignal) => void
  /** Whether the first window was handed to this registration. */
  opened: boolean
}

/**
 * Create the server side of the table windows of one test.
 *
 * A window request is remembered and answered in the same call with the rows
 * standing at that moment and the id of the request; a request that carries no
 * id is answered without one. The first window of a table and a snapshot carry
 * no id. Only {@link TableWindowServer.hold} leaves a request waiting.
 *
 * @param options The page, the tables, and where frames go over a fake socket.
 * @return The server.
 */
export function createTableWindowServer(
  options: TableWindowServerOptions,
): TableWindowServer {
  const tables = options.tables ?? {}
  const requests: RecordedRequest[] = []
  const windowListeners = new Set<(signal: TableWindowSignal) => void>()
  const refusalListeners = new Set<(signal: TableWindowRefusedSignal) => void>()
  const registrations = new Map<string, Registration>()
  // The registration whose binding has not subscribed to the page answer yet.
  let unbound: Registration | undefined
  let held = false

  const stateOf = (
    tableKey: string,
    request?: TableWindowRequest,
  ): TableWindowState => {
    const source = tables[tableKey]
    if (source === undefined) {
      throw new Error(
        `Table window server: no table "${tableKey}" is declared. ` +
          'Add it to `tables` before the page asks for its window.',
      )
    }

    return typeof source === 'function' ? source(request) : source
  }

  const lastRequest = (tableKey?: string): RecordedRequest | undefined => {
    for (let index = requests.length - 1; index >= 0; index -= 1) {
      const request = requests[index]
      if (
        request &&
        (tableKey === undefined || request.tableKey === tableKey)
      ) {
        return request
      }
    }

    return undefined
  }

  const sortOf = (
    sort: TableViewportDescriptor['sort'] | undefined,
  ): TableWindowSignalData['sort'] =>
    (sort ?? []).map(({ field, direction }) => ({ field, direction }))

  const windowOf = (
    state: TableWindowState,
    sort: TableViewportDescriptor['sort'] | undefined,
  ) => ({
    rows: state.rows.map((row): TableWindowSignalData['rows'][number] => ({
      rowKey: row.rowKey,
      slots: row.slots,
      ...(row.staleSources === undefined
        ? {}
        : { staleSources: [...row.staleSources] }),
    })),
    totalCount: state.totalCount ?? state.rows.length,
    totalExact: state.totalExact ?? true,
    limit: state.limit,
    hasRowsBefore: state.hasRowsBefore ?? false,
    hasRowsAfter: state.hasRowsAfter ?? false,
    sort: sortOf(sort),
    firstAnchor: state.firstAnchor ?? null,
    lastAnchor: state.lastAnchor ?? null,
    ...(state.rowsBefore === undefined ? {} : { rowsBefore: state.rowsBefore }),
  })

  // The answer defaults to the latest request, and only while nobody answered it.
  const requestToAnswer = (request?: TableWindowRequest): RecordedRequest => {
    if (request !== undefined) {
      const recorded = requests.find((candidate) => candidate === request)
      if (recorded === undefined) {
        throw new Error(
          'Table window server: the request to answer is not one this server took.',
        )
      }

      return recorded
    }
    const latest = requests.at(-1)
    if (latest === undefined || latest.answered) {
      throw new Error(
        'Table window server: the latest window request is already answered, or the ' +
          'page has not asked for a window yet. hold() keeps a request waiting; ' +
          'pass the request itself to answer an earlier one.',
      )
    }

    return latest
  }

  const answerFrame = (request?: TableWindowRequest): TableWindowFrame => {
    const target = requestToAnswer(request)

    return {
      type: SIGNAL_TYPE_TABLE_WINDOW,
      data: {
        page: target.page,
        tableKey: target.tableKey,
        ...(target.requestId === undefined
          ? {}
          : { requestId: target.requestId }),
        ...windowOf(stateOf(target.tableKey, target), target.sort),
      },
    }
  }

  const refusalFrame = (
    errorCode: string,
    request?: TableWindowRequest,
  ): TableWindowRefusedFrame => {
    const target = requestToAnswer(request)

    return {
      type: SIGNAL_TYPE_TABLE_WINDOW_REFUSED,
      data: {
        page: target.page,
        tableKey: target.tableKey,
        ...(target.requestId === undefined
          ? {}
          : { requestId: target.requestId }),
        errorCode,
      },
    }
  }

  const snapshotFrame = (tableKey: string): TableWindowFrame => {
    const state = stateOf(tableKey)
    // The window keeps the order it last ran in: the one the table asked for.
    const asked = lastRequest(tableKey)

    return {
      type: SIGNAL_TYPE_TABLE_WINDOW,
      data: {
        page: state.page ?? options.page,
        tableKey,
        ...windowOf(state, asked ? asked.sort : state.sort),
      },
    }
  }

  const subscriptionWindow = (tableKey: string): TableWindowSection => {
    const state = stateOf(tableKey)

    return {
      ...windowOf(state, state.sort),
      filter: { ...(state.filter ?? {}) },
      // Absent rather than empty when nothing is running, as on the wire.
      ...(state.progress === undefined || state.progress.length === 0
        ? {}
        : {
            progress: state.progress.map((bar): TableProgressWire => ({
              ...bar,
            })),
          }),
    }
  }

  const publish = (frame: TableWindowServerFrame): void => {
    if (options.deliver) {
      options.deliver(frame)

      return
    }
    if (frame.type === SIGNAL_TYPE_TABLE_WINDOW) {
      for (const listener of [...windowListeners]) {
        listener({
          kind: 'tableWindow',
          data: frame.data,
          envelope: { type: frame.type, data: frame.data },
        })
      }

      return
    }
    for (const listener of [...refusalListeners]) {
      listener({
        kind: 'tableWindowRefused',
        data: frame.data,
        envelope: { type: frame.type, data: frame.data },
      })
    }
  }

  const answer = (request?: TableWindowRequest): void => {
    const target = requestToAnswer(request)
    const frame = answerFrame(target)
    target.answered = true
    publish(frame)
  }

  const refuse = (errorCode: string, request?: TableWindowRequest): void => {
    const target = requestToAnswer(request)
    const frame = refusalFrame(errorCode, target)
    target.answered = true
    publish(frame)
  }

  const take = (
    page: string,
    tableKey: string,
    descriptor: TableViewportDescriptor,
  ): RecordedRequest => {
    const request: RecordedRequest = {
      page,
      tableKey,
      requestId: descriptor.requestId,
      filter: descriptor.filter,
      sort: descriptor.sort,
      limit: descriptor.limit,
      descriptor,
      answered: false,
    }
    requests.push(request)
    if (!held) answer(request)

    return request
  }

  // The first window arrives the way a real server sends it: as the table's
  // section of the page answer, so the table binding normalizes its rows and
  // learns the opening size, order, filter and running work from it.
  const open = (registration: Registration): void => {
    const state = stateOf(registration.tableKey)
    const data: PageResponseWire = {
      page: state.page ?? options.page,
      payload: {
        windows: {
          [registration.tableKey]: {
            ...subscriptionWindow(registration.tableKey),
          },
        },
      },
    }
    registration.opened = true
    registration.listener?.({
      kind: 'project',
      type: SIGNAL_TYPE_PAGE_RESPONSE,
      data,
      envelope: { type: SIGNAL_TYPE_PAGE_RESPONSE, data },
    })
  }

  const connection: TableWindowServerConnection = {
    registerTableWindow: (tableKey, source) => {
      const registration: Registration = { tableKey, source, opened: false }
      registrations.set(tableKey, registration)
      unbound = registration
    },
    unregisterTableWindow: (tableKey, source) => {
      const current = registrations.get(tableKey)
      if (
        current === undefined ||
        (source !== undefined && current.source !== source)
      ) {
        return
      }
      registrations.delete(tableKey)
      if (unbound === current) unbound = undefined
    },
    tableWindowDescriptors: (opening = false) => {
      const descriptors: Record<string, TableViewportDescriptor> = {}
      for (const [tableKey, { source }] of registrations) {
        const descriptor = source.descriptor(opening)
        if (descriptor !== null) {
          const holding = { ...descriptor }
          delete holding.requestId
          descriptors[tableKey] = holding
        }
      }

      return descriptors
    },
    sendTableViewport: (page, tableKey, descriptor) => {
      take(page, tableKey, descriptor)

      return true
    },
    on: (event, listener) => {
      if (event === 'tableWindow') {
        const receive = listener as (signal: TableWindowSignal) => void
        windowListeners.add(receive)

        return () => {
          windowListeners.delete(receive)
        }
      }
      if (event === 'tableWindowRefused') {
        const receive = listener as (signal: TableWindowRefusedSignal) => void
        refusalListeners.add(receive)

        return () => {
          refusalListeners.delete(receive)
        }
      }
      // A table binding registers its table and subscribes to the page answer
      // in the next statement (bindTableViewport), so the first page-answer
      // subscription after a registration is that table's own.
      if (event === 'projectSignal' && unbound !== undefined) {
        const registration = unbound
        unbound = undefined
        registration.listener = listener as (signal: ProjectSignal) => void
        if (tables[registration.tableKey] !== undefined) open(registration)

        return () => {
          registration.listener = undefined
        }
      }

      return () => {}
    },
  }

  return {
    connection,
    tables,
    requests,
    lastRequest,
    receive: (frame) => {
      if (typeof frame !== 'object' || frame === null) return undefined
      const wire = frame as Record<string, unknown>
      if (wire[FIELD_TYPE] !== SIGNAL_TYPE_TABLE_VIEWPORT) return undefined
      const requestId = wire[FIELD_REQUEST_ID]
      const rendered = wire[FIELD_RENDERED]

      return take(String(wire[FIELD_PAGE]), String(wire[FIELD_TABLE_KEY]), {
        ...(typeof requestId === 'string' ? { requestId } : {}),
        // The frame leaves an empty filter and an absent order out.
        filter: (wire[FIELD_FILTER] ?? {}) as Record<string, unknown>,
        sort: (wire[FIELD_SORT] ?? null) as TableViewportDescriptor['sort'],
        limit: Number(wire[FIELD_LIMIT]),
        anchor: (wire[FIELD_ANCHOR] ?? null) as TableAnchor | null,
        anchorDirection: (wire[FIELD_ANCHOR_DIRECTION] ??
          'after') as TableAnchorDirection,
        pageIndex: (wire[FIELD_PAGE_INDEX] ?? null) as number | null,
        ...(Array.isArray(rendered)
          ? { rendered: rendered as readonly string[] }
          : {}),
      })
    },
    hold: () => {
      held = true

      return () => {
        held = false
      }
    },
    answer,
    refuse,
    snapshot: (tableKey) => {
      const registration = registrations.get(tableKey)
      if (
        options.deliver ||
        registration === undefined ||
        registration.opened
      ) {
        publish(snapshotFrame(tableKey))

        return
      }
      if (registration.listener === undefined) {
        throw new Error(
          `Table window server: table "${tableKey}" is registered, but its page-answer ` +
            'subscription never reached the server. Pass every `on` subscription of ' +
            'the fake connection through `connection.on` of the server.',
        )
      }
      open(registration)
    },
    answerFrame,
    refusalFrame,
    snapshotFrame,
    subscriptionWindow,
  }
}
