// The Angular peer of vue/src/admin/communications/HilosCommunicationsChannelConfigurationPage.test.ts
// and react/test/HilosCommunicationsChannelConfigurationPage.test.tsx (HIL-1050), under the
// same case names: the channel field's edit modal on the shared row-edit helper,
// the ↺ that resets only through a confirm dialog (HIL-1147), and the page in the
// admin view mode (HIL-1261): hidden values stay hidden while the field editor
// and reset retain their existing permissions and merge behavior.
import { setImmediate } from 'node:timers/promises'

import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionLifecycle,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createPageViewState,
  createSignal,
  pageIdentity,
  resolveHilosPath,
} from '@hilos/core/base'
import type {
  Hideable,
  HilosConnection,
  HilosPageKey,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
  TableViewportDescriptor,
} from '@hilos/core/base'
import type { HilosCommunicationsContext } from '@hilos/core/admin/communications'
import { HIDDEN_VALUE } from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { registerCommunicationsFieldResetCases } from '../../test-support/communicationsResetConfirmationCases.js'

import { HilosCommunicationsChannelConfigurationPage } from '../src/admin/communications/HilosCommunicationsChannelConfigurationPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'

const TABLE = 'hilosCommunicationsChannelFields'
const ROW_KEY = 'notifications.channel.sms.from'

function router(scopes: ScopeManager, resolveSecrets = true): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
      params: { channelId: 'sms' },
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) =>
      page === HilosPages.INTEGRATIONS_SECRETS && !resolveSecrets
        ? undefined
        : resolveHilosPath(page as HilosPageKey, params),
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

interface FieldSlot {
  channel: string
  field: string
  label: string
  type: string
  value: unknown
  valueSource: string
  defaultValue: unknown
  defaultValueSource: 'env' | 'default'
  secret: boolean
  editable: boolean
  resetDisabledReason: Hideable<string | null>
}

/** The `from` field of the sms channel, with the given effective value and source. */
function fromField(
  value: unknown,
  valueSource = 'settings',
  defaultValue: unknown = 'Hilos',
  defaultValueSource: 'env' | 'default' = 'default',
  resetDisabledReason: Hideable<string | null> = null,
): FieldSlot {
  return {
    channel: 'sms',
    field: 'from',
    label: 'From (sender id)',
    type: 'string',
    value,
    valueSource,
    defaultValue,
    defaultValueSource,
    secret: false,
    editable: true,
    resetDisabledReason,
  }
}

