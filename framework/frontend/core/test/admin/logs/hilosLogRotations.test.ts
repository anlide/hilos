import { describe, expect, it } from 'vitest'

import {
  createHilosLogRotationsActions,
  createHilosLogRotationsTable,
  logRotationsPath,
  readLogRotationsAddress,
  formatRetentionRule,
  formatRotationFileCounts,
  formatRotationRule,
  formatRotationState,
  formatRotationWeight,
  hasRotationNodes,
  resolveHilosLogRotationRow,
  rotationsEmptyState,
  rotationsSearchPlaceholder,
  rotationTakeoutAddress,
  rotationTakeoutCommand,
  rotationTakeoutNotice,
  rotationUndoNotice,
  HILOS_ROTATION_NOTICE_COPY,
  HILOS_ROTATION_STATE_DUE,
  HILOS_ROTATION_STATE_CARRYING,
  HILOS_ROTATION_STATE_KEPT,
  HILOS_ROTATION_STATE_TAKEN,
  LOGS_SIGNAL_SCHEMAS,
  LOGS_TAKEOUT_CONFIRM_ACTION,
  LOGS_TAKEOUT_UNDO_ACTION,
  ROTATIONS_HEADER_SIGNAL,
  ROTATION_BATCH_AT_FIELD,
  ROTATION_BYTES_FIELD,
  ROTATION_DAEMON_FILE_COUNT_FIELD,
  ROTATION_FILTER_NODE,
  ROTATION_FILTER_STATE,
  ROTATION_NODE_FIELD,
  ROTATION_RETENTION_STATE_FIELD,
  type HilosLogRotationRow,
  type HilosLogRotationsAddress,
  type HilosLogRotationsContext,
  type HilosLogRotationsHeader,
} from '../../../src/admin/logs/hilosLogRotations.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import {
  type HilosConnection,
  type TableViewportDescriptor,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { type PageRouteMatch } from '../../../src/routing/PageRouter.js'
import { type ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal } from '../../../src/state/signal.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { HILOS_TABLE_ACTIONS_KEY } from '../../../src/table/hilosTableColumn.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'
import { openLogsPage } from './openLogsPage.js'

function row(
  overrides: Partial<HilosLogRotationRow> = {},
): HilosLogRotationRow {
  return {
    rowKey: 'node-1:1800000000',
    batchAt: 1800000000000,
    node: 'node-1',
    nodeName: null,
    path: 'archive/2027-01-15-08-00-00Z/',
    absolutePath: '/var/log/hilos/archive/2027-01-15-08-00-00Z/',
    daemonFileCount: 2,
    agentFileCount: 12,
    workerFileCount: 8,
    workerMonopolisticFileCount: 2,
    bytes: 1024,
    retentionState: 'kept',
    pruneNotBefore: null,
    ...overrides,
  }
}

function header(
  overrides: Partial<HilosLogRotationsHeader> = {},
): HilosLogRotationsHeader {
  return {
    available: true,
    nodes: [],
    rotationCron: null,
    rotationMaxAgeSeconds: 0,
    rotationMaxLiveSizeBytes: 0,
    retentionKeepBatches: 0,
    retentionMaxAgeSeconds: 0,
    preset: null,
    presetEdited: false,
    ...overrides,
  }
}

function rotationTableRow(
  rowKey: string,
  slot: Record<string, unknown> | undefined,
): TableRow {
  return { rowKey, slots: slot === undefined ? {} : { batch: slot } }
}

describe('resolveHilosLogRotationRow', () => {
  it('reads the batch slot into the view-model', () => {
    const resolved = resolveHilosLogRotationRow(
      rotationTableRow('node-2:1800000000', {
        batchAt: 1800000000000,
        node: 'node-2',
        nodeName: 'North',
        path: 'archive/2027-01-15-08-00-00Z/',
        absolutePath: '/var/log/hilos/archive/2027-01-15-08-00-00Z/',
        daemonFileCount: 3,
        agentFileCount: 11,
        workerFileCount: 8,
        workerMonopolisticFileCount: 2,
        bytes: 4096,
        retentionState: HILOS_ROTATION_STATE_DUE,
        pruneNotBefore: 1800086400000,
      }),
    )

    expect(resolved).toEqual({
      rowKey: 'node-2:1800000000',
      batchAt: 1800000000000,
      node: 'node-2',
      nodeName: 'North',
      path: 'archive/2027-01-15-08-00-00Z/',
      absolutePath: '/var/log/hilos/archive/2027-01-15-08-00-00Z/',
      daemonFileCount: 3,
      agentFileCount: 11,
      workerFileCount: 8,
      workerMonopolisticFileCount: 2,
      bytes: 4096,
      retentionState: HILOS_ROTATION_STATE_DUE,
      pruneNotBefore: 1800086400000,
    })
  })

  it('keeps the effective standalone node id', () => {
    const resolved = resolveHilosLogRotationRow(
      rotationTableRow('standalone:1800000000', {
        node: 'standalone',
        nodeName: null,
        batchAt: 1800000000000,
        bytes: 10,
      }),
    )

    expect(resolved.node).toBe('standalone')
  })

  it('keeps an unreported log root null, so no address is invented for it', () => {
    const resolved = resolveHilosLogRotationRow(
      rotationTableRow('node-1:1800000000', {
        batchAt: 1800000000000,
        bytes: 10,
      }),
    )

    expect(resolved.absolutePath).toBeNull()
  })

  it('keeps an absent prune deadline null, which the modal says in words', () => {
    const resolved = resolveHilosLogRotationRow(
      rotationTableRow('node-1:1800000000', {
        batchAt: 1800000000000,
        bytes: 10,
      }),
    )

    expect(resolved.pruneNotBefore).toBeNull()
  })

  it('takes the identity from the row key, never from inside the slot', () => {
    const resolved = resolveHilosLogRotationRow(
      rotationTableRow('node-1:1800000000', undefined),
    )

    expect(resolved.rowKey).toBe('node-1:1800000000')
    expect(resolved.batchAt).toBe(0)
  })
})

