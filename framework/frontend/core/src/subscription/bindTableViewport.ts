// The per-table viewport binder: wires ONE server-windowed table to the
// connection by its (page, tableKey) address. A table's controller only ever
// sees the windows, refusals, freezes, deltas, counts, appends, own-creates, announcements,
// their withdrawals and progress bars addressed to it — there is no central
// switchboard holding every table and handing each its data
// (table-subscription.md). The binder subscribes the connection's table_window
// / table_window_refused / table_viewport_frozen / table_viewport_delta / table_viewport_count /
// table_viewport_append / table_viewport_own_create / table_viewport_announce /
// table_viewport_unannounce / table_progress / table_facet_counts signals,
// drops everything not addressed to this table or whose page is no longer
// current, normalizes the rows into the page scope, and feeds the sink. The
// returned unbind drops every subscription on the view's unmount.

import {
  admittedPageDeliveries,
  bindPageWindowResponses,
  isCurrentProjectSignal,
  isReplayedProjectSignal,
  ownsTableWindow,
  type HilosConnection,
  type RetainedTableWindow,
  type TableViewportDescriptor,
} from '../connection/HilosConnection.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../protocol/constants.js'
import { type TableViewportDeltaSignalData } from '../protocol/envelope.js'
import {
  type ProjectSignal,
  type TableViewportFrozenSignal,
  type TableWindowRefusedSignal,
  type TableWindowSignal,
} from '../protocol/parseSignal.js'
import {
  type PageResponseWire,
  type TableProgressWire,
} from '../protocol/scopePayload.js'
import {
  normalizeTableRow,
  normalizeTableRowWhileCurrent,
  type NormalizerOptions,
} from '../state/normalizer.js'
import { type Scope, type ScopeManager } from '../state/ScopeManager.js'
import { subscribeSignal, type WritableSignal } from '../state/signal.js'
import {
  type TableSortOrder,
  type TableViewportDelta,
  type TableWindowEdges,
  type TableWindowSink,
} from '../table/TableViewportController.js'
import { type HilosTableProgressFrame } from '../table/tableProgress.js'
import {
  applyTableWindow,
  correctTableWindow,
  matchesRetainedWindow,
  type TableWindowApplication,
} from '../table/tableWindowApplication.js'
import { hilosTableRemovalReason } from '../table/tablePlaceholder.js'
import {
  HOLD_ROW_PROJECTION,
  type TablePresentationChange,
} from '../table/tableViewportGeometry.js'

/** A table's address on the wire: the page it belongs to and its table key. */
export interface TableViewportAddress {
  readonly page: string
  readonly tableKey: string
}

/**
 * Bind one table's window / delta stream to its controller, scoped to the
 * table's `(page, tableKey)` address. A signal for another table, or for this
 * page once it is no longer the current page scope (the stale-signal guard), is
 * dropped; a matching one has its rows normalized into the page scope and is fed
 * to the sink. Call the returned unbind on the view's unmount.
 *
 * @param connection The connection whose table signals are routed.
 * @param scopes The scope manager owning the page scope rows normalize into.
 * @param address The table's `(page, tableKey)` address.
 * @param sink The table controller receiving the window and deltas.
 * @param options Binding-local entity-type overrides for the rows' slots.
 * @return An unbind that drops both subscriptions.
 */
export function bindTableViewport(
  connection: HilosConnection,
  scopes: ScopeManager,
  address: TableViewportAddress,
  sink: TableWindowSink,
  options: NormalizerOptions = {},
): () => void {
  return bindTableViewportInternal(connection, scopes, address, sink, options)
}

/**
 * Internal binding for a table whose actions require its current subscription
 * section before any standalone snapshot or row mutation can be applied.
 */
