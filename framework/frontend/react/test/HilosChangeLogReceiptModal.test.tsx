import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  act,
  cleanup,
  fireEvent,
  isInaccessible,
  render,
  screen,
  within,
} from '@testing-library/react'
import { StrictMode } from 'react'
import { HilosPages, createSignal } from '@hilos/core/base'
import * as core from '@hilos/core/base'
import { bindTimeZoneState, hilosReaderDisplay } from '@hilos/core/base'
import type {
  HilosChangeLogEntry,
  HilosChangeLogReceiptDialog,
  HilosChangeLogReceiptHeader,
  HilosChangeLogReceiptReader,
} from '@hilos/core/admin/change-log'
import type { HilosRouter, PageRouteMatch } from '@hilos/core/base'
import type {
  HilosConnection,
  ProjectSignal,
  ReadonlySignal,
} from '@hilos/core/base'

import { HilosChangeLogReceiptModal } from '../src/admin/changeLog/HilosChangeLogReceiptModal.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'
import { readerMomentText } from '../../test-support/readerMomentText.js'
import { TRIGGER_FIELD_CHANGES } from './helpers/changeLogTable.js'

function header(
  overrides: Partial<HilosChangeLogReceiptHeader> = {},
): HilosChangeLogReceiptHeader {
  return {
    receiptId: 7,
    createdAt: '2026-10-09T10:11:12.123Z',
    actorId: 3,
    actorLabel: 'Ada',
    actorDeleted: false,
    subjectId: null,
    subjectLabel: null,
    subjectDeleted: false,
    sessionId: 5,
    channel: 'web',
    source: 'hilos_app_bots',
    action: 'bot.update',
    agent: 'library',
    entryCount: 1,
    ...overrides,
  }
}

function entry(
  overrides: Partial<HilosChangeLogEntry> = {},
): HilosChangeLogEntry {
  return {
    entryId: 11,
    receiptId: 7,
    archivedReceiptMonth: null,
    createdAt: '2026-10-09T10:11:12.123Z',
    table: 'bot',
    recordKey: [3],
    mutation: 'update',
    changes: [],
    ...overrides,
  }
}

function dialog(
  entries = [entry()],
  receiptHeader = header(),
): HilosChangeLogReceiptDialog {
  return {
    kind: 'receipt',
    receiptId: 7,
    header: receiptHeader,
    entries,
    busyInitial: false,
    busyMore: false,
    refusal: null,
    outcome: null,
    nextAfterEntryId: null,
    expanded: false,
  }
}

/** The real zone binding consumes these connection events, as at boot. */
function zoneConnection() {
  const listeners = new Map<string, Set<(signal: ProjectSignal) => void>>()
  return {
    projectTimeZone: 'UTC',
    on(event: string, listener: (signal: ProjectSignal) => void) {
      const eventListeners = listeners.get(event) ?? new Set()
      eventListeners.add(listener)
      listeners.set(event, eventListeners)
      return () => eventListeners.delete(listener)
    },
    receive(timeZone: string | null) {
      for (const listener of listeners.get('projectSignal') ?? []) {
        listener({
          type: 'handshake_response',
          data: { entities: { currentUser: { id: 1, timeZone } } },
        } as ProjectSignal)
      }
    },
    listenerCount() {
      return [...listeners.values()].reduce(
        (count, eventListeners) => count + eventListeners.size,
        0,
      )
    },
  }
}

/** A navigator whose route map gives the Tracked table page an address only when built. */
function router(tableBuilt: boolean): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.CHANGE_LOG,
      params: {},
      admin: true,
    }),
    currentPath: createSignal('/hilos/change-log'),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    resolvePath: vi.fn((page: string, params: Record<string, string> = {}) =>
      tableBuilt && page === HilosPages.CHANGE_LOG_TABLE_HISTORY
        ? `/hilos/change-log/table/${encodeURIComponent(params.tableId ?? '')}/history/${encodeURIComponent(params.record ?? '')}`
        : undefined,
    ),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

/**
 * Draw the modal over a stub reader, inside a navigator when one is given.
 *
 * @param value The snapshot the modal shows.
 * @param navigator The navigator in context, if any.
 */
