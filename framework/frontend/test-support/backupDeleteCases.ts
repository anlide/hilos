import { BACKUP_HOLDER_NODE_FIELD } from '@hilos/core/admin/backup'
import {
  ActionError,
  hilosToasts,
  type ActionResult,
  type TableRow,
  type TableViewportDelta,
} from '@hilos/core/base'
import type * as Vitest from 'vitest'

import { turnThePage } from './pageTurnFixtures.js'

/** How long the table keeps its rows while a window request stays unanswered. */
const LOADING_DELAY_MS = 400

interface BackupDeleteView {
  readonly dispatched: readonly {
    settle(result: ActionResult): void
    refuse(error: ActionError): void
  }[]
  change(change: () => void): Promise<void>
  deliverDelta(delta: TableViewportDelta): void
}

/**
 * Exercise the same live delete confirmation on each real SDK page.
 *
 * @param runner The instance of Vitest that owns the component test.
 * @param row The archive row initially carried by the mounted table.
 * @param mount Mount the page with an administrator and that archive, on the clock
 *   standing at the call: a case that controls time takes it over first.
 */
export function registerBackupDeleteCases(
  runner: Pick<typeof Vitest, 'it' | 'expect' | 'vi'>,
  row: TableRow,
  mount: () => Promise<BackupDeleteView>,
): void {
  const { it, expect, vi } = runner
  const rowKey = row.rowKey
  const action = 'backup_delete'
  const refusal = 'The backup could not be deleted.'
  const deleted = 'This backup is no longer available to delete.'
  const opener = () =>
    document.querySelector<HTMLButtonElement>(
      `table [data-id="hilos-backup-delete-${rowKey}"]`,
    )
  const confirm = () =>
    document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-backup-delete-confirm"]',
    )
  const cancel = () =>
    document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-backup-delete-cancel"]',
    )
  const notice = () =>
    document.querySelector('[data-id="hilos-backup-delete-notice"]')
  const error = () =>
    document.querySelector('[data-id="hilos-action-error"]')?.textContent ?? ''

  it('keeps the archive row and its Delete past the loading delay after opening', async () => {
    vi.useFakeTimers()
    try {
      const view = await mount()
      const archive = () =>
        document.querySelector(`table [data-id="hilos-table-row-${rowKey}"]`)
      expect(archive()).not.toBeNull()
      expect(opener()?.disabled).toBe(false)

      // Whatever the page asked for as it opened has been answered: an open request
      // would replace the rows with loading right here.
      await view.change(() => vi.advanceTimersByTime(LOADING_DELAY_MS))
      expect(archive()).not.toBeNull()
      expect(opener()?.disabled).toBe(false)
    } finally {
      vi.useRealTimers()
    }
  })

  it('keeps the original id and disables Delete when the backup disappears', async () => {
    const view = await mount()
    await view.change(() => opener()!.click())
    await view.change(() =>
      view.deliverDelta({ kind: 'row_removed', rowKey, reason: 'deleted' }),
    )

    expect(
      document.querySelector('[role="dialog"]')?.getAttribute('aria-label'),
    ).toBe(`Delete · ${rowKey}`)
    expect(document.querySelector('[role="dialog"] code')?.textContent).toBe(
      rowKey,
    )
    expect(notice()?.textContent).toContain(deleted)
    expect(confirm()?.textContent?.trim()).toBe('Delete')
    expect(confirm()?.disabled).toBe(true)
    expect(cancel()?.disabled).toBe(false)
    await view.change(() => confirm()!.click())
    expect(view.dispatched).toHaveLength(0)
    await view.change(() => cancel()!.click())
    expect(confirm()).toBeNull()
  })

  it('keeps the deleted notice after an unreachable backup returns', async () => {
    const view = await mount()
    await view.change(() => opener()!.click())
    await view.change(() =>
      view.deliverDelta({
        kind: 'row_updated',
        rowKey,
        row: {
          rowKey,
          slots: {
            backup: {
              ...(row.slots.backup as object),
              [BACKUP_HOLDER_NODE_FIELD]: 'node-2',
            },
          },
        },
      }),
    )
    expect(notice()?.textContent).toContain(deleted)
    expect(confirm()?.disabled).toBe(true)

    await view.change(() =>
      view.deliverDelta({ kind: 'row_updated', rowKey, row }),
    )
    expect(notice()?.textContent).toContain(deleted)
    expect(confirm()?.disabled).toBe(true)
    await view.change(() => cancel()!.click())
    await view.change(() => opener()!.click())
    expect(notice()).toBeNull()
    expect(confirm()?.disabled).toBe(false)
  })

  it.each(['success', 'refusal'] as const)(
    'holds the opening through its own removal echo until %s',
    async (outcome) => {
      const view = await mount()
      await view.change(() => opener()!.click())
      await view.change(() => confirm()!.click())
      expect(view.dispatched).toHaveLength(1)
      expect(view.dispatched[0]).toMatchObject({
        action,
        payload: { backupId: rowKey },
      })

      await view.change(() =>
        view.deliverDelta({
          kind: 'row_removed',
          rowKey,
          reason: 'deleted',
          own: true,
        }),
      )
      expect(notice()).toBeNull()
      expect(confirm()?.getAttribute('aria-busy')).toBe('true')
      expect(cancel()?.disabled).toBe(true)

      await view.change(() => {
        if (outcome === 'success') view.dispatched[0]!.settle({})
        else
          view.dispatched[0]!.refuse(new ActionError(action, 'fail', refusal))
      })
      if (outcome === 'success') {
        expect(confirm()).toBeNull()
      } else {
        expect(error()).toContain(refusal)
        expect(notice()?.textContent).toContain(deleted)
        expect(confirm()?.disabled).toBe(true)
        expect(cancel()?.disabled).toBe(false)
      }
    },
  )

  it.each(['success', 'refusal'] as const)(
    'leaves a reopened confirmation alone after a late %s',
    async (outcome) => {
      const view = await mount()
      await view.change(() => opener()!.click())
      await view.change(() => confirm()!.click())
      await view.change(() => turnThePage())
      expect(confirm()).toBeNull()
      await view.change(() => opener()!.click())
      expect(confirm()?.disabled).toBe(false)

      try {
        await view.change(() => {
          if (outcome === 'success') view.dispatched[0]!.settle({})
          else
            view.dispatched[0]!.refuse(new ActionError(action, 'fail', refusal))
        })
        expect(confirm()?.disabled).toBe(false)
        expect(error()).toBe('')
        if (outcome === 'refusal') {
          expect(hilosToasts.toasts.get()).toContainEqual(
            expect.objectContaining({ severity: 'error', message: refusal }),
          )
        }
        await view.change(() => confirm()!.click())
        expect(view.dispatched).toHaveLength(2)
        await view.change(() => view.dispatched[1]!.settle({}))
        expect(confirm()).toBeNull()
      } finally {
        hilosToasts.clear()
      }
    },
  )
}