describe('the header schema', () => {
  it.each(['North', null])(
    'keeps the node ID beside its name %s',
    (nodeName) => {
      const frame = header({ nodes: [{ nodeId: 'node-1', nodeName }] })
      expect(LOGS_SIGNAL_SCHEMAS[ROTATIONS_HEADER_SIGNAL].parse(frame)).toEqual(
        frame,
      )
    },
  )

  it.each([
    ['node-1'],
    [{ nodeId: 'node-1' }],
    [{ nodeId: 'node-1', nodeName: 1 }],
    [{ nodeId: 'node-1', nodeName: null, extra: true }],
  ])('rejects an old or malformed node list %j', (nodes) => {
    expect(
      LOGS_SIGNAL_SCHEMAS[ROTATIONS_HEADER_SIGNAL].safeParse({
        ...header(),
        nodes,
      }).success,
    ).toBe(false)
  })

  it('rejects an unknown header key', () => {
    expect(
      LOGS_SIGNAL_SCHEMAS[ROTATIONS_HEADER_SIGNAL].safeParse({
        ...header(),
        extra: true,
      }).success,
    ).toBe(false)
  })

  it('is registered under the page signal the backend sends it as', () => {
    expect(Object.keys(LOGS_SIGNAL_SCHEMAS)).toEqual([ROTATIONS_HEADER_SIGNAL])
  })

  it('accepts the third availability state, which is a null and not a false', () => {
    const parsed = LOGS_SIGNAL_SCHEMAS[ROTATIONS_HEADER_SIGNAL].safeParse({
      ...header(),
      available: null,
    })

    expect(parsed.success).toBe(true)
    expect(parsed.success && parsed.data.available).toBeNull()
  })

  it('refuses a payload whose node list is not an array', () => {
    const parsed = LOGS_SIGNAL_SCHEMAS[ROTATIONS_HEADER_SIGNAL].safeParse({
      ...header(),
      nodes: 'node-1',
    })

    expect(parsed.success).toBe(false)
  })

  it('refuses a payload missing a rule the screen has to print', () => {
    const withoutKeepBatches: Record<string, unknown> = { ...header() }
    delete withoutKeepBatches.retentionKeepBatches
    const parsed =
      LOGS_SIGNAL_SCHEMAS[ROTATIONS_HEADER_SIGNAL].safeParse(withoutKeepBatches)

    expect(parsed.success).toBe(false)
  })
})

describe('hasRotationNodes', () => {
  it('is false for a single-node installation, which names no node at all', () => {
    expect(hasRotationNodes(header({ nodes: [] }))).toBe(false)
  })

  it('is false before the header arrives, so no column flashes on entry', () => {
    expect(hasRotationNodes(null)).toBe(false)
  })

  it('is true once the picture names nodes', () => {
    expect(
      hasRotationNodes(
        header({
          nodes: [
            { nodeId: 'node-1', nodeName: 'North' },
            { nodeId: 'node-2', nodeName: null },
          ],
        }),
      ),
    ).toBe(true)
  })
})

describe('rotationsSearchPlaceholder', () => {
  it('offers only the batch date in a single-node installation, which has no node to match', () => {
    expect(rotationsSearchPlaceholder(header({ nodes: [] }))).toBe(
      'Search by batch date…',
    )
  })

  it('offers only the batch date before the header arrives, so no offer is withdrawn', () => {
    expect(rotationsSearchPlaceholder(null)).toBe('Search by batch date…')
  })

  it('offers the node once the picture names nodes', () => {
    expect(
      rotationsSearchPlaceholder(
        header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }),
      ),
    ).toBe('Search by batch date or node…')
  })
})

describe('rotationsEmptyState', () => {
  it('waits rather than reporting a fault before any picture arrives', () => {
    expect(rotationsEmptyState(null, 0, false)).toBe('unknown')
    expect(rotationsEmptyState(header({ available: null }), 0, false)).toBe(
      'unknown',
    )
  })

  it('reports the fault when the picture arrived and nothing could be read', () => {
    expect(rotationsEmptyState(header({ available: false }), 0, false)).toBe(
      'unreadable',
    )
  })

  it('tells an installation that never rotated from a filter that matched nothing', () => {
    expect(rotationsEmptyState(header(), 0, false)).toBe('never')
    expect(rotationsEmptyState(header(), 0, true)).toBe('nomatch')
  })

  it('says nothing at all when there are rows', () => {
    expect(rotationsEmptyState(header(), 3, true)).toBe('rows')
  })

  it('lets an unreadable picture outrank an empty window, which it explains', () => {
    expect(rotationsEmptyState(header({ available: false }), 0, true)).toBe(
      'unreadable',
    )
  })
})

describe('formatRotationWeight', () => {
  it('reports a zero-byte batch as a measurement and not as missing data', () => {
    expect(formatRotationWeight(row({ bytes: 0 }))).toBe('0 B')
  })

  it('climbs to the largest unit that leaves a readable number', () => {
    expect(formatRotationWeight(row({ bytes: 1024 }))).toBe('1.0 KB')
    expect(formatRotationWeight(row({ bytes: 1536 * 1024 * 1024 }))).toBe(
      '1.5 GB',
    )
  })
})

describe('formatRotationFileCounts', () => {
  it('shows all four classes, daemon first, so they add up to every file of the batch', () => {
    expect(formatRotationFileCounts(row())).toBe('2 / 12 / 8 / 2')
  })

  it('prints a zero rather than skipping it, because the reading is positional', () => {
    expect(formatRotationFileCounts(row({ daemonFileCount: 0 }))).toBe(
      '0 / 12 / 8 / 2',
    )
  })
})

