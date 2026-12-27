// One open window's search and clock, over the existing normalized page list
// and account-zone signals. This projection belongs to one browser instance;
// Hilos::$rt would replicate UI work no other worker or node needs to read
// (framework-first.md, runtime/rt-context.md, architecture/truth-source.md).
import { type ActionHandle } from '../connection/actionLifecycle.js'
import { formatTimeZoneChoiceMoment } from '../format/moment.js'
import { hilosAvailableLanguages } from '../language/availableLanguages.js'
import {
  hilosLanguageChoice,
  languageChoiceInForce,
} from '../language/languageChoiceState.js'
import { hilosTabLanguage } from '../language/tabLanguageState.js'
import { type HilosProfilePageContext } from '../profile/profileRoot.js'
import { offsetMs } from '../session/serverClock.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../state/signal.js'
import { usableTimeZone } from './timeZoneRule.js'
import { hilosBrowserTimeZone, hilosOwnTimeZone } from './timeZoneState.js'

const PROFILE_TIME_ZONES_LIST = 'profileTimeZones'
const TIME_ZONE_PICK_ACTION = 'hilos_time_zone_pick'
/** Row payload key of the exact IANA name, kept scalar by the normalizer. */
const TIME_ZONE_FIELD = 'timeZone'
/** Row payload key of the ISO 3166-1 alpha-2 country code, or null. */
const COUNTRY_CODE_FIELD = 'countryCode'
const COUNTRY_CODE_PATTERN = /^[A-Z]{2}$/
const MINUTE_MS = 60000

/** A named choice, or the separate Automatic reset choice. */
export interface HilosTimeZonePickerRow {
  /** Exact account value to pick; null resets to Automatic. */
  readonly timeZone: string | null
  /** Exact IANA name; for Automatic, its browser/project/UTC fallback name. */
  readonly label: string
  /** HH:mm, or null when this browser cannot show this zone's clock. */
  readonly time: string | null
  /** Follows the confirmed account choice, never a pending action. */
  readonly selected: boolean
  /** Named choices require a usable clock; Automatic always permits reset. */
  readonly available: boolean
}

/** Time zones suggested for the country a person explicitly chose. */
export interface HilosTimeZonePickerRegion {
  /** Display name of the chosen locale's country. */
  readonly countryName: string
  /** Sorted server catalog rows belonging to that country. */
  readonly rows: readonly HilosTimeZonePickerRow[]
}

/** Headless state of one Time zone window; the view owns tracked actions. */
export interface HilosTimeZonePicker {
  /** The input as typed; normalization is confined to the search copy. */
  readonly query: ReadonlySignal<string>
  /** Sorted named choices matching the search, without Automatic. */
  readonly rows: ReadonlySignal<readonly HilosTimeZonePickerRow[]>
  /** The reset choice, hidden while the normalized search is nonempty. */
  readonly automatic: ReadonlySignal<HilosTimeZonePickerRow | null>
  /**
   * Server catalog choices for the explicitly chosen, active country, or null
   * while searching or when no active country choice has catalog zones.
   */
  readonly region: ReadonlySignal<HilosTimeZonePickerRegion | null>
  setQuery(query: string): void
  /** Reset the search, refresh now and run one clock until stop/dispose. */
  start(): void
  stop(): void
  dispose(): void
  /** Dispatch through the existing lifecycle; the session echo moves the mark. */
  pick(timeZone: string | null): ActionHandle
}

/** Search alone equates spaces and underscores, without changing saved names. */
function searchCopy(value: string): string {
  return value.replaceAll('_', ' ').trim().toLowerCase()
}

/**
 * Build one named choice row for a fixed moment and confirmed account choice.
 *
 * @param zone Exact IANA time zone name.
 * @param current Reference server moment in epoch milliseconds.
 * @param own Confirmed account time zone, or null for Automatic.
 */
function buildNamedRow(
  zone: string,
  current: number,
  own: string | null,
): HilosTimeZonePickerRow {
  const time = formatTimeZoneChoiceMoment(current, zone)

  return {
    timeZone: zone,
    label: zone,
    time,
    selected: zone === own,
    available: time !== null,
  }
}

/**
 * Create one profile window over its normalized server catalog.
 *
 * @param context The profile's existing connection, page scope and action lifecycle.
 */
