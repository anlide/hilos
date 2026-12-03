import { TestBed } from '@angular/core/testing'
import { By } from '@angular/platform-browser'
import { HilosIntegrationsSecretsPage } from '@hilos/angular/admin/integrations'
import { HILOS_ROUTER, HilosViewportTable } from '@hilos/angular/base'
import {
  INTEGRATIONS_SERVICE_KEY_SLOT,
  INTEGRATIONS_SERVICE_KEYS_DATA,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_FILTER_SOURCE,
  SERVICE_KEY_LABEL_FIELD,
  type HilosServiceKeyRow,
  type ServiceKeyResetInfo,
} from '@hilos/core/admin/integrations'
import {
  ActionLifecycle,
  bindAdminAccess,
  bindPageScope,
  bindSessionScope,
  createAppPageRouter,
  createHilosRouter,
  createPageViewState,
  createSignal,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosConnection,
  HilosPages,
  hilosToasts,
  PAGE_SIGNAL_SCHEMAS,
  ScopeManager,
  SESSION_SIGNAL_SCHEMAS,
  type ActionResult,
  type WebSocketLike,
} from '@hilos/core/base'
import { getByRole, queryByRole } from '@testing-library/dom'
import { afterEach, describe, expect, it, vi } from 'vitest'

const page = HilosPages.INTEGRATIONS_SECRETS
const tableKey = INTEGRATIONS_SERVICE_KEYS_TABLE
const setAction = 'integrations_service_key_set'
const resetInfoAction = 'integrations_service_key_reset_info'
const resetAction = 'integrations_service_key_reset'
const hooks = {
  set: 'integrations-service-key-set',
  reset: 'integrations-service-key-reset',
  why: 'integrations-service-key-reset-info',
  resetClose: 'integrations-service-key-reset-close',
  confirm: 'integrations-service-key-reset-confirm',
  input: 'integrations-service-key-input',
  submit: 'integrations-service-key-submit',
  cancel: 'integrations-service-key-cancel',
  source: 'integrations-service-key-source',
} as const

const key: HilosServiceKeyRow = {
  code: 'oauth.google.client_secret',
  label: 'Google client secret',
  service: 'Google sign-in',
  sectionPage: HilosPages.SECURITY_OAUTH_PROVIDER,
  sectionParams: { providerId: 'google' },
  sectionLabel: 'Google',
  section: HilosPages.SECURITY,
  source: 'here',
  settable: true,
}
const secondKey: HilosServiceKeyRow = {
  ...key,
  code: 'oauth.github.client_secret',
  label: 'GitHub client secret',
}

const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0).reverse()) release()
  hilosToasts.clear()
})