function seededContext(initial: FieldSlot[]): {
  context: HilosCommunicationsContext
  pushUpdate: (next: FieldSlot) => void
  pushRemove: () => void
  pushLeave: (next: FieldSlot) => void
  answer: (outcome: 'success' | 'fail', requestIndex?: number) => void
  sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }>
  focus: string[]
} {
  let rows = initial.slice()
  const focus: string[] = []
  const scopes = new ScopeManager()
  const pageScope = scopes.openPage(
    HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
  )
  for (const [key, value] of Object.entries({
    pageLabel: 'Channel',
    pageLead: 'A single communication channel and its configuration.',
    pageHeadOwner: {
      page: HilosPages.COMMUNICATIONS_CHANNEL,
      label: 'Channel',
      lead: 'A single communication channel and its configuration.',
      icon: 'bi-envelope-paper',
    },
    pageBreadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page: HilosPages.COMMUNICATIONS, label: 'Communications' },
      { page: HilosPages.COMMUNICATIONS_CHANNEL, label: 'Channel' },
    ],
    pageTabs: [
      { page: HilosPages.COMMUNICATIONS_CHANNEL, label: 'Overview' },
      {
        page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
        label: 'Configuration',
      },
      { page: HilosPages.COMMUNICATIONS_DELIVERIES, label: 'Deliveries' },
    ],
    pageChildren: [],
    channelSummary: {
      channel: 'sms',
      label: 'SMS',
      enabled: true,
      configured: true,
      driver: 'twilio',
      missingFields: 0,
      fieldCount: 5,
      secretFieldCount: 2,
      overriddenFieldCount: 1,
    },
  })) {
    pageScope.data.set(key, value)
  }
  const windowListeners = new Set<(signal: { data: unknown }) => void>()
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  const serveWindow = (
    page: string = HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
    tableKey: string = TABLE,
    descriptor?: TableViewportDescriptor,
  ): void => {
    const data = {
      page,
      tableKey,
      requestId: descriptor?.requestId,
      rows: rows.map((field) => ({
        rowKey: `notifications.channel.${field.channel}.${field.field}`,
        slots: { field },
      })),
      totalCount: rows.length,
      totalExact: true,
      firstAnchor: null,
      lastAnchor: null,
      offset: 0,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
    }
    for (const listener of windowListeners) {
      listener({ data })
    }
  }

  const connection = {
    registerTableWindow(): void {
      serveWindow()
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(
      page: string,
      tableKey: string,
      descriptor: TableViewportDescriptor,
    ): boolean {
      serveWindow(page, tableKey, descriptor)

      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    sendTableRowFocus(page: string, tableKey: string, rowKey: string): boolean {
      focus.push(rowKey)

      return true
    },
    on(
      event: string,
      listener: (signal: { data: unknown }) => void,
    ): () => void {
      if (event === 'tableWindow') {
        windowListeners.add(listener)

        return () => windowListeners.delete(listener)
      }
      if (event === 'tableViewportDelta') {
        deltaListeners.add(listener)

        return () => deltaListeners.delete(listener)
      }

      return () => {}
    },
  }
  const sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }> = []
  const replyListeners = new Map<
    string,
    Set<(signal: Record<string, unknown>) => void>
  >()
  const actions = new ActionLifecycle({
    sendAction: (
      action: string,
      payload: Record<string, unknown>,
      requestId?: string,
    ) => {
      sent.push({ action, payload, requestId })

      return true
    },
    on: (
      event: string,
      listener: (signal: Record<string, unknown>) => void,
    ) => {
      const listeners = replyListeners.get(event) ?? new Set()
      listeners.add(listener)
      replyListeners.set(event, listeners)

      return () => listeners.delete(listener)
    },
  } as unknown as ConstructorParameters<typeof ActionLifecycle>[0])

  return {
    context: {
      connection:
        connection as unknown as HilosCommunicationsContext['connection'],
      scopes,
      actions,
    },
    pushUpdate(next: FieldSlot): void {
      rows = [next]
      for (const listener of deltaListeners) {
        listener({
          data: {
            page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
            tableKey: TABLE,
            kind: 'row_updated',
            rowKey: ROW_KEY,
            row: { rowKey: ROW_KEY, slots: { field: next } },
          },
        })
      }
    },
    pushRemove(): void {
      rows = []
      for (const listener of deltaListeners) {
        listener({
          data: {
            page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
            tableKey: TABLE,
            kind: 'row_removed',
            rowKey: ROW_KEY,
            reason: 'deleted',
          },
        })
      }
    },
    // The row left this tab's window alive, and the frame that takes it off the screen
    // carries the row for the dialog holding it in focus.
    pushLeave(next: FieldSlot): void {
      rows = []
      for (const listener of deltaListeners) {
        listener({
          data: {
            page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
            tableKey: TABLE,
            kind: 'row_removed',
            rowKey: ROW_KEY,
            reason: 'left_set',
            row: { rowKey: ROW_KEY, slots: { field: next } },
          },
        })
      }
    },
    // Answer the last action sent, the way the server replies to it.
    answer(outcome: 'success' | 'fail', requestIndex = sent.length - 1): void {
      const last = sent[requestIndex]
      const event = outcome === 'success' ? 'actionSuccess' : 'actionError'
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          kind: event,
          action: last?.action,
          requestId: last?.requestId,
          reason: 'The channel refused the reset.',
        })
      }
    },
    sent,
    focus,
  }
}

