import { describe, expect, it, vi } from 'vitest'

import {
  createHilosSettingsActions,
  createHilosSettingsTable,
  hasCustomValue,
  isOrphanSetting,
  resolveHilosSettingRow,
  type HilosSettingRow,
  type HilosSettingsContext,
  type HilosSettingsNavigation,
  type SettingValueSource,
} from '../../../src/admin/settings/hilosSettings.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../src/protocol/constants.js'
import {
  createHilosRouter,
  type HilosNavigationState,
  type NavigationEnvironment,
} from '../../../src/routing/HilosRouter.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import {
  HilosPages,
  HILOS_ROUTE_DECLARATIONS,
} from '../../../src/routing/hilosPages.js'
import { createPageRouter } from '../../../src/routing/PageRouter.js'
import { HIDDEN_VALUE, type Hideable } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal, subscribeSignal } from '../../../src/state/signal.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { createTableWindowServer } from '../../../src/testing/index.js'
import { Socket } from '../../status/fixtures.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { proveSettingsAction } from './settingsActionWireContract.js'

/** Build a settings table row whose inline `settings` slot carries the given fields. */
function settingsRow(
  rowKey: string,
  slot: Record<string, unknown> | undefined,
): TableRow {
  return { rowKey, slots: slot === undefined ? {} : { settings: slot } }
}

/** Build a resolved settings view-model with the given value source and override. */
function rowWithSource(
  valueSource: SettingValueSource,
  overrideValue: Hideable<string | null> = null,
): HilosSettingRow {
  return {
    key: 'k',
    type: 'string',
    value: 'v',
    overrideValue,
    defaultValue: null,
    defaultReferenceKey: null,
    valueSource,
    resetDisabledReason: null,
  }
}

describe('resolveHilosSettingRow', () => {
  it('maps every slot field onto the view-model', () => {
    const row = resolveHilosSettingRow(
      settingsRow('chat_bot_timeout_sec', {
        key: 'chat_bot_timeout_sec',
        type: 'float',
        value: '1.5',
        overrideValue: '1.5',
        defaultValue: '1.0',
        defaultReferenceKey: 'default_bot_timeout_sec',
        valueSource: 'reference',
        resetDisabledReason: 'Nothing to reset: a sentence of the server.',
      }),
    )

    expect(row).toEqual({
      key: 'chat_bot_timeout_sec',
      type: 'float',
      value: '1.5',
      overrideValue: '1.5',
      defaultValue: '1.0',
      defaultReferenceKey: 'default_bot_timeout_sec',
      valueSource: 'reference',
      resetDisabledReason: 'Nothing to reset: a sentence of the server.',
    })
  })

  it('keeps a null reset reason as null', () => {
    const row = resolveHilosSettingRow(
      settingsRow('k', {
        key: 'k',
        valueSource: 'override',
        resetDisabledReason: null,
      }),
    )

    expect(row.resetDisabledReason).toBeNull()
  })

  it('maps hidden mark values to the canonical HIDDEN_VALUE', () => {
    const row = resolveHilosSettingRow(
      settingsRow('chat_bot_timeout_sec', {
        key: 'chat_bot_timeout_sec',
        type: 'float',
        value: { _hidden: true },
        overrideValue: { _hidden: true },
        defaultValue: { _hidden: true },
        defaultReferenceKey: { _hidden: true },
        valueSource: 'override',
        resetDisabledReason: { _hidden: true },
      }),
    )

    expect(row.key).toBe('chat_bot_timeout_sec')
    expect(row.type).toBe('float')
    expect(row.value).toBe(HIDDEN_VALUE)
    expect(row.overrideValue).toBe(HIDDEN_VALUE)
    expect(row.defaultValue).toBe(HIDDEN_VALUE)
    expect(row.defaultReferenceKey).toBe(HIDDEN_VALUE)
    expect(row.valueSource).toBe('override')
    expect(row.resetDisabledReason).toBe(HIDDEN_VALUE)
  })

  it('falls back to the row key and orphan source when the slot is absent', () => {
    const row = resolveHilosSettingRow(settingsRow('stray_key', undefined))

    expect(row.key).toBe('stray_key')
    expect(row.type).toBe('')
    expect(row.value).toBeNull()
    expect(row.overrideValue).toBeNull()
    expect(row.defaultValue).toBeNull()
    expect(row.defaultReferenceKey).toBeNull()
    expect(row.valueSource).toBe('orphan')
    expect(row.resetDisabledReason).toBeNull()
  })

  it('narrows an unknown valueSource to orphan', () => {
    const row = resolveHilosSettingRow(
      settingsRow('weird', { key: 'weird', valueSource: 'not-a-source' }),
    )

    expect(row.valueSource).toBe('orphan')
  })
})

