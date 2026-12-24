// The return-address edit modal on the shared row-edit helper (HIL-1134): it
// holds the address row in focus, reloads a pristine modal when the address
// changes elsewhere and says so, shows the conflict chrome without Merge on a
// changed one and answers Keep mine / Take theirs, locks save as "Deleted" when
// the row goes, and asks before discarding a changed draft. The ↺ resets the
// address only through a confirm dialog (HIL-1147).
import { flushPromises, mount } from '@vue/test-utils'
import type { DOMWrapper, VueWrapper } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { registerOauthRedirectResetCases } from '../../../../test-support/oauthResetConfirmationCases.js'
import {
  ActionLifecycle,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  hilosToasts,
  lazyPage,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  createAppPageRouter,
  createPageViewState,
  pageIdentity,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
} from '@hilos/core/base'
import type { HilosSecurityOauthContext } from '@hilos/core/admin/security'

import HilosSecurityOauthPage from './HilosSecurityOauthPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'

const REDIRECT_TABLE = 'hilosSecurityOauthRedirect'
const PROVIDERS_TABLE = 'hilosSecurityOauthProviders'
const ROW_KEY = 'oauth_redirect_uri'

function router(
  scopes: ScopeManager,
  overrides?: Partial<Pick<HilosRouter, 'resolvePath' | 'navigate'>>,
): HilosRouter {
  const scope = scopes.page()
  if (!scope) throw new Error('The Security page scope must be open.')
  scope.data.set('pageLabel', 'OAuth providers')
  scope.data.set('pageLead', 'Providers used for sign-in.')
  scope.data.set('pageHeadOwner', {
    page: HilosPages.SECURITY,
    label: 'Security Center',
    lead: 'Security policies and sign-in.',
    icon: 'bi-shield-lock',
  })
  scope.data.set('pageBreadcrumb', [
    { page: HilosPages.DASHBOARD, label: 'Hilos' },
    { page: HilosPages.SECURITY, label: 'Security Center' },
  ])
  scope.data.set('pageTabs', [
    { page: HilosPages.SECURITY, label: 'Overview' },
    { page: HilosPages.SECURITY_2FA, label: 'Two-factor' },
    {
      page: HilosPages.SECURITY_STEP_UP,
      label: 'Operations that ask for confirmation',
    },
    { page: HilosPages.SECURITY_OAUTH, label: 'OAuth providers' },
    { page: HilosPages.SECURITY_SIGN_IN_METHODS, label: 'Sign-in methods' },
    { page: HilosPages.SECURITY_IMPERSONATION, label: 'Impersonation' },
  ])
  scope.data.set('pageChildren', [])
  const paths = createAppPageRouter({})
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.SECURITY_OAUTH,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath:
      overrides?.resolvePath ?? ((page, params) => paths.path(page, params)),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: overrides?.navigate ?? vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

/** The return-address row's slot, with the given value and, unless named, its usual source. */
function redirectSlot(
  value: unknown,
  source?: string,
): Record<string, unknown> {
  return {
    value,
    source: source ?? (value === '' ? 'default' : 'db'),
    setState: value !== '',
    defaultValue: '',
    defaultSource: 'default',
    defaultSetState: false,
  }
}

function seededContext(
  initial: unknown,
  fallback: Record<string, unknown> = {},
  providerOverrides: Record<string, Record<string, unknown>> = {},
): {
  context: HilosSecurityOauthContext
  pushUpdate: (
    value: unknown,
    source?: string,
    fallback?: Record<string, unknown>,
  ) => void
  pushRemove: () => void
  answer: (
    outcome: 'success' | 'fail',
    errorCode?: string,
    requestId?: string,
  ) => void
  sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }>
  focus: string[]
} {
  let rows = [{ ...redirectSlot(initial), ...fallback }]
  const focus: string[] = []
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_OAUTH)
  const windowListeners = new Set<(signal: { data: unknown }) => void>()
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  const serveWindow = (tableKey: string): void => {
    if (tableKey === PROVIDERS_TABLE) {
      const data = {
        page: HilosPages.SECURITY_OAUTH,
        tableKey,
        rows: [
          { providerKey: 'oauth:github', label: 'GitHub' },
          { providerKey: 'oauth:google', label: 'Google' },
        ].map(({ providerKey, label }) => ({
          rowKey: providerKey,
          slots: {
            provider: {
              providerKey,
              label,
              builtIn: true,
              configured: true,
              missingFields: 0,
              secretSet: true,
              clientIdSource: 'db',
              ...(providerOverrides[providerKey] ?? {}),
            },
          },
        })),
        totalCount: 2,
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

      return
    }
    const served = tableKey === REDIRECT_TABLE ? rows : []
    const data = {
      page: HilosPages.SECURITY_OAUTH,
      tableKey,
      rows: served.map((redirect) => ({
        rowKey: ROW_KEY,
        slots: { redirect },
      })),
      totalCount: served.length,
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
  const pushDelta = (data: Record<string, unknown>): void => {
    for (const listener of deltaListeners) {
      listener({
        data: {
          page: HilosPages.SECURITY_OAUTH,
          tableKey: REDIRECT_TABLE,
          ...data,
        },
      })
    }
  }

  const connection = {
    registerTableWindow(tableKey: string): void {
      serveWindow(tableKey)
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(_page: string, tableKey: string): boolean {
      serveWindow(tableKey)

      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    sendTableRowFocus(
      _page: string,
      _tableKey: string,
      rowKey: string,
    ): boolean {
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
        connection as unknown as HilosSecurityOauthContext['connection'],
      scopes,
      actions,
    },
    pushUpdate(
      value: unknown,
      source?: string,
      fallback: Record<string, unknown> = {},
    ): void {
      rows = [{ ...redirectSlot(value, source), ...fallback }]
      pushDelta({
        kind: 'row_updated',
        rowKey: ROW_KEY,
        row: { rowKey: ROW_KEY, slots: { redirect: rows[0] } },
      })
    },
    pushRemove(): void {
      rows = []
      pushDelta({ kind: 'row_removed', rowKey: ROW_KEY, reason: 'deleted' })
    },
    // Answer the named action (or the latest), the way the server replies to it.
    answer(
      outcome: 'success' | 'fail',
      errorCode?: string,
      requestId?: string,
    ): void {
      const last = sent[sent.length - 1]
      const event = outcome === 'success' ? 'actionSuccess' : 'actionError'
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          kind: event,
          action: last?.action,
          requestId: requestId ?? last?.requestId,
          reason: 'The address refused the reset.',
          ...(errorCode !== undefined ? { errorCode } : {}),
        })
      }
    },
    sent,
    focus,
  }
}

const mounted: ReturnType<typeof mount>[] = []
const disposeViewMaps: Array<() => void> = []

afterEach(() => {
  for (const wrapper of mounted.splice(0)) {
    wrapper.unmount()
  }
  for (const dispose of disposeViewMaps.splice(0)) dispose()
  document.body.classList.remove('modal-open')
})

function modalEl(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function valueInput(): HTMLInputElement {
  return modalEl('hilos-oauth-redirect-input') as HTMLInputElement
}

function saveButton(): HTMLButtonElement {
  return modalEl('hilos-oauth-redirect-save') as HTMLButtonElement
}

function notice(): HTMLElement | null {
  return modalEl('hilos-oauth-redirect-edit-notice')
}

function cancelButton(): HTMLButtonElement {
  return Array.from(
    document.querySelectorAll<HTMLButtonElement>(
      '[data-id="modal"] .modal-footer button',
    ),
  ).find((button) => button.textContent?.trim() === 'Cancel')!
}

// The fieldset the modal stands its body in; a save in flight disables it.
function bodyLock(): HTMLFieldSetElement | null {
  return document.querySelector('[data-id="modal"] .modal-body > fieldset')
}

// Every way a person closes the dialog: the ×, Cancel, Escape and the backdrop.
function tryClosing(): void {
  modalEl('modal-close')?.click()
  cancelButton().click()
  modalEl('modal')?.dispatchEvent(
    new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
  )
  modalEl('modal')?.click()
}

async function typeDraft(text: string): Promise<void> {
  const input = valueInput()
  input.value = text
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

/** Mount the page and open the modal on the seeded address. */
async function openModal(context: HilosSecurityOauthContext): Promise<void> {
  const wrapper = mount(HilosSecurityOauthPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: router(context.scopes) } },
  })
  mounted.push(wrapper)
  await nextTick()
  modalEl('hilos-oauth-redirect-edit')?.click()
  await nextTick()
}