/** Mount the page on the seeded rows. */
function mountPage(
  context: HilosCommunicationsContext,
  nav = router(context.scopes),
): ComponentFixture<HilosCommunicationsChannelConfigurationPage> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: nav }],
  })
  const fixture = TestBed.createComponent(
    HilosCommunicationsChannelConfigurationPage,
  )
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()

  return fixture
}

// The row's controls stand in the document twice — once in the table and once
// in the card the same row becomes on a narrow screen — so the button is looked
// up through the table, which says which of the two is clicked.
function editButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return (fixture.nativeElement as HTMLElement).querySelector(
    'table [data-id="hilos-channel-field-edit-from"]',
  ) as HTMLButtonElement
}

function resetButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return (fixture.nativeElement as HTMLElement).querySelector(
    'table [data-id="hilos-channel-field-reset-from"]',
  ) as HTMLButtonElement
}

function reasonButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return (fixture.nativeElement as HTMLElement).querySelector(
    'table button[hilosActionReason]',
  ) as HTMLButtonElement
}

/** Mount the page and open the modal on the seeded row. */
function openModal(
  context: HilosCommunicationsContext,
): ComponentFixture<HilosCommunicationsChannelConfigurationPage> {
  const fixture = mountPage(context)
  editButton(fixture).click()
  fixture.detectChanges()

  return fixture
}

function el(
  fixture: ComponentFixture<unknown>,
  id: string,
): HTMLElement | null {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `[data-id="${id}"]`,
  )
}

function valueInput(fixture: ComponentFixture<unknown>): HTMLInputElement {
  return el(fixture, 'hilos-channel-edit-value') as HTMLInputElement
}

function saveButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return el(fixture, 'hilos-channel-edit-save') as HTMLButtonElement
}

function confirmButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return el(fixture, 'hilos-channel-reset-confirm') as HTMLButtonElement
}

function cancelButton(root: HTMLElement): HTMLButtonElement {
  return Array.from(
    root.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
  ).find(
    (button) => button.textContent?.trim() === 'Cancel',
  ) as HTMLButtonElement
}

function typeDraft(fixture: ComponentFixture<unknown>, text: string): void {
  const input = valueInput(fixture)
  input.value = text
  input.dispatchEvent(new Event('input', { bubbles: true }))
  fixture.detectChanges()
}

describe('HilosCommunicationsChannelConfigurationPage shared head', () => {
  it('draws the channel identity and current tab above the fields table', () => {
    const { context } = seededContext([fromField('+1000')])
    const fixture = mountPage(context)
    const root = fixture.nativeElement as HTMLElement

    expect(root.querySelectorAll('h1')).toHaveLength(1)
    expect(el(fixture, 'hilos-page-head-title')?.textContent?.trim()).toBe(
      'SMS',
    )
    expect(
      el(fixture, 'hilos-breadcrumb')?.querySelector('[aria-current="page"]')
        ?.textContent,
    ).toContain('SMS')
    expect(
      el(
        fixture,
        `hilos-page-tab-${HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION}`,
      )?.getAttribute('aria-current'),
    ).toBe('page')
    expect(
      el(
        fixture,
        `hilos-page-tab-${HilosPages.COMMUNICATIONS_CHANNEL}`,
      )?.getAttribute('href'),
    ).toBe('/hilos/communications/channel/sms')
    expect(el(fixture, 'hilos-viewport-table')).not.toBeNull()
  })
})