describe('formatRotationState', () => {
  it('labels the verdicts this build knows', () => {
    expect(formatRotationState(row())).toBe('Kept')
    expect(
      formatRotationState(row({ retentionState: HILOS_ROTATION_STATE_DUE })),
    ).toBe('Awaiting carry-off')
    expect(
      formatRotationState(row({ retentionState: HILOS_ROTATION_STATE_TAKEN })),
    ).toBe('Taken — removed at the next cleanup')
    expect(
      formatRotationState(
        row({ retentionState: HILOS_ROTATION_STATE_CARRYING }),
      ),
    ).toBe('Moving to the archive')
  })

  /**
   * The taken badge names the consequence and not only the fact: confirming a
   * takeout is the one permission that lets the batch be deleted, and an operator
   * who reads "Taken" alone is not told what they have just allowed.
   */
  it('says of a taken batch what happens to it next', () => {
    expect(
      formatRotationState(row({ retentionState: HILOS_ROTATION_STATE_TAKEN })),
    ).toContain('cleanup')
  })

  it('prints a verdict it does not know rather than calling it protected', () => {
    expect(formatRotationState(row({ retentionState: 'evicted' }))).toBe(
      'evicted',
    )
  })
})

describe('formatRotationRule', () => {
  it('hides the rotation half when any of its axes is hidden', () => {
    expect(formatRotationRule(header({ rotationCron: HIDDEN_VALUE }))).toBe(
      HIDDEN_VALUE,
    )
    expect(
      formatRotationRule(header({ rotationMaxAgeSeconds: HIDDEN_VALUE })),
    ).toBe(HIDDEN_VALUE)
  })
  it('lists every axis that is on, and joins them as alternatives', () => {
    expect(
      formatRotationRule(
        header({
          rotationCron: '0 4 * * *',
          rotationMaxAgeSeconds: 3600,
          rotationMaxLiveSizeBytes: 512 * 1024 * 1024,
        }),
      ),
    ).toBe('Rotates at 04:00, 1 hour after the last rotation, or at 512 MiB')
  })

  it('joins two axes with "or" alone, as the logging-mode card does', () => {
    expect(
      formatRotationRule(
        header({
          rotationCron: '0 3 * * *',
          rotationMaxLiveSizeBytes: 512 * 1024 * 1024,
        }),
      ),
    ).toBe('Rotates at 03:00 or at 512 MiB')
  })

  it('reads a schedule the screen does not parse as the expression it is', () => {
    expect(formatRotationRule(header({ rotationCron: '15 4 * * 0' }))).toBe(
      'Rotates on the schedule 15 4 * * 0',
    )
  })

  it('leaves a disabled axis out instead of printing it as a zero', () => {
    expect(formatRotationRule(header({ rotationMaxLiveSizeBytes: 1024 }))).toBe(
      'Rotates at 1 KiB',
    )
  })

  it('says outright that nothing but a restart rotates, rather than printing a blank', () => {
    expect(formatRotationRule(header())).toBe(
      'Rotates only when the node restarts',
    )
  })

  it('names the applied mode ahead of the axes when nothing has been edited', () => {
    expect(
      formatRotationRule(
        header({
          preset: 'normal',
          presetEdited: false,
          rotationCron: '0 3 * * *',
          rotationMaxLiveSizeBytes: 512 * 1024 * 1024,
        }),
      ),
    ).toBe('Mode “Normal”: rotates at 03:00 or at 512 MiB')

    expect(
      formatRotationRule(
        header({
          preset: 'frugal',
          presetEdited: false,
          rotationCron: '0 3 * * *',
          rotationMaxLiveSizeBytes: 256 * 1024 * 1024,
        }),
      ),
    ).toBe('Mode “Frugal”: rotates at 03:00 or at 256 MiB')
  })

  it('says the set was edited when a value has drifted from the applied mode', () => {
    expect(
      formatRotationRule(
        header({
          preset: 'normal',
          presetEdited: true,
          rotationCron: '0 3 * * *',
          rotationMaxAgeSeconds: 86400,
          rotationMaxLiveSizeBytes: 512 * 1024 * 1024,
        }),
      ),
    ).toBe(
      'Mode “Normal” with your edits: rotates at 03:00, 1 day after the last rotation, or at 512 MiB',
    )

    expect(
      formatRotationRule(
        header({
          preset: 'normal',
          presetEdited: true,
        }),
      ),
    ).toBe('Mode “Normal” with your edits: rotates only when the node restarts')
  })

  it('leaves the line as the axes alone when no mode is applied', () => {
    expect(
      formatRotationRule(
        header({
          preset: null,
          presetEdited: false,
          rotationCron: '0 3 * * *',
          rotationMaxLiveSizeBytes: 512 * 1024 * 1024,
        }),
      ),
    ).toBe('Rotates at 03:00 or at 512 MiB')
  })

  it('leaves the line as the axes alone when the mode is hidden', () => {
    expect(
      formatRotationRule(
        header({
          preset: HIDDEN_VALUE,
          presetEdited: false,
          rotationCron: '0 3 * * *',
          rotationMaxLiveSizeBytes: 512 * 1024 * 1024,
        }),
      ),
    ).toBe('Rotates at 03:00 or at 512 MiB')
  })
})

describe('formatRetentionRule', () => {
  it('hides the retention half when any of its axes is hidden', () => {
    expect(
      formatRetentionRule(header({ retentionKeepBatches: HIDDEN_VALUE })),
    ).toBe(HIDDEN_VALUE)
  })
  it('joins the two criteria with "and", because both hold at once', () => {
    expect(
      formatRetentionRule(
        header({ retentionKeepBatches: 7, retentionMaxAgeSeconds: 2592000 }),
      ),
    ).toBe(
      'Recommends carrying off a batch outside the newest 7 and older than 30 days',
    )
  })

  it('says outright that nothing is ever recommended when both criteria are off', () => {
    expect(formatRetentionRule(header())).toBe(
      'Nothing is ever recommended for carrying off',
    )
  })
})

