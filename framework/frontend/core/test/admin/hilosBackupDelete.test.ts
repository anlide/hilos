import { expect, it, vi } from 'vitest'

import {
  createHilosBackupDelete,
  createHilosBackupsTable,
  HILOS_BACKUP_DELETE_COPY,
  type HilosBackupsContext,
} from '../../src/admin/backup/index.js'
import { type ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'

const id = '2026-09-10_03-00-00'

function setup(backup: Record<string, unknown> = { finished: true }) {
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.BACKUP)
  const dispatch = vi.fn()
  const connection = {
    sendTableRowFocus: vi.fn(() => true),
  } as unknown as HilosConnection
  const context: HilosBackupsContext = {
    actions: { dispatch } as unknown as ActionLifecycle,
    connection,
    scopes,
  }
  const table = createHilosBackupsTable(context, { openCreate() {} })
  const { controller } = table
  controller.ingestWindow(
    [{ rowKey: id, slots: { backup } }],
    1,
    true,
    null,
    null,
    10,
  )
  const deletion = createHilosBackupDelete(context, table)
  deletion.start()

  return { controller, deletion, dispatch, scopes }
}

it.each([{ finished: false }, { finished: true, holderNode: 'node-2' }])(
  'declines to open on an unavailable backup (%j) and releases focus',
  (backup) => {
    const { controller, deletion } = setup(backup)
    try {
      expect(deletion.open(id)).toBe(false)
      expect(deletion.target.get()).toBeNull()
      expect(controller.focusedRow.get()).toBeUndefined()
    } finally {
      deletion.dispose()
    }
  },
)

it('keeps the opening id and sends it after keep, checksum and shipping changes', async () => {
  const { controller, deletion, dispatch } = setup()
  try {
    expect(deletion.open(id)).toBe(true)
    const target = deletion.target.get()
    expect(target).toEqual({ id })
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: id,
      row: {
        rowKey: id,
        slots: {
          backup: {
            finished: true,
            keep: true,
            checksumState: 'verified',
            shipState: 'shipped',
          },
        },
      },
    })

    expect(controller.focusedRow.get()).toMatchObject({
      keep: true,
      checksumState: 'verified',
      shipState: 'shipped',
    })
    expect(deletion.target.get()).toBe(target)
    expect(deletion.notice.get()).toBeNull()
    expect(deletion.submitAvailable.get()).toBe(true)
    await deletion.submit(async () => true)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith('backup_delete', {
      backupId: id,
    })
    expect(deletion.openState.get()).toBe(false)
    expect(controller.focusedRow.get()).toBeUndefined()
  } finally {
    deletion.dispose()
  }
})

it('drops the confirmation and its focus when the page scope is replaced', () => {
  const { controller, deletion, scopes } = setup()
  try {
    expect(deletion.open(id)).toBe(true)
    scopes.openPage(HilosPages.DASHBOARD)
    expect(deletion.openState.get()).toBe(false)
    expect(controller.focusedRow.get()).toBeUndefined()
    expect(deletion.notice.get()).toBeNull()
  } finally {
    deletion.dispose()
  }
})

it('uses the backup-specific notice when the focused row disappears', async () => {
  const { controller, deletion, dispatch } = setup()
  try {
    expect(deletion.open(id)).toBe(true)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: id,
      reason: 'deleted',
    })
    expect(deletion.notice.get()).toEqual({
      kind: 'deleted',
      text: HILOS_BACKUP_DELETE_COPY.deleted,
    })
    await deletion.submit(async () => true)
    expect(dispatch).not.toHaveBeenCalled()
    expect(deletion.openState.get()).toBe(true)
  } finally {
    deletion.dispose()
  }
})
