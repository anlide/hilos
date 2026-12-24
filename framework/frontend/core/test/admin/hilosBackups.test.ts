import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import {
  BACKUP_FILTER_TIME_ZONE,
  backupMigrationBehind,
  backupMigrationNotes,
  backupProgressPercent,
  formatBackupChecksum,
  formatBackupOutOfReach,
  formatBackupShipping,
  formatBackupDuration,
  formatBackupEta,
  formatBackupJournalArchiveBadge,
  formatBackupJournalArchiveBadgeName,
  formatBackupJournalArchiveMonth,
  formatBackupJournalArchiveNotice,
  formatBackupJournalArchiveReason,
  formatBackupProgressLabel,
  formatBackupRunCaption,
  formatBackupRunTitle,
  formatBackupSize,
  formatRestoreCliCommand,
  formatRestoreOutcomeLine,
  HILOS_BACKUP_VERIFICATION_COPY,
  HILOS_BACKUP_MAINTENANCE_PATH,
  HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY,
  HILOS_BACKUP_CIRCLE_TAB_POINTER_PATH,
  createHilosBackupsActions,
  createHilosBackupsReopenGate,
  createHilosBackupsRestoreGate,
  createHilosBackupsTable,
  hasBackupFailureDetail,
  hasRestoreOutcome,
  isBackupChecksumMismatch,
  isBackupDeletable,
  isBackupJournalArchiveIncomplete,
  isBackupKeepable,
  isBackupOutOfReach,
  isBackupShipFailed,
  isBackupMigrationRefused,
  isBackupSubsystemBusy,
  isBackupRestorable,
  offersBackupRestore,
  resolveHilosBackupRow,
  type HilosBackupRow,
  type HilosBackupsActions,
  type HilosBackupsContext,
  type HilosProgressAnchors,
  type HilosRestoreStatus,
} from '../../src/admin/backup/hilosBackups.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
} from '../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import {
  HilosConnection,
  type TableViewportDescriptor,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { applyServerTime } from '../../src/session/serverClock.js'
import { HIDDEN_VALUE, isHiddenValue } from '../../src/state/hiddenValue.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { type TableRow } from '../../src/state/TableRowsStore.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { type HilosTableProgress } from '../../src/table/tableProgress.js'
import { type HilosTableSelectionTarget } from '../../src/table/tableSelection.js'
import { createTableWindowServer } from '../../src/testing/tableWindowServer.js'
import { bindTimeZoneState } from '../../src/timeZone/timeZoneState.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

/** Deliver the existing session response to the real reader-zone binding. */
function zoneSource() {
  const listeners = new Set<(signal: ProjectSignal) => void>()

  return {
    on(event: string, listener: (payload: never) => void): () => void {
      const typed = listener as (signal: ProjectSignal) => void
      if (event === 'projectSignal') listeners.add(typed)

      return () => listeners.delete(typed)
    },
    choose(timeZone: string): void {
      for (const listener of listeners) {
        listener({
          type: 'handshake_response',
          data: { entities: { currentUser: { id: 1, timeZone } } },
        } as ProjectSignal)
      }
    },
  }
}

let zones: ReturnType<typeof zoneSource>
let releaseZone: () => void

beforeEach(() => {
  zones = zoneSource()
  releaseZone = bindTimeZoneState(zones as unknown as HilosConnection)
  zones.choose('UTC')
})

afterEach(() => {
  releaseZone()
  vi.restoreAllMocks()
  vi.useRealTimers()
  applyServerTime(Date.now())
})

/** Only the browser socket is a double; the table and subscription are real. */
class BackupSocket implements WebSocketLike {
  readonly sent: string[] = []
  private readonly listeners = new Map<
    string,
    Array<(event: { data?: unknown }) => void>
  >()

  /** @param take Reads each frame the connection sends, as the server would. */
  constructor(private readonly take?: (frame: unknown) => void) {}

  send(data: string | ArrayBuffer | Blob): void {
    this.sent.push(String(data))
    this.take?.(JSON.parse(String(data)))
  }

  close(): void {}

  addEventListener(
    type: string,
    listener: (event: { data?: unknown }) => void,
  ): void {
    const list = this.listeners.get(type) ?? []
    list.push(listener)
    this.listeners.set(type, list)
  }

  emit(type: string, event: { data?: unknown } = {}): void {
    for (const listener of this.listeners.get(type) ?? []) listener(event)
  }

  message(type: string, data: unknown): void {
    this.emit('message', { data: JSON.stringify({ type, data }) })
  }
}

/** The outgoing frames these tests inspect at the socket boundary. */
interface BackupRequest extends TableViewportDescriptor {
  readonly type: string
  readonly tableWindows?: Record<string, TableViewportDescriptor>
}

/** A mounted page and a table handle whose start is left to the case. */
function liveBackupTable() {
  const sockets: BackupSocket[] = []
  // Every case names the rows of an answer itself, so a request waits for it.
  const windows = createTableWindowServer({
    page: 'hilos_backup',
    deliver: (frame) => socket().message(frame.type, frame.data),
  })
  windows.hold()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
    webSocketFactory: () => {
      const socket = new BackupSocket((frame) => windows.receive(frame))
      sockets.push(socket)

      return socket
    },
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)
  const sent: Array<{ action: string; payload: unknown }> = []
  const table = createHilosBackupsTable(
    { connection, scopes, actions: dispatchContext(sent).actions },
    { openCreate: () => undefined },
  )
  connection.connect()
  sockets[0]?.emit('open')
  pages.subscribe('hilos_backup')
  pages.releaseOnSession()

  const socket = (): BackupSocket => sockets.at(-1) as BackupSocket
  const requests = (): BackupRequest[] =>
    socket().sent.map((text) => JSON.parse(text) as BackupRequest)
  const viewports = (): BackupRequest[] =>
    requests().filter((frame) => frame.type === 'table_viewport')
  /** Declare the rows of the next window; the page asked for places them in the set. */
  const declare = (
    keys: string[],
    totalCount: number,
    filter: Record<string, unknown> = {},
  ): void => {
    windows.tables['hilosBackups'] = (request) => {
      const rowsBefore = (request?.descriptor.pageIndex ?? 0) * 10

      return {
        filter,
        rows: keys.map((rowKey) => ({
          rowKey,
          slots: { backup: { finished: true } },
        })),
        totalCount,
        hasRowsBefore: rowsBefore > 0,
        hasRowsAfter: rowsBefore + keys.length < totalCount,
        rowsBefore,
        limit: 10,
        sort: [{ field: 'createdAt', direction: 'desc' }],
        firstAnchor: { id: keys[0] },
        lastAnchor: { id: keys.at(-1) },
      }
    }
  }

  return {
    table,
    connection,
    pages,
    sent,
    socket,
    requests,
    viewports,
    subscription(
      keys = ['cold'],
      totalCount = 40,
      filter: Record<string, unknown> = {},
    ): void {
      declare(keys, totalCount, filter)
      socket().message('page_response', {
        page: 'hilos_backup',
        payload: {
          windows: { hilosBackups: windows.subscriptionWindow('hilosBackups') },
        },
      })
    },
    answer(keys = ['b1'], totalCount = 40): void {
      declare(keys, totalCount)
      windows.answer()
    },
    dispose(): void {
      table.dispose()
      table.controller.dispose()
      connection.close()
    },
  }
}

/** What a percentage is counted out of, the server having already made the share one. */
const PERCENT_TOTAL = 100

/** A restore progress frame with only the keys a case cares about spelled out. */
function restoreStatus(
  overrides: Partial<HilosRestoreStatus> = {},
): HilosRestoreStatus {
  return {
    running: false,
    backupId: 'b1',
    scope: 'full',
    phase: null,
    phaseStartedAt: null,
    startedAt: null,
    finishedAt: null,
    outcome: null,
    failureReason: null,
    estimatedSeconds: null,
    rehydrateComplete: true,
    rehydrateProblems: [],
    databaseTouched: false,
    ...overrides,
  }
}

/**
 * The table's bar as the controller holds it, with only what the caption reads spelled
 * out: a share and the project's detail map.
 *
 * @param percent The share the server counted, or null when the run has no estimate.
 * @param detail The keys the backup module puts beside its bar.
 */
