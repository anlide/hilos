import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { TableViewportController } from '@hilos/core/base'
import type { HilosTableFrame, TableViewportDescriptor } from '@hilos/core/base'

import HilosTableEmptyState from './HilosTableEmptyState.vue'

function makeController(
  frame: HilosTableFrame = { columns: [{ key: 'name', label: 'Name' }] },
): {
  controller: TableViewportController<unknown>
  sent: TableViewportDescriptor[]
} {
  const sent: TableViewportDescriptor[] = []
  const controller = new TableViewportController<unknown>({
    resolve: (raw) => ({ name: String(raw.slots['name']) }),
    sendViewport: (descriptor) => sent.push(descriptor),
    initialFilter: { channel: 'mail' },
    frame,
  })
  controller.ingestSubscriptionWindow(
    [],
    0,
    true,
    null,
    null,
    10,
    undefined,
    { channel: 'mail' },
    [],
  )

  return { controller, sent }
}

const FILTERED_FRAME: HilosTableFrame = {
  title: 'Deliveries',
  search: {},
  columns: [{ key: 'name', label: 'Name' }],
  filters: [
    {
      kind: 'select',
      key: 'status',
      label: 'Status',
      options: () => [{ value: 'failed', label: 'Failed' }],
    },
    { kind: 'date_range', fromKey: 'from', toKey: 'to', label: 'Period' },
    { kind: 'toggle', key: 'mine', label: 'Mine only', on: true },
  ],
}