function backend(viewer = false, daemonMounted = false) {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (text) => sent.push(JSON.parse(String(text))),
    close: () => {},
    addEventListener: (event, listener) => listeners.set(event, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: { ...PAGE_SIGNAL_SCHEMAS, ...SESSION_SIGNAL_SCHEMAS },
  })
  const scopes = new ScopeManager()
  const actions = new ActionLifecycle(connection)
  bindSessionScope(connection, scopes)
  const stopAccess = bindAdminAccess(scopes)
  const pages = bindPageScope(connection, scopes)
  const routes = createAppPageRouter({})
  const router = createHilosRouter(routes, pages, {
    pathname: () => routes.path(page, {})!,
    pushState: () => {},
    replaceState: () => {},
    onPopState: () => () => {},
  })
  const outlet = createPageViewState(router)
  outlet.setPages({
    [page]: HilosIntegrationsSecretsPage,
    [HilosPages.SECURITY_OAUTH_PROVIDER]: HilosIntegrationsSecretsPage,
    ...(daemonMounted
      ? { [HilosPages.DAEMON_ENV_MISMATCH]: HilosIntegrationsSecretsPage }
      : {}),
  })
  connect()
  router.start()
  if (viewer) {
    receive('handshake_response', {
      entities: { currentUser: null },
      data: { adminViewMode: true, accessLossReason: null },
    })
  }
  releases.push(() => {
    outlet.dispose()
    router.stop()
    pages.unsubscribe()
    connection.close()
    stopAccess()
  })

  function connect(): void {
    connection.connect()
    listeners.get('open')?.({})
    receive('handshake', { build: 'test' })
    pages.releaseOnSession()
  }

  function receive(type: string, data: unknown, envelope = {}): void {
    listeners.get('message')?.({
      data: JSON.stringify({ type, data, ...envelope }),
    })
  }

  function wireRow(row: HilosServiceKeyRow) {
    return { rowKey: row.code, slots: { [INTEGRATIONS_SERVICE_KEY_SLOT]: row } }
  }

  function answer(rows: readonly HilosServiceKeyRow[]): void {
    receive('page_response', {
      page,
      payload: {
        data: {
          pageLabel: 'Service keys',
          pageHeadOwner: {
            page: HilosPages.INTEGRATIONS,
            label: 'Integrations',
            lead: '',
            icon: null,
          },
          pageTabs: [
            { page: HilosPages.INTEGRATIONS, label: 'Overview' },
            { page, label: 'Service keys' },
          ],
          [INTEGRATIONS_SERVICE_KEYS_DATA]: {
            sections: [{ value: HilosPages.SECURITY, label: 'Security' }],
          },
        },
        windows: {
          [tableKey]: {
            rows: rows.map(wireRow),
            filter: {},
            sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'asc' }],
            limit: 25,
            totalCount: rows.length,
            totalExact: true,
            firstAnchor: null,
            lastAnchor: null,
          },
        },
      },
    })
  }

  function lastViewport() {
    return sent.filter((frame) => frame.type === 'table_viewport').at(-1)
  }

  function answerWindow(
    rows: readonly HilosServiceKeyRow[],
    request: ReturnType<typeof lastViewport> | null = lastViewport(),
  ): void {
    receive('table_window', {
      page,
      tableKey,
      requestId: request?.requestId,
      filter: request?.filter,
      rows: rows.map(wireRow),
      sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'asc' }],
      limit: 25,
      totalCount: rows.length,
      totalExact: true,
      firstAnchor: null,
      lastAnchor: null,
    })
  }

  function refuseWindow(): void {
    receive('table_window_refused', {
      page,
      tableKey,
      requestId: lastViewport()!.requestId,
      errorCode: 'internal_error',
    })
  }

  function freezeWindow(): void {
    receive('table_viewport_frozen', { page, tableKey, since: 1 })
  }

  function protectConnection(): void {
    receive('protected_mode', {
      active: true,
      operation: 'restore',
      title: 'Restoring a backup',
      message: 'Back shortly.',
    })
  }

  function update(row: HilosServiceKeyRow): void {
    receive('table_viewport_delta', {
      page,
      tableKey,
      kind: 'row_updated',
      rowKey: row.code,
      row: wireRow(row),
    })
  }

  function leaveFilteredWindow(row: HilosServiceKeyRow): void {
    receive('table_viewport_delta', {
      page,
      tableKey,
      kind: 'row_removed',
      reason: 'left_set',
      rowKey: row.code,
      row: wireRow(row),
    })
  }

  function actionsSent() {
    return sent.filter((frame) => frame.type === 'action')
  }

  function reply(result: ActionResult<ServiceKeyResetInfo> | string): void {
    const frame = actionsSent().at(-1)!
    const success = typeof result !== 'string'
    receive(
      success ? 'action_success' : 'action_error',
      { action: frame.action, ...(success ? result : { reason: result }) },
      { requestId: frame.requestId, outcome: success ? 'success' : 'fail' },
    )
  }

  return {
    context: { connection, scopes, actions },
    router,
    pages,
    lastViewport,
    actionsSent,
    answer,
    answerWindow,
    refuseWindow,
    freezeWindow,
    protectConnection,
    update,
    leaveFilteredWindow,
    connect,
    reply,
  }
}