describe('HilosCommunicationsChannelConfigurationPage edit modal', () => {
  it('opens on the committed value with save locked and the message line empty', () => {
    const { context } = seededContext([fromField('+1000')])
    const fixture = openModal(context)

    expect(valueInput(fixture).value).toBe('+1000')
    expect(saveButton(fixture).disabled).toBe(true)
    expect(el(fixture, 'hilos-channel-edit-notice')).toBeNull()
    expect(el(fixture, 'hilos-channel-edit-notice-idle')).not.toBeNull()
  })

  it('reloads a pristine edit when the live row changes elsewhere and says so', () => {
    const { context, pushUpdate } = seededContext([fromField('+1000')])
    const fixture = openModal(context)

    pushUpdate(fromField('+2000'))
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('+2000')
    expect(el(fixture, 'conflict-badge')).toBeNull()
    expect(el(fixture, 'hilos-channel-edit-notice')?.textContent).toContain(
      'Updated just now',
    )
    expect(saveButton(fixture).disabled).toBe(true)

    // The person types over the taken value: the note about it goes out.
    typeDraft(fixture, '+3000')
    expect(el(fixture, 'hilos-channel-edit-notice')).toBeNull()
    expect(saveButton(fixture).disabled).toBe(false)
  })

  it('sends nothing on Enter while a conflict stands', () => {
    const { context, pushUpdate, sent } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    typeDraft(fixture, '+mine')
    pushUpdate(fromField('+theirs'))
    fixture.detectChanges()

    valueInput(fixture).form?.dispatchEvent(
      new Event('submit', { cancelable: true }),
    )
    fixture.detectChanges()

    expect(sent).toHaveLength(0)
    expect(el(fixture, 'conflict-badge')).not.toBeNull()
  })

  it('surfaces a conflict on a dirty edit, hides merge, and Keep mine sends mine', () => {
    const { context, pushUpdate, sent } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    typeDraft(fixture, '+mine')

    pushUpdate(fromField('+theirs'))
    fixture.detectChanges()

    expect(el(fixture, 'conflict-badge')).not.toBeNull()
    expect(el(fixture, 'hilos-channel-edit-notice')?.textContent).toContain(
      'Changed elsewhere to "+theirs"',
    )
    expect(el(fixture, 'conflict-merge')).toBeNull()
    expect(saveButton(fixture).disabled).toBe(true)
    expect(valueInput(fixture).value).toBe('+mine')

    el(fixture, 'conflict-accept-mine')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'conflict-badge')).toBeNull()
    expect(el(fixture, 'hilos-channel-edit-notice')).toBeNull()
    expect(saveButton(fixture).disabled).toBe(false)

    saveButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('communications_channel_set')
    expect(sent[0]?.payload).toMatchObject({
      channel: 'sms',
      field: 'from',
      value: '+mine',
    })
  })

  it('holds the edit open and locks Cancel while saving, then keeps a refused draft', async () => {
    const { context, sent, answer, focus } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    typeDraft(fixture, '+pending')
    const field = valueInput(fixture)
    const modal = el(fixture, 'modal')!

    saveButton(fixture).click()
    saveButton(fixture).click()
    fixture.detectChanges()

    const close = el(fixture, 'modal-close') as HTMLButtonElement
    const cancel = cancelButton(fixture.nativeElement as HTMLElement)
    expect(sent).toHaveLength(1)
    expect(close.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)
    expect(field.matches(':disabled')).toBe(true)
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('+pending')
    close.click()
    cancel.click()
    el(fixture, 'modal')?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    modal.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    answer('fail')
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()

    expect(el(fixture, 'modal')).toBe(modal)
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('+pending')
    expect(field.matches(':disabled')).toBe(false)
    expect(close.disabled).toBe(false)
    expect(cancel.disabled).toBe(false)
    expect(el(fixture, 'modal-confirm')).toBeNull()
    expect(el(fixture, 'hilos-action-error')?.textContent).toContain(
      'The channel refused the reset.',
    )
    cancel.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal-confirm-discard')).not.toBeNull()
    el(fixture, 'modal-confirm-cancel')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm')).toBeNull()
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('+pending')

    saveButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toHaveLength(2)
    answer('success')
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('Take theirs sets the field to the live value, says so, and locks save', () => {
    const { context, pushUpdate } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    typeDraft(fixture, '+mine')
    pushUpdate(fromField('+theirs'))
    fixture.detectChanges()

    el(fixture, 'conflict-accept-theirs')?.click()
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('+theirs')
    expect(el(fixture, 'conflict-badge')).toBeNull()
    expect(el(fixture, 'hilos-channel-edit-notice')?.textContent).toContain(
      'Updated just now',
    )
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('locks save as Deleted and keeps the draft when the row goes under the modal', () => {
    const { context, pushRemove } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    typeDraft(fixture, '+mine')
    pushRemove()
    fixture.detectChanges()

    expect(el(fixture, 'hilos-channel-edit-notice')?.textContent).toContain(
      'Deleted elsewhere',
    )
    expect(saveButton(fixture).disabled).toBe(true)
    expect(saveButton(fixture).textContent?.trim()).toBe('Deleted')
    expect(valueInput(fixture).value).toBe('+mine')
    expect(el(fixture, 'modal')).not.toBeNull()
  })

  it('follows a row that left the window under the modal: Updated just now, not Deleted', () => {
    const { context, pushLeave } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    // The other tab's save moved the row under the order or out of the filter: the screen
    // gates the departure, the dialog holding the row in focus reads the body off the frame.
    pushLeave(fromField('+2000'))
    fixture.detectChanges()
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('+2000')
    expect(el(fixture, 'hilos-channel-edit-notice')?.textContent).toContain(
      'Updated just now',
    )
    expect(saveButton(fixture).textContent?.trim()).toBe('Save')
  })

  it('takes the row into focus on open and lets it go on close', () => {
    const { context, focus } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    expect(focus).toEqual([ROW_KEY])

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('asks before discarding a changed draft, and closes a pristine one at once', () => {
    const { context } = seededContext([fromField('+1000')])
    const fixture = openModal(context)
    typeDraft(fixture, '+mine')

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    // The discard question is the modal's own confirm step: the dialog stays.
    expect(el(fixture, 'modal')).not.toBeNull()
    expect(el(fixture, 'modal-confirm-discard')).not.toBeNull()

    el(fixture, 'modal-confirm-discard')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
  })
})

describe('HilosCommunicationsChannelConfigurationPage reset dialog', () => {
  registerCommunicationsFieldResetCases({ expect, it, vi }, async () => {
    const h = seededContext([fromField('+1000')])
    const nav = router(h.context.scopes)
    const fixture = mountPage(h.context, nav)
    async function run(operation: () => void | Promise<void>) {
      await operation()
      fixture.detectChanges()
      await fixture.whenStable()
      fixture.detectChanges()
    }
    const replaceContext = async () => {
      const next = seededContext([fromField('+2000')])
      await run(() => fixture.componentRef.setInput('context', next.context))
    }
    const currentRoute = nav.currentRoute as ReturnType<
      typeof createSignal<PageRouteMatch>
    >
    const original = currentRoute.get()
    return {
      sent: h.sent,
      focus: h.focus,
      run,
      resetElsewhere: () => h.pushUpdate(fromField('+env', 'env')),
      restoreOverride: () => h.pushUpdate(fromField('+1000')),
      typeDraft: (value) =>
        run(() => {
          const input = valueInput(fixture)
          input.value = value
          input.dispatchEvent(new Event('input', { bubbles: true }))
        }),
      leave: () =>
        currentRoute.set({ ...original, params: { channelId: 'email' } }),
      revisit: () => currentRoute.set(original),
      replaceContext,
      answer: (success, requestIndex) =>
        run(async () => {
          h.answer(success ? 'success' : 'fail', requestIndex)
          // The core action reply settles outside Angular's render tasks.
          await setImmediate()
        }),
    }
  })
  function openReset(
    context: HilosCommunicationsContext,
  ): ComponentFixture<HilosCommunicationsChannelConfigurationPage> {
    const fixture = mountPage(context)
    resetButton(fixture).click()
    fixture.detectChanges()

    return fixture
  }

  /** Answer the action and let the page take the reply. */
  async function reply(
    fixture: ComponentFixture<unknown>,
    answer: (outcome: 'success' | 'fail') => void,
    outcome: 'success' | 'fail',
  ): Promise<void> {
    answer(outcome)
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
  }

  it('opens on ↺ with the row in focus and sends nothing', () => {
    const { context, sent, focus } = seededContext([fromField('+1000')])
    const fixture = openReset(context)
    const reset = el(fixture, 'hilos-channel-field-reset-from')

    expect(reset?.getAttribute('title')).toBe('Reset to default')
    expect(reset?.getAttribute('aria-label')).toBe('Reset to default')

    expect(el(fixture, 'modal')?.textContent).toContain(
      'Reset · From (sender id)',
    )
    expect(focus).toEqual([ROW_KEY])
    expect(sent).toEqual([])
  })

  it('shows the value now and where it goes back to', () => {
    const { context } = seededContext([fromField('+1000')])
    const fixture = openReset(context)

    expect(el(fixture, 'hilos-channel-reset-now')?.textContent?.trim()).toBe(
      '+1000',
    )
    expect(
      el(fixture, 'hilos-channel-reset-default')?.textContent?.trim(),
    ).toBe('Hilos Default')
  })

  it.each([
    [0, '0'],
    [false, 'Off'],
    [null, '—'],
    ['', '—'],
  ])('keeps the channel fallback value %s typed', (value, expected) => {
    const { context } = seededContext([fromField('+1000', 'settings', value)])
    const fixture = openReset(context)

    expect(
      el(fixture, 'hilos-channel-reset-default')?.textContent?.trim(),
    ).toBe(`${expected} Default`)
  })

  it('shows the env fallback source and follows a live row update', () => {
    const { context, pushUpdate } = seededContext([
      fromField('+1000', 'settings', '+1200', 'env'),
    ])
    const fixture = openReset(context)

    expect(
      el(fixture, 'hilos-channel-reset-default')?.textContent?.trim(),
    ).toBe('+1200 From env')

    pushUpdate(fromField('+1000', 'settings', false, 'default'))
    fixture.detectChanges()

    expect(
      el(fixture, 'hilos-channel-reset-default')?.textContent?.trim(),
    ).toBe('Off Default')
  })

  it('Reset sends the reset and closes on success, letting the row go', async () => {
    const { context, sent, focus, answer } = seededContext([fromField('+1000')])
    const fixture = openReset(context)

    confirmButton(fixture).click()
    fixture.detectChanges()
    expect(sent.map(({ action, payload }) => ({ action, payload }))).toEqual([
      {
        action: 'communications_channel_reset',
        payload: { channel: 'sms', field: 'from' },
      },
    ])

    await reply(fixture, answer, 'success')
    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('Cancel sends nothing and lets the row go', () => {
    const { context, sent, focus } = seededContext([fromField('+1000')])
    const fixture = openReset(context)

    cancelButton(fixture.nativeElement as HTMLElement).click()
    fixture.detectChanges()

    expect(el(fixture, 'modal')).toBeNull()
    expect(sent).toEqual([])
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('keeps the dialog open with the refusal on a failed reset', async () => {
    const { context, answer } = seededContext([fromField('+1000')])
    const fixture = openReset(context)

    confirmButton(fixture).click()
    fixture.detectChanges()
    await reply(fixture, answer, 'fail')

    expect(el(fixture, 'modal')).not.toBeNull()
    expect(el(fixture, 'hilos-action-error')?.textContent).toContain(
      'The channel refused the reset.',
    )
  })

  it('says a reset elsewhere and locks Reset', () => {
    const { context, pushUpdate } = seededContext([fromField('+1000')])
    const fixture = openReset(context)
    expect(el(fixture, 'hilos-channel-reset-gone')).toBeNull()

    pushUpdate(fromField('+env', 'env'))
    fixture.detectChanges()

    expect(el(fixture, 'hilos-channel-reset-gone')?.textContent?.trim()).toBe(
      'Already reset elsewhere.',
    )
    expect(el(fixture, 'hilos-channel-reset-now')?.textContent?.trim()).toBe(
      '+env',
    )
    expect(confirmButton(fixture).disabled).toBe(true)
  })

  it('locks ↺ while the value is not the admin one', () => {
    const { context } = seededContext([fromField('+env', 'env')])
    const fixture = mountPage(context)

    expect(resetButton(fixture).disabled).toBe(true)
  })

  it('explains a disabled reset with the server reason and sends no action', () => {
    const reason = 'This field is configured by the environment.'
    const { context, sent } = seededContext([
      fromField('+env', 'env', 'Hilos', 'default', reason),
    ])
    const fixture = mountPage(context)
    const reset = resetButton(fixture)
    const why = reasonButton(fixture)

    expect(reset.disabled).toBe(true)
    expect(why.type).toBe('button')
    expect(why.getAttribute('aria-label')).toBe(
      'Why this action is unavailable',
    )
    expect(why.hidden).toBe(false)
    why.click()
    fixture.detectChanges()

    const dialog = document.querySelector<HTMLElement>('[data-id="modal"]')
    expect(dialog?.getAttribute('aria-label')).toBe('Action unavailable')
    expect(
      document.querySelector('[data-id="hilos-action-reason-body"]')
        ?.textContent,
    ).toContain(reason)
    expect(el(fixture, 'hilos-channel-reset-confirm')).toBeNull()
    expect(sent).toEqual([])

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason-close"]',
      )!
      .click()
    fixture.detectChanges()
  })

  it('hides a hidden reason from the title and draws its standard mark', () => {
    const { context, sent } = seededContext([
      fromField('+env', 'env', 'Hilos', 'default', HIDDEN_VALUE),
    ])
    const fixture = mountPage(context)
    const why = reasonButton(fixture)

    expect(why.hidden).toBe(false)
    expect(why.hasAttribute('title')).toBe(false)
    why.click()
    fixture.detectChanges()

    const body = document.querySelector<HTMLElement>(
      '[data-id="hilos-action-reason-body"]',
    )
    expect(body?.querySelector('[data-id="hilos-hidden"]')).not.toBeNull()
    expect(body?.textContent?.trim()).toBe('Hidden')
    expect(why.hasAttribute('title')).toBe(false)
    expect(document.body.textContent).not.toContain('_hidden')
    expect(sent).toEqual([])

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason-close"]',
      )!
      .click()
    fixture.detectChanges()
  })

  it('tracks a reason clearing and returning with the live field row', () => {
    const initialReason = 'This field is configured by the environment.'
    const nextReason = 'The field still comes from the application default.'
    const { context, pushUpdate, sent } = seededContext([
      fromField('+env', 'env', 'Hilos', 'default', initialReason),
    ])
    const fixture = mountPage(context)
    const reset = resetButton(fixture)
    const why = reasonButton(fixture)

    why.click()
    fixture.detectChanges()
    const body = document.querySelector<HTMLElement>(
      '[data-id="hilos-action-reason-body"]',
    )

    pushUpdate(fromField('+admin', 'settings'))
    fixture.detectChanges()
    expect(reset.disabled).toBe(false)
    expect(why.hidden).toBe(true)
    expect(why.hasAttribute('title')).toBe(false)
    expect(body?.textContent).toContain(initialReason)

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason-close"]',
      )!
      .click()
    fixture.detectChanges()

    pushUpdate(fromField('+env', 'env', 'Hilos', 'default', nextReason))
    fixture.detectChanges()
    expect(reset.disabled).toBe(true)
    expect(why.hidden).toBe(false)
    why.click()
    fixture.detectChanges()
    expect(
      document.querySelector('[data-id="hilos-action-reason-body"]')
        ?.textContent,
    ).toContain(nextReason)
    expect(sent).toEqual([])

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason-close"]',
      )!
      .click()
    fixture.detectChanges()
  })
})

describe('HilosCommunicationsChannelConfigurationPage in the admin view mode', () => {
  const releases: (() => void)[] = []

  afterEach(() => {
    for (const release of releases.splice(0)) release()
  })

  /**
   * Bind the session scope and the admin access the way bootHilos does, over
   * handshakes this harness emits.
   */
  function bindSession() {
    const listeners: ((signal: ProjectSignal) => void)[] = []
    const connection = {
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'projectSignal') {
          listeners.push(listener as (signal: ProjectSignal) => void)
        }

        return () => {}
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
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

  it.each([true, false])(
    'shows both secret statuses to a viewer (resolves=%s)',
    (resolves) => {
      bindSession().handshake(null, true)
      const { context, sent } = seededContext([
        {
          ...fromField(null, 'env'),
          field: 'api_key',
          label: 'API key',
          secret: true,
          editable: false,
        },
        {
          ...fromField(null, 'default'),
          field: 'signing_secret',
          label: 'Signing secret',
          secret: true,
          editable: false,
        },
        { ...fromField('+1000'), value: { _hidden: true } },
      ])
      const nav = router(context.scopes, resolves)
      const outlet = createPageViewState(nav)
      outlet.setPages({ [HilosPages.INTEGRATIONS_SECRETS]: true })
      releases.push(outlet.dispose)
      const fixture = mountPage(context, nav)
      const root = fixture.nativeElement as HTMLElement
      const rows = root.querySelectorAll('table tbody tr')
      expect(rows).toHaveLength(3)
      const path = resolveHilosPath(HilosPages.INTEGRATIONS_SECRETS)

      for (const [index, status] of ['Set in env', 'Not set'].entries()) {
        const row = rows[index]!
        expect(row.textContent?.replace(/\s+/g, ' ')).toContain(
          `${status} · kept in Integrations`,
        )
        expect(row.querySelector('button')).toBeNull()
        const link = row.querySelector('a')
        if (resolves) {
          expect(link?.getAttribute('href')).toBe(path)
          expect(link?.getAttribute('aria-disabled')).toBeNull()
          expect(link?.textContent?.trim()).toBe('Integrations')
          expect(link?.querySelector('i')?.getAttribute('aria-hidden')).toBe(
            'true',
          )
          link!.click()
        } else {
          expect(link).toBeNull()
        }
      }

      if (resolves) {
        expect(nav.navigate).toHaveBeenCalledTimes(2)
        expect(nav.navigate).toHaveBeenCalledWith(path)
      } else {
        expect(nav.navigate).not.toHaveBeenCalled()
      }
      expect(editButton(fixture).disabled).toBe(false)
      expect(resetButton(fixture).disabled).toBe(false)
      expect(sent).toEqual([])
    },
  )

  it('a viewer opens a field edit, sees the hidden mark instead of an input, and closes via Cancel', () => {
    const { handshake } = bindSession()
    handshake(null, true)
    const { context, sent, focus } = seededContext([
      { ...fromField('+1000'), value: { _hidden: true } },
    ])
    const fixture = mountPage(context)

    expect(editButton(fixture).disabled).toBe(false)
    editButton(fixture).click()
    fixture.detectChanges()

    expect(valueInput(fixture)).toBeNull()
    expect(el(fixture, 'hilos-hidden')).not.toBeNull()

    expect(saveButton(fixture).disabled).toBe(true)
    saveButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toEqual([])

    const cancel = cancelButton(fixture.nativeElement as HTMLElement)
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    fixture.detectChanges()

    expect(el(fixture, 'modal-confirm-discard')).toBeNull()
    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('a viewer opens the reset of an overridden field with a hidden value and has nothing to reset with', () => {
    const { handshake } = bindSession()
    handshake(null, true)
    const { context, sent, focus } = seededContext([
      { ...fromField('+1000', 'settings'), value: { _hidden: true } },
    ])
    const fixture = mountPage(context)

    expect(resetButton(fixture).disabled).toBe(false)
    resetButton(fixture).click()
    fixture.detectChanges()

    expect(focus).toEqual([ROW_KEY])
    expect(
      el(fixture, 'hilos-channel-reset-now')?.querySelector(
        '[data-id="hilos-hidden"]',
      ),
    ).not.toBeNull()
    expect(confirmButton(fixture).disabled).toBe(true)
    expect(confirmButton(fixture).getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirmButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toEqual([])

    const cancel = cancelButton(fixture.nativeElement as HTMLElement)
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    fixture.detectChanges()

    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })
})
