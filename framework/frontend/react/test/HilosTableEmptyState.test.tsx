import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import { TableViewportController } from '@hilos/core/base'
import type { HilosTableFrame, TableViewportDescriptor } from '@hilos/core/base'

import { HilosTableEmptyState } from '../src/HilosTableEmptyState.js'

// The React port of vue/src/HilosTableEmptyState.test.ts, under the same case
// names, for the four worded states of the body of a table.

afterEach(() => cleanup())

function byId(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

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
  it('says the page own words and offers its main action', () => {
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
    render(<HilosTableEmptyState controller={controller} kind="empty" />)

    expect(byId('hilos-table-empty')?.getAttribute('role')).toBe('status')
    expect(byId('hilos-table-empty-title')?.textContent).toBe(
      'Nothing here yet',
    )
    expect(byId('hilos-table-empty-hint')?.textContent).toBe(
      'Your first backup will show up here',
    )

    const action = byId('hilos-table-empty-action')
    expect(action?.textContent).toBe('Create backup')
    fireEvent.click(action as HTMLElement)
    expect(press).toHaveBeenCalledTimes(1)
  })

  it('falls back to what the page passed in the slot when it declared no empty state', () => {
    const { controller } = makeController()
    render(
      <HilosTableEmptyState controller={controller} kind="empty">
        <span className="none-yet">No rows.</span>
      </HilosTableEmptyState>,
    )

    expect(
      document.querySelector('[data-id="hilos-table-empty"] .none-yet')
        ?.textContent,
    ).toBe('No rows.')
    expect(byId('hilos-table-empty-title')).toBeNull()
    expect(byId('hilos-table-empty-action')).toBeNull()
  })

  it('names the query and every active filter it found nothing for', () => {
    const { controller } = makeController(FILTERED_FRAME)
    controller.setSearch('night')
    controller.setFilter('status', 'failed')
    controller.setFilters({ from: '2026-08-01', to: '2026-08-31' })
    controller.setFilter('mine', true)
    render(
      <HilosTableEmptyState controller={controller} kind="empty_filtered" />,
    )

    const state = byId('hilos-table-no-matches')
    expect(state?.getAttribute('role')).toBe('status')
    expect(state?.textContent).toContain('Nothing found')
    expect(byId('hilos-table-no-matches-terms')?.textContent).toBe(
      'No rows match “night” · Status: Failed · Period: 2026-08-01 – 2026-08-31 · Mine only',
    )

    // A half-open range leaves the missing bound out of the sentence.
    act(() => controller.setFilters({ from: '', to: '2026-08-31' }))
    expect(byId('hilos-table-no-matches-terms')?.textContent).toContain(
      'Period: until 2026-08-31',
    )
    act(() => controller.setFilters({ from: '2026-08-01', to: '' }))
    expect(byId('hilos-table-no-matches-terms')?.textContent).toContain(
      'Period: from 2026-08-01',
    )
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
    ({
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
      render(<HilosTableEmptyState controller={controller} kind="empty_page" />)

      const state = byId('hilos-table-empty-page') as HTMLElement
      expect(state.getAttribute('role')).toBe('status')
      expect(state.textContent).toContain('Nothing on this page')
      expect(state.textContent).toContain(
        'These rows moved while the page was open.',
      )
      const stateIcon = state.querySelector('i')
      expect(stateIcon?.classList.contains(icon)).toBe(true)
      expect(stateIcon?.getAttribute('aria-hidden')).toBe('true')
      expect(
        Array.from(state.querySelectorAll('button'), (button) =>
          button.getAttribute('data-id'),
        ),
      ).toEqual(buttonIds)

      for (const action of actions) {
        if (actions.length > 1) controller.setPage(pageIndex)
        const button = byId(action.id) as HTMLButtonElement
        expect(button.disabled).toBe(false)
        expect(button.textContent?.trim()).toBe(action.label)
        fireEvent.click(button)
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
    render(<HilosTableEmptyState controller={controller} kind="unavailable" />)

    const state = byId('hilos-table-unavailable') as HTMLElement
    expect(state.getAttribute('role')).toBe('status')
    expect(byId('hilos-table-unavailable-title')?.textContent).toBe(
      'List unavailable',
    )
    expect(byId('hilos-table-unavailable-hint')?.textContent).toBe(
      'The rows of this list could not be fetched. The rest of the page still works.',
    )
    expect(state.querySelector('button')).toBeNull()
  })

  it('resets the search and the filters back to the ones the table opened with', () => {
    const { controller, sent } = makeController(FILTERED_FRAME)
    controller.setSearch('night')
    controller.setFilter('status', 'failed')
    render(
      <HilosTableEmptyState controller={controller} kind="empty_filtered" />,
    )

    act(() => {
      fireEvent.click(byId('hilos-table-no-matches-reset') as HTMLElement)
    })

    expect(sent.at(-1)?.filter).toEqual({ channel: 'mail' })
  })
})
