// The framework Hilos settings admin headless: the cataloged-settings view-model,
// the row resolver, and the table / actions factories the per-framework
// HilosSettingsPage view renders from. It is framework-agnostic (imports no UI
// framework) and reads only @hilos/core primitives, so the Vue/React/Angular
// settings views stay thin (multiframework-core.md).
//
// The page is generic: its identity, view-model, table behavior, and the
// add / update / delete round-trips are the framework's; the actual catalog of
// settings is the project's, declared on its backend (the SettingsCatalog) and
// delivered through the page-scoped `settings` table. A project supplies a
// HilosSettingsContext — its scope manager and its connection — and the framework
// owns the rest.

import { type Hideable } from '../../state/hiddenValue.js'
import {
  type HilosConnection,
  type TableWindowContinuation,
} from '../../connection/HilosConnection.js'
import {
  ActionLifecycle,
  type ActionHandle,
} from '../../connection/actionLifecycle.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type PageRouteMatch } from '../../routing/PageRouter.js'
import {
  readHideableStringOrNull,
  readString,
} from '../../state/fieldReaders.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import { subscribeSignal, type ReadonlySignal } from '../../state/signal.js'
import { type TableRow } from '../../state/TableRowsStore.js'
import { bindTableViewport } from '../../subscription/bindTableViewport.js'
import {
  HILOS_TABLE_ACTIONS_KEY,
  type HilosTableColumnOf,
} from '../../table/hilosTableColumn.js'
import { type HilosTableFrame } from '../../table/tableFrame.js'
import { TableViewportController } from '../../table/TableViewportController.js'

/** Where a setting's effective value comes from. */
export type SettingValueSource = 'default' | 'reference' | 'override' | 'orphan'

const VALUE_SOURCES: readonly SettingValueSource[] = [
  'default',
  'reference',
  'override',
  'orphan',
]

/** A public value and its editor label from the settings catalog. */
interface SettingValueOption {
  readonly value: string
  readonly label: string
}

/** One row of the Hilos settings table — the framework settings view-model. */
export interface HilosSettingRow {
  /** The setting key; also the table row key. */
  readonly key: string
  /** Value type: `string` | `integer` | `float` | `boolean`. */
  readonly type: string
  /** Effective value (override when set, else the resolved default), serialized. */
  readonly value: Hideable<string | null>
  /** The persisted override value, or null when on the catalog default. */
  readonly overrideValue: Hideable<string | null>
  /** The catalog default value, serialized; null for an orphan. */
  readonly defaultValue: Hideable<string | null>
  /** The key this setting's default references, when the default is a reference. */
  readonly defaultReferenceKey: Hideable<string | null>
  /** Where the effective value comes from. */
  readonly valueSource: SettingValueSource
  /** The server's sentence why reset is off for this setting, or null when reset applies. */
  readonly resetDisabledReason: Hideable<string | null>
  /** The public choices for a setting that has a catalog of values. */
  readonly valueOptions?: readonly SettingValueOption[]
}

// Wire keys: the framework settings table and its single inline `settings` slot
// (the catalog-merged fields) and the add / update / delete / reset action names.
// A project binds its backend to these keys.
const SETTINGS_TABLE = 'settings'
const SETTINGS_SLOT = 'settings'
const SETTING_ADD_ACTION = 'setting_add'
const SETTING_UPDATE_ACTION = 'setting_update'
const SETTING_DELETE_ACTION = 'setting_delete'
const SETTING_RESET_ACTION = 'setting_reset'

// Row payload keys of the settings slot. They are declared here because this
// module owns the view-model they resolve into, and exported where a view also
// names them as a column key, so the wire name has one owner instead of a copy
// per view.

/** Row payload key of the setting key (also the table's default sort field). */
export const SETTING_KEY_FIELD = 'key'

/** Row payload key of the value type. */
const SETTING_TYPE_FIELD = 'type'

/** Row payload key of the effective value. */
export const SETTING_VALUE_FIELD = 'value'