function runBar(
  percent: number | null,
  detail: {
    phase?: string
    remainingSeconds?: number
    backupId?: unknown
    env?: unknown
    scope?: unknown
  },
): HilosTableProgress {
  return {
    progressKey: 'hilos-backup-run',
    current: percent ?? 0,
    total: percent === null ? null : PERCENT_TOTAL,
    fraction: percent === null ? null : percent / PERCENT_TOTAL,
    detail,
  }
}

/**
 * A context carrying real page scopes; the gate reads nothing else off it, and a fake
 * scope store would test the fake rather than the resolution being asserted.
 */
function gateContext(scopes: ScopeManager): HilosBackupsContext {
  return { scopes } as unknown as HilosBackupsContext
}

/** A context the table factory can be handed to read its declared frame. */
function tableContext(): HilosBackupsContext {
  return {
    connection: {
      sendTableFacets: () => {},
      sendTableViewport: () => {},
      sendTableRendered: () => {},
      sendTableRowFocus: vi.fn(() => true),
    },
  } as unknown as HilosBackupsContext
}

/** A context whose action lifecycle records what was dispatched over it. */
function dispatchContext(
  sent: Array<{ action: string; payload: unknown }>,
): HilosBackupsContext {
  const actions = {
    dispatch(action: string, payload: unknown) {
      sent.push({ action, payload })

      return { done: Promise.resolve(), loading: null }
    },
  } as unknown as ActionLifecycle

  return { actions } as unknown as HilosBackupsContext
}

function row(overrides: Partial<HilosBackupRow> = {}): HilosBackupRow {
  return {
    id: 'b1',
    createdAt: '2026-07-20T10:00:00+00:00',
    env: 'dev',
    scope: 'full',
    sizeBytes: 2048,
    durationSeconds: 7,
    keep: false,
    status: 'success',
    finished: true,
    failureReason: null,
    checksumState: 'none',
    verifiedAt: null,
    shipState: 'none',
    shippedAt: null,
    shipError: null,
    restorePhase: null,
    restoreOutcome: null,
    restoreFinishedAt: null,
    restoreFailureReason: null,
    restoreDatabaseTouched: false,
    restoreMigrationDecision: null,
    restoreMigrationBehind: null,
    restoreMigrationNotice: null,
    holderNode: null,
    holderNodeName: null,
    journalArchiveOmissions: [],
    ...overrides,
  }
}

function backupTableRow(
  rowKey: string,
  slot: Record<string, unknown> | undefined,
): TableRow {
  return { rowKey, slots: slot === undefined ? {} : { backup: slot } }
}

describe('formatBackupDuration', () => {
  it('reports a sub-second run as 0s, not as missing data', () => {
    expect(formatBackupDuration(row({ durationSeconds: 0 }))).toBe('0s')
  })

  it('reports seconds under a minute', () => {
    expect(formatBackupDuration(row({ durationSeconds: 7 }))).toBe('7s')
  })

  it('splits a longer run into minutes and two-digit seconds', () => {
    expect(formatBackupDuration(row({ durationSeconds: 125 }))).toBe('2m 05s')
  })

  it('leads with hours once a run passes an hour', () => {
    expect(formatBackupDuration(row({ durationSeconds: 3725 }))).toBe(
      '1h 02m 05s',
    )
  })

  it('reports a failed run by the time it burned before failing', () => {
    expect(
      formatBackupDuration(
        row({ finished: null, status: 'error', durationSeconds: 3 }),
      ),
    ).toBe('3s')
  })
})

describe('formatBackupSize', () => {
  it('scales bytes to the largest fitting unit', () => {
    expect(formatBackupSize(row({ sizeBytes: 2048 }))).toBe('2.0 KB')
  })

  it('leaves bytes unscaled', () => {
    expect(formatBackupSize(row({ sizeBytes: 512 }))).toBe('512 B')
  })

  it('dashes a failed run, which never wrote an archive', () => {
    expect(formatBackupSize(row({ finished: null, sizeBytes: 0 }))).toBe('—')
  })
})

describe('resolveHilosBackupRow', () => {
  it.each(['North', null])(
    'reads the holder name %s beside its technical ID',
    (holderNodeName) => {
      const resolved = resolveHilosBackupRow(
        backupTableRow('b1', { holderNode: 'm1', holderNodeName }),
      )
      expect(resolved.holderNode).toBe('m1')
      expect(resolved.holderNodeName).toBe(holderNodeName)
    },
  )

  it('reads the node holding an archive out of reach, and its absence as null', () => {
    expect(
      resolveHilosBackupRow(backupTableRow('b1', { holderNode: 'm1' }))
        .holderNode,
    ).toBe('m1')
    expect(
      resolveHilosBackupRow(backupTableRow('b1', {})).holderNode,
    ).toBeNull()
  })

  it('reads the checksum state and the verification instant from the slot', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        checksumState: 'verified',
        verifiedAt: '2026-08-02T06:07:08+00:00',
      }),
    )

    expect(resolved.checksumState).toBe('verified')
    expect(resolved.verifiedAt).toBe('2026-08-02T06:07:08+00:00')
  })

  it('reads the copy state, its instant and its error from the slot', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        shipState: 'failed',
        shippedAt: '2026-08-15T06:07:08+00:00',
        shipError: 'ssh: connect timed out',
      }),
    )

    expect(resolved.shipState).toBe('failed')
    expect(resolved.shippedAt).toBe('2026-08-15T06:07:08+00:00')
    expect(resolved.shipError).toBe('ssh: connect timed out')
  })

  it('reads the journal archive months a copy left out with their reasons', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        journalArchiveOmissions: [
          { month: '2026-03', reason: 'missing' },
          { month: '2026-07', reason: 'damaged' },
        ],
      }),
    )

    // The month stays its YYYY-MM key: a calendar month, not a moment to convert.
    expect(resolved.journalArchiveOmissions).toEqual([
      { month: '2026-03', reason: 'missing' },
      { month: '2026-07', reason: 'damaged' },
    ])
  })

  it('reads an absent or unreadable omission list as none, and drops an entry it cannot read', () => {
    expect(
      resolveHilosBackupRow(backupTableRow('b1', {})).journalArchiveOmissions,
    ).toEqual([])
    expect(
      resolveHilosBackupRow(
        backupTableRow('b1', { journalArchiveOmissions: 'incomplete' }),
      ).journalArchiveOmissions,
    ).toEqual([])
    expect(
      resolveHilosBackupRow(
        backupTableRow('b1', {
          journalArchiveOmissions: [
            { month: '2026-03', reason: 'lost' },
            '2026-04',
            { reason: 'missing' },
            { month: '2026-05', reason: 'damaged' },
          ],
        }),
      ).journalArchiveOmissions,
    ).toEqual([{ month: '2026-05', reason: 'damaged' }])
  })

  it('reads the four free texts sent hidden as the one hidden value (HIL-1260)', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        failureReason: { _hidden: true },
        shipError: { _hidden: true },
        restoreFailureReason: { _hidden: true },
        restoreMigrationNotice: { _hidden: true },
      }),
    )

    expect(resolved.failureReason).toBe(HIDDEN_VALUE)
    expect(resolved.shipError).toBe(HIDDEN_VALUE)
    expect(resolved.restoreFailureReason).toBe(HIDDEN_VALUE)
    expect(resolved.restoreMigrationNotice).toBe(HIDDEN_VALUE)
  })

  it('reads an unknown or absent copy state as none', () => {
    // Same reasoning as the checksum state: a row that cannot say a copy is owed must
    // not show the operator one that is pending forever.
    expect(resolveHilosBackupRow(backupTableRow('b1', {})).shipState).toBe(
      'none',
    )
    expect(
      resolveHilosBackupRow(backupTableRow('b1', { shipState: 'sent' }))
        .shipState,
    ).toBe('none')
    expect(resolveHilosBackupRow(backupTableRow('b1', {})).shippedAt).toBeNull()
    expect(resolveHilosBackupRow(backupTableRow('b1', {})).shipError).toBeNull()
  })

  it('reads an unknown or absent checksum state as none', () => {
    // A row that cannot say it was checked must not render as if it were: a legacy
    // payload has no key at all, and a newer backend could send a state this build
    // does not know.
    expect(resolveHilosBackupRow(backupTableRow('b1', {})).checksumState).toBe(
      'none',
    )
    expect(
      resolveHilosBackupRow(backupTableRow('b1', { checksumState: 'weird' }))
        .checksumState,
    ).toBe('none')
    expect(
      resolveHilosBackupRow(backupTableRow('b1', {})).verifiedAt,
    ).toBeNull()
  })

  it('reads a failure reason from the slot', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        status: 'error',
        finished: null,
        failureReason: 'timed out after 30s',
      }),
    )

    expect(resolved.failureReason).toBe('timed out after 30s')
  })

  it('reads a missing reason as null', () => {
    expect(
      resolveHilosBackupRow(backupTableRow('b1', { status: 'success' }))
        .failureReason,
    ).toBeNull()
  })

  it('reads an empty-string reason as null, so "no detail" is unambiguous', () => {
    expect(
      resolveHilosBackupRow(backupTableRow('b1', { failureReason: '' }))
        .failureReason,
    ).toBeNull()
  })

  it('reads the five restore fields of the archive that was replayed', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        restorePhase: 'failed',
        restoreOutcome: 'error',
        restoreFinishedAt: '2026-08-15T10:34:00+00:00',
        restoreFailureReason: 'import failed',
        restoreDatabaseTouched: true,
      }),
    )

    expect(resolved.restorePhase).toBe('failed')
    expect(resolved.restoreOutcome).toBe('error')
    expect(resolved.restoreFinishedAt).toBe('2026-08-15T10:34:00+00:00')
    expect(resolved.restoreFailureReason).toBe('import failed')
    expect(resolved.restoreDatabaseTouched).toBe(true)
  })

  it('reads the migration verdict the backend judged this archive with', () => {
    const resolved = resolveHilosBackupRow(
      backupTableRow('b1', {
        restoreMigrationDecision: 'refuse',
        restoreMigrationBehind: null,
        restoreMigrationNotice:
          'connection 0: archive at migration 44, code expects 40 (4 ahead);' +
          ' there is no downgrade path',
      }),
    )

    expect(resolved.restoreMigrationDecision).toBe('refuse')
    expect(resolved.restoreMigrationBehind).toBeNull()
    expect(resolved.restoreMigrationNotice).toContain('no downgrade path')
  })

  it('reads an archive with nothing to say about its levels as saying nothing', () => {
    const resolved = resolveHilosBackupRow(backupTableRow('b1', {}))

    expect(resolved.restoreMigrationDecision).toBeNull()
    expect(resolved.restoreMigrationBehind).toBeNull()
    expect(resolved.restoreMigrationNotice).toBeNull()
  })

  it('reads an archive nobody restored as carrying no restore at all', () => {
    const resolved = resolveHilosBackupRow(backupTableRow('b1', {}))

    expect(resolved.restorePhase).toBeNull()
    expect(resolved.restoreOutcome).toBeNull()
    expect(resolved.restoreFinishedAt).toBeNull()
    expect(resolved.restoreFailureReason).toBeNull()
    // Not "unknown": a row that says nothing about a restore says nothing about its
    // damage either, and the flag only ever means "this run had begun writing".
    expect(resolved.restoreDatabaseTouched).toBe(false)
  })
})

