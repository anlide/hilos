// The Angular peer of vue/src/admin/security/HilosSecurityOauthProviderPage.test.ts:
// the provider-field edit modal on the shared row-edit helper (HIL-1134): a
// field's modal holds its row in focus, reloads a pristine edit when the value
// changes elsewhere, shows the conflict chrome without Merge on a changed one and
// answers Keep mine / Take theirs, and locks save as "Deleted" when the row goes.
// The Client secret shows its status and links to Service keys. The ↺ resets
// an ordinary field through a confirm dialog (HIL-1147). In the admin view
// mode a viewer finds Save and Reset disabled, naming the view-mode strip.
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionLifecycle,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HIDDEN_VALUE,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createPageViewState,
  createSignal,
  resolveHilosPath,
} from '@hilos/core/base'
import type {
  Hideable,
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
  TableViewportController,
} from '@hilos/core/base'
import type { HilosSecurityOauthContext } from '@hilos/core/admin/security'
import {
  createTableWindowServer,
  type TableWindowRequest,
  type TableWindowServer,
} from '@hilos/core/testing'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { registerOauthProviderResetCases } from '../../test-support/oauthResetConfirmationCases.js'

import { HilosSecurityOauthProviderPage } from '../src/admin/security/HilosSecurityOauthProviderPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'

const PROVIDER_NAME = 'github'
const PROVIDER = 'oauth:github'
const FIELDS_TABLE = 'hilosSecurityOauthProviderFields'
const PROVIDERS_TABLE = 'hilosSecurityOauthProviders'
const CLIENT_ID_KEY = `${PROVIDER}/client_id`
const SECRET_KEY = `${PROVIDER}/client_secret`
const SCOPE_KEY = `${PROVIDER}/scope`

/** The label each field row carries. */
const FIELD_LABEL: Record<string, string> = {
  client_id: 'Client ID',
  client_secret: 'Client secret',
  scope: 'Scope',
}

function router(resolveSecrets = false): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.SECURITY_OAUTH_PROVIDER,
      params: { providerId: PROVIDER_NAME },
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    resolvePath: (page) =>
      resolveSecrets && page === HilosPages.INTEGRATIONS_SECRETS
        ? resolveHilosPath(HilosPages.INTEGRATIONS_SECRETS)
        : undefined,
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

/** A field row's slot: the client id or the scope with the given value, or the secret. */
function fieldSlot(
  field: 'client_id' | 'client_secret' | 'scope',
  value: string | null = null,
  source = 'db',
  fallback: {
    defaultValue?: unknown
    defaultSource?: 'env' | 'default'
    defaultSetState?: boolean
    resetDisabledReason?: Hideable<string | null>
  } = {},
): Record<string, unknown> {
  const secret = field === 'client_secret'

  return {
    providerKey: PROVIDER,
    field,
    label: FIELD_LABEL[field],
    type: 'string',
    secret,
    value: secret ? null : value,
    source,
    setState: secret ? source !== 'default' : value !== null && value !== '',
    defaultValue:
      fallback.defaultValue !== undefined
        ? fallback.defaultValue
        : secret
          ? null
          : field === 'scope'
            ? 'read:user user:email'
            : '',
    defaultSource: fallback.defaultSource ?? 'default',
    defaultSetState: fallback.defaultSetState ?? field === 'scope',
    resetDisabledReason: fallback.resetDisabledReason ?? null,
  }
}

/** The provider's own row of the providers table. */
const PROVIDER_SLOT: Record<string, unknown> = {
  providerKey: PROVIDER,
  label: 'GitHub',
  builtIn: true,
  configured: true,
  missingFields: 0,
  secretSet: true,
  clientIdSource: 'db',
}

