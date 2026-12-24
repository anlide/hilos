// The Angular port of vue/src/HilosTableEmptyState.test.ts, under the same case
// names the Vue reference and the React port run, for the four worded states of
// the body of a table. Every case mounts a host that binds the inputs and hands
// the page's own words over as a template, the way the table does.
import { Component } from '@angular/core'
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import { describe, expect, it, vi } from 'vitest'
import { TableViewportController } from '@hilos/core/base'
import type { HilosTableFrame, TableViewportDescriptor } from '@hilos/core/base'

import { HilosTableEmptyState } from '../src/HilosTableEmptyState.js'

/** A host binding the inputs the state reads, with the page's words as a template. */
@Component({
  selector: 'test-table-empty-state-host',
  imports: [HilosTableEmptyState],
  template: `
    <hilos-table-empty-state
      [controller]="controller"
      [kind]="kind"
      [fallback]="words"
    />
    <ng-template #words><span class="none-yet">No rows.</span></ng-template>
  `,
})
class EmptyStateHost {
  controller!: TableViewportController<unknown>
  kind: 'empty' | 'empty_filtered' | 'empty_page' | 'unavailable' = 'empty'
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

function mountState(
  controller: TableViewportController<unknown>,
  kind: 'empty' | 'empty_filtered' | 'empty_page' | 'unavailable',
): ComponentFixture<EmptyStateHost> {
  const fixture = TestBed.createComponent(EmptyStateHost)
  fixture.componentInstance.controller = controller
  fixture.componentInstance.kind = kind
  fixture.detectChanges()

  return fixture
}

function byId(
  fixture: ComponentFixture<unknown>,
  id: string,
): HTMLElement | null {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `[data-id="${id}"]`,
  )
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
    const fixture = mountState(controller, 'empty')

    expect(byId(fixture, 'hilos-table-empty')?.getAttribute('role')).toBe(
      'status',
    )
    expect(byId(fixture, 'hilos-table-empty-title')?.textContent?.trim()).toBe(
      'Nothing here yet',
    )
    expect(byId(fixture, 'hilos-table-empty-hint')?.textContent?.trim()).toBe(
      'Your first backup will show up here',
    )

    const action = byId(fixture, 'hilos-table-empty-action')
    expect(action?.textContent?.trim()).toBe('Create backup')
    action?.click()
    expect(press).toHaveBeenCalledTimes(1)
  })

  it('falls back to what the page passed in the slot when it declared no empty state', () => {
    const { controller } = makeController()
    const fixture = mountState(controller, 'empty')

    expect(
      (fixture.nativeElement as HTMLElement).querySelector(
        '[data-id="hilos-table-empty"] .none-yet',
      )?.textContent,
    ).toBe('No rows.')
    expect(byId(fixture, 'hilos-table-empty-title')).toBeNull()
    expect(byId(fixture, 'hilos-table-empty-action')).toBeNull()
  })

  it('names the query and every active filter it found nothing for', () => {
    const { controller } = makeController(FILTERED_FRAME)
    controller.setSearch('night')
    controller.setFilter('status', 'failed')
    controller.setFilters({ from: '2026-08-01', to: '2026-08-31' })
    controller.setFilter('mine', true)
    const fixture = mountState(controller, 'empty_filtered')

    const state = byId(fixture, 'hilos-table-no-matches')
    expect(state?.getAttribute('role')).toBe('status')
    expect(state?.textContent).toContain('Nothing found')
    expect(
      byId(fixture, 'hilos-table-no-matches-terms')?.textContent?.trim(),
    ).toBe(
      'No rows match “night” · Status: Failed · Period: 2026-08-01 – 2026-08-31 · Mine only',
    )

    // A half-open range leaves the missing bound out of the sentence.
    controller.setFilters({ from: '', to: '2026-08-31' })
    fixture.detectChanges()
    expect(
      byId(fixture, 'hilos-table-no-matches-terms')?.textContent,
    ).toContain('Period: until 2026-08-31')
    controller.setFilters({ from: '2026-08-01', to: '' })
    fixture.detectChanges()
    expect(
      byId(fixture, 'hilos-table-no-matches-terms')?.textContent,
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
      const fixture = mountState(controller, 'empty_page')

      const state = byId(fixture, 'hilos-table-empty-page') as HTMLElement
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
        const button = byId(fixture, action.id) as HTMLButtonElement
        expect(button.disabled).toBe(false)
        expect(button.textContent?.trim()).toBe(action.label)
        button.click()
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
    const fixture = mountState(controller, 'unavailable')

    const state = byId(fixture, 'hilos-table-unavailable')
    expect(state?.getAttribute('role')).toBe('status')
    expect(
      byId(fixture, 'hilos-table-unavailable-title')?.textContent?.trim(),
    ).toBe('List unavailable')
    expect(
      byId(fixture, 'hilos-table-unavailable-hint')?.textContent?.trim(),
    ).toBe(
      'The rows of this list could not be fetched. The rest of the page still works.',
    )
    expect(state?.querySelector('button')).toBeNull()
  })

  it('resets the search and the filters back to the ones the table opened with', () => {
    const { controller, sent } = makeController(FILTERED_FRAME)
    controller.setSearch('night')
    controller.setFilter('status', 'failed')
    const fixture = mountState(controller, 'empty_filtered')

    byId(fixture, 'hilos-table-no-matches-reset')?.click()

    expect(sent.at(-1)?.filter).toEqual({ channel: 'mail' })
  })
})
