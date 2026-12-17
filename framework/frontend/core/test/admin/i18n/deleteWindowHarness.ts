// Shared ground of the language and country delete window tests (HIL-2641): a
// table whose focus follows a row the way the viewport controller's does, a
// context whose page scope can change and whose actions answer when the test
// says, and the tracked runner a view hands to `submit`.
import { vi } from 'vitest'
import { type HilosI18nCountryContext } from '../../../src/admin/i18n/hilosI18nCountry.js'
import { type HilosI18nLanguageContext } from '../../../src/admin/i18n/hilosI18nLanguage.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import {
  type ActionHandle,
  type ActionLifecycle,
  type ActionResult,
} from '../../../src/connection/actionLifecycle.js'
import { computedSignal, createSignal } from '../../../src/state/signal.js'
import { type TableViewportController } from '../../../src/table/TableViewportController.js'

/**
 * A table of rows by key with a focus that follows its row, reads undefined
 * once the row is gone and is let go by `releaseFocus`.
 *
 * @param rows The rows the table starts with.
 */
export function focusTable<R extends { readonly rowKey: string }>(
  rows: readonly R[],
) {
  const table = createSignal<ReadonlyMap<string, R>>(
    new Map(rows.map((row) => [row.rowKey, row])),
  )
  const focusKey = createSignal<string | null>(null)
  const releaseFocus = vi.fn(() => focusKey.set(null))
  const controller = {
    focusRow(key: string) {
      const row = table.get().get(key)
      if (row === undefined) return null
      focusKey.set(key)
      return row
    },
    focusedRow: computedSignal(() => {
      const key = focusKey.get()
      return key === null ? undefined : table.get().get(key)
    }),
    releaseFocus,
  } as unknown as TableViewportController<R>

  return {
    controller,
    releaseFocus,
    /**
     * Put a row under a key, or take it away.
     *
     * @param key The row's key.
     * @param row The row, or undefined to remove it.
     */
    put(key: string, row: R | undefined) {
      const next = new Map(table.get())
      if (row === undefined) next.delete(key)
      else next.set(key, row)
      table.set(next)
    },
  }
}

/** A context of both i18n sections whose page scope and replies the test drives. */
export function deleteContext() {
  const page = createSignal<object>({})
  const sent: Array<{ action: string; payload: unknown }> = []
  const replies: Array<{ succeed(): void; refuse(): void }> = []
  const actions = {
    dispatch(action: string, payload: unknown): ActionHandle {
      sent.push({ action, payload })
      let succeed!: () => void
      let refuse!: () => void
      const done = new Promise<ActionResult>((resolve, reject) => {
        succeed = () => resolve({})
        refuse = () => reject(new Error('Refused.'))
      })
      replies.push({ succeed, refuse })
      return {
        requestId: `request-${sent.length}`,
        loading: createSignal(false),
        done,
      }
    },
  } as unknown as ActionLifecycle
  const context = {
    actions,
    scopes: { page: () => page.get() },
  } as unknown as HilosI18nLanguageContext & HilosI18nCountryContext
  const run: HilosActionRun = (handle) =>
    handle.done.then(
      () => true,
      () => false,
    )

  return {
    context,
    sent,
    replies,
    run,
    /** Move to another page scope, as a navigation does. */
    nextPage() {
      page.set({})
    },
  }
}
