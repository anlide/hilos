// The React peer of vue/src/admin/communications/HilosCommunicationsDeliveriesPage.test.ts:
// the retry the pressed row carries while the others wait, and the cases of the
// admin view mode (HIL-1260, HIL-1261): the mark where personal texts are hidden,
// and the retry a viewer finds standing while an admin keeps it.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import {
  type TableViewportController,
  ActionLifecycle,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  hilosBrowserTimeZone,
  hilosTimeZone,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
  TableViewportDescriptor,
} from '@hilos/core/base'
import type { HilosDeliveriesContext } from '@hilos/core/admin/communications'

import { HilosCommunicationsDeliveriesPage } from '../src/admin/communications/HilosCommunicationsDeliveriesPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'
import {
  communicationsHarness,
  channelEl,
  channelSummary,
} from './hilosCommunicationsHarness.js'
import { readerTimeZone } from './readerTimeZone.js'
import { readerMomentText } from '../../test-support/readerMomentText.js'

const TABLE = 'hilosNotificationDeliveries'

function router(): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.COMMUNICATIONS_DELIVERIES,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    resolvePath: () => undefined,
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: () => {},
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

/** One failed email delivery, the only kind a retry is offered on. */
const FAILED_DELIVERY = {
  createdAt: 1790157600000,
  channel: 'email',
  status: 'failed',
  attempts: 3,
  deliveredAt: null,
  lastError: 'mailbox unavailable',
  userId: 3,
  userLabel: null,
  notificationType: 'backup.completed',
  notificationTitle: 'Backup is ready',
}

type Listener = (signal: Record<string, unknown>) => void

interface SentAction {
  action: string
  payload: Record<string, unknown>
  requestId?: string
}

/**
 * A deliveries context that serves one delivery as its window, the neighbors
 * after it, records what is sent and answers it when told.
 */