describe('rotationTakeoutAddress', () => {
  it('leads with the node, because the batch is on that machine and only there', () => {
    expect(rotationTakeoutAddress(row({ nodeName: 'North' }), true)).toBe(
      'node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/',
    )
  })

  it('is the path alone on a standalone installation', () => {
    expect(rotationTakeoutAddress(row({ node: 'standalone' }), false)).toBe(
      '/var/log/hilos/archive/2027-01-15-08-00-00Z/',
    )
  })

  it('has nothing to say when the node reported no log root', () => {
    expect(rotationTakeoutAddress(row({ absolutePath: null }), true)).toBeNull()
  })
})

describe('rotationTakeoutCommand', () => {
  it('copies the batch into a folder named after it, under the node it came from', () => {
    expect(rotationTakeoutCommand(row({ nodeName: 'North' }), true)).toBe(
      'rsync -a node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/ ./cold-logs/node-1/2027-01-15-08-00-00Z/',
    )
  })

  it('drops the node level of the destination on standalone', () => {
    expect(rotationTakeoutCommand(row({ node: 'standalone' }), false)).toBe(
      'rsync -a /var/log/hilos/archive/2027-01-15-08-00-00Z/ ./cold-logs/2027-01-15-08-00-00Z/',
    )
  })

  it('offers no command when there is no address to copy from', () => {
    expect(rotationTakeoutCommand(row({ absolutePath: null }), true)).toBeNull()
  })
})

describe('rotation takeout wire contracts', () => {
  it.each([
    {
      file: 'action/logs_takeout_confirm.json',
      send: 'sendTakeoutConfirm',
      action: LOGS_TAKEOUT_CONFIRM_ACTION,
      success: 'confirmed',
      result: {
        message: 'The batch is recorded as carried off.',
        reply: { takenAt: 1800000060000 },
      },
      refusal: 'This batch is no longer on the node',
    },
    {
      file: 'action/logs_takeout_undo.json',
      send: 'sendTakeoutUndo',
      action: LOGS_TAKEOUT_UNDO_ACTION,
      success: 'withdrawn',
      result: {
        message:
          'Acknowledgement withdrawn — the batch is waiting to be carried off again.',
        reply: undefined,
      },
      refusal: 'The batch is no longer on this node.',
    },
  ] as const)('settles $action from the batch owner', async (proof) => {
    function dispatch() {
      const page = openLogsPage(HilosPages.LOGS_ROTATIONS)
      const actions = createHilosLogRotationsActions(page)
      const handle = actions[proof.send](row())
      return {
        sent: () => String(page.socket.send.mock.lastCall?.[0]),
        deliver(sample: WireContractCase) {
          expect(sample.frame.requestId).toBe(handle.requestId)
          expect(sample.frame.data).toHaveProperty(
            'requestId',
            handle.requestId,
          )
          page.deliver(sample.text)
          return handle.done
        },
        close() {
          // A failed wire assertion can leave this request pending at disconnect.
          void handle.done.catch(() => {})
          page.close()
        },
      }
    }

    const accepted = dispatch()
    const refused = dispatch()
    try {
      await readWireContract(proof.file).prove({
        request: (sample) => {
          sample.expectSent(accepted.sent())
          sample.expectSent(refused.sent())
        },
        [proof.success]: async (sample) => {
          await expect(accepted.deliver(sample)).resolves.toStrictEqual(
            proof.result,
          )
        },
        refused: async (sample) => {
          await expect(refused.deliver(sample)).rejects.toMatchObject({
            action: proof.action,
            outcome: 'fail',
            message: proof.refusal,
          })
        },
      })
    } finally {
      accepted.close()
      refused.close()
    }
  })
})

describe('createHilosLogRotationsActions', () => {
  /** A context whose action lifecycle records what was dispatched over it. */
  function dispatchContext(
    sent: Array<{ action: string; payload: unknown }>,
  ): HilosLogRotationsContext {
    const actions = {
      dispatch(action: string, payload: unknown) {
        sent.push({ action, payload })

        return { done: Promise.resolve(), loading: null }
      },
    } as unknown as ActionLifecycle

    return { actions } as unknown as HilosLogRotationsContext
  }

  it('names the batch by the pair that identifies it — the node and the stamp', () => {
    const sent: Array<{ action: string; payload: unknown }> = []

    createHilosLogRotationsActions(dispatchContext(sent)).sendTakeoutConfirm(
      row({ node: 'node-2', nodeName: null, batchAt: 1800000000000 }),
    )

    expect(sent).toEqual([
      {
        action: LOGS_TAKEOUT_CONFIRM_ACTION,
        payload: { nodeId: 'node-2', batchTimestamp: 1800000000000 },
      },
    ])
  })

  it('sends the effective ID for the standalone node', () => {
    const sent: Array<{ action: string; payload: unknown }> = []

    createHilosLogRotationsActions(dispatchContext(sent)).sendTakeoutConfirm(
      row({ node: 'standalone' }),
    )

    expect(sent[0]?.payload).toEqual({
      nodeId: 'standalone',
      batchTimestamp: 1800000000000,
    })
  })

  it('withdraws under its own action name, naming the same batch', () => {
    const sent: Array<{ action: string; payload: unknown }> = []

    createHilosLogRotationsActions(dispatchContext(sent)).sendTakeoutUndo(
      row({ node: 'node-2', nodeName: null, batchAt: 1800000000000 }),
    )

    expect(sent).toEqual([
      {
        action: LOGS_TAKEOUT_UNDO_ACTION,
        payload: { nodeId: 'node-2', batchTimestamp: 1800000000000 },
      },
    ])
  })

  it('withdraws from the standalone node using its effective ID', () => {
    const sent: Array<{ action: string; payload: unknown }> = []

    createHilosLogRotationsActions(dispatchContext(sent)).sendTakeoutUndo(
      row({ node: 'standalone' }),
    )

    expect(sent[0]?.payload).toEqual({
      nodeId: 'standalone',
      batchTimestamp: 1800000000000,
    })
  })
})