function seededContext(
  clientId: string | null,
  secretSet = true,
): {
  context: HilosSecurityOauthContext
  pushUpdate: (
    value: string,
    source?: string,
    fallback?: {
      defaultValue?: unknown
      defaultSource?: 'env' | 'default'
      defaultSetState?: boolean
      resetDisabledReason?: Hideable<string | null>
    },
  ) => void
  pushProviderConfigured: (configured: boolean) => void
  pushProviderRemove: () => void
  pushRemove: (rowKey: string) => void
  answer: (
    outcome: 'success' | 'fail',
    errorCode?: string,
    reason?: string,
    requestId?: string,
  ) => void
  sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }>
  focus: string[]
  /** The server side of the page's two windows. */
  windows: TableWindowServer
} {
  let fields = new Map<string, Record<string, unknown>>([
    [CLIENT_ID_KEY, fieldSlot('client_id', clientId)],
    [
      SECRET_KEY,
      fieldSlot('client_secret', null, secretSet ? 'db' : 'default'),
    ],
    [SCOPE_KEY, fieldSlot('scope', 'read:user')],
  ])
  let providerSlot: Record<string, unknown> | null = { ...PROVIDER_SLOT }
  const focus: string[] = []
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_OAUTH_PROVIDER)
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  // The window server answers every window request with the rows standing then, of
  // the provider the request names.
  const asked = (request?: TableWindowRequest): boolean =>
    request === undefined || request.filter.provider === PROVIDER
  const windows = createTableWindowServer({
    page: HilosPages.SECURITY_OAUTH_PROVIDER,
    tables: {
      [PROVIDERS_TABLE]: (request) => ({
        rows:
          providerSlot !== null && asked(request)
            ? [{ rowKey: PROVIDER, slots: { provider: providerSlot } }]
            : [],
        limit: 10,
        filter: { provider: PROVIDER },
      }),
      [FIELDS_TABLE]: (request) => ({
        rows: asked(request)
          ? [...fields].map(([rowKey, field]) => ({ rowKey, slots: { field } }))
          : [],
        limit: 10,
        filter: { provider: PROVIDER },
      }),
    },
  })
  const pushDelta = (
    data: Record<string, unknown>,
    tableKey = FIELDS_TABLE,
  ): void => {
    for (const listener of deltaListeners) {
      listener({
        data: {
          page: HilosPages.SECURITY_OAUTH_PROVIDER,
          tableKey,
          ...data,
        },
      })
    }
  }

  const connection = {
    ...windows.connection,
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
      if (event === 'tableViewportDelta') {
        deltaListeners.add(listener)

        return () => deltaListeners.delete(listener)
      }

      return windows.connection.on(event, listener)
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
    pushUpdate(value: string, source = 'db', fallback = {}): void {
      const field = fieldSlot('client_id', value, source, fallback)
      fields = new Map(fields).set(CLIENT_ID_KEY, field)
      pushDelta({
        kind: 'row_updated',
        rowKey: CLIENT_ID_KEY,
        row: { rowKey: CLIENT_ID_KEY, slots: { field } },
      })
    },
    pushProviderConfigured(configured: boolean): void {
      providerSlot = { ...providerSlot, configured }
      pushDelta(
        {
          kind: 'row_updated',
          rowKey: PROVIDER,
          row: {
            rowKey: PROVIDER,
            slots: { provider: providerSlot },
          },
        },
        PROVIDERS_TABLE,
      )
    },
    pushProviderRemove(): void {
      providerSlot = null
      windows.snapshot(PROVIDERS_TABLE)
    },
    pushRemove(rowKey: string): void {
      fields = new Map(fields)
      fields.delete(rowKey)
      pushDelta({ kind: 'row_removed', rowKey, reason: 'deleted' })
    },
    // Answer the named action (or the latest), the way the server replies to it.
    answer(
      outcome: 'success' | 'fail',
      errorCode?: string,
      reason = 'The provider refused the reset.',
      requestId?: string,
    ): void {
      const last = sent[sent.length - 1]
      const event = outcome === 'success' ? 'actionSuccess' : 'actionError'
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          kind: event,
          action: last?.action,
          requestId: requestId ?? last?.requestId,
          reason,
          ...(errorCode !== undefined ? { errorCode } : {}),
        })
      }
    },
    sent,
    focus,
    windows,
  }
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
  return el(fixture, 'hilos-oauth-field-input') as HTMLInputElement
}

function saveButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return el(fixture, 'hilos-oauth-field-save') as HTMLButtonElement
}

function notice(fixture: ComponentFixture<unknown>): HTMLElement | null {
  return el(fixture, 'hilos-oauth-field-edit-notice')
}

function typeDraft(fixture: ComponentFixture<unknown>, text: string): void {
  const input = valueInput(fixture)
  input.value = text
  input.dispatchEvent(new Event('input', { bubbles: true }))
  fixture.detectChanges()
}

function mountPage(
  context: HilosSecurityOauthContext,
  nav = router(),
): ComponentFixture<HilosSecurityOauthProviderPage> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: nav }],
  })
  const fixture = TestBed.createComponent(HilosSecurityOauthProviderPage)
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()

  return fixture
}

/**
 * Mount the page and open the modal of one field. The row's controls stand in
 * the document twice — the table and the narrow-screen card — so the button is
 * looked up through the table.
 */
function openModal(
  context: HilosSecurityOauthContext,
  field: 'client_id' | 'scope',
): ComponentFixture<HilosSecurityOauthProviderPage> {
  const fixture = mountPage(context)
  ;(fixture.nativeElement as HTMLElement)
    .querySelector<HTMLElement>(
      `table [data-id="hilos-oauth-field-edit-${field}"]`,
    )
    ?.click()
  fixture.detectChanges()

  return fixture
}