function seededContext(
  delivery: Record<string, unknown> = FAILED_DELIVERY,
  neighbors: Record<string, Record<string, unknown>> = {},
): {
  context: HilosDeliveriesContext
  sent: SentAction[]
  requests: { registrations: number; viewports: number; windows: number }
  answer: (requestId: string) => void
} {
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.COMMUNICATIONS_DELIVERIES)
  const windowListeners = new Set<Listener>()
  const requests = { registrations: 0, viewports: 0, windows: 0 }
  const serveWindow = (
    page: string = HilosPages.COMMUNICATIONS_DELIVERIES,
    tableKey: string = TABLE,
    descriptor?: TableViewportDescriptor,
  ): void => {
    requests.windows += 1
    const data = {
      page,
      tableKey,
      requestId: descriptor?.requestId,
      rows: [
        { rowKey: '57', slots: { delivery } },
        ...Object.entries(neighbors).map(([rowKey, neighbor]) => ({
          rowKey,
          slots: { delivery: neighbor },
        })),
      ],
      totalCount: 1 + Object.keys(neighbors).length,
      totalExact: true,
      firstAnchor: null,
      lastAnchor: null,
      offset: 0,
      limit: 25,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
    }
    for (const listener of windowListeners) {
      listener({ data })
    }
  }

  const connection = {
    registerTableWindow(
      _key: string,
      controller: TableViewportController<unknown>,
    ): void {
      requests.registrations += 1
      controller.ingestSubscriptionWindow(
        [],
        0,
        true,
        null,
        null,
        25,
        undefined,
        {},
        [],
      )
      serveWindow()
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(
      page: string,
      tableKey: string,
      descriptor: TableViewportDescriptor,
    ): boolean {
      requests.viewports += 1
      serveWindow(page, tableKey, descriptor)

      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    on(event: string, listener: Listener): () => void {
      if (event === 'tableWindow') {
        windowListeners.add(listener)

        return () => windowListeners.delete(listener)
      }

      return () => {}
    },
  }
  const successListeners = new Set<Listener>()
  const sent: SentAction[] = []
  const actions = new ActionLifecycle({
    sendAction: (
      action: string,
      payload: Record<string, unknown>,
      requestId?: string,
    ) => {
      sent.push({ action, payload, requestId })

      return true
    },
    on: (event: string, listener: Listener) => {
      if (event === 'actionSuccess') {
        successListeners.add(listener)

        return () => successListeners.delete(listener)
      }

      return () => {}
    },
  } as unknown as ConstructorParameters<typeof ActionLifecycle>[0])

  return {
    context: {
      connection: connection as unknown as HilosDeliveriesContext['connection'],
      scopes,
      actions,
    },
    sent,
    requests,
    answer(requestId: string): void {
      for (const listener of successListeners) {
        listener({
          kind: 'actionSuccess',
          action: 'communications_delivery_retry',
          message: undefined,
          reply: undefined,
          requestId,
        })
      }
    },
  }
}

function renderPage(context: HilosDeliveriesContext): HTMLElement {
  return render(
    <HilosRouterContext.Provider value={router()}>
      <HilosCommunicationsDeliveriesPage context={context} />
    </HilosRouterContext.Provider>,
  ).container
}

// The row's controls stand in the document twice — once in the table and once
// in the card the same row becomes on a narrow screen — so the button is looked
// up through the table, which says which of the two is clicked.
function retryButton(rowKey = '57'): HTMLButtonElement {
  return document.querySelector(
    `table [data-id="hilos-delivery-retry-${rowKey}"]`,
  ) as HTMLButtonElement
}

// What a Retry tells a sighted person and a screen reader now.
function retryState(rowKey: string) {
  const button = retryButton(rowKey)

  return {
    nativeDisabled: button.disabled,
    spinner:
      button.querySelector('[data-id="loading-button-spinner"]') !== null,
    ariaBusy: button.getAttribute('aria-busy'),
    ariaDisabled: button.getAttribute('aria-disabled'),
  }
}

function formatIndependent(moment: number, timeZone: string): string {
  return readerMomentText(moment, timeZone)
}

const RESTING = {
  nativeDisabled: false,
  spinner: false,
  ariaBusy: null,
  ariaDisabled: null,
}
const OFF = { ...RESTING, nativeDisabled: true, ariaDisabled: 'true' }
const LOCKED = { ...RESTING, ariaBusy: 'true', ariaDisabled: 'true' }

// One retry flies at a time: the row it was pressed on carries it — locked at
// once, its spinner at 300 ms — and every other row's Retry is off natively
// from the first moment, without a spinner of its own.
describe('HilosCommunicationsDeliveriesPage retry', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    cleanup()
    vi.useRealTimers()
  })

  it('spins only the row it retries and turns the other rows off at once', async () => {
    const { context, sent, answer } = seededContext(FAILED_DELIVERY, {
      '58': FAILED_DELIVERY,
    })
    renderPage(context)
    expect(retryState('57')).toEqual(RESTING)
    expect(retryState('58')).toEqual(RESTING)

    fireEvent.click(retryButton('57'))
    expect(sent).toHaveLength(1)
    expect(sent[0]?.payload).toEqual({ deliveryId: 57 })
    expect(retryState('57')).toEqual(LOCKED)
    expect(retryState('58')).toEqual(OFF)

    act(() => {
      vi.advanceTimersByTime(300)
    })
    expect(retryState('57')).toEqual({ ...LOCKED, spinner: true })
    expect(retryState('58')).toEqual(OFF)
    fireEvent.click(retryButton('57'))
    fireEvent.click(retryButton('58'))
    expect(sent).toHaveLength(1)

    await act(async () => {
      answer(sent[0]?.requestId ?? '')
      for (let tick = 0; tick < 4; tick += 1) await Promise.resolve()
    })
    expect(retryState('57')).toEqual(RESTING)
    expect(retryState('58')).toEqual(RESTING)
  })
})