describe('isOrphanSetting', () => {
  it('is true only for an orphan source', () => {
    expect(isOrphanSetting(rowWithSource('orphan'))).toBe(true)
    expect(isOrphanSetting(rowWithSource('override'))).toBe(false)
    expect(isOrphanSetting(rowWithSource('default'))).toBe(false)
    expect(isOrphanSetting(rowWithSource('reference'))).toBe(false)
  })
})

describe('hasCustomValue', () => {
  it('reads the value source so a masked override still counts as custom', () => {
    expect(hasCustomValue(rowWithSource('override', 'mine'))).toBe(true)
    expect(hasCustomValue(rowWithSource('override', HIDDEN_VALUE))).toBe(true)
    expect(hasCustomValue(rowWithSource('orphan', 'mine'))).toBe(true)
    expect(hasCustomValue(rowWithSource('orphan', null))).toBe(true)
    expect(hasCustomValue(rowWithSource('default'))).toBe(false)
    expect(hasCustomValue(rowWithSource('reference'))).toBe(false)
  })
})

describe('createHilosSettingsTable', () => {
  it('shows the catalog empty message only for an unfiltered empty window', () => {
    const context = {
      connection: {
        sendTableViewport: () => undefined,
        sendTableRendered: () => true,
      },
      scopes: {},
      actions: {},
    } as unknown as HilosSettingsContext
    const { controller } = createHilosSettingsTable(context)

    expect(controller.frame.body.get()).toBe('loading')

    controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(controller.frame.body.get()).toBe('empty')
    expect(controller.frame.declaration.empty).toEqual({
      title: 'This project declares no settings',
      hint: 'Setting keys are declared in the project catalog in code. They cannot be added from this screen.',
    })
    expect(controller.frame.declaration.mainAction).toBeUndefined()

    controller.setSearch('missing setting')
    controller.ingestWindow([], 0, true, null, null, 10)

    expect(controller.frame.body.get()).toBe('empty_filtered')

    controller.setSearch('')
    controller.ingestWindow([], 0, true, null, null, 10)

    expect(controller.frame.body.get()).toBe('empty')
    controller.dispose()
  })

  it('asks for the reset reason with the row actions and follows it live', () => {
    const context = {
      connection: { sendTableViewport: () => undefined },
      scopes: {},
      actions: {},
    } as unknown as HilosSettingsContext
    const { controller } = createHilosSettingsTable(context)
    const reason =
      'This setting is on its default, so there is nothing to reset.'
    const slot = { key: 'k', type: 'string', value: 'v' }

    expect(
      controller.frame.columns.get().find((column) => column.key === 'actions')
        ?.reads,
    ).toContain('resetDisabledReason')

    controller.ingestWindow(
      [
        settingsRow('k', {
          ...slot,
          valueSource: 'default',
          resetDisabledReason: reason,
        }),
      ],
      1,
      true,
      null,
      null,
      10,
    )
    expect(controller.rows.get()[0]?.row?.resetDisabledReason).toBe(reason)

    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'k',
      row: settingsRow('k', {
        ...slot,
        valueSource: 'override',
        resetDisabledReason: null,
      }),
    })
    expect(controller.rows.get()[0]?.row?.resetDisabledReason).toBeNull()
    controller.dispose()
  })

  it('leaves row text height unconstrained and has no participating columns', () => {
    const context = {
      connection: { sendTableViewport: () => undefined },
      scopes: {},
      actions: {},
    } as unknown as HilosSettingsContext
    const { controller } = createHilosSettingsTable(context)

    expect(controller.frame.rowHeight.mode).toBe('content')
    expect(
      controller.frame.columns
        .get()
        .filter((column) => column.heightContent !== undefined),
    ).toEqual([])
    controller.dispose()
  })
})

