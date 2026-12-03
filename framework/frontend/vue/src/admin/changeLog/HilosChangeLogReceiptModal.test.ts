import { mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import * as core from '@hilos/core/base'
import {
  bindTimeZoneState,
  createSignal,
  HilosPages,
  hilosTimeZone,
  type HilosConnection,
  type HilosRouter,
  type PageRouteMatch,
  type ProjectSignal,
  type ReadonlySignal,
} from '@hilos/core/base'
import {
  type HilosChangeLogEntry,
  type HilosChangeLogReceiptDialog,
  type HilosChangeLogReceiptHeader,
  type HilosChangeLogReceiptReader,
} from '@hilos/core/admin/change-log'

import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosChangeLogReceiptModal from './HilosChangeLogReceiptModal.vue'
import HilosLongText from '../../HilosLongText.vue'
import { readerMomentText } from '../../../../test-support/readerMomentText.js'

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

const mounted: ReturnType<typeof mount>[] = []
afterEach(() => {
  for (const wrapper of mounted.splice(0)) wrapper.unmount()
  vi.restoreAllMocks()
})

/** The real zone binding consumes these connection events, as at boot. */
function zoneConnection() {
  const listeners = new Map<string, Set<(signal: ProjectSignal) => void>>()
  return {
    projectTimeZone: 'UTC',
    on(event: string, listener: (signal: ProjectSignal) => void) {
      const group = listeners.get(event) ?? new Set()
      listeners.set(event, group)
      group.add(listener)
      return () => group.delete(listener)
    },
    receive(timeZone: string | null) {
      for (const listener of listeners.get('projectSignal') ?? []) {
        listener({
          type: 'handshake_response',
          data: { entities: { currentUser: { id: 3, timeZone } } },
        } as ProjectSignal)
      }
    },
    listenerCount: () =>
      [...listeners.values()].reduce((count, group) => count + group.size, 0),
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

async function render(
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
  const wrapper = mount(HilosChangeLogReceiptModal, {
    props: { dialog: value, reader: markRaw(reader) },
    attachTo: document.body,
    global: navigator
      ? { provide: { [hilosRouterKey as symbol]: navigator } }
      : {},
  })
  mounted.push(wrapper)
  await nextTick()
  return {
    wrapper,
    unmount() {
      mounted.splice(mounted.indexOf(wrapper), 1)
      wrapper.unmount()
    },
    detail: document.querySelector(
      '[data-id="hilos-change-log-detail"]',
    ) as HTMLElement,
    reader,
  }
}

describe('HilosChangeLogReceiptModal', () => {
  it.each([
    [
      'archived',
      '2026-08',
      'Change #11 — receipt in the archive',
      'Its receipt left with August 2026 for the archive. Return that month to see the whole operation.',
    ],
    [
      'ordinary',
      null,
      'Change #11 past the application',
      'No receipt: this change was made past the application, for example directly in the database.',
    ],
  ] as const)(
    'shows an %s bare change with its accessible title and explanation',
    async (_kind, archivedReceiptMonth, expectedTitle, expectedExplanation) => {
      const snapshot = {
        ...dialog([entry({ receiptId: null, archivedReceiptMonth })]),
        kind: 'entry' as const,
        entryId: 11,
        header: null,
      }
      const { detail } = await render(snapshot)
      const modal = document.querySelector('[role="dialog"]')!
      const heading = modal.querySelector('h5')!
      const who = detail.querySelectorAll('dd')[1]!

      expect(modal.getAttribute('aria-label')).toBe(expectedTitle)
      expect(heading.tagName).toBe('H5')
      expect(heading.textContent?.trim()).toBe(expectedTitle)
      expect(who.textContent?.replace(/\s+/g, ' ').trim()).toContain('Unknown')
      expect(who.textContent?.replace(/\s+/g, ' ').trim()).toContain(
        expectedExplanation,
      )
    },
  )

  it('keeps the accessible title neutral through refusal and retry until the archive is confirmed', async () => {
    const pending: HilosChangeLogReceiptDialog = {
      kind: 'entry',
      entryId: 11,
      busyInitial: true,
      busyMore: false,
      refusal: null,
      outcome: null,
      header: null,
      entries: [],
      nextAfterEntryId: null,
      expanded: false,
    }
    const { detail, reader, wrapper } = await render(pending)
    const expectTitle = (expected: string) => {
      const modal = document.querySelector('[role="dialog"]')!
      const heading = modal.querySelector('h5')!
      expect(modal.getAttribute('aria-label')).toBe(expected)
      expect(heading.textContent?.trim()).toBe(expected)
    }

    expectTitle('Change #11')

    await wrapper.setProps({
      dialog: {
        ...pending,
        busyInitial: false,
        outcome: 'fail',
        refusal: 'Could not read the journal',
      },
    })
    expectTitle('Change #11')
    expect(detail.textContent).toContain('Could not read the journal')

    const retryButton = detail.querySelector(
      '[data-id="hilos-change-log-retry"]',
    ) as HTMLButtonElement
    retryButton.click()
    expect(reader.retry).toHaveBeenCalledOnce()
    await wrapper.setProps({ dialog: pending })
    expectTitle('Change #11')

    await wrapper.setProps({
      dialog: {
        ...pending,
        busyInitial: false,
        entries: [entry({ receiptId: null, archivedReceiptMonth: '2026-08' })],
      },
    })
    expectTitle('Change #11 — receipt in the archive')
  })

  it.each(['receipt', 'entry'] as const)(
    'updates an open %s from UTC to Kyiv to Automatic without replacing its snapshot or dialog',
    async (kind) => {
      const resolved = new Intl.DateTimeFormat().resolvedOptions()
      vi.spyOn(
        Intl.DateTimeFormat.prototype,
        'resolvedOptions',
      ).mockReturnValue({
        ...resolved,
        timeZone: 'America/New_York',
      })
      const connection = zoneConnection()
      const release = bindTimeZoneState(
        connection as unknown as HilosConnection,
      )
      connection.receive('UTC')

      // Observe the real mirror seam, including its disposer; state and formatting
      // still use their production implementations.
      const subscribe = core.subscribeSignal
      const callbacks = vi.fn()
      const releases = vi.fn()
      const subscriptions = vi
        .spyOn(core, 'subscribeSignal')
        .mockImplementation(
          <T>(source: ReadonlySignal<T>, listener: (value: T) => void) => {
            const stop = subscribe(source, (value) => {
              callbacks(value)
              listener(value)
            })
            return () => {
              releases()
              stop()
            }
          },
        )
      const snapshot = markRaw(
        kind === 'receipt'
          ? dialog()
          : { ...dialog(), kind, entryId: 11, header: null },
      )
      const expected = (timeZone: string) =>
        readerMomentText(new Date('2026-10-09T10:11:12.123Z'), timeZone)
      const first = await render(snapshot)
      const element = document.querySelector('[role="dialog"]')
      const subscriptionCount = subscriptions.mock.calls.length
      const when = first.detail.querySelector('dd')!
      try {
        expect(when.textContent?.trim()).toBe(expected('UTC'))
        expect(first.wrapper.props('dialog')).toBe(snapshot)
        connection.receive('Europe/Kyiv')
        await nextTick()
        expect(when.textContent?.trim()).toBe(expected('Europe/Kyiv'))
        expect(document.querySelector('[role="dialog"]')).toBe(element)
        expect(first.wrapper.props('dialog')).toBe(snapshot)
        expect(first.reader.dialog.get()).toBe(snapshot)
        expect(callbacks).toHaveBeenCalledTimes(1)

        connection.receive('Europe/Kyiv')
        await nextTick()
        expect(callbacks).toHaveBeenCalledTimes(1)
        connection.receive(null)
        await nextTick()
        expect(when.textContent?.trim()).toBe(expected('America/New_York'))
        expect(document.querySelector('[role="dialog"]')).toBe(element)
        expect(first.wrapper.props('dialog')).toBe(snapshot)
        expect(callbacks).toHaveBeenCalledTimes(2)
        expect(first.reader.openReceipt).not.toHaveBeenCalled()
        expect(first.reader.openEntry).not.toHaveBeenCalled()
        first.unmount()
        expect(releases).toHaveBeenCalledTimes(subscriptionCount)
        connection.receive('UTC')
        expect(callbacks).toHaveBeenCalledTimes(2)

        const rebound = zoneConnection()
        const stop = bindTimeZoneState(rebound as unknown as HilosConnection)
        try {
          expect(connection.listenerCount()).toBe(0)
          expect(rebound.listenerCount()).toBe(2)
          release()
          connection.receive('Europe/Kyiv')
          expect(hilosTimeZone.get()).toBe('America/New_York')
          const second = await render(snapshot)
          rebound.receive('UTC')
          await nextTick()
          expect(second.detail.querySelector('dd')?.textContent?.trim()).toBe(
            expected('UTC'),
          )
          expect(callbacks).toHaveBeenCalledTimes(3)
          expect(subscriptions).toHaveBeenCalledTimes(subscriptionCount * 2)
          second.unmount()
          expect(releases).toHaveBeenCalledTimes(subscriptionCount * 2)
          rebound.receive('Europe/Kyiv')
          expect(callbacks).toHaveBeenCalledTimes(3)
        } finally {
          stop()
          expect(rebound.listenerCount()).toBe(0)
        }
      } finally {
        release()
      }
    },
  )

  it('shows complete escaped long values and distinct absent, NULL, and empty sides', async () => {
    const oldText = 'old <script>bad()</script>\n' + 'x'.repeat(6000)
    const newText = 'new <img src=x onerror=bad()>\n' + 'y'.repeat(6000)
    const { detail, wrapper } = await render(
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
    const fields = [...detail.querySelectorAll('li')]
    const personal = fields.find(
      (field) => field.querySelector('code')?.textContent === 'name',
    )!
    expect(personal.textContent).toContain('changed')
    expect(personal.textContent).toContain('Personal — no value')
    expect(personal.querySelector('i')?.getAttribute('aria-hidden')).toBe(
      'true',
    )
    expect(personal.querySelector('[data-id]')).toBeNull()
    expect(personal.querySelector('strong')).toBeNull()
    expect(detail.textContent).not.toContain('private old')
    expect(detail.textContent).not.toContain('private new')
    expect(
      wrapper
        .findAllComponents(HilosLongText)
        .map((block) => block.props('text')),
    ).toEqual([oldText, newText])
    for (const name of ['nullable', 'added']) {
      const field = fields.find(
        (field) => field.querySelector('code')?.textContent === name,
      )!
      expect(field.querySelector('pre')).toBeNull()
      expect(field.querySelector('strong')?.textContent).toBe(
        name === 'nullable' ? 'Empty string' : 'yes',
      )
      expect(field.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
      expect(
        [...field.querySelectorAll('.visually-hidden')].map(
          (label) => label.textContent,
        ),
      ).toEqual(['Was', 'Now'])
    }
    const operation = detail.querySelector('h3 span')!
    expect(operation.textContent?.trim()).toBe('updated')
    expect(operation.querySelector('i')?.getAttribute('aria-hidden')).toBe(
      'true',
    )
  })

  it('identifies the recorded custom trigger beside each changed field', async () => {
    const { detail } = await render(
      dialog([
        entry({
          changes: (
            [
              ['message_count', 'inline', 'count_messages'],
              ['email', 'fact', 'sync_contact'],
              ['description', 'long', 'refresh_description'],
              ['name', 'inline', null],
            ] as const
          ).map(([field, kind, customTriggerName]) => ({
            field,
            kind,
            oldPresent: true,
            newPresent: true,
            oldValue: '1',
            newValue: '2',
            customTriggerName,
            bodyOmitted: false,
          })),
        }),
      ]),
    )
    const inline = detail.querySelector(
      '[data-id="hilos-change-log-custom-trigger-11-message_count"]',
    )!
    const fact = detail.querySelector(
      '[data-id="hilos-change-log-custom-trigger-11-email"]',
    )!
    const long = detail.querySelector(
      '[data-id="hilos-change-log-custom-trigger-11-description"]',
    )!
    for (const [badge, name] of [
      [inline, 'count_messages'],
      [fact, 'sync_contact'],
      [long, 'refresh_description'],
    ] as const) {
      expect(badge.textContent?.trim()).toBe(`Custom trigger ${name}`)
      expect(badge.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    }
    expect(inline.previousElementSibling?.textContent).toBe('2')
    expect(fact.previousElementSibling?.textContent?.trim()).toBe(
      'Personal — no value',
    )
    expect(long.previousElementSibling?.textContent).toBe('description')
    expect(long.nextElementSibling?.textContent).toContain('Was')
    expect(
      detail.querySelectorAll('[data-id^="hilos-change-log-custom-trigger-"]'),
    ).toHaveLength(3)
  })

  it('uses kind even for a large inline value and a short long value, escaping both', async () => {
    const inline = '<img src=x onerror=bad()>' + 'x'.repeat(6000)
    const { detail, wrapper } = await render(
      dialog([
        entry({
          changes: [
            {
              field: 'token',
              kind: 'inline',
              oldPresent: true,
              newPresent: true,
              oldValue: inline,
              newValue: '<b>new</b>',
              customTriggerName: null,
              bodyOmitted: false,
            },
            {
              field: 'body',
              kind: 'long',
              oldPresent: true,
              newPresent: true,
              oldValue: 'a',
              newValue: 'b',
              customTriggerName: null,
              bodyOmitted: false,
            },
          ],
        }),
      ]),
    )
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-token-old"]')
        ?.textContent,
    ).toBe(inline)
    expect(
      detail.querySelector('[data-id="hilos-change-log-value-11-token-new"]')
        ?.textContent,
    ).toBe('<b>new</b>')
    expect(detail.querySelectorAll('img, b')).toHaveLength(0)
    expect(
      wrapper
        .findAllComponents(HilosLongText)
        .map((block) => block.props('text')),
    ).toEqual(['a', 'b'])
  })

  it('draws creation as a fact and deletion from its saved snapshot with an anonymized key', async () => {
    const changes = [
      {
        field: 'description',
        kind: 'long' as const,
        oldPresent: true,
        newPresent: false,
        oldValue: 'saved snapshot\n<b>whole body</b>',
        newValue: null,
        customTriggerName: null,
        bodyOmitted: false,
      },
      {
        field: 'style',
        kind: 'inline' as const,
        oldPresent: true,
        newPresent: false,
        oldValue: 'saved inline',
        newValue: null,
        customTriggerName: null,
        bodyOmitted: false,
      },
      {
        field: 'email',
        kind: 'fact' as const,
        oldPresent: true,
        newPresent: false,
        oldValue: 'private snapshot',
        newValue: null,
        customTriggerName: null,
        bodyOmitted: false,
      },
    ]
    const { detail } = await render(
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
    expect(created.textContent).not.toContain('saved snapshot')
    expect(created.querySelector('li')).toBeNull()
    expect(created.querySelector('h3 span')?.textContent?.trim()).toBe(
      'created',
    )
    expect(created.querySelector('h3 i')?.getAttribute('aria-hidden')).toBe(
      'true',
    )
    const deleted = detail.querySelector(
      '[data-id="hilos-change-log-entry-12"]',
    )!
    expect(deleted.textContent).toContain('bot #?, retained')
    expect(deleted.textContent).toContain('Snapshot before deletion:')
    expect(
      deleted.querySelector(
        '[data-id="hilos-change-log-value-12-description-old"]',
      )?.textContent,
    ).toBe('saved snapshot\n<b>whole body</b>')
    expect(
      deleted.querySelector('[data-id="hilos-change-log-value-12-style-old"]')
        ?.textContent,
    ).toBe('saved inline')
    expect(deleted.textContent).toContain('Personal — no value')
    expect(deleted.textContent).not.toContain('private snapshot')
    expect(deleted.textContent).not.toContain('changed')
    expect(deleted.textContent).not.toContain('Was')
    expect(deleted.textContent).not.toContain('Now')
    expect(deleted.querySelector('strong, b, [data-id$="-new"]')).toBeNull()
    expect(deleted.querySelector('h3 span')?.textContent?.trim()).toBe(
      'deleted',
    )
    for (const icon of deleted.querySelectorAll('i'))
      expect(icon.getAttribute('aria-hidden')).toBe('true')
    expect(
      deleted.querySelector(
        '[data-id="hilos-change-log-value-12-description-new"]',
      ),
    ).toBeNull()
  })

  it.each([
    ['web', 'Guest', 'Guest — no account yet.'],
    ['cron', 'System', 'System — no person.'],
  ])('keeps %s attribution distinct', async (channel, label, explanation) => {
    const { detail } = await render(
      dialog([entry()], header({ actorId: null, actorLabel: null, channel })),
    )
    expect(detail.textContent).toContain(label)
    expect(detail.textContent).toContain(explanation)
    expect(detail.textContent).not.toContain('Unknown')
    expect(detail.textContent).not.toContain('Deleted user')
  })

  it('retains a deleted person number and the actual cron writer', async () => {
    const { detail } = await render(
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

  it('shows the migration runner only for migration with no recorded writer', async () => {
    const { detail } = await render(
      dialog(
        [entry()],
        header({ channel: 'migration', agent: null, source: null }),
      ),
    )
    expect(detail.textContent).toContain('Migration runner')
    expect(detail.textContent).toContain('bot.update')
  })

  it('links an unmasked record to its Tracked table and closes on the way', async () => {
    const navigator = router(true)
    const { detail, reader } = await render(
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
    link.click()
    expect(reader.close).toHaveBeenCalled()
    expect(navigator.navigate).toHaveBeenCalledWith(
      '/hilos/change-log/table/bot/history/3%2Ca%252Cb',
    )
  })

  it.each([
    ['without a router', undefined, [3]],
    ['while the page is unbuilt', false, [3]],
    ['for a masked key', true, [null, 'retained']],
  ] as const)(
    'keeps the record as text %s',
    async (_case, tableBuilt, recordKey) => {
      const { detail } = await render(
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
    },
  )

  it.each([1, 50])(
    'offers no pagination controls for %s entries',
    async (entryCount) => {
      const { detail } = await render(dialog([entry()], header({ entryCount })))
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