// The progress cases below are the frontend half of
// `framework/tests/Unit/BackupProgressTest.php`: the same phases, the same
// hundred-second run, and the same expected numbers. That pairing is the only thing
// holding the two implementations of one formula together, so a case changed here
// belongs in the PHP suite as well.

/** A run long enough for one weight point to be one percent of it. */
const RUN_SECONDS = 100

/** The instant every progress case measures against. */
const NOW_MS = Date.parse('2026-08-15T12:00:00+00:00')

/** Milliseconds in a second, for turning a case's elapsed seconds into an instant. */
const SECOND_MS = 1000

function anchors(
  phase: string | null,
  phaseElapsedSeconds: number,
  overrides: Partial<HilosProgressAnchors> = {},
): HilosProgressAnchors {
  return {
    phase,
    phaseStartedAt: new Date(
      NOW_MS - phaseElapsedSeconds * SECOND_MS,
    ).toISOString(),
    startedAt: new Date(NOW_MS - phaseElapsedSeconds * SECOND_MS).toISOString(),
    estimatedSeconds: RUN_SECONDS,
    ...overrides,
  }
}

describe('backupProgressPercent', () => {
  it('starts each create phase at the weight behind it', () => {
    expect(backupProgressPercent(anchors('dumping', 0), NOW_MS)).toBe(0)
    expect(backupProgressPercent(anchors('archiving', 0), NOW_MS)).toBe(70)
    expect(backupProgressPercent(anchors('digesting', 0), NOW_MS)).toBe(95)
    expect(backupProgressPercent(anchors('publishing', 0), NOW_MS)).toBe(99)
  })

  it('starts each restore phase at the weight behind it', () => {
    expect(backupProgressPercent(anchors('verifying', 0), NOW_MS)).toBe(0)
    expect(backupProgressPercent(anchors('extracting', 0), NOW_MS)).toBe(5)
    expect(backupProgressPercent(anchors('importing', 0), NOW_MS)).toBe(20)
    expect(backupProgressPercent(anchors('migrating', 0), NOW_MS)).toBe(70)
    expect(backupProgressPercent(anchors('anonymizing', 0), NOW_MS)).toBe(78)
    expect(
      backupProgressPercent(anchors('restoring-journal-archive', 0), NOW_MS),
    ).toBe(88)
    expect(
      backupProgressPercent(anchors('installing-triggers', 0), NOW_MS),
    ).toBe(93)
    expect(backupProgressPercent(anchors('rehydrating', 0), NOW_MS)).toBe(95)
  })

  it('fills a phase from its own share of the run', () => {
    // Dumping owns 70 of the 100 seconds, so half of it is 35 percent of the whole run.
    expect(backupProgressPercent(anchors('dumping', 35), NOW_MS)).toBe(35)
    // Importing starts at 20 percent and adds 11 points over its first 11 seconds.
    expect(backupProgressPercent(anchors('importing', 11), NOW_MS)).toBe(31)
  })

  it('stops a phase that outlives its share at its own ceiling', () => {
    expect(backupProgressPercent(anchors('dumping', 5000), NOW_MS)).toBe(70)
    expect(backupProgressPercent(anchors('importing', 5000), NOW_MS)).toBe(70)
  })

  it('never fills the bar while the run is still going', () => {
    // Publishing ends the run arithmetically, but only a terminal phase shows a full bar.
    expect(backupProgressPercent(anchors('publishing', 5000), NOW_MS)).toBe(99)
    expect(backupProgressPercent(anchors('succeeded', 0), NOW_MS)).toBe(100)
    expect(backupProgressPercent(anchors('failed', 0), NOW_MS)).toBe(100)
  })

  it('reports no percentage at all when the run cannot be estimated', () => {
    expect(
      backupProgressPercent(
        anchors('dumping', 10, { estimatedSeconds: null }),
        NOW_MS,
      ),
    ).toBeNull()
    expect(
      backupProgressPercent(
        anchors('dumping', 10, { estimatedSeconds: 0 }),
        NOW_MS,
      ),
    ).toBeNull()
  })

  it('reports no percentage for a phase this frontend does not know', () => {
    // A value from a newer backend draws no bar rather than an arbitrary one.
    expect(backupProgressPercent(anchors('transmuting', 10), NOW_MS)).toBeNull()
    expect(backupProgressPercent(anchors(null, 0), NOW_MS)).toBeNull()
  })

  it('puts a phase with no instant at its own floor', () => {
    expect(
      backupProgressPercent(
        anchors('importing', 0, { phaseStartedAt: null }),
        NOW_MS,
      ),
    ).toBe(20)
  })
})

describe('formatBackupEta', () => {
  it('counts down what is left of the estimate', () => {
    expect(formatBackupEta(anchors('dumping', 40), NOW_MS)).toBe('~60s left')
  })

  it('says an overrun in words rather than as a number that reads as almost done', () => {
    expect(formatBackupEta(anchors('archiving', 140), NOW_MS)).toBe(
      'taking longer than usual',
    )
  })

  it('says nothing at all when the run cannot be estimated', () => {
    expect(
      formatBackupEta(
        anchors('dumping', 40, { estimatedSeconds: null }),
        NOW_MS,
      ),
    ).toBe('')
    expect(
      formatBackupEta(anchors('dumping', 40, { startedAt: null }), NOW_MS),
    ).toBe('')
  })
})