/** Let a live frame reach the modal. */
async function settle(): Promise<void> {
  await nextTick()
  await nextTick()
}

/** Return the `Secret` column cell of a providers table row, located by its header. */
function secretCell(
  wrapper: Pick<VueWrapper, 'findAll'>,
  row: DOMWrapper<Element>,
): DOMWrapper<Element> {
  const secretIndex = wrapper
    .findAll('table thead th')
    .findIndex((header) => header.text().trim() === 'Secret')
  expect(secretIndex).toBeGreaterThanOrEqual(0)
  const cells = row.findAll('td')
  expect(cells.length).toBeGreaterThan(secretIndex)

  return cells[secretIndex]!
}

/** Collapse surrounding and internal whitespace in a table cell's text. */
function cellText(cell: DOMWrapper<Element>): string {
  return cell.text().replace(/\s+/g, ' ').trim()
}

describe('HilosSecurityOauthPage return-address modal', () => {
  it('opens on the live value with save locked and the message line empty', async () => {
    const { context } = seededContext('https://a.example/cb')
    await openModal(context)

    expect(document.body.querySelectorAll('h1')).toHaveLength(1)
    expect(document.body.querySelector('h1')?.textContent?.trim()).toBe(
      'Security Center',
    )
    const tabs = document.body.querySelector(
      'nav[aria-label="Security Center pages"]',
    )
    expect(tabs?.querySelectorAll('a')).toHaveLength(6)
    expect(
      tabs?.querySelector('[aria-current="page"]')?.textContent?.trim(),
    ).toBe('OAuth providers')
    expect(document.body.textContent).toContain('Providers used for sign-in.')
    expect(
      document.body.querySelector('[data-id="hilos-admin-children"]'),
    ).toBeNull()
    const table = document.body.querySelector('table')
    expect(table?.getAttribute('aria-labelledby')).toBe(
      document.body.querySelector('h1')?.id,
    )

    expect(valueInput().value).toBe('https://a.example/cb')
    expect(saveButton().disabled).toBe(true)
    expect(notice()).toBeNull()
    expect(modalEl('hilos-oauth-redirect-edit-notice-idle')).not.toBeNull()
  })

  it('sends nothing on Enter while a conflict stands', async () => {
    const { context, pushUpdate, sent } = seededContext('https://a.example/cb')
    await openModal(context)
    await typeDraft('https://mine.example/cb')
    pushUpdate('https://b.example/cb')
    await settle()

    valueInput().form?.dispatchEvent(new Event('submit', { cancelable: true }))
    await nextTick()

    expect(sent).toHaveLength(0)
    expect(modalEl('conflict-badge')).not.toBeNull()
  })

  it('reloads a pristine edit when the address changes elsewhere and says so', async () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    await openModal(context)

    pushUpdate('https://b.example/cb')
    await settle()

    expect(valueInput().value).toBe('https://b.example/cb')
    expect(modalEl('conflict-badge')).toBeNull()
    expect(notice()?.textContent).toContain('Updated just now')
    expect(saveButton().disabled).toBe(true)
  })

  it('surfaces a conflict on a changed edit, without Merge, and Keep mine sends mine', async () => {
    const { context, pushUpdate, sent } = seededContext('https://a.example/cb')
    await openModal(context)
    await typeDraft('https://mine.example/cb')

    pushUpdate('')
    await settle()

    expect(modalEl('conflict-badge')).not.toBeNull()
    expect(notice()?.textContent).toContain('Changed elsewhere to "—"')
    expect(modalEl('conflict-merge')).toBeNull()
    expect(saveButton().disabled).toBe(true)

    modalEl('conflict-accept-mine')?.click()
    await nextTick()
    expect(modalEl('conflict-badge')).toBeNull()
    expect(saveButton().disabled).toBe(false)

    saveButton().click()
    await nextTick()
    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('security_oauth_redirect_set')
    expect(sent[0]?.payload).toMatchObject({ value: 'https://mine.example/cb' })
  })

  it('Take theirs puts the live value in, says so, and locks save', async () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    await openModal(context)
    await typeDraft('https://mine.example/cb')
    pushUpdate('https://b.example/cb')
    await settle()

    modalEl('conflict-accept-theirs')?.click()
    await nextTick()

    expect(valueInput().value).toBe('https://b.example/cb')
    expect(notice()?.textContent).toContain('Updated just now')
    expect(saveButton().disabled).toBe(true)
  })

  it('locks save as Deleted and keeps the draft when the row goes under the modal', async () => {
    const { context, pushRemove } = seededContext('https://a.example/cb')
    await openModal(context)
    await typeDraft('https://mine.example/cb')
    pushRemove()
    await settle()

    expect(notice()?.textContent).toContain('Deleted elsewhere')
    expect(saveButton().disabled).toBe(true)
    expect(saveButton().textContent?.trim()).toBe('Deleted')
    expect(valueInput().value).toBe('https://mine.example/cb')
  })

  it('takes the row into focus on open, lets it go on close, and asks before discarding a changed draft', async () => {
    const { context, focus } = seededContext('https://a.example/cb')
    await openModal(context)
    expect(focus).toEqual([ROW_KEY])
    await typeDraft('https://mine.example/cb')

    modalEl('modal-close')?.click()
    await nextTick()
    expect(modalEl('modal-confirm-discard')).not.toBeNull()

    modalEl('modal-confirm-discard')?.click()
    await nextTick()
    expect(modalEl('modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('closes a pristine edit on Save without a request', async () => {
    const { context, sent } = seededContext('https://a.example/cb')
    await openModal(context)

    valueInput().form?.dispatchEvent(new Event('submit', { cancelable: true }))
    await nextTick()

    expect(sent).toHaveLength(0)
    expect(modalEl('modal')).toBeNull()
  })

  it('holds the dialog and locks its body while the save is in flight, and frees the same field after a refusal', async () => {
    const { context, sent, answer, focus } = seededContext(
      'https://a.example/cb',
    )
    await openModal(context)
    await typeDraft('https://mine.example/cb')
    const field = valueInput()
    const body = bodyLock()
    const cancel = cancelButton()
    const close = modalEl('modal-close') as HTMLButtonElement
    expect(body?.contains(field)).toBe(true)
    expect(body?.disabled).toBe(false)

    saveButton().click()
    await nextTick()
    expect(sent.map((entry) => entry.action)).toEqual([
      'security_oauth_redirect_set',
    ])
    expect(body?.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)
    expect(close.disabled).toBe(true)
    tryClosing()
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('modal-confirm')).toBeNull()
    expect(focus).toEqual([ROW_KEY])

    answer('fail')
    await flushPromises()
    expect(modalEl('modal')).not.toBeNull()
    expect(bodyLock()).toBe(body)
    expect(valueInput()).toBe(field)
    expect(field.value).toBe('https://mine.example/cb')
    expect(body?.disabled).toBe(false)
    expect(cancel.disabled).toBe(false)
    expect(close.disabled).toBe(false)

    await typeDraft('https://mine.example/again')
    saveButton().click()
    await nextTick()
    expect(sent[1]?.payload).toMatchObject({
      value: 'https://mine.example/again',
    })
    answer('success')
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })
})