describe('HilosCommunicationsDeliveriesPage with personal texts hidden (HIL-1260)', () => {
  const HIDDEN = { _hidden: true }

  afterEach(cleanup)

  it('draws the mark beside the recipient id, and in place of the title and the error', () => {
    const { context } = seededContext({
      ...FAILED_DELIVERY,
      userLabel: HIDDEN,
      notificationTitle: HIDDEN,
      lastError: HIDDEN,
    })
    renderPage(context)

    // The only cell of the row the mark stands in is the recipient's: the title and
    // the error live in the row's details, closed until it is expanded.
    const cells = Array.from(
      document.querySelectorAll('table [data-id="hilos-table-row-57"] td'),
    ).filter((cell) => cell.querySelector('[data-id="hilos-hidden"]') !== null)
    expect(cells).toHaveLength(1)
    expect(cells[0]?.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Hidden (#3)',
    )
    fireEvent.click(
      document.querySelector(
        'table [data-id="hilos-table-expand-57"]',
      ) as Element,
    )

    const marks = document.querySelectorAll('table dd [data-id="hilos-hidden"]')
    expect(marks).toHaveLength(2)
    expect(document.querySelector('table dd')?.textContent).not.toContain('—')
  })
})

describe('HilosCommunicationsDeliveriesPage in the admin view mode', () => {
  const releases: (() => void)[] = []

  afterEach(() => {
    cleanup()
    for (const release of releases.splice(0)) release()
  })

  /**
   * Bind the session scope and the admin access the way bootHilos does, over
   * handshakes this harness emits.
   */
  function bindSession(scopes: ScopeManager) {
    const listeners: ((signal: ProjectSignal) => void)[] = []
    const connection = {
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'projectSignal') {
          listeners.push(listener as (signal: ProjectSignal) => void)
        }

        return () => {}
      },
    } as unknown as HilosConnection
    bindSessionScope(connection, scopes)
    releases.push(bindAdminAccess(scopes))

    return {
      /**
       * One handshake: who is behind the session, if anybody, and the node's
       * admin view mode, both as the backend stamps them (HIL-1253).
       *
       * @param user The person behind the session, or null for a guest.
       * @param viewMode The node's admin view mode.
       */
      handshake(
        user: { id: number; admin: boolean } | null,
        viewMode: boolean,
      ): void {
        const signal = {
          kind: 'project',
          type: 'handshake_response',
          data: {
            entities: {
              currentUser: user === null ? null : { ...user, name: 'Olena' },
            },
            data: { adminViewMode: viewMode },
          },
          envelope: {},
        } as unknown as ProjectSignal
        for (const listener of listeners) {
          listener(signal)
        }
      },
    }
  }

  it("a viewer finds a failed delivery's Retry standing in view mode", () => {
    const { context, sent } = seededContext()
    bindSession(context.scopes).handshake(null, true)
    renderPage(context)

    const button = retryButton()
    expect(button.disabled).toBe(true)
    expect(button.getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    fireEvent.click(button)
    expect(sent).toEqual([])
  })

  it('an admin on a node in the mode retries as today', async () => {
    const { context, sent, answer } = seededContext()
    bindSession(context.scopes).handshake({ id: 1, admin: true }, true)
    renderPage(context)

    const button = retryButton()
    expect(button.disabled).toBe(false)
    expect(button.getAttribute('aria-describedby')).toBeNull()
    fireEvent.click(button)
    expect(sent[0]?.action).toBe('communications_delivery_retry')
    expect(sent[0]?.payload).toEqual({ deliveryId: 57 })
    await act(async () => {
      answer(sent[0]?.requestId ?? '')
      for (let tick = 0; tick < 4; tick += 1) await Promise.resolve()
    })
  })
})

it('draws the channel shared head and journal without a duplicate channel plaque', () => {
  const h = communicationsHarness(HilosPages.COMMUNICATIONS_DELIVERIES)
  h.mount(<HilosCommunicationsDeliveriesPage context={h.context} />)
  expect(document.querySelectorAll('h1')).toHaveLength(1)
  expect(channelEl('hilos-page-head-title')?.textContent).toBe('Email')
  expect(channelEl('hilos-page-tabs')).not.toBeNull()
  expect(channelEl('hilos-viewport-table')).not.toBeNull()
  expect(
    document.querySelectorAll('[data-id="channel-head-description"]'),
  ).toHaveLength(1)
  expect(document.querySelector('span.form-label.d-block')).toBeNull()
  act(() => h.putSummary({ ...channelSummary, label: 'Live mail' }))
  expect(channelEl('hilos-page-head-title')?.textContent).toBe('Live mail')
  expect(h.sent).toEqual([])
})