describe('formatBackupProgressLabel', () => {
  it('names the phase, how far along it is, and how much longer it has', () => {
    expect(formatBackupProgressLabel(anchors('importing', 11), NOW_MS)).toBe(
      'importing · 31% · ~89s left',
    )
  })

  it('drops the parts a run without an estimate cannot say', () => {
    expect(
      formatBackupProgressLabel(
        anchors('importing', 11, { estimatedSeconds: null }),
        NOW_MS,
      ),
    ).toBe('importing')
  })

  it('keeps the old wording for a run that has announced no phase', () => {
    expect(formatBackupProgressLabel(anchors(null, 0), NOW_MS)).toBe(
      'In progress',
    )
  })
})

describe('formatBackupRunCaption', () => {
  it.each([
    [62, 40, 'archiving · 62% · ~40s left'],
    [99, -8, 'archiving · 99% · taking longer than usual'],
    [null, 40, 'archiving'],
  ])('prefixes the run identity with share %s', (share, remaining, tail) => {
    const progress = runBar(share, {
      backupId: '2026-09-11_14-20-00',
      env: 'prod',
      scope: 'full',
      phase: 'archiving',
      remainingSeconds: remaining,
    })

    expect(formatBackupRunCaption(progress)).toBe(
      `Backup 2026-09-11_14-20-00 · prod · full — ${tail}`,
    )
    expect(formatBackupRunCaption(progress, false)).toBe(tail)
  })

  it('names the phase, the share and the time left of the run', () => {
    expect(
      formatBackupRunCaption(
        runBar(62, { phase: 'archiving', remainingSeconds: 40 }),
      ),
    ).toBe('archiving · 62% · ~40s left')
  })

  it('says a run that outlived its estimate has, in words', () => {
    // Not "0s left" and not "-8s left": both of those read as "about to finish", which
    // is the one thing that is certainly not true of a run past its estimate.
    expect(
      formatBackupRunCaption(
        runBar(99, { phase: 'publishing', remainingSeconds: -8 }),
      ),
    ).toBe('publishing · 99% · taking longer than usual')
  })

  it('leaves out the share the bar does not have, and the time with it', () => {
    expect(formatBackupRunCaption(runBar(null, { phase: 'dumping' }))).toBe(
      'dumping',
    )
  })

  it('keeps the old wording for a run that has announced no phase', () => {
    expect(formatBackupRunCaption(runBar(null, {}))).toBe('In progress')
  })
})

describe('formatBackupRunTitle', () => {
  it('keeps a technical archive name verbatim', () => {
    expect(
      formatBackupRunTitle(
        runBar(null, {
          backupId: 'archive-name',
          env: 'local',
          scope: 'schema-only',
        }),
      ),
    ).toBe('Backup archive-name · local · schema-only')
  })

  it.each([undefined, null, '', '  ', 123, false, [], {}])(
    'falls back to the legacy caption for an invalid archive id %j',
    (backupId) => {
      const progress = runBar(62, {
        backupId,
        env: 'prod',
        scope: 'full',
        phase: 'archiving',
        remainingSeconds: 40,
      })

      expect(formatBackupRunTitle(progress)).toBeNull()
      expect(formatBackupRunCaption(progress)).toBe(
        'archiving · 62% · ~40s left',
      )
      expect(formatBackupRunCaption(progress, false)).toBe(
        'archiving · 62% · ~40s left',
      )
    },
  )

  it('uses dashes for identity parts the bar has not announced', () => {
    const progress = runBar(null, { backupId: 'b1' })

    expect(formatBackupRunTitle(progress)).toBe('Backup b1 · — · —')
    expect(formatBackupRunCaption(progress)).toBe(
      'Backup b1 · — · — — In progress',
    )
    expect(formatBackupRunCaption(progress, false)).toBe('In progress')
  })

  it.each([undefined, null, '', '  ', 123, false, [], {}])(
    'uses a dash for a malformed environment or scope %j',
    (value) => {
      expect(
        formatBackupRunTitle(
          runBar(null, { backupId: 'b1', env: value, scope: 'full' }),
        ),
      ).toBe('Backup b1 · — · full')
      expect(
        formatBackupRunTitle(
          runBar(null, { backupId: 'b1', env: 'prod', scope: value }),
        ),
      ).toBe('Backup b1 · prod · —')
    },
  )
})

describe('isBackupSubsystemBusy', () => {
  it("is busy while the table carries the run's bar", () => {
    expect(isBackupSubsystemBusy(runBar(62, {}), null)).toBe(true)
  })

  it('is busy while a restore this tab is watching runs', () => {
    expect(isBackupSubsystemBusy(null, restoreStatus({ running: true }))).toBe(
      true,
    )
  })

  it('is idle with no bar and no restore', () => {
    expect(isBackupSubsystemBusy(null, null)).toBe(false)
    expect(isBackupSubsystemBusy(null, restoreStatus())).toBe(false)
  })
})

describe('isBackupRestorable', () => {
  it('is true for a completed backup whose archive still matches its digest', () => {
    expect(isBackupRestorable(row({ finished: true }))).toBe(true)
    expect(
      isBackupRestorable(row({ finished: true, checksumState: 'verified' })),
    ).toBe(true)
  })

  it('is false for an archive known to differ from its digest', () => {
    expect(
      isBackupRestorable(row({ finished: true, checksumState: 'mismatch' })),
    ).toBe(false)
  })

  it('is false for an archive the migration gate refuses', () => {
    expect(
      isBackupRestorable(
        row({ finished: true, restoreMigrationDecision: 'refuse' }),
      ),
    ).toBe(false)
  })

  it('is false for a recorded failure, which wrote no archive to replay', () => {
    expect(isBackupRestorable(row({ finished: null, status: 'error' }))).toBe(
      false,
    )
  })
})

describe('isBackupOutOfReach', () => {
  it('names the registered holder beside its ID without changing reachability', () => {
    const far = row({ holderNode: 'm1', holderNodeName: 'North' })
    expect(isBackupOutOfReach(far)).toBe(true)
    expect(formatBackupOutOfReach(far)).toBe(
      'Stored on node North (m1) - the backup agent runs elsewhere, so this archive cannot be reached from here',
    )
  })

  it('is false for an archive no node is named for', () => {
    expect(isBackupOutOfReach(row())).toBe(false)
    expect(formatBackupOutOfReach(row())).toBeNull()
  })

  it('names the node and the reason for an archive stored elsewhere', () => {
    const far = row({ holderNode: 'm1' })

    expect(isBackupOutOfReach(far)).toBe(true)
    expect(formatBackupOutOfReach(far)).toBe(
      'Stored on node m1 - the backup agent runs elsewhere, so this archive cannot be reached from here',
    )
  })

  it('takes every action away but keeps the restore button offered', () => {
    const far = row({ holderNode: 'm1' })

    expect(isBackupRestorable(far)).toBe(false)
    expect(isBackupDeletable(far)).toBe(false)
    expect(isBackupKeepable(far)).toBe(false)
    // A missing button leaves the operator wondering whether restore exists at all; a
    // dead one beside the node badge says why this archive cannot be replayed.
    expect(offersBackupRestore(far)).toBe(true)
  })
})

describe('isBackupMigrationRefused', () => {
  it('is true only for the verdict that refuses, never for an allowed one', () => {
    expect(
      isBackupMigrationRefused(row({ restoreMigrationDecision: 'refuse' })),
    ).toBe(true)
    expect(
      isBackupMigrationRefused(row({ restoreMigrationDecision: 'allow' })),
    ).toBe(false)
    // A row from a build that judged nothing must not read as refused: it would take
    // the button away from every archive on the list.
    expect(isBackupMigrationRefused(row())).toBe(false)
  })
})

describe('backupMigrationBehind', () => {
  it('answers the count only where there is one to show', () => {
    expect(backupMigrationBehind(row({ restoreMigrationBehind: 8 }))).toBe(8)
    expect(backupMigrationBehind(row())).toBeNull()
  })
})