/** Row payload key of the persisted override value. */
const SETTING_OVERRIDE_VALUE_FIELD = 'overrideValue'

/** Row payload key of the catalog default value. */
const SETTING_DEFAULT_VALUE_FIELD = 'defaultValue'

/** Row payload key of the key a referencing default points at. */
const SETTING_DEFAULT_REFERENCE_KEY_FIELD = 'defaultReferenceKey'

/** Row payload key of the effective value's origin. */
const SETTING_VALUE_SOURCE_FIELD = 'valueSource'

/** Row payload key of the server's sentence why reset is off. */
const SETTING_RESET_DISABLED_REASON_FIELD = 'resetDisabledReason'

/** Row payload key of the public value choices. */
const SETTING_VALUE_OPTIONS_FIELD = 'valueOptions'

/** Payload keys inside a catalog value choice. */
const VALUE_OPTION_VALUE_FIELD = 'value'
const VALUE_OPTION_LABEL_FIELD = 'label'

/**
 * The project-supplied context the settings admin reads from: the scope-partitioned
 * stores that own the page-scoped settings table, and the action lifecycle the
 * mutations dispatch over. Everything else (the table key, slot name, view-model,
 * and behavior) is the framework's; the catalog content is the project's backend.
 */
export interface HilosSettingsContext {
  /** The connection the table sends its viewport over and receives its window / deltas from. */
  readonly connection: HilosConnection
  /** The scope manager owning the page scope the table window normalizes into. */
  readonly scopes: ScopeManager
  /** The action lifecycle the add / update / delete / reset tracked actions dispatch over. */
  readonly actions: ActionLifecycle
}

/** Optional router slice that carries the Settings search query in history state. */
export interface HilosSettingsNavigation {
  /** Current matched route, used to scope history sync to the Settings page. */
  readonly currentRoute?: ReadonlySignal<PageRouteMatch>
  /** Search query carried by the active history entry. */
  readonly currentSearch?: ReadonlySignal<string>
  /**
   * Update the current history entry's search query without re-subscribing.
   *
   * @param search The active Settings search text, or empty to clear it.
   */
  replaceSearch?(search: string): void
  /**
   * Listen for navigation leaving the current page so a departing Settings
   * table releases its subscriptions before the next location is published.
   *
   * @param listener Called synchronously when navigation leaves the page.
   */
  onLeave?(listener: () => void): () => void
}

/** The settings mutation surface a settings view binds to. */
export interface HilosSettingsActions {
  /**
   * Create a custom value for a catalog setting, as a tracked action.
   *
   * @param key The setting key.
   * @param value The custom value to persist.
   */
  sendSettingAdd(key: string, value: string): ActionHandle
  /**
   * Update a persisted setting's value, as a tracked action.
   *
   * @param key The setting key.
   * @param value The new value.
   */
  sendSettingUpdate(key: string, value: string): ActionHandle
  /**
   * Delete an orphan setting (a key not in the catalog), as a tracked action.
   *
   * @param key The setting key.
   */
  sendSettingDelete(key: string): ActionHandle
  /**
   * Reset a catalog setting back to its catalog default, as a tracked action.
   * The stored row is removed, so the key reads as being on its default again.
   *
   * @param key The setting key.
   */
  sendSettingReset(key: string): ActionHandle
}

/** Read a row slot as an inline record, or undefined when it is not one. */
function recordSlot(slot: unknown): Record<string, unknown> | undefined {
  return typeof slot === 'object' && slot !== null && !Array.isArray(slot)
    ? (slot as Record<string, unknown>)
    : undefined
}

/** Narrow an unknown valueSource to the typed union, defaulting to orphan. */
function toValueSource(value: unknown): SettingValueSource {
  return VALUE_SOURCES.includes(value as SettingValueSource)
    ? (value as SettingValueSource)
    : 'orphan'
}

