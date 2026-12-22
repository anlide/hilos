import { afterEach, expect, it, vi } from 'vitest'

import { type TableRow } from '../../src/state/TableRowsStore.js'
import { createSignal } from '../../src/state/signal.js'
import { TableViewportController } from '../../src/table/TableViewportController.js'
import { type HilosTableBulkAction } from '../../src/table/tableFrame.js'
import {
  createHilosTableSelectionConfirm,
  HILOS_TABLE_SELECTION_CONFIRM_COPY,
} from '../../src/table/tableSelectionConfirm.js'

const cleanup: Array<() => void> = []
afterEach(() => {
  for (const dispose of cleanup.splice(0)) dispose()
})

function row(rowKey: string, name: string): TableRow {
  return { rowKey, slots: { name } }
}

function setup(initialFilter: Record<string, unknown> = {}) {
  const action = {
    key: 'archive',
    label: 'Archive',
    refusalTitle: "Couldn't archive the marked files",
    run: vi.fn<HilosTableBulkAction['run']>(() => ({
      requestId: 'archive-request',
      loading: createSignal(false),
      done: Promise.resolve({
        reply: { progressKey: 'archive-run', total: 2 },
      }),
    })),
  }
  const controller = new TableViewportController({
    resolve: (shown) => shown,
    sendViewport: () => {},
    initialFilter,
    frame: { title: 'Files', columns: [], bulkActions: [action] },
  })
  const ingest = (rows: readonly TableRow[]) =>
    controller.ingestWindow(rows, rows.length, true, null, null, 10)
  controller.ingestSubscriptionWindow(
    [row('a', 'Alice'), row('b', 'Bob')],
    2,
    true,
    null,
    null,
    10,
    undefined,
    initialFilter,
    [],
  )
  const confirmation = createHilosTableSelectionConfirm(controller)
  confirmation.start()
  cleanup.push(confirmation.dispose, () => controller.dispose())
  return { action, controller, confirmation, ingest }
}

it('opens only for a declared operation and a current selection', async () => {
  const { action, controller, confirmation } = setup()
  expect(confirmation.open(action)).toBe(false)
  controller.selectWindow(true)
  expect(confirmation.open({ ...action, key: 'other' })).toBe(false)
  const alternate = {
    ...action,
    run: vi.fn(() => {
      throw new Error('Use the declared bulk action')
    }),
  }
  expect(confirmation.open(alternate)).toBe(true)
  expect(confirmation.target.get()?.action).toBe(action)
  const selected = controller.selection.target.get()
  const captured = confirmation.target.get()?.target
  expect(captured).toEqual({ kind: 'rows', rowKeys: ['a', 'b'] })
  expect(captured).not.toBe(selected)
  expect(captured?.kind === 'rows' && captured.rowKeys).not.toBe(
    selected?.kind === 'rows' && selected.rowKeys,
  )

  await confirmation.submit(async (handle) => Boolean(await handle.done))
  expect(alternate.run).not.toHaveBeenCalled()
  expect(action.run).toHaveBeenCalledExactlyOnceWith(captured)
  expect(action.run.mock.calls.at(0)?.[0]).toBe(captured)
  expect(confirmation.openState.get()).toBe(false)
})

it('keeps the selection available through an ordinary update of one row', () => {
  const { action, controller, confirmation } = setup()
  controller.selectRow('a', true)
  expect(confirmation.open(action)).toBe(true)
  const occurrence = controller.rows.get()[0]?.occurrence
  controller.ingestDelta({
    kind: 'row_updated',
    rowKey: 'a',
    row: row('a', 'Alice Updated'),
  })

  expect(controller.rows.get()[0]).toMatchObject({
    occurrence,
    row: row('a', 'Alice Updated'),
  })
  expect(confirmation.notice.get()).toBeNull()
  expect(confirmation.canSubmit.get()).toBe(true)
})

it.each(['Alice', 'Another Alice'])(
  'expires the opening after a full window snapshot with the same keys (%s)',
  async (name) => {
    const { action, controller, confirmation, ingest } = setup()
    controller.selectRow('a', true)
    expect(confirmation.open(action)).toBe(true)
    const occurrence = controller.rows.get()[0]?.occurrence
    ingest([row('a', name), row('b', 'Bob')])

    expect(controller.selection.target.get()).toEqual({
      kind: 'rows',
      rowKeys: ['a'],
    })
    expect(controller.rows.get()[0]?.occurrence).not.toBe(occurrence)
    expect(confirmation.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_TABLE_SELECTION_CONFIRM_COPY.deleted,
    })
    await confirmation.submit(async () => true)
    expect(action.run).not.toHaveBeenCalled()
    expect(confirmation.openState.get()).toBe(true)
  },
)

it('sends the original filter and watches the condition independently of its rows', async () => {
  const kinds = ['report']
  const { action, controller, confirmation, ingest } = setup({ kinds })
  controller.selectAllByFilter()
  expect(confirmation.open(action)).toBe(true)
  kinds.push('letter')
  ingest([])

  expect(controller.selection.target.get()).toEqual({
    kind: 'filter',
    filter: { kinds: ['report', 'letter'] },
  })
  expect(confirmation.target.get()?.rows).toBeNull()
  expect(confirmation.notice.get()).toBeNull()
  expect(confirmation.canSubmit.get()).toBe(true)
  await confirmation.submit(async () => true)
  expect(action.run).toHaveBeenCalledExactlyOnceWith({
    kind: 'filter',
    filter: { kinds: ['report'] },
  })
})

it('keeps a filter confirmation open and blocked when the table changes window', () => {
  const { action, controller, confirmation } = setup()
  controller.selectAllByFilter()
  expect(confirmation.open(action)).toBe(true)
  controller.setSearch('report')

  expect(controller.selection.target.get()).toBeNull()
  expect(confirmation.openState.get()).toBe(true)
  expect(confirmation.notice.get()?.kind).toBe('deleted')
  expect(confirmation.canSubmit.get()).toBe(false)
})
