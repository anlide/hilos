// The Angular peer of the Vue and React OAuth page tests: Return address is
// read-only, follows the server row and a replaced context, and hides only a
// value the server marked hidden. Provider configuration links remain available.
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionLifecycle,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  createAppPageRouter,
  createPageViewState,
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

import { afterEach, describe, expect, it, vi } from 'vitest'

import { HilosSecurityOauthPage } from '../src/admin/security/HilosSecurityOauthPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'

const REDIRECT_TABLE = 'hilosSecurityOauthRedirect'
const PROVIDERS_TABLE = 'hilosSecurityOauthProviders'
const ROW_KEY = 'oauth_redirect_uri'

function router(resolveSecrets = true): HilosRouter {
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
    resolvePath: (page, params) =>
      page === HilosPages.INTEGRATIONS_SECRETS && !resolveSecrets
        ? undefined
        : paths.path(page, params),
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
): {
  context: HilosSecurityOauthContext
  pushUpdate: (value: unknown, source?: string) => void
  sent: Array<{ action: string; payload: Record<string, unknown> }>
  focus: string[]
} {
  let rows = [{ ...redirectSlot(initial), ...fallback }]
  const focus: string[] = []
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_OAUTH)
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  const windows = createTableWindowServer({
    page: HilosPages.SECURITY_OAUTH,
    tables: {
      [PROVIDERS_TABLE]: {
        rows: [
          { providerKey: 'oauth:github', label: 'GitHub', secretSet: true },
          { providerKey: 'oauth:google', label: 'Google', secretSet: false },
        ].map(({ providerKey, label, secretSet }) => ({
          rowKey: providerKey,
          slots: {
            provider: {
              providerKey,
              label,
              builtIn: true,
              configured: true,
              missingFields: 0,
              secretSet,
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

function el(
  fixture: ComponentFixture<unknown>,
  id: string,
): HTMLElement | null {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `[data-id="${id}"]`,
  )
}

function mountPage(
  context: HilosSecurityOauthContext,
  nav = router(),
): ComponentFixture<HilosSecurityOauthPage> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: nav }],
  })
  const fixture = TestBed.createComponent(HilosSecurityOauthPage)
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()

  return fixture
}

/** The Return address card, found by its stable value hook. */
function addressCard(fixture: ComponentFixture<unknown>): HTMLElement {
  return (fixture.nativeElement as HTMLElement).querySelector(
    'section[aria-labelledby="hilos-oauth-redirect-heading"]',
  )!
}

/** The place in the card that shows the address, hidden mark or `Not set`. */
function addressValue(fixture: ComponentFixture<unknown>): HTMLElement {
  return el(fixture, 'hilos-oauth-redirect-value')!
}

function expectReadOnlyAddress(
  fixture: ComponentFixture<unknown>,
  sent: readonly { action: string; payload: Record<string, unknown> }[],
  focus: readonly string[],
): void {
  const root = fixture.nativeElement as HTMLElement
  const windows =
    'dialog, [role="dialog"], [role="alertdialog"], [data-id="hilos-oauth-redirect-edit"], [data-id="hilos-oauth-redirect-reset"], [data-id="hilos-oauth-redirect-input"]'
  expect(
    addressCard(fixture).querySelectorAll(
      'button, [role="button"], form, input, textarea, select, [contenteditable]',
    ),
  ).toHaveLength(0)
  expect(root.querySelector(windows)).toBeNull()
  expect(document.body.querySelector(windows)).toBeNull()
  expect(sent).toEqual([])
  expect(focus).toEqual([])
}

describe('HilosSecurityOauthPage return address', () => {
  it('displays the effective database URL and its source, not the fallback', () => {
    const address = 'https://app.example:8443/sign-in/return'
    const seeded = seededContext(address, {
      defaultValue: 'https://fallback.example/auth/callback',
      defaultSource: 'env',
      defaultSetState: true,
    })
    const fixture = mountPage(seeded.context)

    expect(addressValue(fixture).textContent?.trim()).toBe(address)
    expect(addressCard(fixture).textContent).toContain('Set in admin')
    expect(addressCard(fixture).textContent).not.toContain('From env')
    expectReadOnlyAddress(fixture, seeded.sent, seeded.focus)
  })

  it('follows changes to the effective value and source, including an empty address', () => {
    const seeded = seededContext('https://app.example/db-return')
    const fixture = mountPage(seeded.context)

    expect(addressValue(fixture).textContent?.trim()).toBe(
      'https://app.example/db-return',
    )
    expect(addressCard(fixture).textContent).toContain('Set in admin')

    const envAddress = 'https://app.example/env-return'
    seeded.pushUpdate(envAddress, 'env')
    fixture.detectChanges()

    expect(addressValue(fixture).textContent?.trim()).toBe(envAddress)
    expect(addressCard(fixture).textContent).toContain('From env')
    expect(addressCard(fixture).textContent).not.toContain('Set in admin')
    expectReadOnlyAddress(fixture, seeded.sent, seeded.focus)

    seeded.pushUpdate('')
    fixture.detectChanges()

    expect(addressValue(fixture).textContent?.trim()).toBe('Not set')
    expect(addressCard(fixture).textContent).toContain('Default')
    expect(addressCard(fixture).textContent).not.toContain('From env')
    expectReadOnlyAddress(fixture, seeded.sent, seeded.focus)
  })

  it('reads the new context and ignores late address updates from the old context', () => {
    const old = seededContext('https://old.example/auth/callback')
    const nextAddress = 'https://new.example/auth/callback'
    const next = seededContext(nextAddress)
    const fixture = mountPage(old.context)

    expect(addressValue(fixture).textContent?.trim()).toBe(
      'https://old.example/auth/callback',
    )
    expectReadOnlyAddress(fixture, old.sent, old.focus)

    fixture.componentRef.setInput('context', next.context)
    fixture.detectChanges()
    expect(addressValue(fixture).textContent?.trim()).toBe(nextAddress)

    old.pushUpdate('https://late.example/auth/callback', 'env')
    fixture.detectChanges()

    expect(addressValue(fixture).textContent?.trim()).toBe(nextAddress)
    expect(addressCard(fixture).textContent).toContain('Set in admin')
    expectReadOnlyAddress(fixture, next.sent, next.focus)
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

  it('shows the server-provided hidden mark for a viewer without address controls', () => {
    const seeded = seededContext({ _hidden: true })
    bindSession(seeded.context.scopes).handshake(null, true)
    const fixture = mountPage(seeded.context)

    expect(
      addressValue(fixture).querySelector('[data-id="hilos-hidden"]'),
    ).not.toBeNull()
    expectReadOnlyAddress(fixture, seeded.sent, seeded.focus)
  })

  it('shows the full address read-only for an admin when view mode is enabled', () => {
    const address = 'https://admin.example:8443/auth/callback'
    const seeded = seededContext(address)
    bindSession(seeded.context.scopes).handshake({ id: 1, admin: true }, true)
    const fixture = mountPage(seeded.context)

    expect(addressValue(fixture).textContent?.trim()).toBe(address)
    expectReadOnlyAddress(fixture, seeded.sent, seeded.focus)
  })

  it('a viewer sees the provider configure link in place', () => {
    const { context } = seededContext('https://app.example/auth/callback')
    bindSession(context.scopes).handshake(null, true)
    const fixture = mountPage(context)
    const root = fixture.nativeElement as HTMLElement

    expect(
      root
        .querySelector('[data-id="hilos-oauth-provider-open-oauth:github"]')
        ?.getAttribute('href'),
    ).toBe('/hilos/security/oauth/provider/github')
    expect(
      root
        .querySelector('[data-id="hilos-oauth-provider-open-oauth:google"]')
        ?.getAttribute('href'),
    ).toBe('/hilos/security/oauth/provider/google')
  })

  it.each([
    { mounted: true, resolves: true },
    { mounted: true, resolves: false },
    { mounted: false, resolves: true },
  ])(
    'shows secret status to a viewer and links to Service keys when available (mounted=$mounted, resolves=$resolves)',
    ({ mounted, resolves }) => {
      const { context, sent } = seededContext(
        'https://app.example/auth/callback',
      )
      bindSession(context.scopes).handshake(null, true)
      const nav = router(resolves)
      const outlet = createPageViewState(nav)
      outlet.setPages(
        mounted ? { [HilosPages.INTEGRATIONS_SECRETS]: true } : {},
      )
      releases.push(outlet.dispose)
      const fixture = mountPage(context, nav)
      const root = fixture.nativeElement as HTMLElement
      const secretIndex = [
        ...root.querySelectorAll('table thead th'),
      ].findIndex((heading) => heading.textContent?.trim() === 'Secret')
      expect(secretIndex).toBeGreaterThanOrEqual(0)
      const rows = root.querySelectorAll<HTMLTableRowElement>('table tbody tr')
      expect(rows).toHaveLength(2)
      const expectedPath = resolveHilosPath(HilosPages.INTEGRATIONS_SECRETS)

      for (const [index, status] of ['Set', 'Not set'].entries()) {
        const cell = rows[index]!.cells[secretIndex]!
        const link = cell.querySelector('a')
        expect(cell.textContent?.replace(/\s+/g, ' ').trim()).toBe(
          mounted && resolves ? `${status} in Integrations` : status,
        )
        if (mounted && resolves) {
          expect(link?.getAttribute('href')).toBe(expectedPath)
          expect(link?.getAttribute('aria-disabled')).toBeNull()
          link!.click()
        } else {
          expect(link).toBeNull()
        }
      }

      if (mounted && resolves) {
        expect(nav.navigate).toHaveBeenCalledTimes(2)
        expect(nav.navigate).toHaveBeenCalledWith(expectedPath)
      } else {
        expect(nav.navigate).not.toHaveBeenCalled()
      }
      expect(sent).toEqual([])
    },
  )
})