describe('readLogRotationsAddress', () => {
  it('reads the awaiting tail as the awaiting filter', () => {
    expect(readLogRotationsAddress({ state: 'due' })).toBe(
      HILOS_ROTATION_STATE_DUE,
    )
  })

  it('reads a bare address as no filter', () => {
    expect(readLogRotationsAddress({})).toBe('')
  })

  it('reads any other tail as no tail, since the switch has nothing else to land on', () => {
    expect(readLogRotationsAddress({ state: 'kept' })).toBe('')
    expect(readLogRotationsAddress({ state: 'foo' })).toBe('')
  })
})

describe('logRotationsPath', () => {
  it('resolves no filter to the bare address and the awaiting filter to its tail', () => {
    expect(logRotationsPath('')).toBe('/hilos/logs/rotations')
    expect(logRotationsPath(HILOS_ROTATION_STATE_DUE)).toBe(
      '/hilos/logs/rotations/due',
    )
  })
})

describe('createHilosLogRotationsTable and the address', () => {
  /** One `table_rendered` the stub connection was asked to send. */
  interface RenderedFrame {
    page: string
    tableKey: string
    rendered: readonly string[]
  }

  /** One `table_facets` the stub connection was asked to send. */
  interface FacetFrame {
    page: string
    tableKey: string
    facets: Readonly<Record<string, readonly unknown[]>>
  }

  /** A context whose connection records the descriptors and delivers nothing. */
  function stubContext(
    sent: TableViewportDescriptor[],
    focusFrames: Array<{ page: string; tableKey: string; rowKey: string }> = [],
    renderedFrames: RenderedFrame[] = [],
    facetFrames: FacetFrame[] = [],
  ): HilosLogRotationsContext {
    return {
      connection: {
        on: () => () => {},
        registerTableWindow(): void {},
        unregisterTableWindow(): void {},
        tableWindowDescriptors: () => ({}),
        sendTableViewport(
          _page: string,
          _tableKey: string,
          descriptor: TableViewportDescriptor,
        ): boolean {
          sent.push(descriptor)

          return true
        },
        sendTableRowFocus(
          page: string,
          tableKey: string,
          rowKey: string,
        ): boolean {
          focusFrames.push({ page, tableKey, rowKey })

          return true
        },
        sendTableRendered(
          page: string,
          tableKey: string,
          rendered: readonly string[],
        ): boolean {
          renderedFrames.push({ page, tableKey, rendered })

          return true
        },
        sendTableFacets(
          page: string,
          tableKey: string,
          facets: Readonly<Record<string, readonly unknown[]>>,
        ): boolean {
          facetFrames.push({ page, tableKey, facets })

          return true
        },
      } as unknown as HilosConnection,
      scopes: { page: () => undefined } as unknown as ScopeManager,
    } as unknown as HilosLogRotationsContext
  }

  /** A header signal that has not arrived, which is how the screen opens. */
  function quietHeader() {
    return createSignal<HilosLogRotationsHeader | null>(null)
  }

  /** A navigator entered at `params`, recording the addresses it is rewritten to. */
  function fakeAddress(
    params: Record<string, string>,
    rewrites: string[],
  ): HilosLogRotationsAddress {
    const currentRoute = createSignal<PageRouteMatch>({
      page: HilosPages.LOGS_ROTATIONS,
      params,
      admin: true,
    })

    return {
      currentRoute,
      replacePath(pathname: string) {
        rewrites.push(pathname)
        currentRoute.set({
          page: HilosPages.LOGS_ROTATIONS,
          params: pathname.endsWith('/due') ? { state: 'due' } : {},
          admin: true,
        })
      },
    }
  }

  /** What the page subscription serves first: every batch, unfiltered. */
  function servePageWindow(
    table: ReturnType<typeof createHilosLogRotationsTable>,
  ): void {
    table.controller.ingestSubscriptionWindow(
      [
        rotationTableRow('node-1:1800000000', { retentionState: 'kept' }),
        rotationTableRow('node-1:1800000060', { retentionState: 'due' }),
      ],
      2,
      true,
      null,
      null,
      25,
      [{ field: 'batchAt', direction: 'desc' }],
      {},
      [],
    )
  }

  it('opens the awaiting tail on the awaiting filter and never shows the unfiltered window', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({ state: 'due' }, rewrites),
    )
    table.start()

    servePageWindow(table)

    expect(table.state.get()).toBe(HILOS_ROTATION_STATE_DUE)
    expect(table.controller.rows.get()).toEqual([])
    expect(sent[0]?.filter).toEqual({ state: HILOS_ROTATION_STATE_DUE })
    // Entering by the address the table already agrees with writes nothing back.
    expect(rewrites).toEqual([])
  })

  it('rewrites the address as the switch moves the filter', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({ state: 'due' }, rewrites),
    )
    table.start()
    servePageWindow(table)

    table.controller.setFilter('state', '')

    expect(table.state.get()).toBe('')
    expect(rewrites).toEqual(['/hilos/logs/rotations'])

    table.controller.setFilter('state', HILOS_ROTATION_STATE_DUE)

    expect(table.state.get()).toBe(HILOS_ROTATION_STATE_DUE)
    expect(rewrites).toEqual([
      '/hilos/logs/rotations',
      '/hilos/logs/rotations/due',
    ])
  })

  it('drops the awaiting filter the address opened on with the reset, and the tail with it', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({ state: 'due' }, rewrites),
    )
    table.start()
    servePageWindow(table)

    // The generic "Reset filters" clears the bar, not back to what the address opened on.
    table.controller.resetFilters()

    expect(table.controller.filter.get()).toEqual({})
    expect(table.state.get()).toBe('')
    expect(table.controller.frame.activeFilterCount.get()).toBe(0)
    expect(sent.at(-1)?.filter).toEqual({})
    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    table.dispose()
  })

  it('keeps the awaiting filter off when the reset follows the switch turning it off', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({ state: 'due' }, rewrites),
    )
    table.start()
    servePageWindow(table)

    table.controller.setFilter('state', '')
    table.controller.resetFilters()

    expect(table.controller.filter.get()).toEqual({})
    expect(table.state.get()).toBe('')
    expect(sent.at(-1)?.filter).toEqual({})
    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    table.dispose()
  })

  it('drops the awaiting filter the switch turned on from the bare address with the reset', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({}, rewrites),
    )
    table.start()
    servePageWindow(table)

    table.controller.setFilter('state', HILOS_ROTATION_STATE_DUE)
    table.controller.resetFilters()

    expect(table.controller.filter.get()).toEqual({})
    expect(table.state.get()).toBe('')
    expect(table.controller.frame.activeFilterCount.get()).toBe(0)
    expect(sent.at(-1)?.filter).toEqual({})
    expect(rewrites).toEqual([
      '/hilos/logs/rotations/due',
      '/hilos/logs/rotations',
    ])
    table.dispose()
  })

  it('clears the search, the node and the awaiting filter in one window with the reset', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      createSignal<HilosLogRotationsHeader | null>(
        header({
          nodes: [
            { nodeId: 'node-1', nodeName: 'North' },
            { nodeId: 'node-2', nodeName: null },
          ],
        }),
      ),
      fakeAddress({ state: 'due' }, rewrites),
    )
    table.start()
    servePageWindow(table)
    table.controller.setSearch('2027-01')
    table.controller.setFilter(ROTATION_FILTER_NODE, 'node-2')

    expect(table.controller.filter.get()).toEqual({
      search: '2027-01',
      [ROTATION_FILTER_NODE]: 'node-2',
      [ROTATION_FILTER_STATE]: HILOS_ROTATION_STATE_DUE,
    })
    expect(table.controller.frame.activeFilterCount.get()).toBe(2)
    const before = sent.length

    table.controller.resetFilters()

    expect(sent.slice(before).map((descriptor) => descriptor.filter)).toEqual([
      {},
    ])
    expect(table.controller.frame.activeFilterCount.get()).toBe(0)
    expect(table.state.get()).toBe('')
    expect(rewrites).toEqual(['/hilos/logs/rotations'])

    table.controller.ingestWindow(
      [rotationTableRow('node-1:1800000000', { retentionState: 'kept' })],
      1,
      true,
      null,
      null,
      25,
    )

    expect(table.controller.descriptor()?.filter).toEqual({})
    table.dispose()
  })

  it('asks the next window after the reset without the awaiting filter', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({ state: 'due' }, rewrites),
    )
    table.start()
    servePageWindow(table)
    table.controller.resetFilters()
    table.controller.ingestWindow(
      [
        rotationTableRow('node-1:1800000060', { retentionState: 'due' }),
        rotationTableRow('node-1:1800000000', { retentionState: 'kept' }),
      ],
      4,
      true,
      { batchAt: 1800000060000 },
      { batchAt: 1800000000000 },
      2,
    )

    expect(table.controller.frame.footer.get().hasNextPage).toBe(true)
    table.controller.nextPage()

    expect(sent.at(-1)?.filter).toEqual({})
    expect(table.state.get()).toBe('')
    expect(table.controller.frame.activeFilterCount.get()).toBe(0)
    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    table.dispose()
  })

  it('opens a bare or unknown address on All and leaves it as it is', () => {
    const sent: TableViewportDescriptor[] = []
    const rewrites: string[] = []
    const table = createHilosLogRotationsTable(
      stubContext(sent),
      quietHeader(),
      fakeAddress({ state: 'kept' }, rewrites),
    )
    table.start()

    servePageWindow(table)

    expect(table.state.get()).toBe('')
    expect(table.controller.rows.get()).toHaveLength(2)
    expect(rewrites).toEqual([])
  })

  it('without a navigator has neither a preset nor a rewrite', () => {
    const sent: TableViewportDescriptor[] = []
    const table = createHilosLogRotationsTable(stubContext(sent), quietHeader())
    table.start()

    servePageWindow(table)
    table.controller.setFilter('state', HILOS_ROTATION_STATE_DUE)

    expect(table.state.get()).toBe(HILOS_ROTATION_STATE_DUE)
    expect(sent.at(-1)?.filter).toEqual({ state: HILOS_ROTATION_STATE_DUE })
    table.dispose()
  })

  it('holds a dialog batch beyond the window and releases it on close', () => {
    const focusFrames: Array<{
      page: string
      tableKey: string
      rowKey: string
    }> = []
    const table = createHilosLogRotationsTable(
      stubContext([], focusFrames),
      quietHeader(),
    )
    table.start()
    servePageWindow(table)

    expect(table.controller.focusRow('node-1:1800000060')?.rowKey).toBe(
      'node-1:1800000060',
    )
    table.controller.releaseFocus()

    expect(focusFrames).toEqual([
      {
        page: HilosPages.LOGS_ROTATIONS,
        tableKey: 'hilosLogRotations',
        rowKey: 'node-1:1800000060',
      },
      {
        page: HilosPages.LOGS_ROTATIONS,
        tableKey: 'hilosLogRotations',
        rowKey: '',
      },
    ])
    table.dispose()
  })
})

