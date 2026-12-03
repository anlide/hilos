import { describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { HilosPages } from '@hilos/core/base'
import { CHANGE_LOG_TABLE_COPY } from '@hilos/core/admin/change-log'
import {
  BOT,
  SESSION,
  EVENT_MESSAGE,
  harness,
  router,
  mountOverview,
} from '../../../test/helpers/changeLogTable.js'

const customTrigger = {
  name: 'chat_bot_message_count',
  owner: 'custom',
  timing: 'AFTER',
  event: 'INSERT',
  table: 'event_message',
  writesTo: [{ table: 'bot', statement: 'UPDATE', columns: ['message_count'] }],
  validFromMigration: 183,
}

describe('HilosChangeLogTablePage', () => {
  it('draws Overview without any history bindings', async () => {
    const { wrapper } = await mountOverview()
    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(wrapper.get('h1').text()).toBe('bot')
    expect(wrapper.get('h1').classes()).toContain('font-monospace')
    expect(wrapper.get('h1').classes()).toContain('fs-5')
    expect(
      wrapper.get('[data-id="hilos-change-log-table-head-badges"]').text(),
    ).toBe('Project Journaled')
    expect(
      wrapper.get('[data-id="hilos-change-log-table-head-description"]').text(),
    ).toBe('Journaled since migration 071')
    const tiles = ['history', 'columns', 'triggers'].map((part) =>
      wrapper.get(`[data-id="hilos-change-log-table-link-${part}"]`),
    )
    expect(tiles.map((tile) => tile.attributes('href'))).toEqual([
      '/hilos/change-log/table/bot/history',
      '/hilos/change-log/table/bot/columns',
      '/hilos/change-log/table/bot/triggers',
    ])
    expect(tiles.map((tile) => tile.get('h2').text())).toEqual([
      'Changes in 24 hours',
      'Columns',
      'Triggers',
    ])
    expect(tiles.map((tile) => tile.get('.fs-4').text())).toEqual([
      '3',
      '5',
      '3',
    ])
    expect(tiles.map((tile) => tile.get('div.small').text())).toEqual([
      'Last change: —',
      'with value 2 · as fact 1 · noisy 1',
      'Service 3',
    ])
    expect(
      wrapper
        .find('[data-id="hilos-change-log-table-custom-writers"]')
        .exists(),
    ).toBe(false)
    expect(
      wrapper.find('[data-id="hilos-change-log-table-header"]').exists(),
    ).toBe(false)

    expect(
      document.querySelector('[data-id="hilos-viewport-table"]'),
    ).toBeNull()
    expect(
      document.querySelector('[data-id="hilos-change-log-table-columns"]'),
    ).toBeNull()
    expect(
      document.querySelector('[data-id="hilos-change-log-table-triggers"]'),
    ).toBeNull()
    expect(document.querySelector('[data-id="modal"]')).toBeNull()
  })

  it('counts both trigger owners and describes incoming custom writes', async () => {
    const h = harness({ ...BOT, triggers: [...BOT.triggers, customTrigger] })
    const { wrapper } = await mountOverview(h)
    const tile = wrapper.get('[data-id="hilos-change-log-table-link-triggers"]')
    expect(tile.text()).toMatch(/^Triggers\s*4\s*Service 3 · Custom 1$/)
    const note = wrapper.get(
      '[data-id="hilos-change-log-table-custom-writers"]',
    )
    expect(note.get('h2').text()).toBe(CHANGE_LOG_TABLE_COPY.customWritersTitle)
    expect(note.get('h2 i').attributes('aria-hidden')).toBe('true')
    expect(note.attributes('role')).toBeUndefined()
    expect(note.attributes('aria-live')).toBeUndefined()
    const writer = note.get('[data-id="hilos-change-log-table-custom-writer"]')
    expect(writer.text()).toBe(
      'chat_bot_message_count on event_message writes message_count',
    )
    expect(writer.findAll('code').map((part) => part.text())).toEqual([
      'chat_bot_message_count',
      'event_message',
      'message_count',
    ])
    expect(note.get('p:last-child').text()).toBe(
      `${CHANGE_LOG_TABLE_COPY.customWritersRule} ${CHANGE_LOG_TABLE_COPY.customWritersDelivery}`,
    )
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })

  it('describes each incoming trigger using only its declared writes', async () => {
    const h = harness({
      ...BOT,
      triggers: [
        {
          ...customTrigger,
          writesTo: [
            {
              table: 'bot',
              statement: 'UPDATE',
              columns: ['message_count', 'seen_at'],
            },
            { table: 'bot', statement: 'INSERT', columns: [] },
            { table: 'bot', statement: 'DELETE', columns: [] },
          ],
        },
        {
          ...customTrigger,
          name: 'project_cleanup',
          writesTo: [{ table: 'bot', statement: 'DELETE', columns: [] }],
        },
      ],
    })
    const { wrapper } = await mountOverview(h)
    expect(
      wrapper
        .findAll('[data-id="hilos-change-log-table-custom-writer"]')
        .map((writer) => writer.text()),
    ).toEqual([
      'chat_bot_message_count on event_message writes message_count, seen_at; inserts rows; deletes rows',
      'project_cleanup on event_message deletes rows',
    ])
  })

  it('draws an untracked table with two tabs and only the triggers tile', async () => {
    const h = harness({
      ...SESSION,
      triggers: [{ ...customTrigger, table: SESSION.name }],
    })
    const { wrapper } = await mountOverview(
      h,
      router({ tableId: 'hilos_session' }),
    )
    expect(wrapper.get('h1').text()).toBe('hilos_session')
    expect(
      wrapper
        .get('[data-id="hilos-change-log-table-head-badges"]')
        .findAll('span')
        .map((badge) => badge.text()),
    ).toEqual(['Framework', 'No journal label — not written'])
    expect(wrapper.text()).toContain(CHANGE_LOG_TABLE_COPY.untracked)
    expect(
      wrapper
        .findAll('[data-id^="hilos-change-log-table-link-"]')
        .map((link) => link.attributes('href')),
    ).toEqual(['/hilos/change-log/table/hilos_session/triggers'])
    expect(
      wrapper
        .findAll('[data-id^="hilos-page-tab-"]')
        .map((link) => link.text()),
    ).toEqual(['Overview', 'Triggers'])
    const tile = wrapper.get('[data-id="hilos-change-log-table-link-triggers"]')
    expect(tile.text()).toMatch(/^Triggers\s*1\s*Custom 1$/)
    expect(
      wrapper
        .find('[data-id="hilos-change-log-table-custom-writers"]')
        .exists(),
    ).toBe(false)
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })

  it('explains why an untracked custom trigger source still has a Triggers page', async () => {
    const { wrapper } = await mountOverview(
      harness(EVENT_MESSAGE),
      router({ tableId: EVENT_MESSAGE.name }),
    )
    expect(wrapper.get('h1').text()).toBe(EVENT_MESSAGE.name)
    expect(
      wrapper
        .get('[data-id="hilos-change-log-table-head-badges"]')
        .findAll('span')
        .map((badge) => badge.text()),
    ).toEqual(['Project', 'No journal label — not written'])
    expect(wrapper.findAll('p').map((paragraph) => paragraph.text())).toContain(
      `${CHANGE_LOG_TABLE_COPY.untracked} ${CHANGE_LOG_TABLE_COPY.untrackedTriggers}`,
    )
    expect(
      wrapper
        .findAll('[data-id^="hilos-change-log-table-link-"]')
        .map((link) => link.attributes('href')),
    ).toEqual(['/hilos/change-log/table/event_message/triggers'])
    expect(
      wrapper
        .findAll('[data-id^="hilos-page-tab-"]')
        .map((link) => link.text()),
    ).toEqual(['Overview', 'Triggers'])
  })

  it('draws no entity content when the section is damaged', async () => {
    const h = harness({ ...BOT, owner: 'nobody' })
    const { wrapper } = await mountOverview(h)
    expect(
      wrapper.find('[data-id="hilos-change-log-table-header"]').exists(),
    ).toBe(false)
    expect(wrapper.find('[data-id="hilos-viewport-table"]').exists()).toBe(
      false,
    )
    expect(
      wrapper.find('[data-id="hilos-change-log-table-head-badges"]').exists(),
    ).toBe(false)
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })
  it('keeps the total column count, combines facts and counts trigger columns with value', async () => {
    const h = harness({
      ...BOT,
      changesLast24h: 0,
      columns: [
        BOT.columns[0],
        BOT.columns[1],
        BOT.columns[3],
        { ...BOT.columns[3], name: 'photo', mode: 'binary' },
        { ...BOT.columns[3], name: 'token', mode: 'secret' },
        {
          ...BOT.columns[1],
          name: 'message_count',
          mode: 'trig',
          sqlType: 'int',
        },
      ],
    })
    const { wrapper } = await mountOverview(h)
    const columns = wrapper.get(
      '[data-id="hilos-change-log-table-link-columns"]',
    )
    expect(columns.get('.fs-4').text()).toBe('6')
    expect(columns.get('div.small').text()).toBe(
      'with value 2 · as fact 2 · secret 1',
    )
    expect(
      wrapper
        .get('[data-id="hilos-change-log-table-link-history"] .fs-4')
        .text(),
    ).toBe('0')
    expect(h.source.sent).toEqual([])
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
    expect(h.connection.sendTableViewport).not.toHaveBeenCalled()
  })

  it('uses the eligible server tabs for tiles even when a route is built', async () => {
    const h = harness()
    const { wrapper } = await mountOverview(h)
    h.context.scopes.page()!.data.set('pageTabs', [
      { page: HilosPages.CHANGE_LOG_TABLE, label: 'Overview' },
      { page: HilosPages.CHANGE_LOG_TABLE_TRIGGERS, label: 'Triggers' },
    ])
    await nextTick()
    expect(
      wrapper
        .findAll('[data-id^="hilos-change-log-table-link-"]')
        .map((link) => link.attributes('data-id')),
    ).toEqual(['hilos-change-log-table-link-triggers'])
  })
})
