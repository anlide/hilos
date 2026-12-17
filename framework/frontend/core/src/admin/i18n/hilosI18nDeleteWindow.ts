// What the five delete windows of languages and countries share over the one
// delete machine (conflict/rowDelete.ts): the page that closes a window, the
// opening gate on the server's hint, the word a card's opener gets after the
// window's own deletion succeeded, and the window over a names table, whose
// language and country forms differ only in the subject the names belong to.

import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosTableRowEditSource,
  type HilosRowEditSource,
} from '../../conflict/rowEditSession.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import { type HilosI18nNameRow } from './hilosI18nNames.js'

/**
 * The page a delete window belongs to: a new page scope closes it.
 *
 * @param context The project's page scopes.
 */
export function hilosI18nDeletePage(context: {
  readonly scopes: Pick<ScopeManager, 'page'>
}): ReadonlySignal<unknown> {
  return { get: () => context.scopes.page() }
}

/**
 * Open only on a target whose server hint offers deletion, as the openers do.
 * Once the window is open the hint no longer gates it: a later hint leaves the
 * red button to the server, which explains its live verdict on the request.
 *
 * @param source Where the target comes from.
 */
export function hilosI18nDeleteOpenWhenOffered<
  R extends { readonly canDelete: boolean },
>(source: HilosRowEditSource<R>): HilosRowEditSource<R> {
  return {
    open(key) {
      const fresh = source.open(key)
      if (fresh !== null && !fresh.canDelete) {
        source.close()
        return null
      }

      return fresh
    },
    live: source.live,
    close: () => source.close(),
  }
}

/**
 * Tell the opener once the window's own deletion succeeded — a card goes to
 * its list then. The success of an earlier opening, whose window a new page
 * or the view's unmount already closed, tells nothing.
 *
 * @param window The delete window.
 * @param deleted Called after this opening's deletion succeeded; nothing when absent.
 */
export function hilosI18nDeleteAnnounced<T>(
  window: HilosRowDelete<T>,
  deleted: (() => void) | undefined,
): HilosRowDelete<T> {
  if (deleted === undefined) return window

  return {
    ...window,
    async submit(send, run) {
      // Every opening captures a snapshot of its own: the same one still held
      // when the reply comes means the reply belongs to this opening.
      const opened = window.target.get()
      let succeeded = false
      await window.submit(send, async (handle) => {
        const success = await run(handle)
        succeeded = success && window.target.get() === opened

        return success
      })
      if (succeeded) deleted()
    },
  }
}

/** The name a window opens on: a row's base name or one locale's correction of it. */
export type HilosI18nNameDeleteChoice =
  | {
      readonly kind: 'base'
      readonly nameId: number
      readonly expectedName: string
      readonly localeCode?: never
      readonly localeId?: never
    }
  | {
      readonly kind: 'override'
      readonly nameId: number
      readonly expectedName: string
      readonly localeCode: string
      readonly localeId: number
    }

/** What every name delete window captures, whichever subject its names belong to. */
interface HilosI18nNameDeleteCaptured {
  readonly inLanguageId: number
  readonly nameId: number
  readonly expectedName: string
  readonly kind: 'base' | 'override'
  readonly localeId?: number
}

/** A names row with the subject card its names belong to. */
interface HilosI18nNameDeleteLive<C> {
  readonly card: C
  readonly row: HilosI18nNameRow
}

/** A name delete window: the machine, opened on a base name or a locale's correction. */
export interface HilosI18nNameDeleteWindow<T> extends HilosRowDelete<T> {
  /** The names row as it stands now, undefined once it is gone: the base name a correction falls back to. */
  readonly live: ReadonlySignal<HilosI18nNameRow | undefined>
  /**
   * Open on a name of a fresh row; an open window closes first.
   *
   * @param rowKey The names row's key.
   * @param localeId The locale whose correction the window removes; the base name when absent.
   * @returns Whether the window opened.
   */
  open(rowKey?: string, localeId?: number): boolean
}

/** What a names page's window is: its subject, its snapshot and its words. */
export interface HilosI18nNameDeleteOptions<C, T> {
  /**
   * Whether the card is still the subject the window opened on.
   *
   * @param card The subject card as it stands now.
   * @param opened The snapshot taken on open.
   */
  readonly sameSubject: (card: C, opened: T) => boolean
  /**
   * What the body names, taken on open.
   *
   * @param card The subject card.
   * @param row The fresh names row.
   * @param name The name the window opens on.
   */
  readonly capture: (
    card: C,
    row: HilosI18nNameRow,
    name: HilosI18nNameDeleteChoice,
  ) => T
  /** The window's words: `missing` for a gone name, `changed` for a changed text. */
  readonly words: { readonly missing: string; readonly changed: string }
}