/** Read the choices the server supplied for the editor. */
function readValueOptions(payload: unknown): SettingValueOption[] | undefined {
  if (!Array.isArray(payload)) {
    return undefined
  }

  const options: SettingValueOption[] = []
  for (const entry of payload) {
    const option = recordSlot(entry)
    const value = option?.[VALUE_OPTION_VALUE_FIELD]
    const label = option?.[VALUE_OPTION_LABEL_FIELD]
    if (typeof value !== 'string' || typeof label !== 'string') {
      return undefined
    }
    options.push({ value, label })
  }
  return options
}

/**
 * Resolve one raw settings table row into its view-model. The catalog-merged
 * fields ride a single inline `settings` slot (no entity reference — a setting is
 * page-scoped, keyed by its key), so this reads the slot as a plain record.
 *
 * @param row The raw table row from the page-scoped table store.
 */
export function resolveHilosSettingRow(row: TableRow): HilosSettingRow {
  const slot = recordSlot(row.slots[SETTINGS_SLOT]) ?? {}
  const valueOptions = readValueOptions(slot[SETTING_VALUE_OPTIONS_FIELD])

  return {
    key: readString(slot, SETTING_KEY_FIELD) || String(row.rowKey),
    type: readString(slot, SETTING_TYPE_FIELD),
    value: readHideableStringOrNull(slot, SETTING_VALUE_FIELD),
    overrideValue: readHideableStringOrNull(slot, SETTING_OVERRIDE_VALUE_FIELD),
    defaultValue: readHideableStringOrNull(slot, SETTING_DEFAULT_VALUE_FIELD),
    defaultReferenceKey: readHideableStringOrNull(
      slot,
      SETTING_DEFAULT_REFERENCE_KEY_FIELD,
    ),
    valueSource: toValueSource(slot[SETTING_VALUE_SOURCE_FIELD]),
    resetDisabledReason: readHideableStringOrNull(
      slot,
      SETTING_RESET_DISABLED_REASON_FIELD,
    ),
    ...(valueOptions === undefined ? {} : { valueOptions }),
  }
}

/** A setting whose key is not in the catalog — the only deletable kind. */
export function isOrphanSetting(row: HilosSettingRow): boolean {
  return row.valueSource === 'orphan'
}

/**
 * A setting carrying a value of its own rather than sitting on its catalog
 * default — the question the screen actually asks, both to label the row's
 * button and to arm the edit dialog's custom-value switch.
 *
 * Reads the setting's value source rather than checking whether overrideValue
 * is non-null: for an admin both questions have the same answer (an override
 * and an orphan both carry a custom value), but for a viewer in the admin view
 * mode overrideValue is masked (`{"_hidden": true}`) while valueSource remains
 * visible.
 */
export function hasCustomValue(row: HilosSettingRow): boolean {
  return row.valueSource === 'override' || row.valueSource === 'orphan'
}

/** The settings table handle a settings view drives: the controller plus its mount lifecycle. */
export interface HilosSettingsTable {
  /** The server-windowed controller the view renders rows, descriptor, and pending from. */
  readonly controller: TableViewportController<HilosSettingRow>
  /** Bind the table to the connection and request the first window — call on mount. */
  start(): void
  /** Unbind from the connection — call on unmount. */
  dispose(): void
}

/** The columns of the settings table, in display order. */
const SETTINGS_COLUMNS: HilosTableColumnOf<HilosSettingRow>[] = [
  { key: SETTING_KEY_FIELD, label: 'Key', sortable: true },
  {
    key: SETTING_VALUE_FIELD,
    label: 'Value',
    sortable: true,
    // The cell names where the value comes from, and the key a reference points at.
    reads: [
      SETTING_TYPE_FIELD,
      SETTING_VALUE_SOURCE_FIELD,
      SETTING_DEFAULT_REFERENCE_KEY_FIELD,
    ],
  },
  {
    key: HILOS_TABLE_ACTIONS_KEY,
    label: '',
    headerClass: 'text-end',
    cellClass: 'text-end',
    // The buttons follow the override and the origin, and an unavailable reset tells the
    // server's reason; the edit dialog they open shows the catalog default beside the value
    // and merges against the live override.
    reads: [
      SETTING_OVERRIDE_VALUE_FIELD,
      SETTING_VALUE_SOURCE_FIELD,
      SETTING_TYPE_FIELD,
      SETTING_DEFAULT_VALUE_FIELD,
      SETTING_DEFAULT_REFERENCE_KEY_FIELD,
      SETTING_RESET_DISABLED_REASON_FIELD,
      SETTING_VALUE_OPTIONS_FIELD,
    ],
  },
]