describe('the rotation table frame', () => {
  /** One `table_rendered` the stub connection was asked to send. */
  interface RenderedFrame {
    page: string
    tableKey: string
    rendered: readonly string[]
  }

  /** One `table_facets` the stub connection was asked to send. */
  interface FacetFrame {
    page: string
    tableKey: string
    facets: Readonly<Record<string, readonly unknown[]>>
  }

  /**
   * The fields a single-node declaration draws. Node is among them because the
   * actions cell reads it, even though the column itself is absent.
   */
  const singleNodeRendered = [
    ROTATION_BATCH_AT_FIELD,
    'path',
    ROTATION_DAEMON_FILE_COUNT_FIELD,
    'agentFileCount',
    'workerFileCount',
    'workerMonopolisticFileCount',
    ROTATION_BYTES_FIELD,
    ROTATION_RETENTION_STATE_FIELD,
    ROTATION_NODE_FIELD,
    'nodeName',
    'absolutePath',
    'pruneNotBefore',
  ]

  /** The same fields once the Node column stands in the row, which only reorders them. */
  const clusterRendered = [
    ROTATION_BATCH_AT_FIELD,
    'path',
    ROTATION_NODE_FIELD,
    'nodeName',
    ROTATION_DAEMON_FILE_COUNT_FIELD,
    'agentFileCount',
    'workerFileCount',
    'workerMonopolisticFileCount',
    ROTATION_BYTES_FIELD,
    ROTATION_RETENTION_STATE_FIELD,
    'absolutePath',
    'pruneNotBefore',
  ]

  /** A context whose connection records viewport, rendered, and facet frames. */
  function recordingContext(
    sent: TableViewportDescriptor[],
    renderedFrames: RenderedFrame[],
    facetFrames: FacetFrame[],
  ): HilosLogRotationsContext {
    return {
      connection: {
        on: () => () => {},
        registerTableWindow(): void {},
        unregisterTableWindow(): void {},
        tableWindowDescriptors: () => ({}),
        sendTableViewport(
          _page: string,
          _tableKey: string,
          descriptor: TableViewportDescriptor,
        ): boolean {
          sent.push(descriptor)

          return true
        },
        sendTableRendered(
          page: string,
          tableKey: string,
          rendered: readonly string[],
        ): boolean {
          renderedFrames.push({ page, tableKey, rendered })

          return true
        },
        sendTableFacets(
          page: string,
          tableKey: string,
          facets: Readonly<Record<string, readonly unknown[]>>,
        ): boolean {
          facetFrames.push({ page, tableKey, facets })

          return true
        },
        sendTableRowFocus(): boolean {
          return true
        },
      } as unknown as HilosConnection,
      scopes: { page: () => undefined } as unknown as ScopeManager,
    } as unknown as HilosLogRotationsContext
  }

  it('declares the title, the page empty state, and the single-node columns', () => {
    const table = createHilosLogRotationsTable(
      recordingContext([], [], []),
      createSignal(header({ nodes: [] })),
    )
    const frame = table.controller.frame

    expect(frame.declaration?.title).toBe('Rotation batches')
    expect(frame.declaration?.filteredEmpty).toBe('page')
    expect(frame.searchPlaceholder.get()).toBe('Search by batch date…')
    expect(frame.columns.get().map((column) => column.key)).toEqual([
      ROTATION_BATCH_AT_FIELD,
      ROTATION_DAEMON_FILE_COUNT_FIELD,
      ROTATION_BYTES_FIELD,
      ROTATION_RETENTION_STATE_FIELD,
      HILOS_TABLE_ACTIONS_KEY,
    ])
    expect(frame.columns.get()[0]?.card).toBe('title')
    expect(
      frame.columns
        .get()
        .find((column) => column.key === ROTATION_RETENTION_STATE_FIELD)?.card,
    ).toBe('badge')

    const filters = frame.filters.get()
    expect(filters).toHaveLength(1)
    expect(filters[0]?.filter).toEqual({
      key: ROTATION_FILTER_STATE,
      kind: 'toggle',
      label: 'Awaiting carry-off',
      on: HILOS_ROTATION_STATE_DUE,
    })
  })

  it('turns the awaiting toggle off by deleting the state key', () => {
    const sent: TableViewportDescriptor[] = []
    const table = createHilosLogRotationsTable(
      recordingContext(sent, [], []),
      createSignal(header()),
    )
    table.start()
    table.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      undefined,
      {},
      [],
    )
    table.controller.setFilter(ROTATION_FILTER_STATE, HILOS_ROTATION_STATE_DUE)
    table.controller.setFilter(ROTATION_FILTER_STATE, '')

    expect(sent.at(-1)?.filter).toEqual({})
    expect(table.state.get()).toBe('')
  })

  it('grows the node column, the node filter, and the search hint from a late header', () => {
    const headerSignal = createSignal<HilosLogRotationsHeader | null>(null)
    const table = createHilosLogRotationsTable(
      recordingContext([], [], []),
      headerSignal,
    )

    expect(table.controller.frame.searchPlaceholder.get()).toBe(
      'Search by batch date…',
    )
    expect(
      table.controller.frame.columns.get().map((column) => column.key),
    ).not.toContain(ROTATION_NODE_FIELD)
    expect(table.controller.frame.filters.get()).toHaveLength(1)

    headerSignal.set(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: 'North' },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )

    expect(table.controller.frame.searchPlaceholder.get()).toBe(
      'Search by batch date or node…',
    )
    expect(
      table.controller.frame.columns.get().map((column) => column.key),
    ).toEqual([
      ROTATION_BATCH_AT_FIELD,
      ROTATION_NODE_FIELD,
      ROTATION_DAEMON_FILE_COUNT_FIELD,
      ROTATION_BYTES_FIELD,
      ROTATION_RETENTION_STATE_FIELD,
      HILOS_TABLE_ACTIONS_KEY,
    ])
    const filters = table.controller.frame.filters.get()
    expect(filters).toHaveLength(2)
    const nodeFilter = filters[0]?.filter
    expect(nodeFilter?.kind).toBe('select')
    if (nodeFilter?.kind === 'select') {
      expect(nodeFilter.key).toBe(ROTATION_FILTER_NODE)
      expect(nodeFilter.anyLabel).toBe('All nodes')
      expect(nodeFilter.options()).toEqual([
        { value: 'node-1', label: 'North (node-1)' },
        { value: 'node-2', label: 'node-2' },
      ])
    }
  })

  it('drops a selected node that the picture no longer names', () => {
    const sent: TableViewportDescriptor[] = []
    const headerSignal = createSignal(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: 'North' },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )
    const table = createHilosLogRotationsTable(
      recordingContext(sent, [], []),
      headerSignal,
    )
    table.start()
    table.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      [{ field: 'batchAt', direction: 'desc' }],
      {},
      [],
    )
    table.controller.setFilter(ROTATION_FILTER_NODE, 'node-2')

    headerSignal.set(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))

    expect(table.controller.filter.get()[ROTATION_FILTER_NODE]).toBeUndefined()
    expect(sent.at(-1)?.filter?.[ROTATION_FILTER_NODE]).toBeUndefined()
  })

  it('names the real row fields in the rendered list and never the old visual keys', () => {
    const renderedFrames: RenderedFrame[] = []
    const table = createHilosLogRotationsTable(
      recordingContext([], renderedFrames, []),
      createSignal(header({ nodes: [] })),
    )
    table.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      [{ field: 'batchAt', direction: 'desc' }],
      {},
      [],
    )

    expect(renderedFrames).toHaveLength(1)
    expect(renderedFrames[0]?.page).toBe(HilosPages.LOGS_ROTATIONS)
    expect(renderedFrames[0]?.tableKey).toBe('hilosLogRotations')
    expect(renderedFrames[0]?.rendered).toEqual(singleNodeRendered)
    expect(renderedFrames[0]?.rendered).not.toContain('files')
    expect(renderedFrames[0]?.rendered).not.toContain('retention')
    expect(table.controller.descriptor()?.rendered).toEqual(singleNodeRendered)
  })

  it('declares node facet options once the first window lands, and keeps the same rendered fields when the column appears', () => {
    const renderedFrames: RenderedFrame[] = []
    const facetFrames: FacetFrame[] = []
    const headerSignal = createSignal<HilosLogRotationsHeader | null>(null)
    const table = createHilosLogRotationsTable(
      recordingContext([], renderedFrames, facetFrames),
      headerSignal,
    )

    expect(renderedFrames).toEqual([])
    expect(facetFrames).toEqual([])

    table.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      [{ field: 'batchAt', direction: 'desc' }],
      {},
      [],
    )

    expect(renderedFrames).toHaveLength(1)
    expect(renderedFrames[0]?.rendered).toEqual(singleNodeRendered)
    expect(facetFrames).toEqual([])

    headerSignal.set(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: 'North' },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )

    expect(
      table.controller.frame.columns.get().map((column) => column.key),
    ).toContain(ROTATION_NODE_FIELD)
    expect(new Set(table.controller.descriptor()?.rendered)).toEqual(
      new Set(singleNodeRendered),
    )
    expect(facetFrames).toEqual([
      {
        page: HilosPages.LOGS_ROTATIONS,
        tableKey: 'hilosLogRotations',
        facets: { [ROTATION_FILTER_NODE]: ['node-1', 'node-2'] },
      },
    ])
    // The column only reorders fields the actions cell already named, so a second
    // rendered frame, if the order change sends one, still carries that same set.
    for (const frame of renderedFrames) {
      expect(new Set(frame.rendered)).toEqual(new Set(clusterRendered))
    }
  })
})