export function bindTableViewportInternal(
  connection: HilosConnection,
  scopes: ScopeManager,
  address: TableViewportAddress,
  sink: TableWindowSink,
  options: NormalizerOptions,
  subscriptionConfirmed?: WritableSignal<boolean>,
): () => void {
  const unsubscribeScope = subscribeSignal({ get: () => scopes.page() }, () =>
    sink.resetWindowRequests?.(),
  )
  // The page scope only when it is still the table's page — a window racing in
  // after a navigation away must not normalize into the new page's scope.
  const currentScope = (): Scope | undefined => {
    const scope = scopes.page()

    return scope?.key === address.page ? scope : undefined
  }
  const isLive = () =>
    !subscriptionConfirmed ||
    (subscriptionConfirmed.get() &&
      connection[ownsTableWindow](address.tableKey, sink))
  const liveScope = () => (isLive() ? currentScope() : undefined)

  const withPresentationUpdate = <T>(
    change: TablePresentationChange,
    update: () => T,
  ): T =>
    sink.withPresentationUpdate
      ? sink.withPresentationUpdate(change, update)
      : update()

  const applyWindow = (
    application: TableWindowApplication,
    update: () => void,
  ) => {
    if (subscriptionConfirmed && sink[applyTableWindow]) {
      sink[applyTableWindow](application, update)
    } else {
      update()
    }
  }

  const normalizeRows = (
    scope: Scope,
    rows: TableWindowSignal['data']['rows'],
    isCurrent: () => boolean,
  ) => {
    const normalized = []
    for (const row of rows) {
      if (!isCurrent()) return undefined
      normalized.push(
        normalizeTableRowWhileCurrent(scope, row, options, isCurrent),
      )
    }
    if (isCurrent()) return normalized
    return undefined
  }

  const openingControls = (retained: RetainedTableWindow) =>
    retained.opening && {
      sort: toSortOrder(retained.opening.sort),
      limit: retained.opening.limit,
    }
  const matchesWindow = (retained: RetainedTableWindow) => {
    const { descriptor, status, applied, window } = retained
    if (descriptor === undefined || status.kind === 'awaitingWindow')
      return false

    const opening = openingControls(retained)
    const matchesControls = (controls: TableViewportDescriptor | null) =>
      sink[matchesRetainedWindow]?.(controls, opening) ?? true
    return (
      matchesControls(descriptor) &&
      (!descriptor ||
        (!applied && !window) ||
        matchesControls({
          ...descriptor,
          ...applied,
          limit: window?.limit ?? applied?.limit ?? descriptor.limit,
        }))
    )
  }

  const receiveWindow = (
    signal: TableWindowSignal,
    application?: TableWindowApplication,
    accepted?: () => void,
    retained?: RetainedTableWindow,
  ) => {
    const data = signal.data
    if (data.tableKey !== address.tableKey || data.page !== address.page) return
    const scope = liveScope()
    const isCurrent = () =>
      application?.isCurrent() !== false && liveScope() === scope
    if (
      !scope ||
      !isCurrent() ||
      sink.acceptsWindowResponse?.(data.requestId) === false
    )
      return

    applyWindow({ ...application, isCurrent }, () => {
      withPresentationUpdate({ kind: 'window' }, () => {
        if (retained && !matchesWindow(retained)) {
          if (isCurrent()) {
            accepted?.()
            sink[correctTableWindow]?.(
              openingControls(retained),
              data.requestId,
            )
          }
          return
        }
        const rows = normalizeRows(scope, data.rows, isCurrent)
        if (!rows || sink.acceptsWindowResponse?.(data.requestId) === false)
          return
        // The frame names the order it ran in, which may be narrower than the one the
        // descriptor asked for.
        const sort = toSortOrder(data.sort)
        if (retained?.descriptor && sink.descriptor() === null) {
          sink.ingestSubscriptionWindow(
            rows,
            data.totalCount,
            data.totalExact,
            data.firstAnchor,
            data.lastAnchor,
            data.limit,
            sort,
            retained.descriptor.filter,
            [],
            data.rowsBefore ?? null,
            toEdges(data),
          )
          return
        }
        accepted?.()
        sink.ingestWindow(
          rows,
          data.totalCount,
          data.totalExact,
          data.firstAnchor,
          data.lastAnchor,
          data.limit,
          data.rowsBefore ?? null,
          data.requestId,
          toEdges(data),
          { sort },
        )
      })
    })
  }
  const receiveRefusal = (
    signal: TableWindowRefusedSignal,
    isCurrent = () => true,
    accepted?: () => void,
    retained?: RetainedTableWindow,
  ) => {
    const data = signal.data
    if (data.tableKey !== address.tableKey || data.page !== address.page) return
    if (
      !liveScope() ||
      !isCurrent() ||
      sink.acceptsWindowResponse?.(data.requestId) === false
    )
      return
    if (retained && !matchesWindow(retained)) {
      applyWindow({ isCurrent }, () => {
        accepted?.()
        sink[correctTableWindow]?.(openingControls(retained), data.requestId)
      })
      return
    }
    accepted?.()
    sink.ingestRefusal(data.errorCode, data.requestId)
  }

  const receiveFrozen = (signal: TableViewportFrozenSignal) => {
    const data = signal.data
    if (data.tableKey !== address.tableKey || data.page !== address.page) return
    if (liveScope()) sink.ingestFrozen(data.since)
  }

  const receivePageWindow = (
    signal: ProjectSignal,
    ownsDelivery = () => true,
    retained?: RetainedTableWindow,
    unconfirmed = false,
  ) => {
    if (signal.type !== SIGNAL_TYPE_PAGE_RESPONSE) return
    const data = signal.data as PageResponseWire
    if (data.page !== address.page) return

    const scope = currentScope()
    const isCurrentAttempt =
      admittedPageDeliveries.get(signal)?.isCurrentAttempt
    const display = subscriptionConfirmed && isCurrentAttempt?.() !== true
    const isCurrent = () =>
      ownsDelivery() &&
      currentScope() === scope &&
      isCurrentProjectSignal(signal) &&
      (!subscriptionConfirmed ||
        isCurrentAttempt?.() === true ||
        (isReplayedProjectSignal(signal) && !subscriptionConfirmed.get()))
    if (!scope || !isCurrent()) return

    const section = data.payload?.windows?.[address.tableKey]
    const sectionRefusal = data.payload?.refusedWindows?.[address.tableKey]
    if (!section && !sectionRefusal) return

    const matches = !retained || matchesWindow(retained)
    // Rows for these controls stay on screen, but only this table's own request
    // can say which window the server holds after the request in flight.
    const showsUnconfirmed =
      unconfirmed && matches && retained?.status.kind !== 'refused'
    const isResult = matches && !unconfirmed
    const recovery = isResult || showsUnconfirmed ? retained?.window : undefined
    const status = isResult ? retained?.status : undefined
    const refusal = isResult
      ? status?.kind === 'refused'
        ? status.errorCode
        : sectionRefusal?.errorCode
      : undefined
    const window = recovery ?? section
    const controls = (recovery && retained?.descriptor) || section
    let mode: TableWindowApplication['mode']
    if (display || showsUnconfirmed) mode = 'display'
    else if (section && !isResult) mode = 'correct'
    else if (section && refusal !== undefined) mode = 'controls'
    const correction =
      mode === 'correct' && retained ? openingControls(retained) : undefined
    const frozenSince = status?.kind === 'frozen' ? status.since : undefined

    applyWindow({ mode, frozenSince, isCurrent }, () => {
      withPresentationUpdate({ kind: 'window' }, () => {
        if (!isCurrent()) return
        if (subscriptionConfirmed && isCurrentAttempt?.()) {
          subscriptionConfirmed.set(true)
        }
        if (!isCurrent()) return
        if (window) {
          const rows =
            mode === 'controls' || mode === 'correct'
              ? []
              : normalizeRows(scope, window.rows, isCurrent)
          if (!rows || !isCurrent()) return

          if (controls) {
            sink.ingestSubscriptionWindow(
              rows,
              window.totalCount,
              window.totalExact,
              window.firstAnchor,
              window.lastAnchor,
              correction?.limit ?? window.limit,
              correction ? correction.sort : toSortOrder(window.sort),
              controls.filter,
              recovery ? [] : toProgressFrames(section?.progress),
              window.rowsBefore ?? null,
              toEdges(window),
            )
          } else {
            sink.ingestWindow(
              rows,
              window.totalCount,
              window.totalExact,
              window.firstAnchor,
              window.lastAnchor,
              window.limit,
              window.rowsBefore ?? null,
              undefined,
              toEdges(window),
              { sort: toSortOrder(window.sort) },
            )
          }
        }
        if (!isCurrent()) return
        if (!recovery && refusal !== undefined) sink.ingestRefusal(refusal)
        if (
          isCurrent() &&
          retained &&
          (showsUnconfirmed || (sectionRefusal && !isResult))
        ) {
          const asked = sink[correctTableWindow]?.(openingControls(retained))
          // A cold table that cannot ask would wait forever: the refusal is its answer.
          if (asked === false && sectionRefusal) {
            sink.ingestRefusal(sectionRefusal.errorCode)
          }
        }
        if (!subscriptionConfirmed && isCurrent()) {
          connection.clearTableWindowContinuation?.(address.tableKey, sink)
        }
      })
    })
  }

  const unsubscribeWindow = subscriptionConfirmed
    ? undefined
    : connection.on('tableWindow', receiveWindow)
  const unsubscribeWindowRefused = subscriptionConfirmed
    ? undefined
    : connection.on('tableWindowRefused', receiveRefusal)
  const unsubscribeFrozen = subscriptionConfirmed
    ? undefined
    : connection.on('tableViewportFrozen', receiveFrozen)

  // Registration can deliver a window synchronously and restores a replacement
  // mount's controls before the project listener replays its page answer.
  if (!subscriptionConfirmed)
    connection.registerTableWindow(address.tableKey, sink)

  const unsubscribePageWindow = subscriptionConfirmed
    ? connection[bindPageWindowResponses](
        address.tableKey,
        sink,
        () => subscriptionConfirmed.set(false),
        {
          answer: receivePageWindow,
          window: receiveWindow,
          refusal: receiveRefusal,
          frozen: receiveFrozen,
        },
      )
    : connection.on('projectSignal', receivePageWindow)

  const unsubscribeDelta = connection.on('tableViewportDelta', (signal) => {
    const data = signal.data
    if (data.tableKey !== address.tableKey || data.page !== address.page) {
      return
    }
    const scope = liveScope()
    if (!scope) {
      return
    }
    const change = viewportDeltaChange(data)
    if (!change) {
      return
    }
    withPresentationUpdate(change, () => {
      const delta = toViewportDelta(scope, data, options)
      if (delta) {
        sink.ingestDelta(delta)
      }
    })
  })

  const unsubscribeCount = connection.on('tableViewportCount', (signal) => {
    const data = signal.data
    if (!isLive()) return
    if (data.tableKey !== address.tableKey || data.page !== address.page) {
      return
    }
    sink.ingestCount(data.totalCount, data.totalExact, data.hasRowsAfter)
  })

  // The counts beside the table's filter options arrive on a frame of their own, after the
  // window they describe, and name only the filters whose counts moved: the controller lays
  // them over the counts it holds.
  const unsubscribeFacetCounts = connection.on('tableFacetCounts', (signal) => {
    const data = signal.data
    if (!isLive()) return
    if (data.tableKey !== address.tableKey || data.page !== address.page) {
      return
    }
    sink.ingestFacetCounts(data.facets)
  })

  const unsubscribeAppend = connection.on('tableViewportAppend', (signal) => {
    const data = signal.data
    if (data.tableKey !== address.tableKey || data.page !== address.page) {
      return
    }
    const scope = liveScope()
    if (!scope) {
      return
    }
    withPresentationUpdate(
      { kind: 'rows', rowKeys: [String(data.row.rowKey)] },
      () => {
        sink.ingestAppend(
          normalizeTableRow(scope, data.row, options),
          data.totalCount,
          data.totalExact,
          data.firstAnchor,
          data.lastAnchor,
        )
      },
    )
  })

  const unsubscribeOwnCreate = connection.on(
    'tableViewportOwnCreate',
    (signal) => {
      const data = signal.data
      if (data.tableKey !== address.tableKey || data.page !== address.page) {
        return
      }
      const scope = liveScope()
      if (!scope) {
        return
      }
      // An own create can evict an edge or replace a reused key: prepare every
      // old record before normalizing even the newly arriving row's slots.
      withPresentationUpdate({ kind: 'window' }, () => {
        sink.ingestOwnCreate(
          normalizeTableRow(scope, data.row, options),
          data.position,
          data.totalCount,
          data.totalExact,
          data.firstAnchor,
          data.lastAnchor,
          data.requestId,
        )
      })
    },
  )

  // No page scope is asked for here, as none is asked for by the count: the frame
  // carries no row body, so there is nothing to normalize into a store.
  const unsubscribeAnnounce = connection.on(
    'tableViewportAnnounce',
    (signal) => {
      const data = signal.data
      if (!isLive()) return
      if (data.tableKey !== address.tableKey || data.page !== address.page) {
        return
      }
      sink.ingestAnnounce(
        data.rowKey,
        data.placement,
        data.totalCount,
        data.totalExact,
      )
    },
  )

  // Nor here: the withdrawal carries a key and nothing else.
  const unsubscribeUnannounce = connection.on(
    'tableViewportUnannounce',
    (signal) => {
      const data = signal.data
      if (!isLive()) return
      if (data.tableKey !== address.tableKey || data.page !== address.page) {
        return
      }
      sink.ingestUnannounce(data.rowKey)
    },
  )

  // No page scope here either, and for the same reason: a bar carries no row body. What it
  // does carry is the pair (scope, rowKey), and this is where that pair is judged — a row bar
  // with no row to hang under is dropped rather than shown somewhere else, and a row key sent
  // with the other two places is simply not read. The wire schema cannot do it: every schema
  // of the protocol is loose by design and a key it does not name is legal there.
  const unsubscribeProgress = connection.on('tableProgress', (signal) => {
    const data = signal.data
    if (!isLive()) return
    if (data.tableKey !== address.tableKey || data.page !== address.page) {
      return
    }
    if (data.scope === 'row' && data.rowKey === undefined) {
      return
    }
    sink.ingestProgress(toProgressFrame(data))
  })

  // Addressed to the connection that started the run, and only to it: the report answers a
  // press nobody else made. The address is checked here all the same, because one connection
  // can hold several tables of one page and several pages at once.
  const unsubscribeBulkReport = connection.on('tableBulkReport', (signal) => {
    const data = signal.data
    if (!isLive()) return
    if (data.tableKey !== address.tableKey || data.page !== address.page) {
      return
    }
    sink.ingestBulkReport({
      progressKey: data.progressKey,
      touched: data.touched,
      untouched: data.untouched.map((line) => ({
        rowKey: line.rowKey,
        reason: line.reason,
      })),
      // Absent is none omitted. The server leaves the key out when every name fit, and a
      // view reading `undefined` would have to know that rule to draw the same thing.
      untouchedOmitted: data.untouchedOmitted ?? 0,
    })
  })

  return () => {
    unsubscribeScope()
    sink.resetWindowRequests?.()
    unsubscribeWindow?.()
    unsubscribeWindowRefused?.()
    unsubscribeFrozen?.()
    unsubscribePageWindow()
    unsubscribeDelta()
    unsubscribeCount()
    unsubscribeFacetCounts()
    unsubscribeAppend()
    unsubscribeOwnCreate()
    unsubscribeAnnounce()
    unsubscribeUnannounce()
    unsubscribeProgress()
    unsubscribeBulkReport()
    if (!subscriptionConfirmed)
      connection.unregisterTableWindow(address.tableKey, sink)
  }
}