/**
 * What the settings table declares about its frame. No title: the page heading
 * above already names it, and the table takes its accessible name from there.
 */
const SETTINGS_FRAME: HilosTableFrame = {
  search: { placeholder: 'Search settings…' },
  columns: SETTINGS_COLUMNS,
  rowHeight: { mode: 'content' },
  empty: {
    title: 'This project declares no settings',
    hint: 'Setting keys are declared in the project catalog in code. They cannot be added from this screen.',
  },
}

function normalizeSettingsSearch(value: string | undefined): string {
  return value !== undefined && value.trim() !== '' ? value : ''
}

function settingsSearchFilter(search: string): Record<string, unknown> {
  return search === '' ? {} : { search }
}

function isSettingsRoute(
  navigation: HilosSettingsNavigation | undefined,
): boolean {
  return (
    navigation?.currentRoute === undefined ||
    navigation.currentRoute.get().page === HilosPages.SETTINGS
  )
}

/** Adapt a same-subscription continuation after this owner updated its history search. */
class SettingsViewportController extends TableViewportController<HilosSettingRow> {
  private restoring = false

  constructor(
    options: ConstructorParameters<
      typeof TableViewportController<HilosSettingRow>
    >[0],
    private readonly navigation?: HilosSettingsNavigation,
  ) {
    super(options)
  }

  /** True while restoreWindow is adapting the opening filter before super.restoreWindow. */
  get isRestoring(): boolean {
    return this.restoring
  }

  /** Restore the original opening only when the retained search matches this route. */
  override restoreWindow(continuation: TableWindowContinuation): void {
    this.refuseInsideNotification('restoreWindow')
    if (this.navigation === undefined) {
      super.restoreWindow(continuation)
      return
    }
    if (!isSettingsRoute(this.navigation)) return
    if (this.navigation.currentSearch === undefined) {
      super.restoreWindow(continuation)
      return
    }
    const currentSearch =
      typeof continuation.current.filter['search'] === 'string'
        ? continuation.current.filter['search']
        : ''
    if (
      currentSearch !==
      normalizeSettingsSearch(this.navigation.currentSearch.get())
    ) {
      return
    }

    const seed = this.filter.get()
    const openingSearch =
      typeof continuation.opening.filter['search'] === 'string'
        ? continuation.opening.filter['search']
        : ''
    this.restoring = true
    try {
      this.initializeFilter(settingsSearchFilter(openingSearch))
      super.restoreWindow(continuation)
      if (!this.windowControlsAvailable.get()) {
        this.initializeFilter(seed)
      }
    } finally {
      this.restoring = false
    }
  }
}

/**
 * The server-windowed controller for the Hilos settings table: search, sort, and
 * paging change the viewport descriptor sent over the connection, and the backend
 * replies a window plus live deltas scoped to the table's (page, tableKey)
 * address. Rows resolve through {@link resolveHilosSettingRow}. The returned
 * handle's `start` binds the table to its address and requests the first window;
 * `dispose` unbinds it (the view calls them on mount / unmount).
 *
 * @param context The project context (connection and scope stores).
 * @param navigation Optional router slice for reading and updating history search.
 */