it('leaves a late edit refusal with its original context', async () => {
  const old = seededContext('https://a.example/cb')
  const next = seededContext('https://b.example/cb')
  await openModal(old.context)
  await typeDraft('https://mine.example/cb')
  saveButton().click()
  await nextTick()
  expect(old.sent).toHaveLength(1)

  await mounted.at(-1)!.setProps({ context: markRaw(next.context) })
  expect(modalEl('modal')).toBeNull()
  expect(old.focus).toEqual([ROW_KEY, ''])
  modalEl('hilos-oauth-redirect-edit')!.click()
  await nextTick()
  expect(next.focus).toEqual([ROW_KEY])

  const toast = vi.spyOn(hilosToasts, 'push')
  try {
    old.answer('fail')
    await flushPromises()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-action-error')).toBeNull()
    expect(toast).toHaveBeenCalledWith('The address refused the reset.', {
      severity: 'error',
    })
  } finally {
    toast.mockRestore()
    hilosToasts.clear()
  }
})

describe('HilosSecurityOauthPage return-address reset dialog', () => {
  function resetButton(): HTMLButtonElement {
    return modalEl('hilos-oauth-redirect-reset') as HTMLButtonElement
  }

  function confirmButton(): HTMLButtonElement {
    return modalEl('hilos-oauth-redirect-reset-confirm') as HTMLButtonElement
  }

  async function mountPage(context: HilosSecurityOauthContext) {
    const wrapper = mount(HilosSecurityOauthPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    return wrapper
  }

  async function openReset(context: HilosSecurityOauthContext): Promise<void> {
    await mountPage(context)
    resetButton().click()
    await nextTick()
  }

  registerOauthRedirectResetCases({ expect, it, vi }, async (initial) => {
    const backend = seededContext(initial)
    const wrapper = await mountPage(backend.context)
    return {
      root: document.body,
      async run(operation) {
        operation()
        await settle()
        await nextTick()
      },
      typeDraft,
      async replaceContext(value) {
        const next = seededContext(value)
        await wrapper.setProps({ context: markRaw(next.context) })
        await settle()
        return next.focus
      },
      focus: backend.focus,
      sent: backend.sent,
      pushUpdate: backend.pushUpdate,
      answer: (outcome, requestId) =>
        backend.answer(outcome, undefined, requestId),
      leave: () => backend.context.scopes.openPage(HilosPages.SECURITY),
      revisit: () => backend.context.scopes.openPage(HilosPages.SECURITY_OAUTH),
    }
  })

  it('opens on ↺ with the row in focus and sends nothing', async () => {
    const { context, sent, focus } = seededContext('https://a.example/cb')
    await openReset(context)

    expect(modalEl('modal')?.textContent).toContain('Reset · Return address')
    expect(focus).toEqual([ROW_KEY])
    expect(sent).toEqual([])
    expect(resetButton().title).toBe('Reset to default')
    expect(resetButton().getAttribute('aria-label')).toBe('Reset to default')
  })

  it('shows the address now and where it goes back to', async () => {
    const { context } = seededContext('https://a.example/cb')
    await openReset(context)

    expect(modalEl('hilos-oauth-redirect-reset-now')?.textContent?.trim()).toBe(
      'https://a.example/cb',
    )
    expect(
      modalEl('hilos-oauth-redirect-reset-default')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('— Default')
    expect(
      modalEl('hilos-oauth-redirect-reset-default')?.classList.contains(
        'text-break',
      ),
    ).toBe(true)
    expect(modalEl('hilos-oauth-field-reset-signin')).toBeNull()
  })

  it.each([
    {
      value: 'https://env.example/cb',
      source: 'env',
      set: true,
      expected: 'https://env.example/cb From env',
    },
    { value: '', source: 'default', set: false, expected: '— Default' },
    { value: '', source: 'env', set: false, expected: '— From env' },
  ])(
    'shows fallback $value from $source',
    async ({ value, source, set, expected }) => {
      const { context } = seededContext('https://a.example/cb', {
        defaultValue: value,
        defaultSource: source,
        defaultSetState: set,
      })
      await openReset(context)

      expect(
        modalEl('hilos-oauth-redirect-reset-default')
          ?.textContent?.replace(/\s+/g, ' ')
          .trim(),
      ).toBe(expected)
    },
  )

  it('updates fallback value, source and set state in the open dialog', async () => {
    const { context, pushUpdate, sent, focus } = seededContext(
      'https://a.example/cb',
    )
    await openReset(context)
    pushUpdate('https://b.example/cb', 'db', {
      defaultValue: 'https://env.example/cb',
      defaultSource: 'env',
      defaultSetState: true,
    })
    await settle()

    expect(modalEl('hilos-oauth-redirect-reset-now')?.textContent?.trim()).toBe(
      'https://b.example/cb',
    )
    expect(
      modalEl('hilos-oauth-redirect-reset-default')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('https://env.example/cb From env')

    pushUpdate('https://b.example/cb', 'db', {
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
    await settle()
    expect(
      modalEl('hilos-oauth-redirect-reset-default')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('— Default')
    expect(focus).toEqual([ROW_KEY])
    expect(sent).toEqual([])
  })

  it.each([true, false])(
    'keeps the hidden fallback mark when defaultSetState is %s',
    async (defaultSetState) => {
      const { context } = seededContext('https://a.example/cb', {
        defaultValue: { _hidden: true },
        defaultSource: 'env',
        defaultSetState,
      })
      await openReset(context)

      const fallback = modalEl('hilos-oauth-redirect-reset-default')
      expect(fallback?.querySelector('[data-id="hilos-hidden"]')).not.toBeNull()
      expect(fallback?.querySelector('.badge.ms-2')?.textContent?.trim()).toBe(
        'From env',
      )
      expect(fallback?.textContent).not.toContain('[object Object]')
      expect(fallback?.textContent).not.toContain('—')
    },
  )

  it('Reset sends the reset and closes on success, letting the row go', async () => {
    const { context, sent, focus, answer } = seededContext(
      'https://a.example/cb',
    )
    await openReset(context)

    confirmButton().click()
    await nextTick()
    expect(sent.map(({ action, payload }) => ({ action, payload }))).toEqual([
      { action: 'security_oauth_redirect_reset', payload: {} },
    ])

    answer('success')
    await settle()
    await nextTick()
    expect(modalEl('modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('Cancel sends nothing and lets the row go', async () => {
    const { context, sent, focus } = seededContext('https://a.example/cb')
    await openReset(context)

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    cancel?.click()
    await nextTick()

    expect(modalEl('modal')).toBeNull()
    expect(sent).toEqual([])
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('keeps the dialog open with the refusal on a failed reset', async () => {
    const { context, answer } = seededContext('https://a.example/cb')
    await openReset(context)

    confirmButton().click()
    await nextTick()
    answer('fail')
    await settle()
    await nextTick()

    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-action-error')?.textContent).toContain(
      'The address refused the reset.',
    )
  })

  it('says a reset elsewhere and locks Reset', async () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    await openReset(context)
    expect(modalEl('hilos-oauth-redirect-reset-gone')).toBeNull()

    pushUpdate('https://env.example/cb', 'env')
    await settle()

    expect(
      modalEl('hilos-oauth-redirect-reset-gone')?.textContent?.trim(),
    ).toBe('Already reset elsewhere.')
    expect(modalEl('hilos-oauth-redirect-reset-now')?.textContent?.trim()).toBe(
      'https://env.example/cb',
    )
    expect(confirmButton().disabled).toBe(true)
  })

  it('locks ↺ while the address is not set in admin', async () => {
    const { context } = seededContext('')
    await mountPage(context)

    expect(resetButton().disabled).toBe(true)
  })
})

async function mountProviders(
  context: HilosSecurityOauthContext,
  nav: HilosRouter = router(context.scopes),
  integrationsMounted = true,
) {
  const views = createPageViewState(nav)
  views.setPages({
    [HilosPages.SECURITY_OAUTH]: HilosSecurityOauthPage,
    ...(integrationsMounted
      ? {
          [HilosPages.INTEGRATIONS_SECRETS]: lazyPage(() =>
            import('../integrations/HilosIntegrationsSecretsPage.vue').then(
              (module) => module.default,
            ),
          ),
        }
      : {}),
  })
  disposeViewMaps.push(views.dispose)
  const wrapper = mount(HilosSecurityOauthPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: nav } },
  })
  mounted.push(wrapper)
  await nextTick()

  return wrapper
}

describe('HilosSecurityOauthPage provider secret links', () => {
  it('shows Set and Not set with in Integrations links and navigates without sending an action', async () => {
    const { context, sent } = seededContext(
      'https://a.example/cb',
      {},
      {
        'oauth:google': {
          secretSet: false,
          configured: false,
          missingFields: 1,
        },
      },
    )
    const nav = router(context.scopes)
    const wrapper = await mountProviders(context, nav)
    const rows = wrapper.findAll('table tbody tr')
    expect(rows).toHaveLength(2)

    const githubRow = rows[0]!
    const githubSecret = secretCell(wrapper, githubRow)
    expect(cellText(githubSecret)).toBe('Set in Integrations')
    const githubLink = githubSecret.get(
      'a[data-id="hilos-oauth-provider-integrations-oauth:github"]',
    )
    expect(githubLink.attributes('href')).toBe('/hilos/integrations/secrets')
    expect(githubLink.text().trim()).toBe('in Integrations')
    expect(
      githubRow
        .get('a[data-id="hilos-oauth-provider-open-oauth:github"]')
        .attributes('href'),
    ).toBe('/hilos/security/oauth/provider/github')

    const googleRow = rows[1]!
    const googleSecret = secretCell(wrapper, googleRow)
    expect(cellText(googleSecret)).toBe('Not set in Integrations')
    const googleLink = googleSecret.get(
      'a[data-id="hilos-oauth-provider-integrations-oauth:google"]',
    )
    expect(googleLink.attributes('href')).toBe('/hilos/integrations/secrets')
    expect(googleLink.text().trim()).toBe('in Integrations')
    expect(
      googleRow
        .get('a[data-id="hilos-oauth-provider-open-oauth:google"]')
        .attributes('href'),
    ).toBe('/hilos/security/oauth/provider/google')

    // Both the desktop table and narrow-screen cards read the same secret slot.
    expect(
      wrapper.findAll(
        'a[data-id="hilos-oauth-provider-integrations-oauth:github"]',
      ),
    ).toHaveLength(2)

    await githubLink.trigger('click')
    await googleLink.trigger('click')
    expect(nav.navigate).toHaveBeenCalledTimes(2)
    expect(nav.navigate).toHaveBeenNthCalledWith(
      1,
      '/hilos/integrations/secrets',
    )
    expect(nav.navigate).toHaveBeenNthCalledWith(
      2,
      '/hilos/integrations/secrets',
    )
    expect(sent).toEqual([])
  })

  it('keeps Set and Not set without links when Service keys is not mounted', async () => {
    const { context, sent } = seededContext(
      'https://a.example/cb',
      {},
      {
        'oauth:google': {
          secretSet: false,
          configured: false,
          missingFields: 1,
        },
      },
    )
    const nav = router(context.scopes)
    expect(nav.resolvePath(HilosPages.INTEGRATIONS_SECRETS)).toBe(
      '/hilos/integrations/secrets',
    )
    const wrapper = await mountProviders(context, nav, false)
    const rows = wrapper.findAll('table tbody tr')
    expect(rows).toHaveLength(2)

    expect(cellText(secretCell(wrapper, rows[0]!))).toBe('Set')
    expect(rows[0]!.text()).not.toContain('in Integrations')
    expect(
      rows[0]!
        .find('[data-id="hilos-oauth-provider-integrations-oauth:github"]')
        .exists(),
    ).toBe(false)
    expect(
      rows[0]!
        .find('a[data-id="hilos-oauth-provider-open-oauth:github"]')
        .exists(),
    ).toBe(true)

    expect(cellText(secretCell(wrapper, rows[1]!))).toBe('Not set')
    expect(rows[1]!.text()).not.toContain('in Integrations')
    expect(
      rows[1]!
        .find('[data-id="hilos-oauth-provider-integrations-oauth:google"]')
        .exists(),
    ).toBe(false)
    expect(
      rows[1]!
        .find('a[data-id="hilos-oauth-provider-open-oauth:google"]')
        .exists(),
    ).toBe(true)
    expect(sent).toEqual([])
  })
})

describe('HilosSecurityOauthPage in the admin view mode', () => {
  const releases: (() => void)[] = []

  afterEach(() => {
    for (const release of releases.splice(0)) release()
  })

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

  function resetButton(): HTMLButtonElement {
    return modalEl('hilos-oauth-redirect-reset') as HTMLButtonElement
  }

  function confirmButton(): HTMLButtonElement {
    return modalEl('hilos-oauth-redirect-reset-confirm') as HTMLButtonElement
  }

  it('a viewer opens return address edit, sees the hidden mark instead of an input, and closes via Cancel', async () => {
    const { context, sent } = seededContext({ _hidden: true })
    bindSession(context.scopes).handshake(null, true)
    await openModal(context)

    expect(modalEl('hilos-oauth-redirect-input')).toBeNull()
    expect(modalEl('hilos-hidden')).not.toBeNull()
    expect(saveButton().disabled).toBe(true)

    saveButton().click()
    await nextTick()
    expect(sent).toEqual([])

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    await nextTick()

    expect(modalEl('modal')).toBeNull()
  })

  it('a viewer opens return address reset, finds confirm disabled, and closes via Cancel', async () => {
    const { context, sent } = seededContext({ _hidden: true })
    bindSession(context.scopes).handshake(null, true)
    const wrapper = mount(HilosSecurityOauthPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()

    expect(
      document.querySelector(
        'code[data-id="hilos-oauth-redirect-value"] [data-id="hilos-hidden"]',
      ),
    ).not.toBeNull()

    expect(resetButton().disabled).toBe(false)
    resetButton().click()
    await nextTick()

    expect(
      modalEl('hilos-oauth-redirect-reset-now')?.querySelector(
        '[data-id="hilos-hidden"]',
      ),
    ).not.toBeNull()
    expect(confirmButton().disabled).toBe(true)
    expect(confirmButton().getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirmButton().click()
    await nextTick()
    expect(sent).toEqual([])

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    await nextTick()

    expect(modalEl('modal')).toBeNull()
  })

  it('a viewer sees the provider configure link in place', async () => {
    const { context } = seededContext('https://a.example/cb')
    bindSession(context.scopes).handshake(null, true)
    const wrapper = mount(HilosSecurityOauthPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()

    expect(
      wrapper
        .get('[data-id="hilos-oauth-provider-open-oauth:github"]')
        .attributes('href'),
    ).toBe('/hilos/security/oauth/provider/github')
    expect(
      wrapper
        .get('[data-id="hilos-oauth-provider-open-oauth:google"]')
        .attributes('href'),
    ).toBe('/hilos/security/oauth/provider/google')
  })

  it('a viewer sees secret status and can follow the in Integrations link without sending an action', async () => {
    const { context, sent } = seededContext(
      'https://a.example/cb',
      {},
      {
        'oauth:google': {
          secretSet: false,
          configured: false,
          missingFields: 1,
        },
      },
    )
    bindSession(context.scopes).handshake(null, true)
    const nav = router(context.scopes)
    const wrapper = await mountProviders(context, nav)

    const rows = wrapper.findAll('table tbody tr')
    expect(rows).toHaveLength(2)

    const githubSecret = secretCell(wrapper, rows[0]!)
    expect(cellText(githubSecret)).toBe('Set in Integrations')
    const googleSecret = secretCell(wrapper, rows[1]!)
    expect(cellText(googleSecret)).toBe('Not set in Integrations')

    const githubLink = githubSecret.get(
      'a[data-id="hilos-oauth-provider-integrations-oauth:github"]',
    )
    expect(githubLink.attributes('href')).toBe('/hilos/integrations/secrets')
    expect(githubLink.text().trim()).toBe('in Integrations')
    expect(githubLink.attributes('aria-disabled')).toBeUndefined()

    const googleLink = googleSecret.get(
      'a[data-id="hilos-oauth-provider-integrations-oauth:google"]',
    )
    expect(googleLink.attributes('href')).toBe('/hilos/integrations/secrets')
    expect(googleLink.text().trim()).toBe('in Integrations')
    expect(googleLink.attributes('aria-disabled')).toBeUndefined()

    await githubLink.trigger('click')
    expect(nav.navigate).toHaveBeenCalledWith('/hilos/integrations/secrets')
    expect(sent).toEqual([])
  })

  it('an admin on a node in the mode has Save and Reset active', async () => {
    const { context } = seededContext('https://a.example/cb')
    bindSession(context.scopes).handshake({ id: 1, admin: true }, true)
    await openModal(context)

    await typeDraft('https://mine.example/cb')
    expect(saveButton().disabled).toBe(false)
    expect(saveButton().getAttribute('aria-describedby')).toBeNull()

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    cancel?.click()
    await nextTick()

    modalEl('modal-confirm-discard')?.click()
    await nextTick()

    resetButton().click()
    await nextTick()

    expect(confirmButton().disabled).toBe(false)
    expect(confirmButton().getAttribute('aria-describedby')).toBeNull()
  })
})
