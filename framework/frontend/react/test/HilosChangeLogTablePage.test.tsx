import { afterEach, describe, expect, it } from 'vitest'
import { act, cleanup, screen, within } from '@testing-library/react'
import {
  CHANGE_LOG_TABLE_COPY,
  CHANGE_LOG_TABLE_SECTION,
  CHANGE_LOG_TABLES_UNTRACKED_NOTE,
} from '@hilos/core/admin/change-log'
import {
  HilosPages,
  bindAdminAccess,
  bindSessionScope,
  hilosAdminAccess,
} from '@hilos/core/base'

import {
  BOT,
  CUSTOM_TRIGGER,
  TABLE_TABS,
  TRIGGER_WRITTEN_COLUMN,
  UNTRACKED_TRIGGER_SOURCE,
  answerTable,
  mountTable as mountOverview,
  tableHarness,
  tableRouter,
  updateTable,
} from './helpers/changeLogTable.js'

const releases: (() => void)[] = []

function element(id: string, root: ParentNode = document): HTMLElement {
  const found = root.querySelector(`[data-id="${id}"]`)
  expect(found).not.toBeNull()
  return found as HTMLElement
}

function text(node: Element): string {
  return (node.textContent ?? '').replace(/\s+/g, ' ').trim()
}

describe('HilosChangeLogTablePage', () => {
  afterEach(() => {
    cleanup()
    for (const release of releases.splice(0)) release()
  })

  it('draws Overview with its entity head and three linked summaries without bindings', () => {
    const h = tableHarness()
    const { container } = mountOverview(h)
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1)
    expect(screen.getByRole('heading', { level: 1, name: 'bot' })).toBeTruthy()
    expect(
      Array.from(
        element('hilos-change-log-table-head-badges', container).children,
        text,
      ),
    ).toEqual(['Project', CHANGE_LOG_TABLE_COPY.journaled])
    expect(
      text(element('hilos-change-log-table-head-description', container)),
    ).toBe('Journaled since migration 071')
    const tiles = ['history', 'columns', 'triggers'].map((part) =>
      element(`hilos-change-log-table-link-${part}`, container),
    )
    expect(
      tiles.map((tile) => [tile.tagName, tile.getAttribute('href')]),
    ).toEqual([
      ['A', '/hilos/change-log/table/bot/history'],
      ['A', '/hilos/change-log/table/bot/columns'],
      ['A', '/hilos/change-log/table/bot/triggers'],
    ])
    expect(
      tiles.map(
        (tile) => within(tile).getByRole('heading', { level: 2 }).textContent,
      ),
    ).toEqual(['Changes in 24 hours', 'Columns', 'Triggers'])
    for (const [index, count, summary] of [
      [0, '3', 'Last change: —'],
      [1, '5', 'with value 2 · as fact 1 · noisy 1'],
      [2, '3', 'Service 3'],
    ] as const) {
      expect(within(tiles[index]).getByText(count)).toBeTruthy()
      expect(within(tiles[index]).getByText(summary)).toBeTruthy()
    }
    for (const icon of container.querySelectorAll('i'))
      expect(icon.closest('[aria-hidden="true"]')).not.toBeNull()
    for (const id of [
      'hilos-change-log-table-header',
      'hilos-viewport-table',
      'hilos-change-log-table-columns',
      'hilos-change-log-table-triggers',
      'modal',
    ])
      expect(document.querySelector(`[data-id="${id}"]`)).toBeNull()
    expect(h.source.sendAction).not.toHaveBeenCalled()
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
    expect(h.connection.sendTableViewport).not.toHaveBeenCalled()
    expect(h.connection.on).not.toHaveBeenCalled()
  })

  it('keeps the total column count, combines facts and omits zero modes', () => {
    const h = tableHarness({
      ...BOT,
      changesLast24h: 0,
      columns: [
        BOT.columns[0],
        BOT.columns[3],
        { ...BOT.columns[3], name: 'photo', mode: 'binary' },
        { ...BOT.columns[3], name: 'token', mode: 'secret' },
      ],
    })
    const { container } = mountOverview(h)
    const columns = element('hilos-change-log-table-link-columns', container)
    expect(within(columns).getByText('4')).toBeTruthy()
    expect(within(columns).getByText('as fact 2 · secret 1')).toBeTruthy()
    expect(
      within(
        element('hilos-change-log-table-link-history', container),
      ).getByText('0'),
    ).toBeTruthy()
    updateTable(h, { ...BOT, changesLast24h: null, columns: [] })
    expect(within(columns).getByText('0')).toBeTruthy()
    expect(
      within(
        element('hilos-change-log-table-link-history', container),
      ).getByText('—'),
    ).toBeTruthy()
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
    expect(h.source.sendAction).not.toHaveBeenCalled()
  })

  it('uses only eligible server tabs for tiles even when other routes are built', () => {
    const h = tableHarness()
    const { container } = mountOverview(h)
    act(() => h.scope.data.set('pageTabs', [TABLE_TABS[0], TABLE_TABS[2]]))
    expect(
      Array.from(
        container.querySelectorAll('[data-id^="hilos-change-log-table-link-"]'),
        (tile) => tile.getAttribute('data-id'),
      ),
    ).toEqual(['hilos-change-log-table-link-triggers'])
    const tabs = screen.getByRole('navigation', { name: 'Table pages' })
    expect(
      within(tabs)
        .getAllByRole('link')
        .map((link) => link.textContent),
    ).toEqual(['Overview', 'Triggers'])
  })

  it('omits links to unbuilt pages and hides the row when only Overview remains', () => {
    const h = tableHarness()
    const r = tableRouter(h, { tableId: 'bot' }, [
      HilosPages.CHANGE_LOG_TABLE_COLUMNS,
      HilosPages.CHANGE_LOG_TABLE_TRIGGERS,
      HilosPages.CHANGE_LOG_TABLE_HISTORY,
    ])
    const { container } = mountOverview(h, r)
    expect(screen.getByRole('heading', { name: 'bot', level: 1 })).toBeTruthy()
    expect(screen.queryByRole('navigation', { name: 'Table pages' })).toBeNull()
    expect(
      container.querySelectorAll('[data-id^="hilos-change-log-table-link-"]'),
    ).toHaveLength(0)
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })

  it('counts both trigger owners and describes only incoming writes to this table', () => {
    const attached = {
      ...CUSTOM_TRIGGER,
      name: 'bot_summary',
      table: 'bot',
      writesTo: [{ table: 'bot_summary', statement: 'INSERT', columns: [] }],
    }
    const h = tableHarness({
      ...BOT,
      columns: [...BOT.columns, TRIGGER_WRITTEN_COLUMN],
      triggers: [
        ...BOT.triggers,
        attached,
        {
          ...CUSTOM_TRIGGER,
          writesTo: [
            ...CUSTOM_TRIGGER.writesTo,
            { table: 'bot', statement: 'INSERT', columns: [] },
            { table: 'bot', statement: 'DELETE', columns: [] },
            { table: 'queue', statement: 'UPDATE', columns: ['priority'] },
          ],
        },
      ],
    })
    mountOverview(h)
    const tile = within(element('hilos-change-log-table-link-triggers'))
    expect(tile.getByText('5')).toBeTruthy()
    expect(tile.getByText('Service 3 · Custom 2')).toBeTruthy()
    expect(
      within(element('hilos-change-log-table-link-columns')).getByText(
        'with value 3 · as fact 1 · noisy 1',
      ),
    ).toBeTruthy()
    const note = element('hilos-change-log-table-custom-writers')
    const heading = within(note).getByRole('heading', {
      level: 2,
      name: CHANGE_LOG_TABLE_COPY.customWritersTitle,
    })
    expect(heading.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(note.hasAttribute('role')).toBe(false)
    expect(note.hasAttribute('aria-live')).toBe(false)
    const writers = note.querySelectorAll(
      '[data-id="hilos-change-log-table-custom-writer"]',
    )
    expect(Array.from(writers, text)).toEqual([
      'chat_bot_message_count on event_message writes message_count; inserts rows; deletes rows',
    ])
    expect(Array.from(writers[0]!.querySelectorAll('code'), text)).toEqual([
      'chat_bot_message_count',
      'event_message',
      'message_count',
    ])
    expect(text(note.lastElementChild!)).toBe(
      `${CHANGE_LOG_TABLE_COPY.customWritersRule} ${CHANGE_LOG_TABLE_COPY.customWritersDelivery}`,
    )
    updateTable(h, { ...BOT, triggers: [...BOT.triggers, attached] })
    expect(
      screen.queryByRole('heading', {
        name: CHANGE_LOG_TABLE_COPY.customWritersTitle,
      }),
    ).toBeNull()
    expect(tile.getByText('Service 3 · Custom 1')).toBeTruthy()
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })

  it('draws an untracked table with its explanation, two tabs and only the triggers tile', () => {
    const h = tableHarness(UNTRACKED_TRIGGER_SOURCE)
    const { container } = mountOverview(
      h,
      tableRouter(h, { tableId: UNTRACKED_TRIGGER_SOURCE.name }),
    )
    expect(
      screen.getByRole('heading', { name: 'event_message', level: 1 }),
    ).toBeTruthy()
    expect(
      Array.from(
        element('hilos-change-log-table-head-badges', container).children,
        text,
      ),
    ).toEqual(['Project', CHANGE_LOG_TABLES_UNTRACKED_NOTE])
    expect(
      text(element('hilos-change-log-table-head-description', container)),
    ).toBe(CHANGE_LOG_TABLE_COPY.untracked)
    expect(
      screen.getByText(
        `${CHANGE_LOG_TABLE_COPY.untracked} ${CHANGE_LOG_TABLE_COPY.untrackedTriggers}`,
      ),
    ).toBeTruthy()
    expect(
      Array.from(
        container.querySelectorAll('[data-id^="hilos-change-log-table-link-"]'),
        (link) => link.getAttribute('href'),
      ),
    ).toEqual(['/hilos/change-log/table/event_message/triggers'])
    const tile = within(
      element('hilos-change-log-table-link-triggers', container),
    )
    expect(tile.getByText('1')).toBeTruthy()
    expect(tile.getByText('Custom 1')).toBeTruthy()
    updateTable(h, { ...UNTRACKED_TRIGGER_SOURCE, triggers: [] })
    expect(tile.getByText('0')).toBeTruthy()
    expect(tile.getByText('—')).toBeTruthy()
    const tabs = screen.getByRole('navigation', { name: 'Table pages' })
    expect(
      within(tabs)
        .getAllByRole('link')
        .map((link) => link.textContent),
    ).toEqual(['Overview', 'Triggers'])
    for (const zone of [
      'hilos-change-log-table-columns',
      'hilos-change-log-table-triggers',
      'hilos-viewport-table',
    ]) {
      expect(container.querySelector(`[data-id="${zone}"]`)).toBeNull()
    }
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
    expect(h.connection.on).not.toHaveBeenCalled()
  })

  it('draws no entity content when the section is damaged', () => {
    const h = tableHarness({ ...BOT, owner: 'nobody' })
    const { container } = mountOverview(h)
    for (const id of [
      'hilos-change-log-table-header',
      'hilos-change-log-table-head-badges',
      'hilos-viewport-table',
    ])
      expect(container.querySelector(`[data-id="${id}"]`)).toBeNull()
    expect(
      container.querySelectorAll('[data-id^="hilos-change-log-table-link-"]'),
    ).toHaveLength(0)
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
    expect(h.connection.on).not.toHaveBeenCalled()
  })

  it.each(['full', 'view'] as const)(
    'keeps %s metadata visible on Overview without history bindings',
    (access) => {
      const h = tableHarness()
      bindSessionScope(h.context.connection, h.context.scopes)
      releases.push(bindAdminAccess(h.context.scopes))
      h.emit('projectSignal', {
        type: 'handshake_response',
        data: {
          entities: {
            currentUser: { id: 9, name: 'Ada', admin: access === 'full' },
          },
          data: { adminViewMode: true },
        },
      })
      expect(hilosAdminAccess.get()).toBe(access)
      const section = h.context.scopes
        .pageDataSignal(CHANGE_LOG_TABLE_SECTION)
        .get()
      answerTable(
        h.context.scopes.openPage(HilosPages.CHANGE_LOG_TABLE),
        section,
      )
      const { container } = mountOverview(h)
      expect(
        screen.getByRole('heading', { name: 'bot', level: 1 }),
      ).toBeTruthy()
      expect(container.textContent).not.toContain('Ada')
      expect(
        document.querySelector('[data-id="hilos-viewport-table"]'),
      ).toBeNull()
      expect(document.querySelector('[data-id="modal"]')).toBeNull()
      expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
      expect(h.source.sendAction).not.toHaveBeenCalled()
    },
  )
})
