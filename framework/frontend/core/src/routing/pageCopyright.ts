/**
 * The tab remembers its current page through the page scope filled by the
 * server's answer. Hilos::$rt would store that same answer a second time
 * (docs/agents/framework-first.md).
 */

import { formatCalendarDay } from '../format/moment.js'
import { readString } from '../state/fieldReaders.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../state/signal.js'

const PAGE_COPYRIGHT_KEY = 'pageCopyright'
const CALENDAR_DAY = /^\d{4}-\d{2}-\d{2}$/

export type HilosCopyrightNotice = 'none' | 'year' | 'date'

export interface HilosPageCopyright {
  readonly holder: string
  readonly notice: HilosCopyrightNotice
  readonly createdOn: string
  readonly modifiedOn: string
}

/** Read the current page's copyright from its answer, or null when absent or malformed. */
export function pageCopyright(
  scopes: ScopeManager,
): ReadonlySignal<HilosPageCopyright | null> {
  const data = scopes.pageDataSignal(PAGE_COPYRIGHT_KEY)
  return computedSignal<HilosPageCopyright | null>(() => {
    const wire = data.get()
    if (wire === null || typeof wire !== 'object' || Array.isArray(wire)) {
      return null
    }

    const fields = wire as Record<string, unknown>
    const holder = readString(fields, 'holder')
    const notice = readString(fields, 'notice')
    const createdOn = readString(fields, 'createdOn')
    const modifiedOn = readString(fields, 'modifiedOn')
    if (
      holder.trim() === '' ||
      (notice !== 'none' && notice !== 'year' && notice !== 'date') ||
      !CALENDAR_DAY.test(createdOn) ||
      !CALENDAR_DAY.test(modifiedOn)
    ) {
      return null
    }

    return { holder, notice, createdOn, modifiedOn }
  })
}

const copyrightSource =
  createSignal<ReadonlySignal<HilosPageCopyright | null> | null>(null)

/** The current page's copyright for the shell, or null while none is available. */
export const hilosPageCopyright: ReadonlySignal<HilosPageCopyright | null> =
  computedSignal(() => copyrightSource.get()?.get() ?? null)

/** Bind the shell to the active page subscription's selector. */
export function bindPageCopyright(
  source: ReadonlySignal<HilosPageCopyright | null> | null,
): void {
  copyrightSource.set(source)
}

/** Release a selector only while it still supplies the shell. */
export function unbindPageCopyright(
  source: ReadonlySignal<HilosPageCopyright | null>,
): void {
  if (copyrightSource.get() === source) bindPageCopyright(null)
}

function formatPageDay(day: string): string {
  return formatCalendarDay(day) ?? day
}

/** Write the copyright mark using the page's own days and the chosen notice form. */
export function hilosCopyrightMark(copyright: HilosPageCopyright): string {
  const { holder, notice, createdOn, modifiedOn } = copyright
  if (notice === 'none') return `© ${holder}`

  const createdYear = createdOn.slice(0, 4)
  const modifiedYear = modifiedOn.slice(0, 4)
  const first = notice === 'year' ? createdYear : formatPageDay(createdOn)
  if (createdYear === modifiedYear) return `© ${first} ${holder}`

  const last = notice === 'year' ? modifiedYear : formatPageDay(modifiedOn)
  return `© ${first}–${last} ${holder}`
}

export interface HilosPageAboutView {
  readonly created: string
  readonly modified: string
  readonly holder: string
}

/** Present both full calendar days and the holder for the page's About window. */
export function hilosPageAboutView(
  copyright: HilosPageCopyright,
): HilosPageAboutView {
  return {
    created: formatPageDay(copyright.createdOn),
    modified: formatPageDay(copyright.modifiedOn),
    holder: copyright.holder,
  }
}