it('updates formatted delivery moments live without a new window or losing table state', () => {
  vi.useFakeTimers()
  const reader = readerTimeZone()
  try {
    const createdAt = Date.parse('2026-10-24T03:30:00Z')
    const deliveredAt = createdAt + 15_000
    const invalidMoment = 8_640_000_000_000_001
    const browserZone = hilosBrowserTimeZone.get() ?? 'UTC'
    const readerZone =
      browserZone === 'Pacific/Honolulu' ? 'Asia/Tokyo' : 'Pacific/Honolulu'
    const { context, requests } = seededContext(
      { ...FAILED_DELIVERY, createdAt, deliveredAt },
      {
        '58': { ...FAILED_DELIVERY, createdAt: 0, deliveredAt: null },
        '59': {
          ...FAILED_DELIVERY,
          createdAt: invalidMoment,
          deliveredAt: invalidMoment,
        },
      },
    )
    act(() => reader.choose('UTC'))
    renderPage(context)

    const search = document.querySelector(
      '[data-id="hilos-table-search"]',
    ) as HTMLInputElement
    fireEvent.change(search, { target: { value: 'backup' } })
    act(() => vi.advanceTimersByTime(300))
    expect(search.value).toBe('backup')
    fireEvent.click(
      document.querySelector(
        'table [data-id="hilos-table-expand-57"]',
      ) as Element,
    )

    const table = document.querySelector('table')
    const row57 = document.querySelector('table [data-id="hilos-table-row-57"]')
    const cells57 = row57?.querySelectorAll('td')
    const row58 = document.querySelector('table [data-id="hilos-table-row-58"]')
    const cells58 = row58?.querySelectorAll('td')
    const row59 = document.querySelector('table [data-id="hilos-table-row-59"]')
    const cells59 = row59?.querySelectorAll('td')
    expect(cells57?.[0]?.textContent?.trim()).toBe(
      formatIndependent(createdAt, 'UTC'),
    )
    expect(cells57?.[4]?.textContent?.trim()).toBe(
      formatIndependent(deliveredAt, 'UTC'),
    )
    expect(cells58?.[0]?.textContent?.trim()).toBe(formatIndependent(0, 'UTC'))
    expect(cells58?.[0]?.textContent?.trim()).not.toBe('')
    expect(cells58?.[4]?.textContent?.trim()).toBe('—')
    expect(cells59?.[0]?.textContent?.trim()).toBe('—')
    expect(cells59?.[4]?.textContent?.trim()).toBe('—')
    expect(table?.querySelector('dd')?.textContent).toContain('Backup is ready')
    expect(readerZone).not.toBe(browserZone)

    const beforeZoneChange = { ...requests }
    act(() => reader.choose(readerZone))

    expect(hilosTimeZone.get()).toBe(readerZone)
    expect(requests).toEqual(beforeZoneChange)
    expect(document.querySelector('table')).toBe(table)
    expect(document.querySelector('table [data-id="hilos-table-row-57"]')).toBe(
      row57,
    )
    expect(
      (
        document.querySelector(
          '[data-id="hilos-table-search"]',
        ) as HTMLInputElement
      ).value,
    ).toBe('backup')
    expect(table?.querySelector('dd')?.textContent).toContain('Backup is ready')
    expect(row57?.querySelectorAll('td')[0]?.textContent?.trim()).toBe(
      formatIndependent(createdAt, readerZone),
    )
    expect(row57?.querySelectorAll('td')[4]?.textContent?.trim()).toBe(
      formatIndependent(deliveredAt, readerZone),
    )
    expect(row58?.querySelectorAll('td')[0]?.textContent?.trim()).toBe(
      formatIndependent(0, readerZone),
    )
    expect(row58?.querySelectorAll('td')[0]?.textContent?.trim()).not.toBe('')
    expect(row58?.querySelectorAll('td')[4]?.textContent?.trim()).toBe('—')
    expect(row59?.querySelectorAll('td')[0]?.textContent?.trim()).toBe('—')
    expect(row59?.querySelectorAll('td')[4]?.textContent?.trim()).toBe('—')
  } finally {
    cleanup()
    reader.release()
    vi.useRealTimers()
  }
})