function mount(bench: ReturnType<typeof backend>) {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: bench.router }],
  })
  const fixture = TestBed.createComponent(HilosIntegrationsSecretsPage)
  fixture.componentRef.setInput('context', bench.context)
  const root = fixture.nativeElement as HTMLElement
  document.body.append(root)
  releases.push(() => {
    fixture.destroy()
    root.remove()
  })
  fixture.detectChanges()

  return {
    fixture,
    root,
    get controller() {
      const table = fixture.debugElement.query(By.directive(HilosViewportTable))
      const viewport =
        table.componentInstance as HilosViewportTable<HilosServiceKeyRow>
      return viewport.controller()
    },
    change: () => fixture.detectChanges(),
    async settle() {
      await Promise.resolve()
      await fixture.whenStable()
      fixture.detectChanges()
    },
  }
}

function element<T extends HTMLElement>(
  id: string,
  root: ParentNode = document,
): T {
  const found = root.querySelector<T>(`[data-id="${id}"]`)
  if (!found) throw new Error(`Missing ${id}`)
  return found
}

function rowFor(row: HilosServiceKeyRow, root: ParentNode): Element | null {
  return root.querySelector(`tr[data-id="hilos-table-row-${row.code}"]`)
}

const button = (id: string) => element<HTMLButtonElement>(id)
const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]')
const text = (node: Element | null) =>
  node?.textContent?.replace(/\s+/g, ' ').trim()

function resetSources() {
  const details = dialog()!.querySelector('dl')!

  return [...details.querySelectorAll('dt')].map((term) => [
    text(term),
    ...[...term.nextElementSibling!.children].map(text),
  ])
}