/**
 * The name the window opens on, or null when the row offers none: no base
 * name, or no stored correction for the locale.
 *
 * @param row The names row.
 * @param localeId The locale of a correction; the base name when absent.
 */
function hilosI18nNameDeleteChoice(
  row: HilosI18nNameRow,
  localeId: number | undefined,
): HilosI18nNameDeleteChoice | null {
  if (row.name === null) return null
  if (localeId === undefined) {
    return row.nameId === null
      ? null
      : { kind: 'base', nameId: row.nameId, expectedName: row.name }
  }
  const correction = row.corrections.find((item) => item.localeId === localeId)
  if (
    correction === undefined ||
    correction.nameId === null ||
    correction.name === null
  ) {
    return null
  }

  return {
    kind: 'override',
    nameId: correction.nameId,
    expectedName: correction.name,
    localeCode: correction.localeCode,
    localeId,
  }
}

/**
 * The live name a snapshot stands for: the row's base name, or its correction
 * for the snapshot's locale; undefined when the row has no base name, and with
 * it no corrections.
 *
 * @param row The names row as it stands now.
 * @param opened The snapshot taken on open.
 */
function hilosI18nNameDeleteLiveName(
  row: HilosI18nNameRow,
  opened: HilosI18nNameDeleteCaptured,
):
  { readonly nameId: number | null; readonly name: string | null } | undefined {
  if (row.name === null) return undefined

  return opened.kind === 'base'
    ? row
    : row.corrections.find((item) => item.localeId === opened.localeId)
}

/**
 * Create the delete window of a names page over the table's focus and the
 * subject card. The target is gone when another row stands under the key, the
 * card is another subject, the name is no longer there or another name stands
 * at its place (another nameId); it changed when the text it confirms is not
 * the same.
 *
 * @param context The project's page scopes.
 * @param controller The names table holding the row live.
 * @param card The page's subject card, null while there is none.
 * @param options The subject, the snapshot and the words of this names page.
 */
export function createHilosI18nNameDeleteWindow<
  C,
  T extends HilosI18nNameDeleteCaptured,
>(
  context: { readonly scopes: Pick<ScopeManager, 'page'> },
  controller: TableViewportController<HilosI18nNameRow>,
  card: ReadonlySignal<C | null>,
  options: HilosI18nNameDeleteOptions<C, T>,
): HilosI18nNameDeleteWindow<T> {
  const focus = hilosTableRowEditSource(controller, (row) => row.rowKey)
  // The locale of the opening being made: what the next capture reads.
  let locale: number | undefined
  const source: HilosRowEditSource<HilosI18nNameDeleteLive<C>> = {
    open(key) {
      const subject = card.get()
      if (subject === null) return null
      const row = focus.open(key)
      if (row === null) return null
      if (hilosI18nNameDeleteChoice(row, locale) === null) {
        focus.close()
        return null
      }

      return { card: subject, row }
    },
    live: computedSignal(() => {
      const subject = card.get()
      const row = focus.live.get()

      return subject === null || row === undefined
        ? undefined
        : { card: subject, row }
    }),
    close: () => focus.close(),
  }
  const remove = createHilosRowDelete<HilosI18nNameDeleteLive<C>, T>({
    source,
    // The source opens only on a row that offers the chosen name.
    capture: (fresh) =>
      options.capture(
        fresh.card,
        fresh.row,
        hilosI18nNameDeleteChoice(fresh.row, locale)!,
      ),
    sameTarget: (opened, live) => {
      const name = hilosI18nNameDeleteLiveName(live.row, opened)

      return (
        options.sameSubject(live.card, opened) &&
        live.row.inLanguageId === opened.inLanguageId &&
        name !== undefined &&
        name.name !== null &&
        name.nameId === opened.nameId
      )
    },
    unchanged: (opened, live) =>
      hilosI18nNameDeleteLiveName(live.row, opened)?.name ===
      opened.expectedName,
    page: hilosI18nDeletePage(context),
    words: { deleted: options.words.missing, changed: options.words.changed },
  })

  return {
    ...remove,
    live: focus.live,
    open(rowKey, localeId) {
      locale = localeId

      return remove.open(rowKey)
    },
  }
}