describe('backupMigrationNotes', () => {
  it('splits the newline-joined notice into one line per connection', () => {
    const notes = backupMigrationNotes(
      row({
        restoreMigrationNotice:
          'connection 0: archive at migration 32, code expects 40;' +
          ' 8 migration(s) will be applied after the import\n' +
          'connection 1: archive records no migration level' +
          ' (sidecar predates the field); restoring without the compatibility check',
      }),
    )

    // The gate's own refusal carries a semicolon inside one sentence, which is why the
    // wire joins on a newline and this splits on one.
    if (isHiddenValue(notes)) {
      throw new Error('the notes are not hidden')
    }
    expect(notes).toHaveLength(2)
    expect(notes[0]).toContain('8 migration(s) will be applied')
    expect(notes[1]).toContain('sidecar predates the field')
  })

  it('keeps a hidden notice hidden — one mark, not a line per note (HIL-1260)', () => {
    expect(
      backupMigrationNotes(row({ restoreMigrationNotice: HIDDEN_VALUE })),
    ).toBe(HIDDEN_VALUE)
  })

  it('is empty for an archive with nothing to say, so the block is not rendered', () => {
    expect(backupMigrationNotes(row())).toEqual([])
    expect(backupMigrationNotes(row({ restoreMigrationNotice: '' }))).toEqual(
      [],
    )
  })
})

describe('hasRestoreOutcome', () => {
  it('is true only once a restore of this archive has ended', () => {
    expect(hasRestoreOutcome(row({ restoreOutcome: 'success' }))).toBe(true)
    expect(hasRestoreOutcome(row({ restorePhase: 'importing' }))).toBe(false)
    expect(hasRestoreOutcome(row())).toBe(false)
  })
})

describe('formatRestoreCliCommand', () => {
  it('substitutes the archive and its scope, so nothing is retyped', () => {
    expect(
      formatRestoreCliCommand(
        row({ id: '2026-08-15_10-30-00', scope: 'full' }),
      ),
    ).toBe('php cli.php backup:restore 2026-08-15_10-30-00 --scope=full --yes')
  })

  it('keeps the configured entry path out of the instruction', () => {
    // Where the script lives inside the container says nothing about how an operator
    // reaches the machine, so the command names the canonical entry and not the env value.
    expect(formatRestoreCliCommand(row())).toContain('php cli.php')
  })

  it('leaves a placeholder rather than guessing a scope the record never named', () => {
    expect(formatRestoreCliCommand(row({ scope: null }))).toContain(
      '--scope=<scope>',
    )
  })
})

describe('formatRestoreOutcomeLine', () => {
  it('says the system is still closed, and names no button', () => {
    // The same line is shown on the maintenance placeholder, where the reopen block does
    // not exist - so it reports the state and leaves the control to the surface that has one.
    const line = formatRestoreOutcomeLine(restoreStatus({ outcome: 'success' }))

    expect(line).toBe(
      'Restored. The system stays closed to everyone but this browser until it is reopened.',
    )
    expect(line).not.toContain('Reopen')
  })

  it('is empty while the run is still going', () => {
    expect(formatRestoreOutcomeLine(restoreStatus({ outcome: null }))).toBe('')
  })
})

describe('createHilosBackupsReopenGate', () => {
  it('withholds it when the backend says another browser owns the window', () => {
    const scopes = new ScopeManager()
    scopes.openPage('hilos_backup').data.set('backupReopen', { offered: false })

    expect(createHilosBackupsReopenGate(gateContext(scopes)).get()).toBe(false)
  })

  it('withholds it when the section has not arrived at all', () => {
    // The moment before the subscription lands, and every backend older than the leaf.
    const scopes = new ScopeManager()
    scopes.openPage('hilos_backup')

    expect(createHilosBackupsReopenGate(gateContext(scopes)).get()).toBe(false)
  })

  it('withholds it when the section is not the shape it promised', () => {
    const scopes = new ScopeManager()
    scopes.openPage('hilos_backup').data.set('backupReopen', { offered: 'yes' })

    expect(createHilosBackupsReopenGate(gateContext(scopes)).get()).toBe(false)
  })

  it('re-resolves to the new page scope when navigation swaps it', () => {
    const scopes = new ScopeManager()
    scopes.openPage('hilos_backup').data.set('backupReopen', { offered: true })
    const gate = createHilosBackupsReopenGate(gateContext(scopes))
    expect(gate.get()).toBe(true)

    scopes.openPage('hilos_users')
    expect(gate.get()).toBe(false)
  })
})

type SendBackupWireAction = (context: HilosBackupsContext) => ActionHandle

/** Opens a connection with the real lifecycle and records what reaches the socket. */
function backupWireClient() {
  const socket = new BackupSocket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const context = {
    connection,
    scopes: new ScopeManager(),
    actions: new ActionLifecycle(connection),
  }
  connection.connect()
  socket.emit('open')

  return {
    socket,
    submit(send: SendBackupWireAction) {
      const before = socket.sent.length
      const handle = send(context)
      const settled = handle.done.then(
        (result) => ({ result }),
        (error: unknown) => ({ error }),
      )
      expect(socket.sent).toHaveLength(before + 1)
      const sent = socket.sent[before]
      if (sent === undefined) throw new Error('No action reached the socket')

      return { handle, sent, settled }
    },
    close: () => connection.close(),
  }
}

/** Compares a captured browser request with its sample. */
function proveBackupWireRequest(
  contractCase: WireContractCase,
  send: SendBackupWireAction,
) {
  const client = backupWireClient()
  try {
    contractCase.expectSent(client.submit(send).sent)
  } finally {
    client.close()
  }
}

/** Delivers a server frame and closes the socket so a lost correlation settles immediately. */
function receiveBackupWireReply(
  contractCase: WireContractCase,
  send: SendBackupWireAction,
  outcome: 'success' | 'fail',
  client = backupWireClient(),
) {
  try {
    const { handle, sent, settled } = client.submit(send)
    const { action } = JSON.parse(sent) as { action: string }
    const data = contractCase.frame.data as WireJsonObject
    expect(data.action).toBe(action)
    expect(data.requestId).toBe(handle.requestId)
    expect(contractCase.frame.requestId).toBe(handle.requestId)
    expect(contractCase.frame.outcome).toBe(outcome)

    client.socket.emit('message', { data: contractCase.text })

    return { action, settled }
  } finally {
    client.close()
  }
}

/** Checks what the real action handle reports when the server refuses a request. */
async function proveBackupWireRefusal(
  contractCase: WireContractCase,
  send: SendBackupWireAction,
  reason: string,
  client?: ReturnType<typeof backupWireClient>,
) {
  const { action, settled } = receiveBackupWireReply(
    contractCase,
    send,
    'fail',
    client,
  )
  const outcome = await settled
  expect(outcome).toMatchObject({ error: expect.any(ActionError) })
  expect(outcome).toMatchObject({
    error: {
      action,
      outcome: 'fail',
      message: reason,
      errorType: undefined,
      errorDetail: undefined,
      errorCode: undefined,
    },
  })
}

/** Runs the delete operation declared on the actual backup table. */
function sendBackupBulkDelete(
  target: HilosTableSelectionTarget,
): SendBackupWireAction {
  return (context) => {
    const table = createHilosBackupsTable(context, {
      openCreate: () => undefined,
    })
    const button = table.controller.frame.declaration?.bulkActions?.find(
      (action) => action.key === 'delete',
    )
    if (button === undefined) throw new Error('No backup bulk delete button')

    return button.run(target)
  }
}

