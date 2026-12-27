// What the Angular return page and its shell decide on a provider return; the
// relay protocol itself is proved in core/test/auth/oauthTrip.test.ts. The page
// stands inside HilosLayout the way a demo mounts it: one branch, chosen by the
// path, of the shell's page template.
import {
  Component,
  computed,
  inject,
  InjectionToken,
  signal,
  type Type,
} from '@angular/core'
import { TestBed } from '@angular/core/testing'
import {
  AUTH_ACTION_LEGAL_CONSENT,
  AUTH_ACTION_OAUTH_CALLBACK,
  AUTH_ACTION_OAUTH_RETURN_TARGET,
  AUTH_OAUTH_CALLBACK_PATH,
  bootHilos,
  createAppPageRouter,
  createHilosAuthContext,
  createHilosConnection,
  dropOAuthAccount,
  HILOS_PAGE_ROUTES,
  HilosPages,
  OAUTH_REASON_ACCOUNT_BLOCKED,
  OAUTH_REASON_CONSENT_REQUIRED,
  OAUTH_RESULT_SIGNAL,
  OAUTH_RETURN_MESSAGE_TYPE,
  ScopeManager,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
  type HilosAuthContext,
  type HilosConnection,
} from '@hilos/core/base'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../core/src/protocol/constants.js'
import { consentTerms } from '../../core/test/legal/consentFixture.js'
import { Socket } from '../../core/test/status/fixtures.js'
import { layoutReconsentHandshake } from '../../test-support/layoutReconsentFixtures.js'
import { HilosAuthSurface } from '../src/auth/HilosAuthSurface.js'
import { HilosOAuthCallbackPage } from '../src/auth/HilosOAuthCallbackPage.js'
import { HilosLayout } from '../src/HilosLayout.js'
import { HilosPageTemplate } from '../src/HilosPageTemplate.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'
import { hilosSignal } from '../src/hilosSignal.js'
import { HILOS_VIEW_LAYER } from '../src/hilosViewLayer.js'
import { HilosView } from '../src/HilosView.js'

const PROVIDER = 'oauth:github'
const CODE = 'provider-code'
const STATE = 'issued-attempt.signature'
const COMPLETE_QUERY = `code=${CODE}&state=${STATE}`
const PROFILE_PATH = HILOS_PAGE_ROUTES[HilosPages.PROFILE]
const CUSTOM_CALLBACK_PATH = '/sign-in/return'
const OPENER_ORIGIN = 'https://origin.test'
const RETURN_TARGET = {
  mode: 'login',
  provider: PROVIDER,
  openerOrigin: window.location.origin,
  sameSession: true,
  validForMs: 10_000,
}

/** What the mounted application reads from the case that opened it. */
interface ReturnApp {
  readonly connection: HilosConnection
  readonly context: HilosAuthContext
  readonly callbackPath: string
  /** Called for every routed outlet the application creates. */
  readonly outletCreated: () => void
}

const RETURN_APP = new InjectionToken<ReturnApp>('RETURN_APP')

/** The sign-in form a project closes over its own auth context. */
@Component({
  selector: 'test-return-auth-surface',
  imports: [HilosAuthSurface],
  template: `<hilos-auth-surface [context]="app.context" />`,
})
class ReturnAuthSurface {
  protected readonly app = inject(RETURN_APP)
}

/** The project's routed outlet, reporting its own creation. */
@Component({
  selector: 'test-return-outlet',
  imports: [HilosView],
  template: `<hilos-view [pages]="{}" [authSurface]="authSurface" />`,
})
class ReturnOutlet {
  protected readonly authSurface: Type<unknown> = ReturnAuthSurface

  constructor() {
    inject(RETURN_APP).outletCreated()
  }
}

/** The application root, shaped like a demo's. */
@Component({
  imports: [
    HilosLayout,
    HilosOAuthCallbackPage,
    HilosPageTemplate,
    ReturnOutlet,
  ],
  template: `<hilos-layout [connection]="app.connection">
    <ng-template hilosPage>
      @if (onCallbackPath()) {
        <hilos-oauth-callback-page [context]="app.context" />
      } @else {
        <test-return-outlet />
      }
      @if (sibling()) {
        <p>Project page content</p>
      }
    </ng-template>
  </hilos-layout>`,
})
class ReturnRoot {
  readonly sibling = signal(false)
  protected readonly app = inject(RETURN_APP)
  private readonly currentPath = hilosSignal(inject(HILOS_ROUTER).currentPath)
  protected readonly onCallbackPath = computed(
    () => this.currentPath() === this.app.callbackPath,
  )
}

let release: (() => void) | undefined

/**
 * Find a rendered element by its `data-id`.
 *
 * @param id The `data-id` to look for.
 * @returns The element, or null when it is not on screen.
 */