/**
 * Read one bar off the wire, keeping the row key only where a bar is tied to a row.
 *
 * @param data The bar as the frame or the window section carried it.
 * @return The bar the controller takes in.
 */
function toProgressFrame(data: TableProgressWire): HilosTableProgressFrame {
  return {
    scope: data.scope,
    progressKey: data.progressKey,
    ...(data.scope === 'row' ? { rowKey: data.rowKey } : {}),
    current: data.current,
    total: data.total,
    ended: data.ended,
    detail: data.detail,
  }
}

/**
 * Read the work a subscription answer named, dropping a row bar that names no row.
 *
 * An absent list is an empty one here, and the difference matters: an empty snapshot is the
 * server saying nothing is running, which takes down whatever was left standing.
 *
 * @param progress The bars the window section carried, or undefined when it carried none.
 * @return The bars the controller takes in, in the order they arrived.
 */
function toProgressFrames(
  progress: readonly TableProgressWire[] | undefined,
): readonly HilosTableProgressFrame[] {
  return (progress ?? [])
    .filter((bar) => bar.scope !== 'row' || bar.rowKey !== undefined)
    .map(toProgressFrame)
}

/**
 * Read the server's word on the two edges of a window off the frame or section carrying it.
 *
 * @param window The window as it arrived.
 * @return The two words, in the shape the controller takes them.
 */
