// The React peer of vue/src/admin/security/HilosSecurityOauthPage.test.ts:
// the Return address card shows the effective address and its source read-only,
// follows the server row and a replaced context, and draws the hidden mark only
// for a value the server hid. The providers table keeps its links.
import { afterEach, describe, expect, it } from 'vitest'
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import {
  ActionLifecycle,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  createAppPageRouter,
  resolveHilosPath,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
} from '@hilos/core/base'
import type { HilosSecurityOauthContext } from '@hilos/core/admin/security'
import { createTableWindowServer } from '@hilos/core/testing'

import { HilosSecurityOauthPage } from '../src/admin/security/HilosSecurityOauthPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'
import { renderServiceKeysNeighbor } from './hilosServiceKeysNeighbor.js'

const REDIRECT_TABLE = 'hilosSecurityOauthRedirect'
const PROVIDERS_TABLE = 'hilosSecurityOauthProviders'
const ROW_KEY = 'oauth_redirect_uri'
const oauthPath = resolveHilosPath(HilosPages.SECURITY_OAUTH)

function router(): HilosRouter {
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
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) => paths.path(page, params),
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
  providerSecretStates: Record<string, boolean> = {},
  fallback: Record<string, unknown> = {},
): {
  context: HilosSecurityOauthContext
  pushUpdate: (value: string, source?: string) => void
  sent: Array<{ action: string; payload: Record<string, unknown> }>
  focus: string[]
} {
  let rows = [{ ...redirectSlot(initial), ...fallback }]
  const focus: string[] = []
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_OAUTH)
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  // The window server answers every window request with the rows standing then.
  const windows = createTableWindowServer({
    page: HilosPages.SECURITY_OAUTH,
    tables: {
      [PROVIDERS_TABLE]: {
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
              secretSet: providerSecretStates[providerKey] ?? true,
              clientIdSource: 'db',
            },
          },
        })),
        limit: 10,
      },
      [REDIRECT_TABLE]: () => ({
        rows: rows.map((redirect) => ({
          rowKey: ROW_KEY,
          slots: { redirect },
        })),
        limit: 10,
      }),
    },
  })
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
  const sent: Array<{ action: string; payload: Record<string, unknown> }> = []
  const actions = new ActionLifecycle({
    sendAction: (action: string, payload: Record<string, unknown>) => {
      sent.push({ action, payload })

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
    pushUpdate(value: string, source?: string): void {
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

afterEach(cleanup)

const RETURN_ADDRESS_VALUE = '[data-id="hilos-oauth-redirect-value"]'

/** The page under one router, so a rerender replaces the context alone. */
function pageView(
  context: HilosSecurityOauthContext,
  nav: HilosRouter = router(),
) {
  return (
    <HilosRouterContext.Provider value={nav}>
      <HilosSecurityOauthPage context={context} />
    </HilosRouterContext.Provider>
  )
}

/** The Return address card, found by the name its heading gives it. */
function addressCard(): HTMLElement {
  return screen.getByRole('region', { name: 'Return address' })
}

/** The place in the card that shows the address, the hidden mark or `Not set`. */
function addressValue(): HTMLElement {
  const value = addressCard().querySelector<HTMLElement>(RETURN_ADDRESS_VALUE)
  if (!value) throw new Error('The Return address card must show a value.')

  return value
}

function expectReadOnlyAddress({
  sent,
  focus,
}: Pick<ReturnType<typeof seededContext>, 'sent' | 'focus'>): void {
  expect(
    addressCard().querySelectorAll(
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

describe('HilosSecurityOauthPage return address', () => {
  it('displays the effective database URL and its source, not the fallback', () => {
    const address = 'https://app.example:8443/sign-in/return'
    const seeded = seededContext(
      address,
      {},
      {
        defaultValue: 'https://fallback.example/auth/callback',
        defaultSource: 'env',
        defaultSetState: true,
      },
    )
    render(pageView(seeded.context))

    expect(addressValue().textContent?.trim()).toBe(address)
    expect(addressCard().textContent).toContain('Set in admin')
    expect(addressCard().textContent).not.toContain('From env')
    expectReadOnlyAddress(seeded)
  })

  it('follows changes to the effective value and source, including an empty address', () => {
    const seeded = seededContext('https://app.example/db-return')
    render(pageView(seeded.context))
    expect(addressValue().textContent?.trim()).toBe(
      'https://app.example/db-return',
    )
    expect(addressCard().textContent).toContain('Set in admin')

    const envAddress = 'https://app.example/env-return'
    act(() => {
      seeded.pushUpdate(envAddress, 'env')
    })

    expect(addressValue().textContent?.trim()).toBe(envAddress)
    expect(addressCard().textContent).toContain('From env')
    expect(addressCard().textContent).not.toContain('Set in admin')
    expectReadOnlyAddress(seeded)

    act(() => {
      seeded.pushUpdate('')
    })

    expect(addressValue().textContent?.trim()).toBe('Not set')
    expect(addressCard().textContent).toContain('Default')
    expect(addressCard().textContent).not.toContain('From env')
    expectReadOnlyAddress(seeded)
  })

  it('reads the new context and ignores late address updates from the old context', () => {
    const old = seededContext('https://old.example/auth/callback')
    const nextAddress = 'https://new.example/auth/callback'
    const next = seededContext(nextAddress)
    const nav = router()
    const view = render(pageView(old.context, nav))
    expect(addressValue().textContent?.trim()).toBe(
      'https://old.example/auth/callback',
    )
    expectReadOnlyAddress(old)

    view.rerender(pageView(next.context, nav))
    expect(addressValue().textContent?.trim()).toBe(nextAddress)

    act(() => {
      old.pushUpdate('https://late.example/auth/callback', 'env')
    })

    expect(addressValue().textContent?.trim()).toBe(nextAddress)
    expect(addressCard().textContent).toContain('Set in admin')
    expectReadOnlyAddress(next)
  })
})

describe('HilosSecurityOauthPage provider secret links', () => {
  afterEach(cleanup)

  it('shows both secret states with a normal Service keys link and sends no action', () => {
    const { context, sent } = seededContext('https://a.example/cb', {
      'oauth:google': false,
    })
    const view = renderServiceKeysNeighbor(
      oauthPath,
      () => <HilosSecurityOauthPage context={context} />,
      true,
    )
    const githubLink = view.container.querySelector(
      '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
    ) as HTMLAnchorElement
    const googleLink = view.container.querySelector(
      '[data-id="hilos-oauth-provider-integrations-oauth:google"]',
    ) as HTMLAnchorElement

    expect(githubLink.getAttribute('href')).toBe('/hilos/integrations/secrets')
    expect(githubLink.textContent?.trim()).toBe('in Integrations')
    expect(googleLink.getAttribute('href')).toBe('/hilos/integrations/secrets')
    expect(googleLink.textContent?.trim()).toBe('in Integrations')
    expect(view.container.textContent).toContain('Set')
    expect(view.container.textContent).toContain('Not set')
    expect(
      view.container.querySelectorAll(
        '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
      ),
    ).toHaveLength(2)

    fireEvent.click(githubLink)
    expect(view.router.currentPath.get()).toBe('/hilos/integrations/secrets')
    expect(sent).toEqual([])
  })

  it('keeps secret status when Service keys has a route but no project view', () => {
    const { context } = seededContext('https://a.example/cb')
    const view = renderServiceKeysNeighbor(
      oauthPath,
      () => <HilosSecurityOauthPage context={context} />,
      false,
    )

    expect(view.router.resolvePath(HilosPages.INTEGRATIONS_SECRETS)).toBe(
      '/hilos/integrations/secrets',
    )
    expect(view.container.textContent).toContain('Set')
    expect(
      view.container.querySelector(
        '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
      ),
    ).toBeNull()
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

  it('displays the server-provided hidden mark for a viewer', () => {
    const seeded = seededContext({ _hidden: true })
    bindSession(seeded.context.scopes).handshake(null, true)
    render(pageView(seeded.context))

    expect(
      addressValue().querySelector('[data-id="hilos-hidden"]'),
    ).not.toBeNull()
    expect(addressCard().textContent).toContain('Set in admin')
    expectReadOnlyAddress(seeded)
  })

  it('a viewer sees the provider configure link in place', () => {
    const { context, sent } = seededContext('https://a.example/cb')
    bindSession(context.scopes).handshake(null, true)
    const view = renderServiceKeysNeighbor(
      oauthPath,
      () => <HilosSecurityOauthPage context={context} />,
      true,
    )

    expect(
      document
        .querySelector('[data-id="hilos-oauth-provider-open-oauth:github"]')
        ?.getAttribute('href'),
    ).toBe('/hilos/security/oauth/provider/github')
    expect(
      document
        .querySelector('[data-id="hilos-oauth-provider-open-oauth:google"]')
        ?.getAttribute('href'),
    ).toBe('/hilos/security/oauth/provider/google')
    const integrationsLink = document.querySelector(
      '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
    ) as HTMLAnchorElement
    expect(integrationsLink.getAttribute('href')).toBe(
      '/hilos/integrations/secrets',
    )
    fireEvent.click(integrationsLink)
    expect(view.router.currentPath.get()).toBe('/hilos/integrations/secrets')
    expect(sent).toEqual([])
  })

  it('displays the full address read-only for an admin when view mode is enabled', () => {
    const address = 'https://app.example:8443/auth/callback'
    const seeded = seededContext(address)
    bindSession(seeded.context.scopes).handshake({ id: 1, admin: true }, true)
    render(pageView(seeded.context))

    expect(addressValue().textContent?.trim()).toBe(address)
    expect(addressCard().textContent).toContain('Set in admin')
    expectReadOnlyAddress(seeded)
  })
})