describe('Backup action wire contracts', () => {
  it.each([
    {
      name: 'create',
      sample: () => readWireContract('action/backup_create.json'),
      send: (actions: HilosBackupsActions) => actions.sendBackupCreate('full'),
      reason: 'Backups are not configured: BACKUP_DIR',
    },
    {
      name: 'delete',
      sample: () => readWireContract('action/backup_delete.json'),
      send: (actions: HilosBackupsActions) =>
        actions.sendBackupDelete('backup-one'),
      reason: 'Cannot delete a backup that is in progress',
    },
    {
      name: 'set keep',
      sample: () => readWireContract('action/backup_set_keep.json'),
      send: (actions: HilosBackupsActions) =>
        actions.sendBackupSetKeep('backup-one', true),
      reason: 'Only a successful backup can be pinned',
    },
    {
      name: 'restore',
      sample: () => readWireContract('action/backup_restore.json'),
      send: (actions: HilosBackupsActions) =>
        actions.sendBackupRestore('backup-one'),
      reason:
        'Restoring from the UI is disabled on this environment; use the CLI',
    },
  ])(
    'sends and settles $name on the wire',
    async ({ sample, send, reason }) => {
      const submit: SendBackupWireAction = (context) =>
        send(createHilosBackupsActions(context))

      await sample().prove({
        request: (contractCase) => proveBackupWireRequest(contractCase, submit),
        reply: async (contractCase) => {
          const { settled } = receiveBackupWireReply(
            contractCase,
            submit,
            'success',
          )
          expect(await settled).toEqual({
            result: { message: undefined, reply: undefined },
          })
        },
        refused: (contractCase) =>
          proveBackupWireRefusal(contractCase, submit, reason),
      })
    },
  )

  it('sends both bulk delete targets and settles their acceptance on the wire', async () => {
    const rows = sendBackupBulkDelete({
      kind: 'rows',
      rowKeys: ['backup-one', 'backup-schema'],
    })
    const filter = sendBackupBulkDelete({
      kind: 'filter',
      filter: { scope: 'full', [BACKUP_FILTER_TIME_ZONE]: 'UTC' },
    })

    await readWireContract('action/backup_bulk_delete.json').prove({
      'request-rows': (contractCase) =>
        proveBackupWireRequest(contractCase, rows),
      'request-filter': (contractCase) =>
        proveBackupWireRequest(contractCase, filter),
      'reply-rows': async (contractCase) => {
        const { settled } = receiveBackupWireReply(
          contractCase,
          rows,
          'success',
        )
        expect(await settled).toEqual({
          result: {
            message: undefined,
            reply: { progressKey: 'hilosBackups:1', total: 2 },
          },
        })
      },
      'reply-filter': async (contractCase) => {
        const { settled } = receiveBackupWireReply(
          contractCase,
          filter,
          'success',
        )
        expect(await settled).toEqual({
          result: {
            message: undefined,
            reply: { progressKey: 'hilosBackups:1', total: 1 },
          },
        })
      },
      refused: async (contractCase) => {
        const client = backupWireClient()
        try {
          client.submit(rows)
          await proveBackupWireRefusal(
            contractCase,
            rows,
            'A bulk action is already running here',
            client,
          )
        } finally {
          client.close()
        }
      },
    })
  })
})