function toEdges(window: TableWindowEdges): TableWindowEdges {
  return {
    hasRowsBefore: window.hasRowsBefore,
    hasRowsAfter: window.hasRowsAfter,
  }
}

/**
 * Read a wire order into the controller's, or undefined when the window ran in none.
 *
 * An empty list is no ordering rather than an order over nothing — the same reading the
 * backend gives it — so the two sides agree on what an unsorted window looks like.
 *
 * @param sort The order as the frame carried it.
 * @return The order, or undefined when the window ran in none.
 */
function toSortOrder(
  sort:
    | readonly { readonly field: string; readonly direction: 'asc' | 'desc' }[]
    | null
    | undefined,
): TableSortOrder | undefined {
  return sort === null || sort === undefined || sort.length === 0
    ? undefined
    : sort.map((component) => ({
        field: component.field,
        direction: component.direction,
      }))
}

/** Check the delta's required fields before entering a presentation boundary. */
function viewportDeltaChange(
  data: TableViewportDeltaSignalData,
):
  | (TablePresentationChange & { readonly [HOLD_ROW_PROJECTION]?: string })
  | null {
  switch (data.kind) {
    case 'row_updated':
    case 'row_moved':
      if (data.row === undefined) {
        return null
      }
      break
    case 'row_removed':
    case 'row_stale':
      break
    default:
      return null
  }

  if (data.rowKey === undefined) {
    return null
  }
  const rowKey = String(data.rowKey)
  const holdsProjection =
    data.own !== true &&
    (data.kind === 'row_moved' ||
      (data.kind === 'row_removed' && data.row !== undefined))

  return holdsProjection
    ? { kind: 'rows', rowKeys: [rowKey], [HOLD_ROW_PROJECTION]: rowKey }
    : { kind: 'rows', rowKeys: [rowKey] }
}