describe('HilosIntegrationsSecretsPage', () => {
  it.each([false, true])(
    'draws the valid cluster states and links only to a mounted Daemon page (mounted=%s)',
    (daemonMounted) => {
      const bench = backend(false, daemonMounted)
      bench.answer([
        { ...secondKey, source: 'none', envPresence: { state: 'pending' } },
        {
          ...key,
          source: 'env',
          envPresence: {
            state: 'ready',
            setNodes: 1,
            totalNodes: 3,
            unansweredNodes: 1,
          },
          daemonMismatchPage: HilosPages.DAEMON_ENV_MISMATCH,
        },
      ])
      const { root, change } = mount(bench)
      const table = root.querySelector('table')!
      expect(table.getAttribute('aria-labelledby')).toBe(
        root.querySelector('h1')?.id,
      )
      const activeSort = table.querySelector('[aria-sort="ascending"]')
      expect(text(activeSort)).toContain('Key')
      expect(text(table)).toContain('Used for')
      expect(text(table)).toContain('Value')
      expect(text(table)).toContain('Checking environment coverage')
      expect(text(table)).toContain(
        'Set on 1 of 3 nodes · 1 node has not reported',
      )
      expect(
        table
          .querySelector('a[href="/hilos/security/oauth/provider/google"]')
          ?.textContent?.trim(),
      ).toBe('Google')
      expect(
        [...table.querySelectorAll('a')].some(
          (link) => text(link) === 'Environment differences',
        ),
      ).toBe(daemonMounted)
      expect(text(root)).toContain('Source')
      expect(text(root)).toContain('Section')
      expect(button(hooks.reset).disabled).toBe(true)

      const search = element<HTMLInputElement>('hilos-table-search', root)
      search.value = 'Google'
      search.dispatchEvent(new Event('input', { bubbles: true }))
      change()
      expect(bench.lastViewport()).toMatchObject({
        type: 'table_viewport',
        tableKey,
        filter: { search: 'Google' },
      })
    },
  )

  it('updates a visible value and waits for Apply when a row leaves the filter', () => {
    const bench = backend()
    bench.answer([key, secondKey])
    const { root, change } = mount(bench)

    const filter = element(
      `hilos-table-filter-${SERVICE_KEY_FILTER_SOURCE}`,
      root,
    )
    element<HTMLButtonElement>('hilos-dropdown-toggle', filter).click()
    change()
    const option = [
      ...filter.querySelectorAll<HTMLButtonElement>('[role="option"]'),
    ].find((button) => text(button) === 'Set here')!
    option.click()
    change()
    expect(bench.lastViewport()?.filter).toEqual({
      [SERVICE_KEY_FILTER_SOURCE]: 'here',
    })
    bench.answerWindow([key, secondKey])
    change()

    bench.update({ ...key, service: 'Updated sign-in service' })
    change()
    expect(text(rowFor(key, root))).toContain('Updated sign-in service')
    bench.leaveFilteredWindow({ ...key, source: 'env' })
    change()
    expect(text(element(hooks.source, rowFor(key, root)!))).toBe('Set here')
    button('hilos-table-apply').click()
    change()
    expect(text(rowFor(key, root))).toContain('No longer in this list')
    expect(rowFor(key, root)?.querySelector('button')).toBeNull()
    expect(text(rowFor(secondKey, root))).toContain(secondKey.label)
  })

  it('leaves the read-only guidance and links available while disabling mutations', async () => {
    const bench = backend(true)
    const fromEnv = { ...key, source: 'env' } as const
    bench.answer([fromEnv, secondKey])
    const view = mount(bench)
    const row = rowFor(fromEnv, view.root)!
    const replace = row.querySelector<HTMLButtonElement>(
      '[aria-label="Replace Google client secret"]',
    )!
    const reset = row.querySelector<HTMLButtonElement>(
      '[aria-label="Reset Google client secret to default"]',
    )!
    expect(replace.disabled).toBe(true)
    expect(reset.disabled).toBe(true)
    expect(replace.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    expect(row.querySelector('a[href]')).not.toBeNull()
    replace.click()
    expect(bench.actionsSent()).toEqual([])
    button(hooks.why).click()
    view.change()
    expect(bench.actionsSent().at(-1)).toMatchObject({
      action: resetInfoAction,
      data: { code: key.code },
    })
    bench.reply({
      reply: {
        source: 'env',
        reason: 'Remove the value from the environment.',
      },
    })
    await view.settle()
    expect(text(dialog())).toContain('Remove the value from the environment.')
    expect(dialog()?.querySelector(`[data-id="${hooks.confirm}"]`)).toBeNull()
    expect(dialog()?.getAttribute('aria-label')).toBe(
      'Why reset is unavailable · Google client secret',
    )
    button(hooks.resetClose).click()
    await view.settle()
    expect(dialog()).toBeNull()
  })

  it('opens a named empty password form, keeps the draft on refusal and closes on ack before the live row changes', async () => {
    const bench = backend()
    const unsetKey = { ...key, source: 'none' } as const
    bench.answer([unsetKey])
    const view = mount(bench)
    const open = button(hooks.set)
    expect(open.getAttribute('aria-label')).toBe('Set Google client secret')
    open.focus()
    open.click()
    await view.settle()
    const field = element<HTMLInputElement>(hooks.input)
    expect(field.type).toBe('password')
    expect(field.labels?.[0]?.textContent?.trim()).toBe(key.label)
    expect(field.value).toBe('')
    expect(document.activeElement).toBe(field)
    expect(button(hooks.submit).disabled).toBe(true)
    field.value = 'new key'
    field.dispatchEvent(new Event('input', { bubbles: true }))
    view.change()
    field.form!.requestSubmit(button(hooks.submit))
    view.change()
    expect(button(hooks.submit).getAttribute('aria-busy')).toBe('true')
    expect(bench.actionsSent()).toEqual([
      expect.objectContaining({
        action: setAction,
        data: { code: key.code, value: 'new key' },
      }),
    ])
    bench.reply('Provide a longer value.')
    await view.settle()
    expect(text(dialog()?.querySelector('[role="alert"]') ?? null)).toContain(
      'Provide a longer value.',
    )
    expect(field.value).toBe('new key')
    field.form!.requestSubmit(button(hooks.submit))
    bench.reply({})
    await view.settle()
    expect(dialog()).toBeNull()
    expect(text(element(hooks.source, view.root))).toBe('Not set')
    bench.update(key)
    view.change()
    expect(text(element(hooks.source, view.root))).toBe('Set here')
    button(hooks.set).click()
    await view.settle()
    expect(element<HTMLInputElement>(hooks.input).value).toBe('')
    button(hooks.cancel).click()
    await view.settle()
    expect(dialog()).toBeNull()
  })

  it('uses the reset forecast and warning for a single acknowledged confirmation', async () => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    button(hooks.reset).click()
    view.change()
    expect(button(hooks.confirm).disabled).toBe(true)
    const warning = 'Signing in with Google will become unavailable.'
    bench.reply({ reply: { source: 'here', afterSource: 'none', warning } })
    await view.settle()
    expect(resetSources()).toEqual([
      ['Current', 'Set', 'Set here'],
      ['After reset', 'Not set', 'Not set'],
    ])
    expect(text(dialog())).toContain(warning)
    button(hooks.confirm).click()
    expect(bench.actionsSent().at(-1)).toMatchObject({
      action: resetAction,
      data: { code: key.code, expectedAfterSource: 'none', warningShown: true },
    })
    const refusal = 'The default changed. Review the reset again.'
    bench.reply(refusal)
    await view.settle()
    expect(text(dialog()?.querySelector('[role="alert"]') ?? null)).toContain(
      refusal,
    )
    expect(button(hooks.confirm).disabled).toBe(true)
    expect(bench.actionsSent().at(-1)?.action).toBe(resetInfoAction)
    bench.reply({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await view.settle()
    expect(resetSources()[1]).toEqual(['After reset', 'Set', 'From env'])
    button(hooks.confirm).click()
    expect(bench.actionsSent().at(-1)?.data).toEqual({
      code: key.code,
      expectedAfterSource: 'env',
      warningShown: false,
    })
    bench.reply({ message: 'Service key reset.' })
    await view.settle()
    expect(dialog()).toBeNull()
    expect(text(element(hooks.source, view.root))).toBe('Set here')
  })

  it('requires a new reset forecast for the same key after a search', async () => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    const pending = mockPreviews(bench)
    const search = element<HTMLInputElement>('hilos-table-search', view.root)
    const searchFor = (value: string) => {
      search.value = value
      search.dispatchEvent(new Event('input', { bubbles: true }))
      view.change()
    }

    const open = button(hooks.reset)
    open.focus()
    open.click()
    view.change()
    searchFor('Google')
    const firstSearch = bench.lastViewport()
    expect(firstSearch?.requestId).toEqual(expect.any(String))
    searchFor('Google client')
    expect(bench.lastViewport()?.requestId).not.toBe(firstSearch?.requestId)
    expect(text(element(hooks.source, rowFor(key, view.root)!))).toBe(
      'Set here',
    )
    expect(button(hooks.confirm).disabled).toBe(true)
    bench.answerWindow([key], firstSearch)
    bench.answerWindow([key], null)
    pending[0]!({
      reply: { source: 'here', afterSource: 'env', warning: 'Old forecast.' },
    })
    await view.settle()

    const modal = getByRole(document.body, 'dialog', {
      name: 'Reset to default · Google client secret',
    })
    const confirm = getByRole<HTMLButtonElement>(modal, 'button', {
      name: 'Reset',
    })
    expect(confirm.disabled).toBe(true)
    expect(text(modal)).not.toContain('Old forecast.')
    expect(pending).toHaveLength(1)

    bench.answerWindow([key])
    await view.settle()
    expect(pending).toHaveLength(2)
    expect(confirm.disabled).toBe(true)

    const warning = 'Signing in with Google will become unavailable.'
    pending[1]!({
      reply: { source: 'here', afterSource: 'none', warning },
    })
    await view.settle()
    const describedConfirm = getByRole<HTMLButtonElement>(modal, 'button', {
      name: 'Reset',
      description: warning,
    })
    expect(describedConfirm.disabled).toBe(false)
    expect(text(modal)).toContain(warning)
    expect(document.activeElement).toBe(modal)
    modal.dispatchEvent(
      new KeyboardEvent('keydown', {
        key: 'Tab',
        shiftKey: true,
        bubbles: true,
        cancelable: true,
      }),
    )
    expect(document.activeElement).toBe(describedConfirm)

    searchFor('client secret')
    expect(text(element(hooks.source, rowFor(key, view.root)!))).toBe(
      'Set here',
    )
    expect(confirm.disabled).toBe(true)
    expect(
      queryByRole(modal, 'button', { name: 'Reset', description: warning }),
    ).toBeNull()
  })

  it.each(['refusal', 'freeze'] as const)(
    'requires a fresh window and preview after a viewport %s',
    async (outcome) => {
      const bench = backend()
      bench.answer([key])
      const view = mount(bench)
      const pending = mockPreviews(bench)
      button(hooks.reset).click()
      view.change()
      if (outcome === 'refusal') {
        view.controller.refresh()
        bench.refuseWindow()
      } else {
        bench.freezeWindow()
      }
      pending[0]!({
        reply: {
          source: 'here',
          afterSource: 'none',
          warning: 'Old forecast.',
        },
      })
      await view.settle()
      expect(button(hooks.confirm).disabled).toBe(true)
      expect(text(dialog())).not.toContain('Old forecast.')
      expect(pending).toHaveLength(1)

      bench.answerWindow([key], null)
      await view.settle()
      expect(pending).toHaveLength(2)
      expect(button(hooks.confirm).disabled).toBe(true)
      pending[1]!({
        reply: { source: 'here', afterSource: 'env', warning: null },
      })
      await view.settle()
      expect(button(hooks.confirm).disabled).toBe(false)
    },
  )

  it('can read a preview after the transport declines a viewport send', async () => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    const pending = mockPreviews(bench)
    vi.spyOn(bench.context.connection, 'sendTableViewport').mockReturnValueOnce(
      false,
    )
    view.controller.refresh()
    expect(bench.lastViewport()).toBeUndefined()
    view.change()

    button(hooks.reset).click()
    view.change()
    expect(pending).toHaveLength(1)
    pending[0]!({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await view.settle()
    expect(button(hooks.confirm).disabled).toBe(false)
  })

  it('requires a new window when a declined viewport supersedes a sent one', async () => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    const pending = mockPreviews(bench)
    button(hooks.reset).click()
    pending[0]!({
      reply: { source: 'here', afterSource: 'env', warning: 'Old forecast.' },
    })
    await view.settle()
    expect(button(hooks.confirm).disabled).toBe(false)

    view.controller.setSearch('Google')
    const sent = bench.lastViewport()
    const send = vi.spyOn(bench.context.connection, 'sendTableViewport')
    send.mockReturnValueOnce(false)
    view.controller.setSearch('Google client')
    bench.answerWindow([key], sent)
    view.change()
    expect(button(hooks.confirm).disabled).toBe(true)
    expect(text(dialog())).not.toContain('Old forecast.')
    expect(pending).toHaveLength(1)

    button(hooks.resetClose).click()
    view.change()
    button(hooks.reset).click()
    view.change()
    expect(button(hooks.confirm).disabled).toBe(true)
    expect(pending).toHaveLength(1)

    await view.settle()
    expect(send).toHaveBeenCalledTimes(2)
    expect(bench.lastViewport()?.requestId).not.toBe(sent?.requestId)
    expect(bench.lastViewport()?.filter).toEqual({ search: 'Google client' })

    bench.answerWindow([key])
    await view.settle()
    expect(pending).toHaveLength(2)
    expect(button(hooks.confirm).disabled).toBe(true)
    const warning = 'Signing in with Google will become unavailable.'
    pending[1]!({
      reply: { source: 'here', afterSource: 'none', warning },
    })
    await view.settle()
    expect(
      getByRole<HTMLButtonElement>(dialog()!, 'button', {
        name: 'Reset',
        description: warning,
      }).disabled,
    ).toBe(false)
  })

  it('waits for the subscription when a recovery viewport is also declined', async () => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    const pending = mockPreviews(bench)
    button(hooks.reset).click()
    view.controller.refresh()
    const send = vi
      .spyOn(bench.context.connection, 'sendTableViewport')
      .mockReturnValueOnce(false)
      .mockReturnValueOnce(false)
    view.controller.refresh()
    await view.settle()
    expect(send).toHaveBeenCalledTimes(2)
    expect(button(hooks.confirm).disabled).toBe(true)

    bench.context.connection.close()
    bench.connect()
    await view.settle()
    expect(send).toHaveBeenCalledTimes(2)
    expect(pending).toHaveLength(1)
    bench.answer([key])
    await view.settle()
    expect(pending).toHaveLength(2)
    expect(button(hooks.confirm).disabled).toBe(true)
    pending[1]!({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await view.settle()
    expect(button(hooks.confirm).disabled).toBe(false)
  })

  it.each([
    'newer viewport',
    'new scope',
    'disconnect',
    'protected mode',
  ] as const)('drops a queued viewport recovery after %s', async (change) => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    view.controller.refresh()
    const send = vi.spyOn(bench.context.connection, 'sendTableViewport')
    send.mockReturnValueOnce(false)
    view.controller.refresh()

    if (change === 'newer viewport') {
      view.controller.refresh()
    } else if (change === 'new scope') {
      bench.pages.subscribe(page)
      bench.answer([secondKey])
    } else if (change === 'disconnect') {
      bench.context.connection.close()
      bench.connect()
    } else {
      bench.protectConnection()
      expect(bench.context.connection.protectedMode.active).toBe(true)
    }

    await view.settle()
    expect(send).toHaveBeenCalledTimes(change === 'newer viewport' ? 2 : 1)
  })

  it('drops late guidance after cancellation, another row, a live source change and subscription replacement', async () => {
    const bench = backend()
    bench.answer([secondKey, key])
    const view = mount(bench)
    const pending = mockPreviews(bench)
    const clickReset = (row: HilosServiceKeyRow) => {
      rowFor(row, view.root)!
        .querySelector<HTMLButtonElement>(`[data-id="${hooks.reset}"]`)!
        .click()
      view.change()
    }

    clickReset(key)
    button(hooks.resetClose).click()
    view.change()
    clickReset(secondKey)
    pending[0]!({
      reply: { source: 'here', afterSource: 'none', warning: 'Old forecast.' },
    })
    await view.settle()
    expect(text(dialog())).not.toContain('Old forecast.')
    expect(button(hooks.confirm).disabled).toBe(true)
    bench.update({ ...secondKey, source: 'env' })
    pending[1]!({
      reply: { source: 'here', afterSource: 'none', warning: 'Old source.' },
    })
    await view.settle()
    expect(text(dialog())).toContain('Already reset elsewhere.')
    expect(text(dialog())).not.toContain('Old source.')
    expect(button(hooks.confirm).disabled).toBe(true)

    bench.update(secondKey)
    view.change()
    expect(pending).toHaveLength(3)
    bench.pages.subscribe(page)
    bench.answer([secondKey])
    pending[2]!({
      reply: {
        source: 'here',
        afterSource: 'none',
        warning: 'Old subscription.',
      },
    })
    await view.settle()
    expect(dialog()).toBeNull()
    clickReset(secondKey)
    expect(button(hooks.confirm).disabled).toBe(true)
    pending[3]!({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await view.settle()
    expect(button(hooks.confirm).disabled).toBe(false)
    expect(resetSources()[1]).toEqual(['After reset', 'Set', 'From env'])
  })

  it('waits for a fresh viewport and reset preview after the connection drops', async () => {
    const bench = backend()
    bench.answer([key])
    const view = mount(bench)
    const pending = mockPreviews(bench)
    button(hooks.reset).click()
    view.change()
    view.controller.refresh()
    bench.context.connection.close()
    bench.connect()
    pending[0]!({
      reply: {
        source: 'here',
        afterSource: 'none',
        warning: 'Outdated forecast.',
      },
    })
    await view.settle()
    expect(pending).toHaveLength(1)
    expect(button(hooks.confirm).disabled).toBe(true)
    expect(text(dialog())).not.toContain('Outdated forecast.')

    bench.answer([key])
    await view.settle()
    expect(pending).toHaveLength(2)
    expect(button(hooks.confirm).disabled).toBe(true)
    pending[1]!({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await view.settle()
    expect(button(hooks.confirm).disabled).toBe(false)
  })
})

function mockPreviews(bench: ReturnType<typeof backend>) {
  const pending: Array<(result: ActionResult<ServiceKeyResetInfo>) => void> = []
  vi.spyOn(bench.context.actions, 'dispatch').mockImplementation((action) => {
    expect(action).toBe(resetInfoAction)
    const done = new Promise<ActionResult<ServiceKeyResetInfo>>((resolve) =>
      pending.push(resolve),
    )

    return {
      requestId: String(pending.length),
      loading: createSignal(false),
      done,
    }
  })
  return pending
}
