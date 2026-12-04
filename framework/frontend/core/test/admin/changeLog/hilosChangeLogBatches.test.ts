import { describe, expect, it, vi } from 'vitest'
import {
  changeLogBatchState,
  createHilosChangeLogBatchesTable,
  formatChangeLogBatchEntries,
  formatChangeLogBatchFileSize,
  formatChangeLogBatchMonth,
  formatChangeLogBatchWeight,
  isChangeLogBatchSentBack,
  resolveHilosChangeLogBatchesRow,
} from '../../../src/admin/changeLog/hilosChangeLogBatches.js'
import { type HilosChangeLogContext } from '../../../src/admin/changeLog/hilosChangeLog.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'

const BATCH = {
  month: '2025-09',
  state: 'returned',
  entries: 1_234_000,
  databaseBytes: 1536,
  fileBytes: null,
  protectedFromNight: true,
  canReturn: false,
  canSendBack: true,
}

describe('Change Log archive batches', () => {
  it('reads the batch fields from its slot and the key from the envelope', () => {
    expect(
      resolveHilosChangeLogBatchesRow({
        rowKey: '2025-09',
        slots: { batch: BATCH },
      }),
    ).toEqual({
      rowKey: '2025-09',
      month: '2025-09',
      state: 'returned',
      entries: 1_234_000,
      databaseBytes: 1536,
      fileBytes: null,
      protectedFromNight: true,
      canReturn: false,
      canSendBack: true,
      returnRefusal: null,
    })
  })

  it('preserves the server words on an archived batch', () => {
    const returnRefusal = 'The archive file could not be read.'
    const row = resolveHilosChangeLogBatchesRow({
      rowKey: '2025-09',
      slots: { batch: { ...BATCH, state: 'archived', returnRefusal } },
    })
    expect(row.returnRefusal).toBe(returnRefusal)
  })

  it.each([
    ['returned', false, true],
    ['returned', true, false],
    ['returning', false, false],
    ['archived', false, false],
    ['transferring', false, false],
  ])(
    'recognizes a %s batch with nightly protection %s as sent back: %s',
    (state, protectedFromNight, sentBack) => {
      const row = resolveHilosChangeLogBatchesRow({
        rowKey: BATCH.month,
        slots: { batch: { ...BATCH, state, protectedFromNight } },
      })
      expect(isChangeLogBatchSentBack(row)).toBe(sentBack)
    },
  )

  it.each([
    ['transferring', 'Moving to the archive', 'info', 'bi-truck'],
    ['archived', 'In the archive', 'secondary', 'bi-archive'],
    ['returning', 'Returning to the database', 'info', 'bi-arrow-return-left'],
    ['returned', 'Returned to the database', 'success', 'bi-database-check'],
    ['queued', 'queued', 'secondary', 'bi-question-circle'],
  ])('presents the %s state', (state, label, tone, icon) => {
    expect(changeLogBatchState(state)).toEqual({ label, tone, icon })
  })

  it('formats the recorded month, compact count, weight and optional file size', () => {
    const row = resolveHilosChangeLogBatchesRow({
      rowKey: '2025-09',
      slots: { batch: BATCH },
    })
    expect(formatChangeLogBatchMonth(row)).toBe('September 2025')
    expect(formatChangeLogBatchMonth({ ...row, month: 'unknown' })).toBe(
      'unknown',
    )
    expect(formatChangeLogBatchEntries(row)).toBe('1.2M')
    expect(formatChangeLogBatchWeight(row)).toBe('1.5 KB')
    expect(formatChangeLogBatchFileSize(row)).toBe('—')
    expect(formatChangeLogBatchFileSize({ ...row, fileBytes: 512 })).toBe(
      '512 B',
    )
  })

  it('declares the sortable columns, cards, search, filter and empty state', () => {
    const connection = {
      sendTableViewport: vi.fn(),
      sendTableRendered: vi.fn(),
    } as unknown as HilosChangeLogContext['connection']
    const { controller } = createHilosChangeLogBatchesTable({
      connection,
      scopes: new ScopeManager(),
    })

    expect(controller.frame.declaration).toEqual({
      columns: [
        { key: 'month', label: 'Month', sortable: true, card: 'title' },
        {
          key: 'entries',
          label: 'Records',
          sortable: true,
          headerClass: 'text-end',
          cellClass: 'text-end',
          card: 'field',
        },
        {
          key: 'databaseBytes',
          label: 'Weight',
          sortable: true,
          headerClass: 'text-end',
          cellClass: 'text-end',
          card: 'field',
        },
        {
          key: 'fileBytes',
          label: 'File size',
          sortable: true,
          headerClass: 'text-end',
          cellClass: 'text-end',
          card: 'field',
        },
        {
          key: 'state',
          label: 'Where',
          card: 'badge',
          reads: ['returnRefusal', 'protectedFromNight'],
        },
        {
          key: 'actions',
          label: '',
          reads: ['month', 'state', 'canReturn', 'canSendBack'],
        },
      ],
      search: { placeholder: 'Month, e.g. 2025-09' },
      filters: [
        { kind: 'toggle', key: 'returned', label: 'Only returned', on: true },
      ],
      empty: {
        title: 'Archive is empty',
        hint: 'A month moved out of the database appears here as one batch.',
      },
    })
  })
})