/** Reduce a raw addressed delta to the controller's normalized delta, or null when malformed. */
function toViewportDelta(
  scope: Scope,
  data: TableViewportDeltaSignalData,
  options: NormalizerOptions,
): TableViewportDelta | null {
  switch (data.kind) {
    case 'row_updated':
      if (data.rowKey === undefined || data.row === undefined) {
        return null
      }

      return {
        kind: 'row_updated',
        rowKey: String(data.rowKey),
        row: normalizeTableRow(scope, data.row, options),
        own: data.own === true,
      }
    case 'row_moved':
      if (data.rowKey === undefined || data.row === undefined) {
        return null
      }

      return {
        kind: 'row_moved',
        rowKey: String(data.rowKey),
        row: normalizeTableRow(scope, data.row, options),
        position: typeof data.position === 'number' ? data.position : undefined,
        own: data.own === true,
      }
    case 'row_removed':
      if (data.rowKey === undefined) {
        return null
      }

      // The body rides a removal only for the receiver holding the row in focus, and only
      // while the row is alive; every other receiver, and a gone row, get the key alone.
      return {
        kind: 'row_removed',
        rowKey: String(data.rowKey),
        reason: hilosTableRemovalReason(data.reason),
        row:
          data.row === undefined
            ? undefined
            : normalizeTableRow(scope, data.row, options),
        own: data.own === true,
      }
    case 'row_stale':
      if (data.rowKey === undefined) {
        return null
      }

      // An absent list is the empty one: this kind says what the row's frozen
      // sources ARE now, and having none of them is how a thaw is spelled.
      return {
        kind: 'row_stale',
        rowKey: String(data.rowKey),
        staleSources: data.staleSources ?? [],
      }
    default:
      return null
  }
}