describe('Settings history search navigation', () => {
  const pageRouter = createPageRouter(HILOS_ROUTE_DECLARATIONS)

  const allSettingRows: TableRow[] = [
    settingsRow('auth.session.ttl', {
      key: 'auth.session.ttl',
      type: 'integer',
      value: '3600',
      overrideValue: null,
      defaultValue: '3600',
      defaultReferenceKey: null,
      valueSource: 'default',
      resetDisabledReason: null,
    }),
    settingsRow('moderation.image.provider', {
      key: 'moderation.image.provider',
      type: 'string',
      value: 'openai',
      overrideValue: 'openai',
      defaultValue: 'local',
      defaultReferenceKey: null,
      valueSource: 'override',
      resetDisabledReason: null,
    }),
    settingsRow('moderation.text.provider', {
      key: 'moderation.text.provider',
      type: 'string',
      value: 'claude',
      overrideValue: 'claude',
      defaultValue: 'local',
      defaultReferenceKey: null,
      valueSource: 'override',
      resetDisabledReason: null,
    }),
  ]

  function settingsHarness(
    initialSearch = '',
    initialPath = '/hilos/settings',
  ) {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    const currentRoute = createSignal(pageRouter.match(initialPath))
    const currentSearch = createSignal(initialSearch)
    const replaced: string[] = []
    const replaceSearch = vi.fn((search: string) => {
      replaced.push(search)
      currentSearch.set(search.trim() === '' ? '' : search)
    })
    const navigation: HilosSettingsNavigation = {
      currentRoute,
      currentSearch,
      replaceSearch,
    }
    const windows = createTableWindowServer({
      page: HilosPages.SETTINGS,
      deliver: (frame) => {
        socket.emit('message', { data: JSON.stringify(frame) })
      },
      tables: {
        settings: (request) => {
          const query =
            typeof request?.filter['search'] === 'string'
              ? request.filter['search'].trim()
              : ''
          const rows =
            query === ''
              ? allSettingRows
              : allSettingRows.filter((row) =>
                  String(row.rowKey).includes(query),
                )
          return {
            rows,
            limit: 25,
            sort: [{ field: 'key', direction: 'asc' }],
          }
        },
      },
    })
    windows.hold()
    socket.send.mockImplementation((text: unknown) => {
      windows.receive(JSON.parse(String(text)))
    })

    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    pages.subscribe(HilosPages.SETTINGS)

    const context: HilosSettingsContext = {
      connection,
      scopes,
      actions: new ActionLifecycle(connection),
    }

    const pushColdPageResponse = (
      filter: Record<string, unknown> = {},
      rows: TableRow[] = allSettingRows,
    ) => {
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: HilosPages.SETTINGS,
        payload: {
          windows: {
            settings: {
              filter,
              sort: [{ field: 'key', direction: 'asc' }],
              rows,
              totalCount: rows.length,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: null,
              lastAnchor: null,
              limit: 25,
            },
          },
        },
      })
    }

    const cleanup = () => {
      pages.unsubscribe()
      connection.close()
    }

    return {
      context,
      connection,
      scopes,
      pages,
      socket,
      navigation,
      currentRoute,
      currentSearch,
      replaced,
      replaceSearch,
      windows,
      pushColdPageResponse,
      cleanup,
    }
  }

  it('rejects a cold unfiltered window without rendering its rows, sends one corrective request, and resets to empty', () => {
    const h = settingsHarness('moderation.')
    const table = createHilosSettingsTable(h.context, h.navigation)

    try {
      expect(table.controller.search.get()).toBe('moderation.')
      expect(table.controller.filter.get()).toEqual({ search: 'moderation.' })

      table.start()
      h.pushColdPageResponse()

      // Mismatched cold window is discarded without drawing its unfiltered rows.
      expect(table.controller.rows.get()).toEqual([])
      expect(table.controller.windowControlsAvailable.get()).toBe(true)
      expect(h.windows.requests).toHaveLength(1)
      expect(h.windows.requests[0]?.descriptor.filter).toEqual({
        search: 'moderation.',
      })
      expect(h.replaced).toEqual([])

      h.windows.answer()

      expect(table.controller.rows.get().map(({ row }) => row?.key)).toEqual([
        'moderation.image.provider',
        'moderation.text.provider',
      ])
      expect(table.controller.search.get()).toBe('moderation.')
      expect(h.replaced).toEqual([])

      // Reset returns to the empty initialFilter baseline and clears history search.
      table.controller.resetFilters()
      expect(table.controller.filter.get()).toEqual({})
      expect(table.controller.search.get()).toBe('')
      expect(h.replaced).toEqual([''])
      expect(h.windows.requests).toHaveLength(2)
      expect(h.windows.requests[1]?.descriptor.filter).toEqual({})

      h.windows.answer()
      expect(table.controller.rows.get().map(({ row }) => row?.key)).toEqual([
        'auth.session.ttl',
        'moderation.image.provider',
        'moderation.text.provider',
      ])
    } finally {
      table.dispose()
      h.cleanup()
    }
  })

  it('preserves exact non-trimmed search text and treats whitespace-only as unfiltered', () => {
    const spaced = settingsHarness(' moderation. ')
    const spacedTable = createHilosSettingsTable(
      spaced.context,
      spaced.navigation,
    )
    try {
      expect(spacedTable.controller.filter.get()).toEqual({
        search: ' moderation. ',
      })
      spacedTable.start()
      spaced.pushColdPageResponse()
      expect(spaced.windows.requests).toHaveLength(1)
      expect(spaced.windows.requests[0]?.descriptor.filter).toEqual({
        search: ' moderation. ',
      })
    } finally {
      spacedTable.dispose()
      spaced.cleanup()
    }

    const blank = settingsHarness('   ')
    const blankTable = createHilosSettingsTable(blank.context, blank.navigation)
    try {
      expect(blankTable.controller.filter.get()).toEqual({})
      blankTable.start()
      blank.pushColdPageResponse()
      expect(blank.windows.requests).toEqual([])
      expect(blankTable.controller.rows.get()).toHaveLength(3)
    } finally {
      blankTable.dispose()
      blank.cleanup()
    }
  })

  it('syncs setSearch and clear to replaceSearch and follows external currentSearch changes before and after metadata', () => {
    const h = settingsHarness('moderation.')
    const table = createHilosSettingsTable(h.context, h.navigation)

    try {
      // External change between construction and start updates the opening filter.
      h.currentSearch.set('auth.')
      table.start()
      expect(table.controller.filter.get()).toEqual({ search: 'auth.' })
      expect(h.windows.requests).toEqual([])
      expect(h.replaced).toEqual([])

      // External change after start before first window updates opening filter without sending.
      h.currentSearch.set('moderation.')
      expect(table.controller.filter.get()).toEqual({ search: 'moderation.' })
      expect(h.windows.requests).toEqual([])
      expect(h.replaced).toEqual([])

      // Deliver matching window so windowControlsAvailable becomes true.
      h.pushColdPageResponse({ search: 'moderation.' }, allSettingRows.slice(1))
      expect(table.controller.windowControlsAvailable.get()).toBe(true)
      expect(h.windows.requests).toEqual([])

      // User search updates replaceSearch once with no recursion or extra viewport.
      table.controller.setSearch('auth.')
      expect(h.replaced).toEqual(['auth.'])
      expect(h.currentSearch.get()).toBe('auth.')
      expect(h.windows.requests).toHaveLength(1)
      expect(h.windows.requests[0]?.descriptor.filter).toEqual({
        search: 'auth.',
      })
      h.windows.answer()

      // Clearing search notifies replaceSearch with empty string.
      table.controller.setSearch('')
      expect(h.replaced).toEqual(['auth.', ''])
      expect(h.currentSearch.get()).toBe('')
      expect(h.windows.requests).toHaveLength(2)
      expect(h.windows.requests[1]?.descriptor.filter).toEqual({})
      h.windows.answer()

      // External popstate change on /hilos/settings updates controller without calling replaceSearch.
      h.currentSearch.set('moderation.')
      expect(table.controller.search.get()).toBe('moderation.')
      expect(h.windows.requests).toHaveLength(3)
      expect(h.windows.requests[2]?.descriptor.filter).toEqual({
        search: 'moderation.',
      })
      expect(h.replaced).toEqual(['auth.', ''])
      h.windows.answer()

      // External popstate clearing search resets filter without calling replaceSearch.
      h.currentSearch.set('')
      expect(table.controller.search.get()).toBe('')
      expect(h.windows.requests).toHaveLength(4)
      expect(h.windows.requests[3]?.descriptor.filter).toEqual({})
      expect(h.replaced).toEqual(['auth.', ''])

      // Route away from Settings suppresses both directions.
      h.currentRoute.set(pageRouter.match('/hilos/integrations/secrets'))
      h.currentSearch.set('moderation.')
      expect(table.controller.search.get()).toBe('')
      table.controller.setSearch('auth.')
      expect(h.replaced).toEqual(['auth.', ''])
    } finally {
      table.dispose()
      h.cleanup()
    }
  })

  it('restores the retained current search across an access wait and rejects mismatched continuations', () => {
    const h = settingsHarness('moderation.')
    const first = createHilosSettingsTable(h.context, h.navigation)

    try {
      first.start()
      h.pushColdPageResponse({ search: 'moderation.' }, allSettingRows.slice(1))
      first.controller.setSearch('auth.')
      h.windows.answer()
      expect(h.currentSearch.get()).toBe('auth.')
      expect(h.replaced).toEqual(['auth.'])

      // Access re-decision retains the window continuation and re-opens the page scope.
      h.pages.awaitPageAnswer()

      // Replacement mount starts with currentSearch = 'auth.' while opening was 'moderation.'.
      const replacement = createHilosSettingsTable(h.context, h.navigation)
      try {
        h.pushColdPageResponse({ search: 'auth.' }, [allSettingRows[0]!])
        replacement.start()

        expect(replacement.controller.windowControlsAvailable.get()).toBe(true)
        expect(replacement.controller.filter.get()).toEqual({ search: 'auth.' })
        expect(
          replacement.controller.rows.get().map(({ row }) => row?.key),
        ).toEqual(['auth.session.ttl'])
        // No corrective request and no replaceSearch rewrite during restoration.
        expect(h.windows.requests).toHaveLength(1)
        expect(h.replaced).toEqual(['auth.'])

        // A foreign opening key or mismatched currentSearch is rejected and preserves seed.
        const retained = replacement.controller.retainWindow()!
        const mismatched = createHilosSettingsTable(h.context, {
          currentRoute: createSignal(pageRouter.match('/hilos/settings')),
          currentSearch: createSignal('moderation.'),
        })
        mismatched.controller.restoreWindow(retained)
        expect(mismatched.controller.windowControlsAvailable.get()).toBe(false)
        expect(mismatched.controller.filter.get()).toEqual({
          search: 'moderation.',
        })

        const wrongRoute = createHilosSettingsTable(h.context, {
          currentRoute: createSignal(pageRouter.match('/hilos')),
          currentSearch: createSignal('auth.'),
        })
        wrongRoute.controller.restoreWindow(retained)
        expect(wrongRoute.controller.windowControlsAvailable.get()).toBe(false)

        const foreignOpening = createHilosSettingsTable(h.context, {
          currentRoute: createSignal(pageRouter.match('/hilos/settings')),
          currentSearch: createSignal('auth.'),
        })
        foreignOpening.controller.restoreWindow({
          ...retained,
          opening: {
            ...retained.opening,
            filter: { ...retained.opening.filter, foreign: 'value' },
          },
        })
        expect(foreignOpening.controller.windowControlsAvailable.get()).toBe(
          false,
        )
        expect(foreignOpening.controller.filter.get()).toEqual({
          search: 'auth.',
        })

        // Calling restoreWindow from inside the table's own notification is refused.
        const notified = createHilosSettingsTable(h.context, {
          currentRoute: createSignal(pageRouter.match('/hilos/settings')),
          currentSearch: createSignal('auth.'),
        })
        let caught: unknown
        const stop = subscribeSignal(notified.controller.filter, () => {
          try {
            notified.controller.restoreWindow(retained)
          } catch (error) {
            caught = error
          }
        })
        notified.controller.initializeFilter({ search: 'moderation.' })
        stop()
        expect(caught).toBeInstanceOf(Error)
        expect((caught as Error).message).toContain(
          "restoreWindow is refused: it was called from inside this table's own notification",
        )
      } finally {
        replacement.dispose()
      }
    } finally {
      first.dispose()
      h.cleanup()
    }
  })

  it('releases navigation subscriptions when context.scopes.page() changes', () => {
    const h = settingsHarness('moderation.')
    const table = createHilosSettingsTable(h.context, h.navigation)

    try {
      table.start()
      h.pushColdPageResponse({ search: 'moderation.' }, allSettingRows.slice(1))

      // Leaving the Settings page opens another page scope.
      h.pages.subscribe(HilosPages.DASHBOARD)

      h.currentSearch.set('auth.')
      expect(table.controller.search.get()).toBe('moderation.')
      expect(h.windows.requests).toEqual([])

      table.controller.setSearch('other.')
      expect(h.replaced).toEqual([])
    } finally {
      table.dispose()
      h.cleanup()
    }
  })

  it('coordinates with HilosRouter across navigate, replaceSearch, popstate and departure without recursion', () => {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    let pathname = '/hilos/integrations/secrets'
    let historyState: unknown = null
    let popListener: (() => void) | null = null
    const triggerPop = (nextPath: string, nextState: unknown) => {
      pathname = nextPath
      historyState = nextState
      popListener?.()
    }
    const replacedStates: Array<HilosNavigationState | null | undefined> = []
    const env: NavigationEnvironment = {
      pathname: () => pathname,
      state: () => historyState,
      pushState: (next, state) => {
        pathname = next
        historyState = state ?? null
      },
      replaceState: (next, state) => {
        pathname = next
        historyState = state ?? null
        replacedStates.push(state)
      },
      onPopState: (listener) => {
        popListener = listener
        return () => {
          popListener = null
        }
      },
    }
    const navigator = createHilosRouter(pageRouter, pages, env)
    const windows = createTableWindowServer({
      page: HilosPages.SETTINGS,
      deliver: (frame) => {
        socket.emit('message', { data: JSON.stringify(frame) })
      },
      tables: {
        settings: (request) => {
          const query =
            typeof request?.filter['search'] === 'string'
              ? request.filter['search'].trim()
              : ''
          const rows =
            query === ''
              ? allSettingRows
              : allSettingRows.filter((row) =>
                  String(row.rowKey).includes(query),
                )
          return {
            rows,
            limit: 25,
            sort: [{ field: 'key', direction: 'asc' }],
          }
        },
      },
    })
    windows.hold()
    socket.send.mockImplementation((text: unknown) => {
      windows.receive(JSON.parse(String(text)))
    })

    const pushCold = () => {
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: HilosPages.SETTINGS,
        payload: {
          windows: {
            settings: {
              filter: {},
              sort: [{ field: 'key', direction: 'asc' }],
              rows: allSettingRows,
              totalCount: allSettingRows.length,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: null,
              lastAnchor: null,
              limit: 25,
            },
          },
        },
      })
    }

    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    navigator.start()

    const context: HilosSettingsContext = {
      connection,
      scopes,
      actions: new ActionLifecycle(connection),
    }

    navigator.navigate('/hilos/settings', { search: 'moderation.' })
    const first = createHilosSettingsTable(context, navigator)
    try {
      first.start()
      pushCold()
      expect(windows.requests).toHaveLength(1)
      expect(windows.requests[0]?.descriptor.filter).toEqual({
        search: 'moderation.',
      })
      windows.answer()
      expect(replacedStates).toEqual([])

      first.controller.setSearch('auth.')
      expect(historyState).toEqual({ search: 'auth.' })
      expect(navigator.currentSearch?.get()).toBe('auth.')
      expect(replacedStates).toEqual([{ search: 'auth.' }])
      expect(windows.requests).toHaveLength(2)
      windows.answer()

      first.controller.setSearch('')
      expect(historyState).toBeNull()
      expect(navigator.currentSearch?.get()).toBe('')
      expect(replacedStates).toEqual([{ search: 'auth.' }, null])
      expect(windows.requests).toHaveLength(3)
      windows.answer()

      // Popstate back to another Settings entry with search: 'moderation.'.
      // The departing table releases subscriptions on onLeave before location updates,
      // so it sends no extra table_viewport for the dying subscription.
      triggerPop('/hilos/settings', { search: 'moderation.' })
      expect(windows.requests).toHaveLength(3)

      const second = createHilosSettingsTable(context, navigator)
      try {
        second.start()
        pushCold()
        expect(windows.requests).toHaveLength(4)
        expect(windows.requests[3]?.descriptor.filter).toEqual({
          search: 'moderation.',
        })
        windows.answer()
        expect(second.controller.rows.get().map(({ row }) => row?.key)).toEqual(
          ['moderation.image.provider', 'moderation.text.provider'],
        )
        // Navigating to /hilos/settings with null state (e.g. menu click) releases
        // the departing table on onLeave without sending an extra table_viewport.
        navigator.navigate('/hilos/settings')
        expect(windows.requests).toHaveLength(4)

        const third = createHilosSettingsTable(context, navigator)
        try {
          third.start()
          pushCold()
          expect(windows.requests).toHaveLength(4)
          expect(
            third.controller.rows.get().map(({ row }) => row?.key),
          ).toEqual([
            'auth.session.ttl',
            'moderation.image.provider',
            'moderation.text.provider',
          ])
          // Leaving to Integrations releases subscriptions without rewriting history state.
          const countBeforeLeave = replacedStates.length
          navigator.navigate('/hilos/integrations/secrets')
          expect(replacedStates).toHaveLength(countBeforeLeave)
        } finally {
          third.dispose()
        }
      } finally {
        second.dispose()
      }
    } finally {
      first.dispose()
      navigator.stop()
      pages.unsubscribe()
      connection.close()
    }
  })

  it('does not rewrite history or re-enter initializeFilter before the first window arrives', () => {
    const h = settingsHarness('moderation.')
    const table = createHilosSettingsTable(h.context, h.navigation)

    try {
      table.start()
      expect(() =>
        table.controller.initializeFilter({ search: 'auth.' }),
      ).not.toThrow()
      expect(table.controller.filter.get()).toEqual({ search: 'auth.' })
      expect(table.controller.search.get()).toBe('auth.')
      expect(h.replaced).toEqual([])
      expect(h.windows.requests).toEqual([])

      // Synchronizing currentSearch to the already-initialized value during a
      // notification before the first window must not re-enter initializeFilter.
      let reenteredError: unknown
      const stop = subscribeSignal(table.controller.search, () => {
        try {
          h.currentSearch.set(table.controller.search.get())
        } catch (error) {
          reenteredError = error
        }
      })
      try {
        table.controller.initializeFilter({ search: 'session.' })
      } finally {
        stop()
      }
      expect(reenteredError).toBeUndefined()
      expect(table.controller.search.get()).toBe('session.')
      expect(h.replaced).toEqual([])
      expect(h.windows.requests).toEqual([])
    } finally {
      table.dispose()
      h.cleanup()
    }
  })
})