function mountModal(
  value: HilosChangeLogReceiptDialog,
  navigator?: HilosRouter,
) {
  const reader: HilosChangeLogReceiptReader = {
    dialog: createSignal(value),
    openReceipt: vi.fn(async () => {}),
    openEntry: vi.fn(async () => {}),
    more: vi.fn(async () => {}),
    retry: vi.fn(async () => {}),
    collapse: vi.fn(),
    close: vi.fn(),
    dispose: vi.fn(),
  }
  function tree(snapshot: HilosChangeLogReceiptDialog) {
    const modal = (
      <HilosChangeLogReceiptModal dialog={snapshot} reader={reader} />
    )
    return navigator ? (
      <HilosRouterContext.Provider value={navigator}>
        {modal}
      </HilosRouterContext.Provider>
    ) : (
      modal
    )
  }
  const { rerender } = render(tree(value))
  return {
    detail: document.querySelector(
      '[data-id="hilos-change-log-detail"]',
    ) as HTMLElement,
    reader,
    update: (snapshot: HilosChangeLogReceiptDialog) => rerender(tree(snapshot)),
  }
}

describe('HilosChangeLogReceiptModal', () => {
  // The modal is portalled to the document body, so a modal left mounted would
  // stay there for the next case to find.
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
  })

  it.each([
    {
      month: '2026-08',
      title: 'Change #11 — receipt in the archive',
      explanation:
        'Its receipt left with August 2026 for the archive. Return that month to see the whole operation.',
    },
    {
      month: null,
      title: 'Change #11 past the application',
      explanation:
        'No receipt: this change was made past the application, for example directly in the database.',
    },
  ])('shows a confirmed change as $title', ({ month, title, explanation }) => {
    mountModal({
      ...dialog([entry({ receiptId: null, archivedReceiptMonth: month })]),
      kind: 'entry',
      entryId: 11,
      header: null,
    })
    const modal = screen.getByRole('dialog', { name: title })
    expect(within(modal).getByRole('heading', { name: title })).toBeDefined()
    expect(within(modal).getByText('Unknown')).toBeDefined()
    expect(within(modal).getByText(explanation)).toBeDefined()
  })

  it('keeps the entry title neutral while loading, on refusal, and during retry', () => {
    const pending = {
      ...dialog([]),
      kind: 'entry' as const,
      entryId: 11,
      header: null,
      busyInitial: true,
    }
    const { update, reader } = mountModal(pending)
    const modal = screen.getByRole('dialog', { name: 'Change #11' })
    update({
      ...pending,
      busyInitial: false,
      outcome: 'fail',
      refusal: 'Could not read the journal',
    })
    expect(screen.getByRole('dialog', { name: 'Change #11' })).toBe(modal)
    expect(modal.textContent).toContain('Could not read the journal')

    fireEvent.click(within(modal).getByRole('button', { name: 'Retry' }))
    expect(reader.retry).toHaveBeenCalledOnce()
    update(pending)
    expect(screen.getByRole('dialog', { name: 'Change #11' })).toBe(modal)
    update({
      ...pending,
      busyInitial: false,
      entries: [entry({ receiptId: null, archivedReceiptMonth: '2026-08' })],
    })
    expect(
      screen.getByRole('dialog', {
        name: 'Change #11 — receipt in the archive',
      }),
    ).toBe(modal)

    update(dialog())
    expect(screen.getByRole('dialog', { name: 'Receipt #7' })).toBe(modal)
    expect(modal.textContent).not.toContain('Its receipt left')
  })

  it('updates the open receipt across UTC, Kyiv and Automatic without replacing it', () => {
    const resolved = new Intl.DateTimeFormat().resolvedOptions()
    vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({
      ...resolved,
      timeZone: 'America/New_York',
    })
    const connection = zoneConnection()
    const release = bindTimeZoneState(connection as unknown as HilosConnection)
    const receive = (timeZone: string | null) =>
      act(() => connection.receive(timeZone))
    receive('UTC')

    const subscribe = core.subscribeSignal
    const callbacks = vi.fn()
    const releases = vi.fn()
    let activeRedrawSubscriptions = 0
    const subscriptions = vi
      .spyOn(core, 'subscribeSignal')
      .mockImplementation(
        <T,>(source: ReadonlySignal<T>, listener: (value: T) => void) => {
          let active = true
          const stop = subscribe(source, (value) => {
            if (source === hilosReaderDisplay) callbacks(value)
            listener(value)
          })
          if (source === hilosReaderDisplay) activeRedrawSubscriptions++
          return () => {
            if (!active) return
            active = false
            if (source === hilosReaderDisplay) activeRedrawSubscriptions--
            releases()
            stop()
          }
        },
      )

    const snapshot = dialog()
    const reader: HilosChangeLogReceiptReader = {
      dialog: createSignal(snapshot),
      openReceipt: vi.fn(async () => {}),
      openEntry: vi.fn(async () => {}),
      more: vi.fn(async () => {}),
      retry: vi.fn(async () => {}),
      collapse: vi.fn(),
      close: vi.fn(),
      dispose: vi.fn(),
    }
    const mounted = render(
      <StrictMode>
        <HilosChangeLogReceiptModal dialog={snapshot} reader={reader} />
      </StrictMode>,
    )
    const element = document.querySelector('[role="dialog"]')
    const detail = document.querySelector(
      '[data-id="hilos-change-log-detail"]',
    ) as HTMLElement
    const when = detail.querySelector('dd')!
    const expected = (timeZone: string) =>
      readerMomentText(new Date('2026-10-09T10:11:12.123Z'), timeZone)

    try {
      expect(when.textContent?.trim()).toBe(expected('UTC'))
      expect(activeRedrawSubscriptions).toBe(1)
      expect(connection.listenerCount()).toBe(2)

      receive('Europe/Kyiv')
      expect(when.textContent?.trim()).toBe(expected('Europe/Kyiv'))
      expect(document.querySelector('[role="dialog"]')).toBe(element)
      expect(reader.dialog.get()).toBe(snapshot)
      expect(activeRedrawSubscriptions).toBe(1)
      expect(callbacks).toHaveBeenCalledTimes(1)

      receive('Europe/Kyiv')
      expect(callbacks).toHaveBeenCalledTimes(1)
      receive(null)
      expect(when.textContent?.trim()).toBe(expected('America/New_York'))
      expect(document.querySelector('[role="dialog"]')).toBe(element)
      expect(reader.dialog.get()).toBe(snapshot)
      expect(callbacks).toHaveBeenCalledTimes(2)
      expect(reader.openReceipt).not.toHaveBeenCalled()
      expect(reader.openEntry).not.toHaveBeenCalled()

      mounted.unmount()
      expect(activeRedrawSubscriptions).toBe(0)
      receive('UTC')
      expect(callbacks).toHaveBeenCalledTimes(2)
      expect(connection.listenerCount()).toBe(2)

      release()
      const rebound = zoneConnection()
      const stop = bindTimeZoneState(rebound as unknown as HilosConnection)
      const receiveRebound = (timeZone: string | null) =>
        act(() => rebound.receive(timeZone))
      receiveRebound('UTC')
      const reboundMount = render(
        <StrictMode>
          <HilosChangeLogReceiptModal dialog={snapshot} reader={reader} />
        </StrictMode>,
      )
      try {
        expect(
          document
            .querySelector('[data-id="hilos-change-log-detail"]')
            ?.querySelector('dd')
            ?.textContent?.trim(),
        ).toBe(expected('UTC'))
        expect(activeRedrawSubscriptions).toBe(1)
        receiveRebound('Europe/Kyiv')
        expect(
          document
            .querySelector('[data-id="hilos-change-log-detail"]')
            ?.querySelector('dd')
            ?.textContent?.trim(),
        ).toBe(expected('Europe/Kyiv'))
        expect(callbacks).toHaveBeenCalledTimes(3)
        reboundMount.unmount()
        expect(activeRedrawSubscriptions).toBe(0)
        receiveRebound(null)
        expect(callbacks).toHaveBeenCalledTimes(3)
      } finally {
        stop()
      }
      expect(releases).toHaveBeenCalledTimes(subscriptions.mock.calls.length)
    } finally {
      mounted.unmount()
      release()
    }
  })

  it('identifies the recorded custom trigger beside the field it changed', () => {
    const { detail } = mountModal(
      dialog([entry({ changes: TRIGGER_FIELD_CHANGES })]),
    )
    for (const [field, name] of [
      ['message_count', 'chat_bot_message_count'],
      ['email', 'sync_contact'],
      ['description', 'refresh_description'],
    ]) {
      const badge = within(detail).getByText(`Custom trigger ${name}`)
      expect(badge.getAttribute('data-id')).toBe(
        `hilos-change-log-custom-trigger-11-${field}`,
      )
      expect(isInaccessible(badge)).toBe(false)
      expect(badge.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
      expect(badge.closest('li')?.querySelector('code')?.textContent).toBe(
        field,
      )
    }
    const inline = within(detail).getByText('message_count').closest('li')!
    expect(inline.textContent).toMatch(
      /Was\s+1\s+Now\s+2 Custom trigger chat_bot_message_count/,
    )
    const ordinary = within(detail).getByText('name').closest('li')!
    expect(within(ordinary).queryByText(/^Custom trigger /)).toBeNull()
    expect(within(detail).getAllByText(/^Custom trigger /)).toHaveLength(3)
  })

  it('shows complete escaped long values and distinct absent, NULL, and empty sides', () => {
    const oldText = 'old <script>bad()</script>\n' + 'x'.repeat(6000)
    const newText = 'new <img src=x onerror=bad()>\n' + 'y'.repeat(6000)
    const { detail } = mountModal(
      dialog([
        entry({
          changes: [
            {
              field: 'description',
              kind: 'long',
              oldPresent: true,
              newPresent: true,
              oldValue: oldText,
              newValue: newText,
              customTriggerName: null,
              bodyOmitted: false,
            },
            {
              field: 'nullable',
              kind: 'inline',
              oldPresent: true,
              newPresent: true,
              oldValue: null,
              newValue: '',
              customTriggerName: null,
              bodyOmitted: false,
            },
            {
              field: 'added',
              kind: 'inline',
              oldPresent: false,
              newPresent: true,
              oldValue: null,
              newValue: 'yes',
              customTriggerName: null,
              bodyOmitted: false,
            },
            {
              field: 'name',
              kind: 'fact',
              oldPresent: true,
              newPresent: true,
              oldValue: 'private old',
              newValue: 'private new',
              customTriggerName: null,
              bodyOmitted: false,
            },
          ],
        }),
      ]),
    )
    expect(
      detail.querySelector(
        '[data-id="hilos-change-log-value-11-description-old"]',
      )?.textContent,
    ).toBe(oldText)
    expect(
      detail.querySelector(
        '[data-id="hilos-change-log-value-11-description-new"]',
      )?.textContent,
    ).toBe(newText)
    expect(detail.querySelectorAll('script, img')).toHaveLength(0)
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-nullable-old"]')
        ?.textContent,
    ).toBe('NULL')
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-nullable-new"]')
        ?.textContent,
    ).toBe('Empty string')
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-added-old"]')
        ?.textContent,
    ).toBe('Absent')
    expect(detail.textContent).toContain('Personal — no value')
    expect(detail.textContent).not.toContain('private old')
    expect(detail.textContent).not.toContain('private new')
    const fact = within(detail).getByText('name', {
      selector: 'code',
    }).parentElement!
    expect(fact.textContent).toContain('changed')
    expect(
      fact.querySelector('[data-id^="hilos-change-log-value-"]'),
    ).toBeNull()
    expect(fact.querySelector('strong, pre')).toBeNull()
    const operation = within(detail).getByText('updated')
    expect(operation.querySelector('i')?.getAttribute('aria-hidden')).toBe(
      'true',
    )
    const inline = within(detail).getByText('nullable', {
      selector: 'code',
    }).parentElement!
    expect(
      Array.from(
        inline.querySelectorAll('.visually-hidden'),
        (label) => label.textContent,
      ),
    ).toEqual(['Was', 'Now'])
    expect(inline.querySelector('strong')?.textContent).toBe('Empty string')
    expect(inline.querySelector('pre')).toBeNull()
    expect(
      Array.from(detail.querySelectorAll('pre'), (value) => value.textContent),
    ).toEqual([oldText, newText])
    for (const icon of detail.querySelectorAll('i'))
      expect(icon.getAttribute('aria-hidden')).toBe('true')
  })

  it('uses the projected kind for large inline and short long values and escapes both', () => {
    const oldValue = '<script>bad()</script>' + 'x'.repeat(6000)
    const newValue = '<img src=x onerror=bad()>' + 'y'.repeat(6000)
    const { detail } = mountModal(
      dialog([
        entry({
          changes: [
            {
              field: 'inline',
              kind: 'inline',
              oldPresent: true,
              newPresent: true,
              oldValue,
              newValue,
              customTriggerName: null,
              bodyOmitted: false,
            },
            {
              field: 'long',
              kind: 'long',
              oldPresent: true,
              newPresent: true,
              oldValue: '<b>short old</b>',
              newValue: '<em>short new</em>',
              customTriggerName: null,
              bodyOmitted: false,
            },
            {
              field: 'omitted',
              kind: 'inline',
              oldPresent: true,
              newPresent: true,
              oldValue: 'raw old',
              newValue: 'raw new',
              customTriggerName: null,
              bodyOmitted: true,
            },
          ],
        }),
      ]),
    )
    const inline = within(detail).getByText('inline', {
      selector: 'code',
    }).parentElement!
    const oldNode = inline.querySelector(
      '[data-id="hilos-change-log-value-11-inline-old"]',
    )!
    const newNode = inline.querySelector(
      '[data-id="hilos-change-log-value-11-inline-new"]',
    )!
    expect(oldNode.textContent).toBe(oldValue)
    expect(newNode.textContent).toBe(newValue)
    expect(newNode.tagName).toBe('STRONG')
    expect(oldNode.querySelector('.visually-hidden')).toBeNull()
    expect(newNode.querySelector('.visually-hidden')).toBeNull()
    expect(
      within(inline).getByText('Was').classList.contains('visually-hidden'),
    ).toBe(true)
    expect(
      within(inline).getByText('Now').classList.contains('visually-hidden'),
    ).toBe(true)
    expect(inline.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(inline.querySelector('pre')).toBeNull()
    expect(
      Array.from(detail.querySelectorAll('pre'), (value) => value.textContent),
    ).toEqual(['<b>short old</b>', '<em>short new</em>'])
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-omitted-old"]')
        ?.textContent,
    ).toBe('Value omitted')
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-omitted-new"]')
        ?.textContent,
    ).toBe('Value omitted')
    expect(detail.textContent).not.toContain('raw old')
    expect(detail.textContent).not.toContain('raw new')
    expect(detail.querySelector('script, img, b, em')).toBeNull()
  })

  it('draws creation as a fact and deletion from its saved snapshot with an anonymized key', () => {
    const changes = [
      {
        field: 'description',
        kind: 'long' as const,
        oldPresent: true,
        newPresent: false,
        oldValue: 'saved <script>snapshot</script>\n' + 'x'.repeat(6000),
        newValue: null,
        customTriggerName: null,
        bodyOmitted: false,
      },
      {
        field: 'name',
        kind: 'inline' as const,
        oldPresent: true,
        newPresent: true,
        oldValue: '<b>saved name</b>',
        newValue: 'should not appear',
        customTriggerName: null,
        bodyOmitted: false,
      },
      {
        field: 'email',
        kind: 'fact' as const,
        oldPresent: true,
        newPresent: true,
        oldValue: 'private old',
        newValue: 'private new',
        customTriggerName: null,
        bodyOmitted: false,
      },
    ]
    const { detail } = mountModal(
      dialog(
        [
          entry({ mutation: 'create', changes }),
          entry({
            entryId: 12,
            mutation: 'delete',
            recordKey: [null, 'retained'],
            changes,
          }),
        ],
        header({ entryCount: 2 }),
      ),
    )
    const created = detail.querySelector(
      '[data-id="hilos-change-log-entry-11"]',
    )!
    expect(created.textContent).toContain(
      'Created as a fact; values belong to the record itself.',
    )
    expect(
      created.querySelector('[data-id^="hilos-change-log-value-"]'),
    ).toBeNull()
    expect(created.querySelector('li')).toBeNull()
    expect(
      within(created as HTMLElement)
        .getByText('created')
        .querySelector('i')
        ?.getAttribute('aria-hidden'),
    ).toBe('true')
    expect(created.textContent).not.toContain('saved')
    const deleted = detail.querySelector(
      '[data-id="hilos-change-log-entry-12"]',
    )!
    expect(deleted.textContent).toContain('bot #?, retained')
    expect(deleted.textContent).toContain('Snapshot before deletion:')
    expect(deleted.querySelector('pre')?.textContent).toBe(changes[0]!.oldValue)
    expect(
      deleted.querySelector('[data-id="hilos-change-log-value-12-name-old"]')
        ?.textContent,
    ).toBe('<b>saved name</b>')
    expect(
      deleted.querySelector('[data-id="hilos-change-log-value-12-email-old"]'),
    ).toBeNull()
    expect(deleted.querySelector('[data-id$="-new"]')).toBeNull()
    expect(
      deleted.querySelector('strong, .visually-hidden, b, script'),
    ).toBeNull()
    expect(
      within(deleted as HTMLElement)
        .getByText('deleted')
        .querySelector('i')
        ?.getAttribute('aria-hidden'),
    ).toBe('true')
    const fact = within(deleted as HTMLElement).getByText('email', {
      selector: 'code',
    }).parentElement!
    expect(fact.textContent).toContain('Personal — no value')
    expect(fact.textContent).not.toContain('changed')
    expect(fact.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(
      within(deleted as HTMLElement)
        .getByText('name', { selector: 'code' })
        .parentElement!.querySelector('i'),
    ).toBeNull()
    expect(
      within(deleted as HTMLElement)
        .getByText('description', { selector: 'code' })
        .parentElement!.querySelector('i'),
    ).toBeNull()
    for (const value of [
      'private old',
      'private new',
      'should not appear',
      'Was',
      'Now',
    ])
      expect(detail.textContent).not.toContain(value)
    expect(
      deleted.querySelector(
        '[data-id="hilos-change-log-value-12-description-new"]',
      ),
    ).toBeNull()
  })

  it.each([
    ['web', 'Guest', 'Guest — no account yet.'],
    ['cron', 'System', 'System — no person.'],
  ])('keeps %s attribution distinct', (channel, label, explanation) => {
    const { detail } = mountModal(
      dialog([entry()], header({ actorId: null, actorLabel: null, channel })),
    )
    expect(detail.textContent).toContain(label)
    expect(detail.textContent).toContain(explanation)
    expect(detail.textContent).not.toContain('Unknown')
    expect(detail.textContent).not.toContain('Deleted user')
  })

  it('retains a deleted person number and the actual cron writer', () => {
    const { detail } = mountModal(
      dialog(
        [entry()],
        header({
          actorId: 9,
          actorLabel: 'Deleted user #9',
          actorDeleted: true,
          channel: 'cron',
          action: 'sweep_second_factor_remove',
          agent: 'hilos_user:9',
          source: '* * * * *',
        }),
      ),
    )
    expect(detail.textContent).toContain('Deleted user #9')
    expect(detail.textContent).toContain(
      'This person was deleted; the receipt keeps their number.',
    )
    expect(detail.textContent).toContain('hilos_user:9')
    expect(detail.textContent).toContain('* * * * *')
    expect(detail.textContent).toContain('sweep_second_factor_remove')
  })

  it('shows the migration runner only for migration with no recorded writer', () => {
    const { detail } = mountModal(
      dialog(
        [entry()],
        header({ channel: 'migration', agent: null, source: null }),
      ),
    )
    expect(detail.textContent).toContain('Migration runner')
    expect(detail.textContent).toContain('bot.update')
  })

  it('links an unmasked record to its Tracked table and closes on the way', () => {
    const navigator = router(true)
    const { detail, reader } = mountModal(
      dialog([entry({ recordKey: [3, 'a,b'] })]),
      navigator,
    )
    const link = detail.querySelector(
      '[data-id="hilos-change-log-receipt-record-11"]',
    ) as HTMLAnchorElement
    expect(link).not.toBeNull()
    expect(link.tagName).toBe('A')
    expect(link.textContent).toBe('bot #3, a,b')
    expect(navigator.resolvePath).toHaveBeenCalledWith(
      HilosPages.CHANGE_LOG_TABLE_HISTORY,
      { tableId: 'bot', record: '3,a%2Cb' },
    )
    expect(link.getAttribute('href')).toBe(
      '/hilos/change-log/table/bot/history/3%2Ca%252Cb',
    )
    act(() => link.click())
    expect(reader.close).toHaveBeenCalled()
    expect(navigator.navigate).toHaveBeenCalledWith(
      '/hilos/change-log/table/bot/history/3%2Ca%252Cb',
    )
  })

  it.each([
    ['without a router', undefined, [3]],
    ['while the page is unbuilt', false, [3]],
    ['for a masked key', true, [null, 'retained']],
  ] as const)('keeps the record as text %s', (_case, tableBuilt, recordKey) => {
    const { detail } = mountModal(
      dialog([entry({ recordKey: [...recordKey] })]),
      tableBuilt === undefined ? undefined : router(tableBuilt),
    )
    expect(
      detail.querySelector('[data-id="hilos-change-log-receipt-record-11"]'),
    ).toBeNull()
    expect(detail.querySelector('a')).toBeNull()
    expect(
      detail.querySelector('[data-id="hilos-change-log-entry-11"] h3 code')
        ?.textContent,
    ).toBe(recordKey[0] === null ? 'bot #?, retained' : 'bot #3')
  })

  it.each([1, 50])(
    'offers no pagination controls for %s entries',
    (entryCount) => {
      const { detail } = mountModal(dialog([entry()], header({ entryCount })))
      expect(
        detail.querySelector('[data-id="hilos-change-log-detail-count"]'),
      ).toBeNull()
      expect(
        detail.querySelector('[data-id="hilos-change-log-more"]'),
      ).toBeNull()
      expect(
        detail.querySelector('[data-id="hilos-change-log-hide"]'),
      ).toBeNull()
    },
  )
})