function byId(id: string): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[data-id="${id}"]`)
}

/**
 * Open the return window: the application over one connection and auth context.
 *
 * @param query The return's query string.
 * @param options Content beside the page, and the path the provider returns to.
 * @returns The world a case drives.
 */
async function mountReturn(
  query = COMPLETE_QUERY,
  { sibling = false, callbackPath = AUTH_OAUTH_CALLBACK_PATH } = {},
) {
  window.history.replaceState({}, '', `${callbackPath}?${query}`)
  const socket = new Socket()
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const dispatch = vi.spyOn(actions, 'dispatch')
  const scopes = new ScopeManager()
  const router = bootHilos({
    connection,
    actions,
    scopes,
    router: createAppPageRouter({ main: { path: '/', admin: false } }),
    viewLayer: HILOS_VIEW_LAYER,
  })
  const outletCreated = vi.fn()
  const app: ReturnApp = {
    connection,
    context: createHilosAuthContext({
      connection,
      actions,
      scopes,
      channels: [],
    }),
    callbackPath,
    outletCreated,
  }
  TestBed.configureTestingModule({
    providers: [
      { provide: HILOS_ROUTER, useValue: router },
      { provide: RETURN_APP, useValue: app },
    ],
  })
  const fixture = TestBed.createComponent(ReturnRoot)
  fixture.componentInstance.sibling.set(sibling)
  release = () => {
    fixture.destroy()
    router.stop()
    connection.close()
  }

  /** Let the pending promises and the renders that follow them settle. */
  async function flush(): Promise<void> {
    fixture.detectChanges()
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
  }
  await flush()

  /** The request id of the latest dispatch of an action that reached the wire. */
  function requestOf(action: string): string {
    const index = dispatch.mock.calls.map(([name]) => name).lastIndexOf(action)
    const handle = dispatch.mock.results[index]?.value
    expect(handle?.sent).toBe(true)

    return handle!.requestId
  }

  return {
    dispatch,
    outletCreated,
    async answer(action: string, reply?: unknown): Promise<void> {
      const requestId = requestOf(action)
      socket.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_SUCCESS,
          outcome: 'success',
          requestId,
          data: { action, requestId, reply },
        }),
      })
      await flush()
    },
    async refuse(
      action: string,
      reason: string,
      errorCode?: string,
    ): Promise<void> {
      const requestId = requestOf(action)
      socket.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_ERROR,
          outcome: 'fail',
          requestId,
          data: { action, requestId, reason, errorCode },
        }),
      })
      await flush()
    },
    async push(type: string, data: Record<string, unknown>): Promise<void> {
      socket.push(type, data)
      await flush()
    },
    async welcome(): Promise<void> {
      socket.emit('open')
      socket.push(SIGNAL_TYPE_HANDSHAKE, { build: 'test-build' })
      await flush()
    },
    async session(
      data: Record<string, unknown> = {},
      userId?: number,
    ): Promise<void> {
      socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
        entities: {
          currentUser: userId === undefined ? null : { id: userId },
        },
        data: {
          accessLossReason: null,
          authMethods: [{ key: PROVIDER, name: 'GitHub' }],
          ...data,
        },
      })
      await flush()
    },
    async navigate(path: string): Promise<void> {
      router.navigate(path)
      await flush()
    },
    async click(id: string): Promise<void> {
      byId(id)!.click()
      await flush()
    },
    /** Draw other project content beside whatever the page template shows. */
    async showSibling(): Promise<void> {
      fixture.componentInstance.sibling.set(true)
      await flush()
    },
    /** Refuse the profile to a guest, which opens the sign-in form in its place. */
    async openProfileForm(): Promise<void> {
      expect(window.location.pathname).toBe(PROFILE_PATH)
      expect(socket.send).toHaveBeenCalledWith(
        JSON.stringify({
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.PROFILE,
          params: {},
        }),
      )
      socket.push(SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR, {
        page: HilosPages.PROFILE,
        httpCode: 401,
        errorCode: 'unauthenticated',
        title: 'Unauthorized',
        message: 'Authentication is required.',
      })
      await flush()
      expect(byId('auth-surface')).not.toBeNull()
    },
    actionsSent: () => dispatch.mock.calls.map(([action]) => action),
  }
}

type ReturnWorld = Awaited<ReturnType<typeof mountReturn>>

/**
 * Open a return on a session that is already prepared.
 *
 * @param query The return's query string.
 * @param userId The person signed in here, or none for a guest.
 * @returns The world a case drives.
 */
async function openReturn(
  query?: string,
  userId?: number,
): Promise<ReturnWorld> {
  const world = await mountReturn(query)
  await world.welcome()
  await world.session({}, userId)

  return world
}

/**
 * Give the return window an opener, live or already closed.
 *
 * @param closed Whether the starting tab is gone.
 * @returns The opener's `postMessage`.
 */
function setOpener(closed: boolean) {
  const postMessage = vi.fn()
  Object.defineProperty(window, 'opener', {
    configurable: true,
    value: { closed, postMessage },
  })

  return postMessage
}

/** Accept the return the way the starting tab does, over a port of its own. */
function acceptReturn() {
  const port = { postMessage: vi.fn(), close: vi.fn() }
  const acceptance = new MessageEvent('message', {
    origin: OPENER_ORIGIN,
    data: { type: 'hilos.oauth.accept', state: STATE },
  })
  Object.defineProperties(acceptance, {
    source: { value: window.opener },
    ports: { value: [port] },
  })
  window.dispatchEvent(acceptance)

  return port
}

/**
 * Prepare a session whose person has not accepted the lapsed terms.
 *
 * @param world The return window's world.
 */
async function frozenSession(world: ReturnWorld): Promise<void> {
  const { data, entities } = layoutReconsentHandshake({
    frozen: true,
    lapsed: [{ document: 'terms', deadline: '2026-09-01' }],
  })
  await world.session(data, entities.currentUser!.id)
}

beforeEach(() => {
  // A real close would take the test document down with it.
  vi.spyOn(window, 'close').mockImplementation(() => {})
})

afterEach(() => {
  release?.()
  release = undefined
  dropOAuthAccount()
  vi.restoreAllMocks()
  Reflect.deleteProperty(window, 'opener')
  sessionStorage.clear()
  window.history.replaceState({}, '', '/')
})

describe('HilosOAuthCallbackPage', () => {
  it.each([
    ['a sign-in', 'login', undefined],
    ['a link', 'link', 8],
  ])(
    'hands %s once to its live tab on another origin and stays open',
    async (_kind, mode, userId) => {
      const postMessage = setOpener(false)
      const world = await mountReturn()
      await world.welcome()
      expect(byId('auth-oauth-verifying')?.textContent?.trim()).toBe(
        'Signing you in…',
      )
      expect(world.actionsSent()).toEqual([])
      expect(postMessage).not.toHaveBeenCalled()

      await world.session({}, userId)
      expect(world.dispatch).toHaveBeenCalledExactlyOnceWith(
        AUTH_ACTION_OAUTH_RETURN_TARGET,
        { state: STATE, callbackOrigin: window.location.origin },
        expect.objectContaining({ replySchema: expect.anything() }),
      )
      expect(postMessage).not.toHaveBeenCalled()

      await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
        ...RETURN_TARGET,
        mode,
        openerOrigin: OPENER_ORIGIN,
        sameSession: false,
      })
      expect(postMessage).toHaveBeenCalledExactlyOnceWith(
        { type: 'hilos.oauth.ready' },
        OPENER_ORIGIN,
      )

      const port = acceptReturn()
      expect(port.postMessage).toHaveBeenCalledExactlyOnceWith({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: CODE,
        state: STATE,
        error: '',
      })
      expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
      expect(window.close).not.toHaveBeenCalled()
      expect(byId('auth-oauth-verifying')).not.toBeNull()
    },
  )

  it('continues a first sign-in on the profile form when the starting tab is closed', async () => {
    const postMessage = setOpener(true)
    const world = await openReturn()
    await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
    expect(world.actionsSent()).toEqual([
      AUTH_ACTION_OAUTH_RETURN_TARGET,
      AUTH_ACTION_OAUTH_CALLBACK,
    ])
    expect(world.dispatch.mock.calls[1]?.[1]).toMatchObject({
      provider: PROVIDER,
      code: CODE,
      state: STATE,
    })
    await world.answer(AUTH_ACTION_OAUTH_CALLBACK)

    const email = 'new@example.test'
    await world.push(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'return-window',
      provider: PROVIDER,
      reason: OAUTH_REASON_CONSENT_REQUIRED,
      message: null,
      email,
      accountToken: 'account-proof',
    })
    await world.openProfileForm()
    await world.answer(AUTH_ACTION_LEGAL_CONSENT, consentTerms())

    expect(byId('auth-consent-provider')?.textContent?.trim()).toBe(email)
    expect(byId('auth-consent-accept')).not.toBeNull()
    expect(byId('auth-oauth-callback')).toBeNull()
    expect(postMessage).not.toHaveBeenCalled()
  })

  it.each(['signed in', 'blocked'])(
    'goes home when the sign-in continued here ends %s',
    async (outcome) => {
      setOpener(true)
      const world = await openReturn()
      await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
      await world.answer(AUTH_ACTION_OAUTH_CALLBACK)
      expect(window.location.pathname).toBe(AUTH_OAUTH_CALLBACK_PATH)

      if (outcome === 'signed in') {
        await world.session({}, 7)
      } else {
        await world.push(OAUTH_RESULT_SIGNAL, {
          acceptKey: 'return-window',
          provider: PROVIDER,
          reason: OAUTH_REASON_ACCOUNT_BLOCKED,
          message: null,
        })
      }

      expect(window.location.pathname).toBe('/')
      expect(byId('auth-oauth-callback')).toBeNull()
    },
  )

  it('refuses a return in another session and opens the form from Back to sign in', async () => {
    setOpener(true)
    const world = await openReturn()
    await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      sameSession: false,
    })

    const refusal = byId('auth-oauth-callback-error')
    expect(refusal?.getAttribute('role')).toBe('alert')
    expect(refusal?.textContent?.trim()).toBe(
      'Sign-in was not completed. Return to the site where you started and try again.',
    )
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])

    expect(byId('auth-oauth-to-login')?.textContent?.trim()).toBe(
      'Back to sign in',
    )
    await world.click('auth-oauth-to-login')
    await world.openProfileForm()
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('leaves a link incomplete in its own session when the starting tab is closed', async () => {
    setOpener(true)
    const world = await openReturn(undefined, 7)
    await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      mode: 'link',
    })

    expect(byId('auth-oauth-callback-error')?.textContent?.trim()).toBe(
      'Linking was not completed. Return to your original profile and try again.',
    )
    expect(byId('auth-oauth-to-login')).toBeNull()
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    expect(window.location.pathname).toBe(AUTH_OAUTH_CALLBACK_PATH)
  })

  it.each([
    ['oauth_link_expired', false],
    [undefined, true],
  ])(
    'shows the server refusal verbatim, and with code %s offers sign-in: %s',
    async (errorCode, offersSignIn) => {
      setOpener(false)
      const world = await openReturn(undefined, 8)
      const reason = 'This attempt has expired. Start again from your profile.'
      await world.refuse(AUTH_ACTION_OAUTH_RETURN_TARGET, reason, errorCode)

      expect(byId('auth-oauth-callback-error')?.textContent?.trim()).toBe(
        reason,
      )
      expect(byId('auth-oauth-to-login') !== null).toBe(offersSignIn)
      expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    },
  )

  it.each([
    ['a repeated state', `${COMPLETE_QUERY}&state=${STATE}`],
    ['an error beside the code', `${COMPLETE_QUERY}&error=`],
  ])('refuses a return with %s before any request', async (_label, query) => {
    const world = await openReturn(query)

    expect(byId('auth-oauth-callback-error')?.textContent?.trim()).toBe(
      'This sign-in link is invalid or incomplete.',
    )
    expect(world.actionsSent()).toEqual([])
  })

  it('relays the return of a session with unaccepted terms, then shows the terms screen on the profile', async () => {
    const postMessage = setOpener(false)
    const world = await mountReturn(COMPLETE_QUERY, {
      callbackPath: CUSTOM_CALLBACK_PATH,
    })
    await world.welcome()
    const page = byId('auth-oauth-callback')
    expect(page).not.toBeNull()

    await frozenSession(world)
    expect(byId('auth-oauth-callback')).toBe(page)
    expect(byId('legal-frozen-screen')).toBeNull()

    await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      openerOrigin: OPENER_ORIGIN,
      sameSession: false,
    })
    expect(postMessage).toHaveBeenCalledExactlyOnceWith(
      { type: 'hilos.oauth.ready' },
      OPENER_ORIGIN,
    )
    const port = acceptReturn()
    expect(port.postMessage).toHaveBeenCalledExactlyOnceWith({
      type: OAUTH_RETURN_MESSAGE_TYPE,
      code: CODE,
      state: STATE,
      error: '',
    })

    await world.navigate(PROFILE_PATH)
    expect(byId('legal-frozen-screen')).not.toBeNull()
    expect(byId('auth-oauth-callback')).toBeNull()
    expect(world.outletCreated).not.toHaveBeenCalled()
  })

  it.each(['before', 'after'])(
    'keeps a return page behind the terms screen when other content joins it %s the freeze',
    async (moment) => {
      const world = await mountReturn(COMPLETE_QUERY, {
        sibling: moment === 'before',
      })
      await world.welcome()
      expect(byId('auth-oauth-callback')).not.toBeNull()

      await frozenSession(world)
      if (moment === 'after') {
        expect(byId('legal-frozen-screen')).toBeNull()
        await world.showSibling()
      }

      expect(byId('legal-frozen-screen')).not.toBeNull()
      expect(byId('auth-oauth-callback')).toBeNull()
      expect(document.body.textContent).not.toContain('Project page content')
    },
  )

  it('takes a late target reply nowhere after the person has left', async () => {
    const postMessage = setOpener(false)
    const world = await openReturn()
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])

    await world.navigate('/')
    expect(byId('auth-oauth-callback')).toBeNull()
    await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)

    expect(postMessage).not.toHaveBeenCalled()
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    expect(window.location.pathname).toBe('/')
  })
})