describe('Backup page response wire contract', () => {
  it('opens the Backup scope and its first history window', async () => {
    await readWireContract('page/hilos_backup.json').prove({
      admin: (contractCase) => {
        const socket = new BackupSocket()
        const { connection, actions } = createHilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
        })
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const context = { connection, actions, scopes }
        const table = createHilosBackupsTable(context, {
          openCreate: () => undefined,
        })
        const { controller } = table
        const restore = createHilosBackupsRestoreGate(context)
        const reopen = createHilosBackupsReopenGate(context)

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(HilosPages.BACKUP)
          table.start()

          expect(pages.pageIdentity.get()).toBeUndefined()
          expect(controller.loaded.get()).toBe(false)
          expect(reopen.get()).toBe(false)
          socket.emit('message', { data: contractCase.text })

          expect(pages.pageIdentity.get()).toEqual({
            label: 'Backups',
            lead: 'Database and file backup jobs and their history.',
            breadcrumb: [
              { page: HilosPages.DASHBOARD, label: 'Hilos' },
              { page: HilosPages.BACKUP, label: 'Backups' },
            ],
            children: [],
          })
          expect(restore.get()).toEqual({ uiEnabled: true, targetEnv: 'test' })
          expect(reopen.get()).toBe(true)
          expect(controller.loaded.get()).toBe(true)
          expect(controller.rows.get().map((view) => view.row)).toMatchObject([
            {
              id: '2026-08-24_11-00-00',
              createdAt: '2026-08-24T11:00:00.000000Z',
              env: 'test',
              scope: 'full',
              sizeBytes: 512,
              status: 'success',
              finished: true,
              restoreMigrationDecision: 'allow',
            },
          ])
          expect(controller.frame.footer.get()).toMatchObject({
            totalCount: 1,
            totalExact: true,
          })
          expect(
            Object.values(connection.tableWindowDescriptors()),
          ).toMatchObject([
            { limit: 10, filter: { [BACKUP_FILTER_TIME_ZONE]: 'UTC' } },
          ])
          expect(controller.rowsBefore.get()).toBe(0)
        } finally {
          table.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})

describe('createHilosBackupsTable', () => {
  it('sends the backup row key to the history table focus address', () => {
    const context = tableContext()
    const { controller } = createHilosBackupsTable(context, { openCreate() {} })
    const rowKey = '2026-09-10_03-00-00'
    controller.ingestWindow(
      [{ rowKey, slots: { backup: { finished: true } } }],
      1,
      true,
      null,
      null,
      10,
    )

    expect(controller.focusRow(rowKey)?.id).toBe(rowKey)
    expect(
      context.connection.sendTableRowFocus,
    ).toHaveBeenCalledExactlyOnceWith(HilosPages.BACKUP, 'hilosBackups', rowKey)
    controller.releaseFocus()
    expect(context.connection.sendTableRowFocus).toHaveBeenLastCalledWith(
      HilosPages.BACKUP,
      'hilosBackups',
      '',
    )
  })

  // The one seam between the view and the core this leaf adds: the create button is
  // declared on the frame, and its press is the opener the view lent. Drawing the
  // button is the bar's and the empty state's, covered in every view already.
  it('declares the create button as the main action of its frame', () => {
    const table = createHilosBackupsTable(tableContext(), {
      openCreate: () => undefined,
    })

    expect(table.controller.frame.declaration?.mainAction?.label).toBe(
      'Create backup',
    )
  })

  it('lets the Status column read the journal archive months beside the outcome', () => {
    const table = createHilosBackupsTable(tableContext(), {
      openCreate: () => undefined,
    })

    expect(
      table.controller.frame.columns
        .get()
        .find((column) => column.key === 'status')?.reads,
    ).toEqual(['finished', 'journalArchiveOmissions'])
  })

  it('presses the main action into the opener the view lent, once', () => {
    let opened = 0
    const table = createHilosBackupsTable(tableContext(), {
      openCreate: () => {
        opened += 1
      },
    })

    table.controller.frame.declaration?.mainAction?.press()

    expect(opened).toBe(1)
  })

  it('marks a failed backup as refused and a completed backup as not refused', () => {
    const table = createHilosBackupsTable(tableContext(), {
      openCreate: () => undefined,
    })
    table.controller.ingestWindow(
      [
        {
          rowKey: 'failed-run',
          slots: { backup: { finished: null } },
        },
        {
          rowKey: 'successful-run',
          slots: { backup: { finished: true } },
        },
        {
          rowKey: 'explicit-boolean-run',
          slots: { backup: { finished: false } },
        },
      ],
      3,
      true,
      null,
      null,
      10,
    )

    const rows = table.controller.rows.get()
    expect(rows[0]?.refused).toBe(true)
    expect(rows[1]?.refused).toBe(false)
    expect(rows[2]?.refused).toBe(false)
  })

  it('uses the current zone at start and waits for the preset window on cold entry', () => {
    const live = liveBackupTable()
    const { table } = live
    try {
      expect(BACKUP_FILTER_TIME_ZONE).toBe('timeZone')
      expect(table.controller.filter.get()).toEqual({ timeZone: 'UTC' })
      zones.choose('Asia/Tokyo')
      table.start()
      table.start()
      expect(table.controller.filter.get()).toEqual({ timeZone: 'Asia/Tokyo' })
      expect(live.viewports()).toHaveLength(0)
      live.subscription()

      expect(live.viewports()).toHaveLength(1)
      expect(live.viewports().at(-1)?.filter).toEqual({
        timeZone: 'Asia/Tokyo',
      })
      expect(table.controller.loaded.get()).toBe(false)
      expect(table.controller.rows.get()).toEqual([])
      expect(table.controller.frame.body.get()).toBe('loading')
      expect(table.controller.descriptor()).toMatchObject({
        filter: { timeZone: 'Asia/Tokyo' },
        sort: [{ field: 'createdAt', direction: 'desc' }],
        limit: 10,
        anchor: null,
        anchorDirection: 'after',
        pageIndex: null,
      })

      live.answer([], 0)
      expect(table.controller.descriptor()?.filter).toEqual({
        timeZone: 'Asia/Tokyo',
      })
      expect(table.controller.frame.activeFilterCount.get()).toBe(0)
      expect(table.controller.frame.filters.get()).toHaveLength(2)
      expect(table.controller.frame.body.get()).toBe('empty')
    } finally {
      live.dispose()
    }
  })

  it('follows a live zone through cold refusal without losing the full initialized map', () => {
    const live = liveBackupTable()
    const { controller } = live.table
    try {
      live.table.start()
      controller.initializeFilter({ timeZone: 'UTC', scope: 'full' })
      controller.ingestRefusal('internal_error')
      zones.choose('Asia/Tokyo')
      expect(controller.filter.get()).toEqual({
        timeZone: 'Asia/Tokyo',
        scope: 'full',
      })
      expect(live.viewports()).toEqual([])
      live.subscription()
      expect(live.viewports().at(-1)?.filter).toEqual({
        timeZone: 'Asia/Tokyo',
        scope: 'full',
      })
      live.answer()
      controller.resetFilters()
      expect(controller.filter.get()).toEqual({ timeZone: 'Asia/Tokyo' })
    } finally {
      live.dispose()
    }
  })

  it('preserves the period, scope and search across two zone changes, then resets to the latest zone', () => {
    const live = liveBackupTable()
    const { controller } = live.table
    try {
      live.table.start()
      live.subscription()
      live.answer()
      controller.setFilters({
        from: '2026-08-01',
        to: '2026-08-31',
        scope: 'full',
      })
      controller.setSearch('archive')
      live.answer()
      controller.setPage(2)
      live.answer()
      expect(controller.frame.footer.get().page).toBe(2)
      controller.selectWindow(true)
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'b1',
        row: { rowKey: 'b1', slots: { backup: { finished: true } } },
      })
      expect(controller.pendingCount.get()).toBe(1)
      expect(controller.selection.target.get()).toEqual({
        kind: 'rows',
        rowKeys: ['b1'],
      })

      zones.choose('America/New_York')
      const first = {
        timeZone: 'America/New_York',
        from: '2026-08-01',
        to: '2026-08-31',
        scope: 'full',
        search: 'archive',
      }
      expect(controller.filter.get()).toEqual(first)
      expect(controller.search.get()).toBe('archive')
      expect(controller.selection.target.get()).toBeNull()
      expect(controller.pendingCount.get()).toBe(0)
      expect(controller.frame.footer.get().page).toBe(0)
      expect(live.viewports().at(-1)).toMatchObject({
        filter: first,
        anchor: null,
        anchorDirection: 'after',
      })
      expect(live.viewports().at(-1)).not.toHaveProperty('pageIndex')
      expect(controller.descriptor()?.pageIndex).toBeNull()
      live.answer()
      controller.selectAllByFilter()
      expect(controller.selection.target.get()).toEqual({
        kind: 'filter',
        filter: first,
      })
      const bulk = controller.frame.declaration?.bulkActions?.[0]
      const target = controller.selection.target.get()
      if (bulk === undefined || target === null)
        throw new Error('No bulk target')
      bulk.run(target)
      expect(live.sent).toEqual([
        {
          action: 'backup_bulk_delete',
          payload: { tableKey: 'hilosBackups', filter: first },
        },
      ])
      bulk.run({ kind: 'rows', rowKeys: ['b1'] })
      expect(live.sent[1]).toEqual({
        action: 'backup_bulk_delete',
        payload: { tableKey: 'hilosBackups', rowKeys: ['b1'] },
      })

      zones.choose('Europe/Warsaw')
      expect(controller.filter.get()).toEqual({
        ...first,
        timeZone: 'Europe/Warsaw',
      })
      expect(controller.selection.target.get()).toBeNull()
      controller.resetFilters()
      expect(controller.filter.get()).toEqual({ timeZone: 'Europe/Warsaw' })
      expect(controller.search.get()).toBe('')
      expect(controller.descriptor()?.filter).toEqual({
        timeZone: 'Europe/Warsaw',
      })
      expect(live.viewports().at(-1)?.filter).toEqual({
        timeZone: 'Europe/Warsaw',
      })
      live.answer([], 0)
      expect(controller.frame.activeFilterCount.get()).toBe(0)
      expect(controller.frame.body.get()).toBe('empty')
    } finally {
      live.dispose()
    }
  })

  it('reports an unsent offline condition on reconnect and waits for its rows', () => {
    vi.useFakeTimers()
    const live = liveBackupTable()
    const { controller } = live.table
    try {
      live.table.start()
      live.subscription()
      live.answer(['old-zone'])
      controller.setFilters({ from: '2026-08-01', to: '2026-08-31' })
      live.answer(['old-period'])
      live.socket().emit('close')
      const before = live.socket().sent.length
      zones.choose('Asia/Tokyo')
      expect(live.socket().sent).toHaveLength(before)
      expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
        'old-period',
      ])
      vi.advanceTimersByTime(400)
      expect(controller.frame.body.get()).toBe('loading')

      vi.advanceTimersByTime(600)
      live.socket().emit('open')
      live.pages.releaseOnSession()
      expect(live.requests()).toHaveLength(1)
      expect(live.requests()[0]).toMatchObject({
        type: 'page_subscribe',
        tableWindows: {
          hilosBackups: {
            filter: {
              timeZone: 'Asia/Tokyo',
              from: '2026-08-01',
              to: '2026-08-31',
            },
          },
        },
      })
      expect(
        live.requests()[0]?.tableWindows?.['hilosBackups']?.filter,
      ).toEqual(controller.descriptor()?.filter)
      live.subscription(['new-zone'], 40, {
        timeZone: 'Asia/Tokyo',
        from: '2026-08-01',
        to: '2026-08-31',
      })
      expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
        'new-zone',
      ])
      expect(controller.frame.body.get()).toBe('rows')
    } finally {
      live.dispose()
    }
  })

  it('owns one subscription per start and releases it across dispose and restart', () => {
    const live = liveBackupTable()
    const on = vi.spyOn(live.connection, 'on')
    const { table } = live
    try {
      table.start()
      const count = on.mock.calls.length
      table.start()
      expect(on).toHaveBeenCalledTimes(count)
      live.subscription()
      live.answer()
      const before = live.viewports().length
      zones.choose('Asia/Tokyo')
      expect(live.viewports()).toHaveLength(before + 1)
      table.dispose()
      table.dispose()
      expect(live.connection.tableWindowDescriptors()).toEqual({})
      zones.choose('Europe/Warsaw')
      expect(live.viewports()).toHaveLength(before + 1)
      expect(table.controller.filter.get()).toEqual({ timeZone: 'Asia/Tokyo' })

      table.start()
      table.start()
      expect(table.controller.filter.get()).toEqual({
        timeZone: 'Europe/Warsaw',
      })
      expect(live.viewports()).toHaveLength(before + 3)
      zones.choose('America/New_York')
      expect(live.viewports()).toHaveLength(before + 4)
      table.dispose()
      zones.choose('UTC')
      expect(live.viewports()).toHaveLength(before + 4)
    } finally {
      live.dispose()
    }
  })
})