describe('HilosSecurityOauthProviderPage field modal', () => {
  it.each([
    { field: 'client_id', value: 'Iv1.a', key: CLIENT_ID_KEY },
    { field: 'scope', value: 'read:user', key: SCOPE_KEY },
  ] as const)(
    'opens $field on the live value with save locked and the message line empty',
    ({ field, value, key }) => {
      const { context, focus } = seededContext('Iv1.a')
      const fixture = openModal(context, field)

      expect(valueInput(fixture).type).toBe('text')
      expect(valueInput(fixture).value).toBe(value)
      expect(saveButton(fixture).disabled).toBe(true)
      expect(notice(fixture)).toBeNull()
      expect(focus).toEqual([key])
    },
  )

  it('sends nothing on Enter while a conflict stands', () => {
    const { context, pushUpdate, sent } = seededContext('Iv1.a')
    const fixture = openModal(context, 'client_id')
    typeDraft(fixture, 'Iv1.mine')
    pushUpdate('Iv1.b')
    fixture.detectChanges()

    valueInput(fixture).form?.dispatchEvent(
      new Event('submit', { cancelable: true }),
    )
    fixture.detectChanges()

    expect(sent).toHaveLength(0)
    expect(el(fixture, 'conflict-badge')).not.toBeNull()
  })

  it('reloads a pristine edit when the value changes elsewhere and says so', () => {
    const { context, pushUpdate } = seededContext('Iv1.a')
    const fixture = openModal(context, 'client_id')

    pushUpdate('Iv1.b')
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('Iv1.b')
    expect(notice(fixture)?.textContent).toContain('Updated just now')
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('surfaces a conflict on a changed edit, without Merge, and Keep mine sends mine', () => {
    const { context, pushUpdate, sent } = seededContext('Iv1.a')
    const registrations = vi.spyOn(context.connection, 'registerTableWindow')
    const fixture = openModal(context, 'client_id')
    typeDraft(fixture, 'Iv1.mine')

    pushUpdate('', 'default')
    fixture.detectChanges()

    expect(el(fixture, 'conflict-badge')).not.toBeNull()
    expect(notice(fixture)?.textContent).toContain('Changed elsewhere to "—"')
    expect(el(fixture, 'conflict-merge')).toBeNull()
    expect(saveButton(fixture).disabled).toBe(true)

    el(fixture, 'conflict-accept-mine')?.click()
    fixture.detectChanges()
    saveButton(fixture).click()
    fixture.detectChanges()
    for (const table of [PROVIDERS_TABLE, FIELDS_TABLE]) {
      const controller = registrations.mock.calls.find(
        ([tableKey]) => tableKey === table,
      )?.[1] as TableViewportController<unknown> | undefined
      expect(controller?.filter.get()).toEqual({ provider: 'oauth:github' })
    }
    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('security_oauth_provider_set')
    expect(sent[0]?.payload).toMatchObject({
      providerKey: PROVIDER,
      field: 'client_id',
      value: 'Iv1.mine',
    })
  })

  it('Take theirs puts the live value in, says so, and locks save', () => {
    const { context, pushUpdate } = seededContext('Iv1.a')
    const fixture = openModal(context, 'client_id')
    typeDraft(fixture, 'Iv1.mine')
    pushUpdate('Iv1.b')
    fixture.detectChanges()

    el(fixture, 'conflict-accept-theirs')?.click()
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('Iv1.b')
    expect(notice(fixture)?.textContent).toContain('Updated just now')
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('locks save as Deleted and keeps the draft when the row goes, and lets the row go on close', () => {
    const { context, pushRemove, focus, sent } = seededContext('Iv1.a')
    const fixture = openModal(context, 'client_id')
    typeDraft(fixture, 'Iv1.mine')
    pushRemove(CLIENT_ID_KEY)
    fixture.detectChanges()

    expect(notice(fixture)?.textContent).toContain('Deleted elsewhere')
    expect(saveButton(fixture).textContent?.trim()).toBe('Deleted')
    expect(saveButton(fixture).disabled).toBe(true)
    expect(valueInput(fixture).value).toBe('Iv1.mine')
    const field = valueInput(fixture)
    saveButton(fixture).click()
    field.form?.dispatchEvent(new Event('submit', { cancelable: true }))
    fixture.detectChanges()
    expect(sent).toHaveLength(0)

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm')?.getAttribute('aria-label')).toBe(
      'Discard changes?',
    )
    expect(el(fixture, 'modal')).not.toBeNull()
    expect(valueInput(fixture)).toBe(field)
    expect(valueInput(fixture).value).toBe('Iv1.mine')
    expect(focus).toEqual([CLIENT_ID_KEY])
    el(fixture, 'modal-confirm-cancel')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm')).toBeNull()
    expect(el(fixture, 'modal')).not.toBeNull()
    expect(valueInput(fixture)).toBe(field)
    expect(valueInput(fixture).value).toBe('Iv1.mine')
    expect(focus).toEqual([CLIENT_ID_KEY])

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm-discard')).not.toBeNull()
    el(fixture, 'modal-confirm-discard')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([CLIENT_ID_KEY, ''])
    expect(sent).toHaveLength(0)
  })

  it('holds the field edit while saving and keeps a refused draft for retry', async () => {
    const world = seededContext('Iv1.a')
    const fixture = openModal(world.context, 'client_id')
    typeDraft(fixture, 'Iv1.mine')
    const field = valueInput(fixture)
    const modal = el(fixture, 'modal')!

    saveButton(fixture).click()
    fixture.detectChanges()

    const close = el(fixture, 'modal-close') as HTMLButtonElement
    const cancel = Array.from(
      modal.querySelectorAll<HTMLButtonElement>('button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')!
    expect(world.sent).toHaveLength(1)
    expect(field.matches(':disabled')).toBe(true)
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('Iv1.mine')
    expect(close.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)

    close.click()
    cancel.click()
    modal.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    modal.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    world.answer('fail')
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBe(modal)
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('Iv1.mine')
    expect(field.matches(':disabled')).toBe(false)
    expect(close.disabled).toBe(false)
    expect(cancel.disabled).toBe(false)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    saveButton(fixture).click()
    fixture.detectChanges()
    expect(world.sent).toHaveLength(2)
    world.answer('success')
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
  })
})

describe('HilosSecurityOauthProviderPage reset dialog', () => {
  function resetButton(
    fixture: ComponentFixture<unknown>,
    field: string,
  ): HTMLButtonElement {
    return (fixture.nativeElement as HTMLElement).querySelector(
      `table [data-id="hilos-oauth-field-reset-${field}"]`,
    ) as HTMLButtonElement
  }

  function reasonButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
    return (fixture.nativeElement as HTMLElement).querySelector(
      'table button[hilosActionReason]',
    ) as HTMLButtonElement
  }

  function confirmButton(
    fixture: ComponentFixture<unknown>,
  ): HTMLButtonElement {
    return el(fixture, 'hilos-oauth-field-reset-confirm') as HTMLButtonElement
  }

  function openReset(
    context: HilosSecurityOauthContext,
    field: 'client_id' | 'scope',
  ): ComponentFixture<HilosSecurityOauthProviderPage> {
    const fixture = mountPage(context)
    resetButton(fixture, field).click()
    fixture.detectChanges()

    return fixture
  }

  function cancelButton(root: HTMLElement): HTMLButtonElement {
    return Array.from(
      root.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find(
      (button) => button.textContent?.trim() === 'Cancel',
    ) as HTMLButtonElement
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

  registerOauthProviderResetCases({ expect, it, vi }, async (initial) => {
    const backend = seededContext(initial)
    const nav = router()
    const route = createSignal(nav.currentRoute.get())
    const navigation = { ...nav, currentRoute: route }
    const fixture = mountPage(backend.context, navigation)
    let answerAgain = () => {}
    return {
      root: fixture.nativeElement as HTMLElement,
      async run(operation) {
        operation()
        await Promise.resolve()
        await Promise.resolve()
        fixture.detectChanges()
      },
      typeDraft: (value) => typeDraft(fixture, value),
      async replaceContext(value) {
        const next = seededContext(value)
        fixture.componentRef.setInput('context', next.context)
        fixture.detectChanges()
        return next.focus
      },
      focus: backend.focus,
      sent: backend.sent,
      pushUpdate: backend.pushUpdate,
      answer: (outcome, requestId) =>
        backend.answer(outcome, undefined, undefined, requestId),
      // The other provider's rows are still on their way when the person is back: the
      // dialog closes before any answer, as over a socket.
      leave: () => {
        answerAgain = backend.windows.hold()
        route.set({ ...route.get(), params: { providerId: 'google' } })
      },
      revisit: () => {
        answerAgain()
        route.set({ ...route.get(), params: { providerId: PROVIDER_NAME } })
      },
      setConfigured: backend.pushProviderConfigured,
    }
  })

  it('opens on ↺ with the row in focus and sends nothing', () => {
    const { context, sent, focus } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')
    const reset = resetButton(fixture, 'client_id')

    expect(reset.getAttribute('title')).toBe('Reset to default')
    expect(reset.getAttribute('aria-label')).toBe('Reset to default')

    expect(el(fixture, 'modal')?.textContent).toContain('Reset · Client ID')
    expect(focus).toEqual([CLIENT_ID_KEY])
    expect(sent).toEqual([])
  })

  it('shows the value now, where it goes back to, and what it costs sign-in', () => {
    const { context } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')

    expect(
      el(fixture, 'hilos-oauth-field-reset-now')?.textContent?.trim(),
    ).toBe('Iv1.a')
    expect(
      el(fixture, 'hilos-oauth-field-reset-default')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('— Default')
    expect(
      el(fixture, 'hilos-oauth-field-reset-signin')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('After this reset, sign-in with GitHub stops being offered.')
  })

  it('shows the resolved fallback and source and follows live row changes', () => {
    const { context, pushUpdate } = seededContext('Iv1.a')
    pushUpdate('Iv1.a', 'db', {
      defaultValue: 'Iv1.env',
      defaultSource: 'env',
      defaultSetState: true,
    })
    const fixture = openReset(context, 'client_id')

    expect(
      el(fixture, 'hilos-oauth-field-reset-default')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('Iv1.env From env')

    pushUpdate('Iv1.a', 'db', {
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
    fixture.detectChanges()

    expect(
      el(fixture, 'hilos-oauth-field-reset-default')
        ?.textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('— Default')
  })

  it('shows a hidden fallback marker without reading its value', () => {
    const { context, pushUpdate } = seededContext('Iv1.a')
    pushUpdate('Iv1.a', 'db', {
      defaultValue: { _hidden: true },
      defaultSource: 'default',
      defaultSetState: false,
    })
    const fixture = openReset(context, 'client_id')

    expect(
      el(fixture, 'hilos-oauth-field-reset-default')?.querySelector(
        '[data-id="hilos-hidden"]',
      ),
    ).not.toBeNull()
  })

  it('says nothing of sign-in when resetting the scope', () => {
    const { context } = seededContext('Iv1.a')
    const fixture = openReset(context, 'scope')

    expect(el(fixture, 'modal')?.textContent).toContain('Reset · Scope')
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).toBeNull()
  })

  it('removes the warning when the live provider becomes unready or absent', () => {
    const { context, pushProviderConfigured, pushProviderRemove } =
      seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).not.toBeNull()

    pushProviderConfigured(false)
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).toBeNull()

    pushProviderConfigured(true)
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).not.toBeNull()

    pushProviderRemove()
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).toBeNull()
  })

  it('does not warn when the fallback keeps the provider configured or the reset is gone', () => {
    const { context, pushUpdate, pushRemove } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')
    pushUpdate('Iv1.a', 'db', {
      defaultValue: 'Iv1.env',
      defaultSource: 'env',
      defaultSetState: true,
    })
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).toBeNull()

    pushUpdate('Iv1.a', 'db', {
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).not.toBeNull()

    pushUpdate('Iv1.env', 'env')
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).toBeNull()

    pushUpdate('Iv1.a', 'db', {
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
    fixture.detectChanges()
    pushRemove(CLIENT_ID_KEY)
    fixture.detectChanges()
    expect(el(fixture, 'hilos-oauth-field-reset-signin')).toBeNull()
  })

  it('Reset sends the reset and closes on success, letting the row go', async () => {
    const { context, sent, focus, answer } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')

    confirmButton(fixture).click()
    fixture.detectChanges()
    expect(sent.map(({ action, payload }) => ({ action, payload }))).toEqual([
      {
        action: 'security_oauth_provider_reset',
        payload: { providerKey: PROVIDER, field: 'client_id' },
      },
    ])

    await reply(fixture, answer, 'success')
    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([CLIENT_ID_KEY, ''])
  })

  it('Cancel sends nothing and lets the row go', () => {
    const { context, sent, focus } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')

    cancelButton(fixture.nativeElement as HTMLElement).click()
    fixture.detectChanges()

    expect(el(fixture, 'modal')).toBeNull()
    expect(sent).toEqual([])
    expect(focus).toEqual([CLIENT_ID_KEY, ''])
  })

  it('keeps the dialog open with the refusal on a failed reset', async () => {
    const { context, answer } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')

    confirmButton(fixture).click()
    fixture.detectChanges()
    await reply(fixture, answer, 'fail')

    expect(el(fixture, 'modal')).not.toBeNull()
    expect(el(fixture, 'hilos-action-error')?.textContent).toContain(
      'The provider refused the reset.',
    )
  })

  it('says a reset elsewhere and locks Reset', () => {
    const { context, pushUpdate } = seededContext('Iv1.a')
    const fixture = openReset(context, 'client_id')
    expect(el(fixture, 'hilos-oauth-field-reset-gone')).toBeNull()

    pushUpdate('Iv1.env', 'env')
    fixture.detectChanges()

    expect(
      el(fixture, 'hilos-oauth-field-reset-gone')?.textContent?.trim(),
    ).toBe('Already reset elsewhere.')
    expect(
      el(fixture, 'hilos-oauth-field-reset-now')?.textContent?.trim(),
    ).toBe('Iv1.env')
    expect(confirmButton(fixture).disabled).toBe(true)
  })

  it('locks ↺ while the value is not set in admin', () => {
    const { context, pushUpdate } = seededContext('Iv1.a')
    const fixture = mountPage(context)
    expect(resetButton(fixture, 'client_id').disabled).toBe(false)

    pushUpdate('Iv1.env', 'env')
    fixture.detectChanges()

    expect(resetButton(fixture, 'client_id').disabled).toBe(true)
  })

  it('explains a disabled reset with the server reason and sends no action', () => {
    const reason = 'This field is configured by the environment.'
    const { context, pushUpdate, sent } = seededContext('Iv1.a')
    pushUpdate('Iv1.env', 'env', { resetDisabledReason: reason })
    const fixture = mountPage(context)
    const reset = resetButton(fixture, 'client_id')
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
    expect(el(fixture, 'hilos-oauth-field-reset-confirm')).toBeNull()
    expect(sent).toEqual([])

    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason-close"]',
      )!
      .click()
    fixture.detectChanges()
  })

  it('hides a hidden reason from the title and draws its standard mark', () => {
    const { context, pushUpdate, sent } = seededContext('Iv1.a')
    pushUpdate('Iv1.env', 'env', { resetDisabledReason: HIDDEN_VALUE })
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

  it('tracks a reason clearing and returning with the live provider field', () => {
    const initialReason = 'The field is configured by the environment.'
    const nextReason = 'The field is still using its application default.'
    const { context, pushUpdate, sent } = seededContext('Iv1.a')
    pushUpdate('Iv1.env', 'env', { resetDisabledReason: initialReason })
    const fixture = mountPage(context)
    const reset = resetButton(fixture, 'client_id')
    const why = reasonButton(fixture)

    why.click()
    fixture.detectChanges()
    const body = document.querySelector<HTMLElement>(
      '[data-id="hilos-action-reason-body"]',
    )

    pushUpdate('Iv1.admin', 'db')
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

    pushUpdate('Iv1.env', 'env', { resetDisabledReason: nextReason })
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

describe('HilosSecurityOauthProviderPage in the admin view mode', () => {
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

  function resetButton(
    fixture: ComponentFixture<unknown>,
    field: 'client_id' | 'scope',
  ): HTMLButtonElement {
    return (fixture.nativeElement as HTMLElement).querySelector(
      `table [data-id="hilos-oauth-field-reset-${field}"]`,
    ) as HTMLButtonElement
  }

  function confirmButton(
    fixture: ComponentFixture<unknown>,
  ): HTMLButtonElement {
    return el(fixture, 'hilos-oauth-field-reset-confirm') as HTMLButtonElement
  }

  /** Let a reply reach the tracked driver and the page. */
  async function settle(fixture: ComponentFixture<unknown>): Promise<void> {
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
  }

  it.each([
    { resolves: true, set: true, status: 'Set', source: 'Set in admin' },
    { resolves: false, set: false, status: 'Not set', source: 'Default' },
  ])(
    'shows $status for Client secret without write controls (resolves=$resolves)',
    ({ resolves, set, status, source }) => {
      const { context, sent } = seededContext('Iv1.a', set)
      bindSession(context.scopes).handshake(null, true)
      const nav = router(resolves)
      const outlet = createPageViewState(nav)
      outlet.setPages({ [HilosPages.INTEGRATIONS_SECRETS]: true })
      releases.push(outlet.dispose)
      const fixture = mountPage(context, nav)
      const value = el(fixture, 'hilos-oauth-field-value-client_secret')!
      const row = value.closest('tr')!
      expect(value.textContent?.trim()).toBe(status)
      expect(row.textContent).toContain('· kept in Integrations')
      expect(row.textContent).toContain(source)
      expect(row.querySelector('button')).toBeNull()
      expect(el(fixture, 'hilos-oauth-field-input')).toBeNull()

      const link = row.querySelector('a')
      if (resolves) {
        const path = resolveHilosPath(HilosPages.INTEGRATIONS_SECRETS)
        expect(link?.getAttribute('href')).toBe(path)
        expect(link?.getAttribute('aria-disabled')).toBeNull()
        expect(link?.textContent?.trim()).toBe('Integrations')
        expect(link?.querySelector('i')?.getAttribute('aria-hidden')).toBe(
          'true',
        )
        link!.click()
        expect(nav.navigate).toHaveBeenCalledWith(path)
      } else {
        expect(link).toBeNull()
      }
      expect(el(fixture, 'modal')).toBeNull()
      expect(sent).toEqual([])
    },
  )

  it('a viewer opens field edit and finds Save disabled with the mode strip reference', async () => {
    const { context, sent, answer } = seededContext('Iv1.a')
    bindSession(context.scopes).handshake(null, true)
    const fixture = openModal(context, 'client_id')

    expect(saveButton(fixture).disabled).toBe(true)
    expect(saveButton(fixture).getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    typeDraft(fixture, 'Iv1.mine')
    expect(saveButton(fixture).disabled).toBe(true)

    const form = (fixture.nativeElement as HTMLElement).querySelector(
      '[data-id="modal"] form',
    )
    expect(form).not.toBeNull()
    form?.dispatchEvent(
      new Event('submit', { bubbles: true, cancelable: true }),
    )
    fixture.detectChanges()

    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('security_oauth_provider_set')
    expect(sent[0]?.payload).toEqual({
      providerKey: PROVIDER,
      field: 'client_id',
      value: 'Iv1.mine',
    })

    answer(
      'fail',
      'view_mode',
      'View mode: you can look around, but not change anything.',
    )
    await settle(fixture)

    expect(el(fixture, 'modal')).not.toBeNull()
    expect(el(fixture, 'hilos-action-error')?.textContent).toContain(
      'View mode: you can look around, but not change anything.',
    )
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('a viewer opens field reset and finds confirm disabled with the mode strip reference', () => {
    const { context, sent } = seededContext('Iv1.a')
    bindSession(context.scopes).handshake(null, true)
    const fixture = mountPage(context)

    expect(resetButton(fixture, 'client_id').disabled).toBe(false)
    resetButton(fixture, 'client_id').click()
    fixture.detectChanges()

    expect(confirmButton(fixture).disabled).toBe(true)
    expect(confirmButton(fixture).getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirmButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toEqual([])
  })

  it('an admin on a node in the mode has Save and Reset active', () => {
    const { context } = seededContext('Iv1.a')
    bindSession(context.scopes).handshake({ id: 1, admin: true }, true)
    const fixture = openModal(context, 'client_id')

    typeDraft(fixture, 'Iv1.mine')
    expect(saveButton(fixture).disabled).toBe(false)
    expect(saveButton(fixture).getAttribute('aria-describedby')).toBeNull()

    const cancel = Array.from(
      (
        fixture.nativeElement as HTMLElement
      ).querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    cancel?.click()
    fixture.detectChanges()

    el(fixture, 'modal-confirm-discard')?.click()
    fixture.detectChanges()

    resetButton(fixture, 'client_id').click()
    fixture.detectChanges()

    expect(confirmButton(fixture).disabled).toBe(false)
    expect(confirmButton(fixture).getAttribute('aria-describedby')).toBeNull()
  })
})