export function createHilosTimeZonePicker(
  context: HilosProfilePageContext,
): HilosTimeZonePicker {
  const items = context.scopes.pageListSignal(PROFILE_TIME_ZONES_LIST)
  const query = createSignal('')
  const search = computedSignal(() => searchCopy(query.get()))
  const now = createSignal(Date.now() + offsetMs())
  let disposed = false
  let stopClock: (() => void) | null = null

  const catalog = computedSignal(() => {
    const zones = new Set<string>()
    const countries = new Map<string, string>()
    for (const item of items.get()) {
      const zone = item.slots[TIME_ZONE_FIELD]
      if (typeof zone !== 'string' || zone === '' || zone.trim() !== zone) {
        continue
      }
      zones.add(zone)
      const countryCode = item.slots[COUNTRY_CODE_FIELD]
      if (
        typeof countryCode === 'string' &&
        COUNTRY_CODE_PATTERN.test(countryCode)
      ) {
        countries.set(zone, countryCode)
      }
    }

    return {
      names: [...zones].sort(),
      countries,
    }
  })

  const names = computedSignal(() => {
    const zones = new Set(catalog.get().names)
    const own = hilosOwnTimeZone.get()
    if (own !== null) zones.add(own)

    return [...zones].sort()
  })

  const rows = computedSignal(() => {
    const current = now.get()
    const own = hilosOwnTimeZone.get()
    const needle = search.get()

    return names
      .get()
      .filter((zone) => searchCopy(zone).includes(needle))
      .map((zone) => buildNamedRow(zone, current, own))
  })

  const automatic = computedSignal((): HilosTimeZonePickerRow | null => {
    if (search.get() !== '') return null
    const zone =
      hilosBrowserTimeZone.get() ??
      usableTimeZone(context.connection.projectTimeZone) ??
      'UTC'

    return {
      timeZone: null,
      label: zone,
      time: formatTimeZoneChoiceMoment(now.get(), zone),
      selected: hilosOwnTimeZone.get() === null,
      available: true,
    }
  })

  const region = computedSignal((): HilosTimeZonePickerRegion | null => {
    if (search.get() !== '') return null

    const tab = hilosTabLanguage.get()
    const languages = hilosAvailableLanguages.languages.get()
    if (tab === null || languages === null) return null

    const chosen = languageChoiceInForce(hilosLanguageChoice.get(), tab)
    if (chosen === null || chosen.localeId === null) return null

    const locale = languages
      .find((entry) => entry.id === tab.languageId)
      ?.locales.find((entry) => entry.id === chosen.localeId)
    const countryCode = locale?.countryCode?.toUpperCase() ?? ''
    const countryName = locale?.countryName ?? ''
    if (countryCode === '' || countryName.trim() === '') return null

    const { names: serverNames, countries } = catalog.get()
    const matched = serverNames.filter(
      (zone) => countries.get(zone) === countryCode,
    )
    if (matched.length === 0) return null

    const current = now.get()
    const own = hilosOwnTimeZone.get()

    return {
      countryName,
      rows: matched.map((zone) => buildNamedRow(zone, current, own)),
    }
  })

  const stop = (): void => {
    stopClock?.()
    stopClock = null
  }

  return {
    query,
    rows,
    automatic,
    region,
    setQuery(value) {
      if (!disposed) query.set(value)
    },
    start() {
      if (disposed) return
      stop()
      query.set('')
      let active = true
      let timer: ReturnType<typeof setTimeout> | undefined
      const refresh = (): void => {
        if (!active) return
        clearTimeout(timer)
        const current = Date.now() + offsetMs()
        now.set(current)
        if (!active) return
        timer = setTimeout(
          refresh,
          MINUTE_MS - (((current % MINUTE_MS) + MINUTE_MS) % MINUTE_MS),
        )
      }
      const page = typeof document === 'undefined' ? null : document
      const onVisibility = (): void => {
        if (page?.visibilityState === 'visible') refresh()
      }
      globalThis.addEventListener?.('focus', refresh)
      page?.addEventListener?.('visibilitychange', onVisibility)
      stopClock = () => {
        active = false
        clearTimeout(timer)
        globalThis.removeEventListener?.('focus', refresh)
        page?.removeEventListener?.('visibilitychange', onVisibility)
      }
      refresh()
    },
    stop,
    dispose() {
      stop()
      disposed = true
    },
    pick: (timeZone) =>
      context.actions.dispatch(TIME_ZONE_PICK_ACTION, { timeZone }),
  }
}