describe('HilosTableEmptyState', () => {
  it('says the page own words and offers its main action', async () => {
    const press = vi.fn()
    const { controller } = makeController({
      title: 'Backups',
      columns: [{ key: 'name', label: 'Name' }],
      empty: {
        title: 'Nothing here yet',
        hint: 'Your first backup will show up here',
      },
      mainAction: { label: 'Create backup', press },
    })
    const wrapper = mount(HilosTableEmptyState, {
      props: { controller, kind: 'empty' },
    })

    const empty = wrapper.find('[data-id="hilos-table-empty"]')
    expect(empty.attributes('role')).toBe('status')
    expect(wrapper.find('[data-id="hilos-table-empty-title"]').text()).toBe(
      'Nothing here yet',
    )
    expect(wrapper.find('[data-id="hilos-table-empty-hint"]').text()).toBe(
      'Your first backup will show up here',
    )

    const action = wrapper.find('[data-id="hilos-table-empty-action"]')
    expect(action.text()).toBe('Create backup')
    await action.trigger('click')
    expect(press).toHaveBeenCalledTimes(1)
  })

  it('falls back to what the page passed in the slot when it declared no empty state', () => {
    const { controller } = makeController()
    const wrapper = mount(HilosTableEmptyState, {
      props: { controller, kind: 'empty' },
      slots: { default: () => h('span', { class: 'none-yet' }, 'No rows.') },
    })

    expect(wrapper.find('[data-id="hilos-table-empty"] .none-yet').text()).toBe(
      'No rows.',
    )
    expect(wrapper.find('[data-id="hilos-table-empty-title"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="hilos-table-empty-action"]').exists()).toBe(
      false,
    )
  })

  it('names the query and every active filter it found nothing for', async () => {
    const { controller } = makeController(FILTERED_FRAME)
    controller.setSearch('night')
    controller.setFilter('status', 'failed')
    controller.setFilters({ from: '2026-08-01', to: '2026-08-31' })
    controller.setFilter('mine', true)
    const wrapper = mount(HilosTableEmptyState, {
      props: { controller, kind: 'empty_filtered' },
    })

    const state = wrapper.find('[data-id="hilos-table-no-matches"]')
    expect(state.attributes('role')).toBe('status')
    expect(state.text()).toContain('Nothing found')
    expect(
      wrapper.find('[data-id="hilos-table-no-matches-terms"]').text(),
    ).toBe(
      'No rows match “night” · Status: Failed · Period: 2026-08-01 – 2026-08-31 · Mine only',
    )

    // A half-open range leaves the missing bound out of the sentence.
    controller.setFilters({ from: '', to: '2026-08-31' })
    await wrapper.vm.$nextTick()
    expect(
      wrapper.find('[data-id="hilos-table-no-matches-terms"]').text(),
    ).toContain('Period: until 2026-08-31')
    controller.setFilters({ from: '2026-08-01', to: '' })
    await wrapper.vm.$nextTick()
    expect(
      wrapper.find('[data-id="hilos-table-no-matches-terms"]').text(),
    ).toContain('Period: from 2026-08-01')
  })

  it.each([
    {
      direction: 'back only',
      totalCount: 21,
      pageIndex: 1,
      rowsBefore: 10,
      hasRowsBefore: true,
      hasRowsAfter: false,
      icon: 'bi-arrow-left-circle',
      buttonIds: ['hilos-table-empty-page-back'],
      actions: [
        {
          id: 'hilos-table-empty-page-back',
          label: 'Back to the rows',
          pageIndex: 0,
        },
      ],
    },
    {
      direction: 'forward only',
      totalCount: 21,
      pageIndex: 0,
      rowsBefore: 0,
      hasRowsBefore: false,
      hasRowsAfter: true,
      icon: 'bi-arrow-right-circle',
      buttonIds: ['hilos-table-empty-page-forward'],
      actions: [
        {
          id: 'hilos-table-empty-page-forward',
          label: 'Forward to the rows',
          pageIndex: 1,
        },
      ],
    },
    {
      direction: 'both ways',
      totalCount: 21,
      pageIndex: 1,
      rowsBefore: 10,
      hasRowsBefore: true,
      hasRowsAfter: true,
      icon: 'bi-arrow-left-right',
      buttonIds: [
        'hilos-table-empty-page-back',
        'hilos-table-empty-page-forward',
      ],
      actions: [
        {
          id: 'hilos-table-empty-page-back',
          label: 'Back to the rows',
          pageIndex: 0,
        },
        {
          id: 'hilos-table-empty-page-forward',
          label: 'Forward to the rows',
          pageIndex: 2,
        },
      ],
    },
    {
      direction: 'nowhere',
      totalCount: 10,
      pageIndex: 0,
      rowsBefore: 0,
      hasRowsBefore: false,
      hasRowsAfter: false,
      icon: 'bi-arrow-left-right',
      buttonIds: [],
      actions: [],
    },
  ] as const)(
    'shows the empty-page exits for $direction',
    async ({
      totalCount,
      pageIndex,
      rowsBefore,
      hasRowsBefore,
      hasRowsAfter,
      icon,
      buttonIds,
      actions,
    }) => {
      const { controller, sent } = makeController(FILTERED_FRAME)
      controller.ingestWindow(
        [{ rowKey: 'row-start', slots: {} }],
        totalCount,
        true,
        { id: 1 },
        { id: 1 },
        10,
        0,
        undefined,
        { hasRowsBefore: false, hasRowsAfter },
      )
      controller.setPage(pageIndex)
      const requestId = sent.at(-1)?.requestId
      controller.ingestWindow(
        [],
        totalCount,
        true,
        null,
        null,
        10,
        rowsBefore,
        requestId,
        { hasRowsBefore, hasRowsAfter },
      )
      const wrapper = mount(HilosTableEmptyState, {
        props: { controller, kind: 'empty_page' },
      })

      const state = wrapper.find('[data-id="hilos-table-empty-page"]')
      expect(state.attributes('role')).toBe('status')
      expect(state.text()).toContain('Nothing on this page')
      expect(state.text()).toContain(
        'These rows moved while the page was open.',
      )
      const stateIcon = state.find('i')
      expect(stateIcon.classes()).toContain(icon)
      expect(stateIcon.attributes('aria-hidden')).toBe('true')
      expect(
        state.findAll('button').map((button) => button.attributes('data-id')),
      ).toEqual(buttonIds)

      for (const action of actions) {
        if (actions.length > 1) controller.setPage(pageIndex)
        const button = state.find(`[data-id="${action.id}"]`)
        expect((button.element as HTMLButtonElement).disabled).toBe(false)
        expect(button.text()).toBe(action.label)
        await button.trigger('click')
        expect(sent.at(-1)).toMatchObject({
          pageIndex: action.pageIndex,
          anchor: null,
        })
      }
    },
  )

  it('says the list is unavailable when the server refused the window', () => {
    const { controller } = makeController()
    controller.ingestRefusal('internal_error')
    const wrapper = mount(HilosTableEmptyState, {
      props: { controller, kind: 'unavailable' },
    })

    const state = wrapper.find('[data-id="hilos-table-unavailable"]')
    expect(state.attributes('role')).toBe('status')
    expect(
      wrapper.find('[data-id="hilos-table-unavailable-title"]').text(),
    ).toBe('List unavailable')
    expect(
      wrapper.find('[data-id="hilos-table-unavailable-hint"]').text(),
    ).toBe(
      'The rows of this list could not be fetched. The rest of the page still works.',
    )
    expect(state.find('button').exists()).toBe(false)
  })

  it('resets the search and the filters back to the ones the table opened with', async () => {
    const { controller, sent } = makeController(FILTERED_FRAME)
    controller.setSearch('night')
    controller.setFilter('status', 'failed')
    const wrapper = mount(HilosTableEmptyState, {
      props: { controller, kind: 'empty_filtered' },
    })

    await wrapper
      .find('[data-id="hilos-table-no-matches-reset"]')
      .trigger('click')

    expect(sent.at(-1)?.filter).toEqual({ channel: 'mail' })
  })
})