describe('rotationTakeoutNotice', () => {
  it('names a batch that left the node', () => {
    expect(rotationTakeoutNotice(undefined)).toBe(
      HILOS_ROTATION_NOTICE_COPY.batchGone,
    )
  })

  it('names a batch confirmed in another place', () => {
    expect(
      rotationTakeoutNotice(
        row({ retentionState: HILOS_ROTATION_STATE_TAKEN }),
      ),
    ).toBe(HILOS_ROTATION_NOTICE_COPY.takeoutTaken)
  })

  it('names a batch that returned under protection', () => {
    expect(
      rotationTakeoutNotice(row({ retentionState: HILOS_ROTATION_STATE_KEPT })),
    ).toBe(HILOS_ROTATION_NOTICE_COPY.takeoutProtected)
  })

  it('offers no notice while the batch is still recommended for takeout', () => {
    expect(
      rotationTakeoutNotice(row({ retentionState: HILOS_ROTATION_STATE_DUE })),
    ).toBeNull()
  })
})

describe('rotationUndoNotice', () => {
  it('names a batch that left the node', () => {
    expect(rotationUndoNotice(undefined)).toBe(
      HILOS_ROTATION_NOTICE_COPY.batchGone,
    )
  })

  it('names an acknowledgement withdrawn elsewhere', () => {
    expect(
      rotationUndoNotice(row({ retentionState: HILOS_ROTATION_STATE_DUE })),
    ).toBe(HILOS_ROTATION_NOTICE_COPY.undoWithdrawn)
  })

  it('offers no notice while the acknowledgement stands', () => {
    expect(
      rotationUndoNotice(row({ retentionState: HILOS_ROTATION_STATE_TAKEN })),
    ).toBeNull()
  })
})