describe('Settings wire contracts', () => {
  const key = 'example_integer'
  const orphan = 'retired_label'
  const saved = 'Setting "example_integer" saved.'
  const wrongType =
    "Setting 'example_integer' takes a whole number; 'many' is not one"

  it('sends an add and settles a save or a value refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_add.json'),
      'setting_add',
      {
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingAdd(key, 'many'),
          outcome: { refusal: wrongType },
        },
        saved: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingAdd(key, '7'),
          outcome: { message: saved },
        },
      },
    )
  })

  it('sends an update and settles a save or a value refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_update.json'),
      'setting_update',
      {
        saved: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingUpdate(key, '12'),
          outcome: { message: saved },
        },
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingUpdate(key, 'many'),
          outcome: { refusal: wrongType },
        },
      },
    )
  })

  it('sends a delete and settles a silent success or a catalog refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_delete.json'),
      'setting_delete',
      {
        deleted: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingDelete(orphan),
          outcome: { message: undefined },
        },
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingDelete(key),
          outcome: {
            refusal: 'Only orphan settings (not in catalog) can be deleted',
          },
        },
      },
    )
  })

  it('sends a reset and settles a return to default or an orphan refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_reset.json'),
      'setting_reset',
      {
        reset: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingReset(key),
          outcome: {
            message: 'Setting "example_integer" is back to its default.',
          },
        },
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingReset(orphan),
          outcome: {
            refusal:
              "Setting 'retired_label' is an orphan and has no catalog default to reset to",
          },
        },
      },
    )
  })

  it('reads the Settings page identity and initial settings table', async () => {
    await readWireContract('page/hilos_settings.json').prove({
      subscribed: (sample) => {
        const socket = new Socket()
        const connection = new HilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
          projectSchemas: PAGE_SIGNAL_SCHEMAS,
        })
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const table = createHilosSettingsTable({
          connection,
          scopes,
          actions: new ActionLifecycle(connection),
        })

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(HilosPages.SETTINGS)
          socket.emit('message', { data: sample.text })
          table.start()

          expect(pageIdentity(scopes).get()).toMatchObject({
            label: 'Settings',
            breadcrumb: [
              { page: HilosPages.DASHBOARD, label: 'Hilos' },
              { page: HilosPages.SETTINGS, label: 'Settings' },
            ],
          })
          const valueOptions = [
            { value: 'local', label: 'Local (Ollama)' },
            { value: 'external', label: 'OpenAI-compatible service' },
            { value: 'openai', label: 'OpenAI' },
            { value: 'claude', label: 'Claude' },
          ]
          const rows = table.controller.rows.get().map(({ row }) => row)
          expect(rows).toEqual([
            {
              key,
              type: 'integer',
              value: '7',
              overrideValue: '7',
              defaultValue: '3',
              defaultReferenceKey: null,
              valueSource: 'override',
              resetDisabledReason: null,
            },
            {
              key: 'moderation.image.provider',
              type: 'string',
              value: 'claude',
              overrideValue: 'claude',
              defaultValue: 'local',
              defaultReferenceKey: null,
              valueSource: 'override',
              resetDisabledReason: null,
              valueOptions,
            },
            {
              key: 'moderation.text.provider',
              type: 'string',
              value: 'local',
              overrideValue: null,
              defaultValue: 'local',
              defaultReferenceKey: null,
              valueSource: 'default',
              resetDisabledReason:
                'This setting already uses its default value, so there is no override to reset.',
              valueOptions,
            },
          ])
          expect(rows[0]).not.toHaveProperty('valueOptions')

          const imageKey = 'moderation.image.provider'
          socket.emit('message', {
            data: JSON.stringify({
              type: 'table_viewport_delta',
              data: {
                page: HilosPages.SETTINGS,
                tableKey: 'settings',
                kind: 'row_updated',
                rowKey: imageKey,
                row: settingsRow(imageKey, {
                  ...rows[1],
                  value: 'openai',
                  overrideValue: 'openai',
                }),
              },
            }),
          })
          expect(table.controller.rows.get()[1]?.row).toEqual({
            ...rows[1],
            value: 'openai',
            overrideValue: 'openai',
            valueOptions,
          })
        } finally {
          table.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