export function createHilosSettingsTable(
  context: HilosSettingsContext,
  navigation?: HilosSettingsNavigation,
): HilosSettingsTable {
  const controller = new SettingsViewportController(
    {
      resolve: resolveHilosSettingRow,
      sendViewport: (descriptor) =>
        context.connection.sendTableViewport(
          HilosPages.SETTINGS,
          SETTINGS_TABLE,
          descriptor,
        ),
      sendRendered: (rendered) =>
        context.connection.sendTableRendered(
          HilosPages.SETTINGS,
          SETTINGS_TABLE,
          rendered,
        ),
      sendFocus: (rowKey) =>
        context.connection.sendTableRowFocus(
          HilosPages.SETTINGS,
          SETTINGS_TABLE,
          rowKey,
        ),
      frame: SETTINGS_FRAME,
    },
    navigation,
  )
  const syncOpeningFilter = (): void => {
    if (!isSettingsRoute(navigation)) return
    controller.initializeFilter(
      settingsSearchFilter(
        normalizeSettingsSearch(navigation?.currentSearch?.get()),
      ),
    )
  }
  syncOpeningFilter()
  const teardown: Array<() => void> = []
  const dispose = (): void => {
    for (const off of teardown.splice(0)) {
      off()
    }
  }

  return {
    controller,
    start() {
      if (teardown.length > 0) return
      const scope = context.scopes.page()
      syncOpeningFilter()
      teardown.push(
        bindTableViewport(
          context.connection,
          context.scopes,
          { page: HilosPages.SETTINGS, tableKey: SETTINGS_TABLE },
          controller,
        ),
      )
      if (navigation === undefined) return
      if (context.scopes.page() !== scope) {
        dispose()
        return
      }
      const isActive = (): boolean =>
        context.scopes.page() === scope && isSettingsRoute(navigation)

      teardown.push(
        subscribeSignal(controller.search, () => {
          if (
            controller.isRestoring ||
            !controller.windowControlsAvailable.get() ||
            !isActive()
          ) {
            return
          }
          const current = controller.search.get()
          if (
            navigation.currentSearch === undefined ||
            normalizeSettingsSearch(navigation.currentSearch.get()) !== current
          ) {
            navigation.replaceSearch?.(current)
          }
        }),
      )
      if (navigation.currentSearch !== undefined) {
        const currentSearch = navigation.currentSearch
        teardown.push(
          subscribeSignal(currentSearch, () => {
            if (!isActive()) return
            const next = normalizeSettingsSearch(currentSearch.get())
            if (next === controller.search.get()) return
            if (!controller.windowControlsAvailable.get()) {
              controller.initializeFilter(settingsSearchFilter(next))
            } else {
              controller.setSearch(next)
            }
          }),
        )
      }
      teardown.push(
        subscribeSignal({ get: () => context.scopes.page() }, (current) => {
          if (current !== scope) dispose()
        }),
      )
      if (navigation.onLeave !== undefined) {
        teardown.push(
          navigation.onLeave(() => {
            dispose()
          }),
        )
      }
    },
    dispose,
  }
}

/**
 * The settings mutation surface: the add / update / delete / reset submits as
 * tracked actions over the lifecycle. Each returns an ActionHandle whose `done` resolves
 * on the backend's `::success` ack and rejects on `::fail` — the view closes the
 * dialog on success and surfaces the failure (authoritative-backend). The
 * committed row returns separately over the live settings table; own-change is
 * decided server-side now (the backend tags the echoed delta `own` for the author
 * connection), so this surface only dispatches and no longer marks rows.
 *
 * @param context The project context (the action lifecycle the actions dispatch over).
 */
export function createHilosSettingsActions(
  context: HilosSettingsContext,
): HilosSettingsActions {
  return {
    sendSettingAdd(key, value) {
      return context.actions.dispatch(SETTING_ADD_ACTION, {
        key,
        value,
      })
    },
    sendSettingUpdate(key, value) {
      return context.actions.dispatch(SETTING_UPDATE_ACTION, {
        key,
        value,
      })
    },
    sendSettingDelete(key) {
      return context.actions.dispatch(SETTING_DELETE_ACTION, { key })
    },
    sendSettingReset(key) {
      return context.actions.dispatch(SETTING_RESET_ACTION, { key })
    },
  }
}