describe('formatBackupChecksum', () => {
  it('dashes a backup that carries no digest at all', () => {
    // Every backup written before checksums existed reads this way; it is "nothing to
    // check", and must not look like a failed check.
    expect(formatBackupChecksum(row({ checksumState: 'none' }))).toBe('—')
  })

  it('reports a recorded digest nobody has checked yet', () => {
    expect(formatBackupChecksum(row({ checksumState: 'present' }))).toBe(
      'present',
    )
  })

  it('shows the day a verified archive was checked, not the full instant', () => {
    expect(
      formatBackupChecksum(
        row({
          checksumState: 'verified',
          verifiedAt: '2026-08-02T06:07:08.000000Z',
        }),
      ),
    ).toBe('✓ 02.08.2026')
  })

  it('still marks a verified archive whose instant went missing', () => {
    expect(
      formatBackupChecksum(
        row({ checksumState: 'verified', verifiedAt: null }),
      ),
    ).toBe('✓')
  })

  it('shouts about an archive that did not match', () => {
    expect(formatBackupChecksum(row({ checksumState: 'mismatch' }))).toBe(
      'MISMATCH',
    )
  })

  it.each([
    ['America/New_York', '2026-08-02T00:30:00.000000Z', '✓ 01.08.2026'],
    ['Asia/Tokyo', '2026-08-02T23:30:00.000000Z', '✓ 03.08.2026'],
  ])('shows the local day in %s at %s', (zone, verifiedAt, expected) => {
    zones.choose(zone)
    applyServerTime(Date.now() + 86400000)
    expect(
      formatBackupChecksum(row({ checksumState: 'verified', verifiedAt })),
    ).toBe(expected)
  })

  it.each(['not an instant', '2026-02-30T00:00:00Z', '2026-08-02 06:07:08'])(
    'keeps a bare tick for an unrepresentable check instant %s',
    (verifiedAt) => {
      expect(
        formatBackupChecksum(row({ checksumState: 'verified', verifiedAt })),
      ).toBe('✓')
    },
  )
})

describe('isBackupChecksumMismatch', () => {
  it('is true only for a mismatching archive', () => {
    expect(isBackupChecksumMismatch(row({ checksumState: 'mismatch' }))).toBe(
      true,
    )
    expect(isBackupChecksumMismatch(row({ checksumState: 'verified' }))).toBe(
      false,
    )
    expect(isBackupChecksumMismatch(row({ checksumState: 'none' }))).toBe(false)
  })
})

describe('formatBackupShipping', () => {
  it('shows a dash when the installation ships nowhere', () => {
    expect(formatBackupShipping(row({ shipState: 'none' }))).toBe('—')
  })

  it('shows a waiting marker while a copy is owed', () => {
    expect(formatBackupShipping(row({ shipState: 'pending' }))).toBe('pending')
  })

  it('shows the date a copy landed', () => {
    expect(
      formatBackupShipping(
        row({ shipState: 'shipped', shippedAt: '2026-08-16T06:07:08.000000Z' }),
      ),
    ).toBe('✓ 16.08.2026')
  })

  it('shows a bare tick for a copy that landed without an instant', () => {
    expect(
      formatBackupShipping(row({ shipState: 'shipped', shippedAt: null })),
    ).toBe('✓')
  })

  it('shouts when the last attempt did not make it', () => {
    expect(formatBackupShipping(row({ shipState: 'failed' }))).toBe('FAILED')
  })

  it.each([
    ['America/New_York', '2026-08-16T00:30:00.000000Z', '✓ 15.08.2026'],
    ['Asia/Tokyo', '2026-08-16T23:30:00.000000Z', '✓ 17.08.2026'],
  ])('shows the local day in %s at %s', (zone, shippedAt, expected) => {
    zones.choose(zone)
    expect(formatBackupShipping(row({ shipState: 'shipped', shippedAt }))).toBe(
      expected,
    )
  })

  it.each(['not an instant', '2026-02-30T00:00:00Z', '2026-08-16 06:07:08'])(
    'keeps a bare tick for an unrepresentable copy instant %s',
    (shippedAt) => {
      expect(
        formatBackupShipping(row({ shipState: 'shipped', shippedAt })),
      ).toBe('✓')
    },
  )
})

describe('isBackupShipFailed', () => {
  it('is true only for a copy that did not make it', () => {
    expect(isBackupShipFailed(row({ shipState: 'failed' }))).toBe(true)
    expect(isBackupShipFailed(row({ shipState: 'shipped' }))).toBe(false)
    expect(isBackupShipFailed(row({ shipState: 'pending' }))).toBe(false)
    expect(isBackupShipFailed(row({ shipState: 'none' }))).toBe(false)
  })
})

describe('isBackupJournalArchiveIncomplete', () => {
  const omitted = [{ month: '2026-03', reason: 'missing' }] as const

  it('is true only for a completed copy that left a journal month out', () => {
    expect(
      isBackupJournalArchiveIncomplete(
        row({ journalArchiveOmissions: omitted }),
      ),
    ).toBe(true)
    expect(isBackupJournalArchiveIncomplete(row())).toBe(false)
    expect(
      isBackupJournalArchiveIncomplete(
        row({
          finished: null,
          status: 'error',
          journalArchiveOmissions: omitted,
        }),
      ),
    ).toBe(false)
  })
})

describe('the words of an incomplete journal archive', () => {
  const missing = { month: '2026-03', reason: 'missing' } as const
  const damaged = { month: '2026-07', reason: 'damaged' } as const
  const shortOfOne = row({ journalArchiveOmissions: [missing] })
  const shortOfTwo = row({ journalArchiveOmissions: [missing, damaged] })

  it('counts the omitted months on the badge', () => {
    expect(formatBackupJournalArchiveBadge(shortOfOne)).toBe('−1 journal month')
    expect(formatBackupJournalArchiveBadge(shortOfTwo)).toBe(
      '−2 journal months',
    )
  })

  it('names the badge by its caption and what pressing it shows', () => {
    expect(formatBackupJournalArchiveBadgeName(shortOfOne)).toBe(
      '−1 journal month: show which are missing',
    )
    expect(formatBackupJournalArchiveBadgeName(shortOfTwo)).toBe(
      '−2 journal months: show which are missing',
    )
  })

  it('says what a restore leaves the system without, for one month and for several', () => {
    expect(formatBackupJournalArchiveNotice(shortOfOne)).toBe(
      'This copy is intact and can be restored. But 1 month of the journal archive is not in it: after a restore from this copy, the system will not have it either.',
    )
    expect(formatBackupJournalArchiveNotice(shortOfTwo)).toBe(
      'This copy is intact and can be restored. But 2 months of the journal archive are not in it: after a restore from this copy, the system will not have them either.',
    )
  })

  it('names the month in words, and a key it cannot read as it came', () => {
    expect(formatBackupJournalArchiveMonth(missing)).toBe('March 2026')
    expect(
      formatBackupJournalArchiveMonth({ month: '2026-3', reason: 'missing' }),
    ).toBe('2026-3')
  })

  it('names why the file of the month was not taken', () => {
    expect(formatBackupJournalArchiveReason(missing)).toBe('file missing')
    expect(formatBackupJournalArchiveReason(damaged)).toBe('file damaged')
  })
})

describe('hasBackupFailureDetail', () => {
  it('is true only for a failed backup that carries a reason', () => {
    expect(
      hasBackupFailureDetail(
        row({ finished: null, status: 'error', failureReason: 'boom' }),
      ),
    ).toBe(true)
  })

  it('is false for a failure with no stored reason (a legacy record)', () => {
    expect(
      hasBackupFailureDetail(
        row({ finished: null, status: 'error', failureReason: null }),
      ),
    ).toBe(false)
  })

  it('is false for a successful backup', () => {
    expect(hasBackupFailureDetail(row({ finished: true }))).toBe(false)
  })

  it('is true for a failure whose reason is hidden: the window says "Hidden" (HIL-1260)', () => {
    expect(
      hasBackupFailureDetail(
        row({ finished: null, status: 'error', failureReason: HIDDEN_VALUE }),
      ),
    ).toBe(true)
  })
})

describe('backup verification and circle pointers', () => {
  it('offers the verification exit through Maintenance', () => {
    expect(HILOS_BACKUP_MAINTENANCE_PATH).toBe('/hilos/maintenance')
    expect(HILOS_BACKUP_VERIFICATION_COPY).toEqual({
      title: 'Verification window open',
      body:
        'The verification window is open and the system remains closed to visitors. ' +
        'Check the system, then open it in Maintenance. Every connected page reloads when you do.',
      button: 'Open the system',
    })
  })

  it('points adopted views directly to the circle tab before Restore', () => {
    expect(HILOS_BACKUP_CIRCLE_TAB_POINTER_PATH).toBe(
      '/hilos/maintenance/circle',
    )
    expect(HILOS_BACKUP_CIRCLE_TAB_POINTER_COPY).toEqual({
      title: 'Who can check the system after a restore',
      body:
        'The verifier circle is kept at /hilos/maintenance/circle. Set it up before you press Restore: ' +
        'only members with a tab open at that moment are let into the verification window.',
      open: 'Open Maintenance',
    })
  })
})
