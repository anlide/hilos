import { mount } from '@vue/test-utils'
import type { DOMWrapper, VueWrapper } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  ActionLifecycle,
  HilosPages,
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
  pushUpdate: (value: unknown, source?: string) => void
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
  const actions = new ActionLifecycle({
    sendAction: (
      action: string,
      payload: Record<string, unknown>,
      requestId?: string,
    ) => {
      sent.push({ action, payload, requestId })

      return true
    },
    on: () => () => {},
  } as unknown as ConstructorParameters<typeof ActionLifecycle>[0])

  return {
    context: {
      connection:
        connection as unknown as HilosSecurityOauthContext['connection'],
      scopes,
      actions,
    },
    pushUpdate(value: unknown, source?: string): void {
      rows = [redirectSlot(value, source)]
      pushDelta({
        kind: 'row_updated',
        rowKey: ROW_KEY,
        row: { rowKey: ROW_KEY, slots: { redirect: rows[0] } },
      })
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
})

async function mountPage(
  context: HilosSecurityOauthContext,
  nav: HilosRouter = router(context.scopes),
) {
  const wrapper = mount(HilosSecurityOauthPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: nav } },
  })
  mounted.push(wrapper)
  await nextTick()

  return wrapper
}

const RETURN_ADDRESS_CARD =
  'section[aria-labelledby="hilos-oauth-redirect-heading"]'
const RETURN_ADDRESS_VALUE = '[data-id="hilos-oauth-redirect-value"]'

function expectReadOnlyAddress(
  wrapper: Pick<VueWrapper, 'get'>,
  { sent, focus }: Pick<ReturnType<typeof seededContext>, 'sent' | 'focus'>,
): void {
  expect(
    wrapper
      .get(RETURN_ADDRESS_CARD)
      .findAll(
        'button, [role="button"], form, input, textarea, select, [contenteditable]',
      ),
  ).toHaveLength(0)
  expect(
    document.body.querySelector(
      'dialog, [role="dialog"], [role="alertdialog"], [data-id="hilos-oauth-redirect-edit"], [data-id="hilos-oauth-redirect-reset"], [data-id="hilos-oauth-redirect-input"]',
    ),
  ).toBeNull()
  expect(sent).toEqual([])
  expect(focus).toEqual([])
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

describe('HilosSecurityOauthPage return address', () => {
  it('displays the effective database URL and its source above the named providers table', async () => {
    const address = 'https://app.example:8443/sign-in/return'
    const seeded = seededContext(address, {
      defaultValue: 'https://fallback.example/auth/callback',
      defaultSource: 'env',
      defaultSetState: true,
    })
    const wrapper = await mountPage(seeded.context)
    const card = wrapper.get(RETURN_ADDRESS_CARD)

    expect(card.get('h2').text()).toBe('Return address')
    expect(card.get(RETURN_ADDRESS_VALUE).text()).toBe(address)
    expect(card.text()).toContain('Set in admin')
    expect(card.text()).not.toContain('From env')
    const heading = wrapper.get('h1[id]')
    expect(heading.text()).toBe('Security Center')
    expect(wrapper.get('table').attributes('aria-labelledby')).toBe(
      heading.attributes('id'),
    )
    expectReadOnlyAddress(wrapper, seeded)
  })

  it('follows changes to the effective value and source, including an empty address', async () => {
    const seeded = seededContext('https://app.example/db-return')
    const wrapper = await mountPage(seeded.context)
    const card = wrapper.get(RETURN_ADDRESS_CARD)
    expect(card.get(RETURN_ADDRESS_VALUE).text()).toBe(
      'https://app.example/db-return',
    )
    expect(card.text()).toContain('Set in admin')

    const envAddress = 'https://app.example/env-return'
    seeded.pushUpdate(envAddress, 'env')
    await nextTick()

    expect(card.get(RETURN_ADDRESS_VALUE).text()).toBe(envAddress)
    expect(card.text()).toContain('From env')
    expect(card.text()).not.toContain('Set in admin')
    expectReadOnlyAddress(wrapper, seeded)

    seeded.pushUpdate('')
    await nextTick()

    expect(card.get(RETURN_ADDRESS_VALUE).text()).toBe('Not set')
    expect(card.text()).toContain('Default')
    expect(card.text()).not.toContain('From env')
    expectReadOnlyAddress(wrapper, seeded)
  })

  it('reads the new context and ignores late address updates from the old context', async () => {
    const old = seededContext('https://old.example/auth/callback')
    const nextAddress = 'https://new.example/auth/callback'
    const next = seededContext(nextAddress)
    const wrapper = await mountPage(old.context)
    expect(wrapper.get(RETURN_ADDRESS_VALUE).text()).toBe(
      'https://old.example/auth/callback',
    )
    expectReadOnlyAddress(wrapper, old)

    await wrapper.setProps({ context: markRaw(next.context) })
    expect(wrapper.get(RETURN_ADDRESS_VALUE).text()).toBe(nextAddress)

    old.pushUpdate('https://late.example/auth/callback', 'env')
    await nextTick()

    expect(wrapper.get(RETURN_ADDRESS_VALUE).text()).toBe(nextAddress)
    expect(wrapper.get(RETURN_ADDRESS_CARD).text()).toContain('Set in admin')
    expectReadOnlyAddress(wrapper, next)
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

  return mountPage(context, nav)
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

  it('displays the server-provided hidden mark for a viewer', async () => {
    const seeded = seededContext({ _hidden: true })
    bindSession(seeded.context.scopes).handshake(null, true)
    const wrapper = await mountPage(seeded.context)
    const card = wrapper.get(RETURN_ADDRESS_CARD)
    const value = card.get(RETURN_ADDRESS_VALUE)

    expect(value.find('[data-id="hilos-hidden"]').exists()).toBe(true)
    expect(card.text()).toContain('Set in admin')
    expectReadOnlyAddress(wrapper, seeded)
  })

  it('a viewer sees the provider configure link in place', async () => {
    const { context } = seededContext('https://a.example/cb')
    bindSession(context.scopes).handshake(null, true)
    const wrapper = await mountPage(context)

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

  it('displays the full address read-only for an admin when view mode is enabled', async () => {
    const address = 'https://app.example:8443/auth/callback'
    const seeded = seededContext(address)
    bindSession(seeded.context.scopes).handshake({ id: 1, admin: true }, true)
    const wrapper = await mountPage(seeded.context)
    const card = wrapper.get(RETURN_ADDRESS_CARD)

    expect(card.get(RETURN_ADDRESS_VALUE).text()).toBe(address)
    expect(card.text()).toContain('Set in admin')
    expectReadOnlyAddress(wrapper, seeded)
  })
})
