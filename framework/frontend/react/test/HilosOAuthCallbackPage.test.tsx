// What the React return page and its shell decide on a provider return; the relay
// protocol itself is proved in core/test/auth/oauthTrip.test.ts. Everything mounts
// in StrictMode, whose second mount must neither lose nor repeat the hand-over.
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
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
} from '@hilos/core/base'

import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../core/src/protocol/constants.js'
import { consentTerms } from '../../core/test/legal/consentFixture.js'
import { Socket } from '../../core/test/status/fixtures.js'
import { layoutReconsentHandshake } from '../../test-support/layoutReconsentFixtures.js'
import { HilosAuthSurface } from '../src/auth/HilosAuthSurface.js'
import { HilosOAuthCallbackPage } from '../src/auth/HilosOAuthCallbackPage.js'
import { HilosLayout } from '../src/HilosLayout.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'
import { HilosView } from '../src/HilosView.js'
import { HILOS_VIEW_LAYER } from '../src/hilosViewLayer.js'
import { useSignal } from '../src/useSignal.js'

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

/** Let the pending promises and the renders that follow them settle. */
async function flush(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0))
  })
}

/**
 * Mount the return and the routed outlet over one connection and auth context.
 *
 * @param query The return's query string.
 * @param layout Whether the page stands alone, in the shell, or beside other content.
 * @param callbackPath The path the provider brings the window back to.
 * @returns The world a case drives.
 */
function mountReturn(
  query = COMPLETE_QUERY,
  layout: 'bare' | 'shell' | 'shell-with-sibling' = 'bare',
  callbackPath = AUTH_OAUTH_CALLBACK_PATH,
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
  const context = createHilosAuthContext({
    connection,
    actions,
    scopes,
    channels: [],
  })

  function AuthSurface() {
    return <HilosAuthSurface context={context} />
  }

  function App() {
    const path = useSignal(router.currentPath)
    const page =
      path === callbackPath ? (
        <HilosOAuthCallbackPage context={context} />
      ) : (
        <HilosView pages={{}} authSurface={AuthSurface} />
      )
    if (layout === 'bare') {
      return page
    }

    return layout === 'shell' ? (
      <HilosLayout connection={connection}>{page}</HilosLayout>
    ) : (
      <HilosLayout connection={connection}>
        {page}
        <p>Project page content</p>
      </HilosLayout>
    )
  }

  render(
    <StrictMode>
      <HilosRouterContext.Provider value={router}>
        <App />
      </HilosRouterContext.Provider>
    </StrictMode>,
  )
  release = () => {
    cleanup()
    router.stop()
    connection.close()
  }

  /** The request id of the latest dispatch of an action that reached the wire. */
  function requestOf(action: string): string {
    const index = dispatch.mock.calls.map(([name]) => name).lastIndexOf(action)
    const handle = dispatch.mock.results[index]?.value
    expect(handle?.sent).toBe(true)

    return handle!.requestId
  }

  return {
    router,
    dispatch,
    socket,
    async answer(action: string, reply?: unknown): Promise<void> {
      const requestId = requestOf(action)
      act(() => {
        socket.emit('message', {
          data: JSON.stringify({
            type: SIGNAL_TYPE_ACTION_SUCCESS,
            outcome: 'success',
            requestId,
            data: { action, requestId, reply },
          }),
        })
      })
      await flush()
    },
    async refuse(
      action: string,
      reason: string,
      errorCode?: string,
    ): Promise<void> {
      const requestId = requestOf(action)
      act(() => {
        socket.emit('message', {
          data: JSON.stringify({
            type: SIGNAL_TYPE_ACTION_ERROR,
            outcome: 'fail',
            requestId,
            data: { action, requestId, reason, errorCode },
          }),
        })
      })
      await flush()
    },
    async push(type: string, data: Record<string, unknown>): Promise<void> {
      act(() => socket.push(type, data))
      await flush()
    },
    async welcome(): Promise<void> {
      act(() => {
        socket.emit('open')
        socket.push(SIGNAL_TYPE_HANDSHAKE, { build: 'test-build' })
      })
      await flush()
    },
    async session(
      data: Record<string, unknown> = {},
      userId?: number,
    ): Promise<void> {
      act(() =>
        socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
          entities: {
            currentUser: userId === undefined ? null : { id: userId },
          },
          data: {
            accessLossReason: null,
            authMethods: [{ key: PROVIDER, name: 'GitHub' }],
            ...data,
          },
        }),
      )
      await flush()
    },
    async navigate(path: string): Promise<void> {
      act(() => router.navigate(path))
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
      act(() =>
        socket.push(SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR, {
          page: HilosPages.PROFILE,
          httpCode: 401,
          errorCode: 'unauthenticated',
          title: 'Unauthorized',
          message: 'Authentication is required.',
        }),
      )
      await flush()
      expect(byId('auth-surface')).not.toBeNull()
    },
    actionsSent: () => dispatch.mock.calls.map(([action]) => action),
  }
}

type ReturnWorld = ReturnType<typeof mountReturn>

/** Mount a return on a session that is already prepared. */
async function openReturn(
  query?: string,
  userId?: number,
): Promise<ReturnWorld> {
  const world = mountReturn(query)
  await world.welcome()
  await world.session({}, userId)

  return world
}

/** Give the return window an opener, live or already closed. */
function setOpener(closed: boolean) {
  const postMessage = vi.fn()
  Object.defineProperty(window, 'opener', {
    configurable: true,
    value: { closed, postMessage },
  })

  return postMessage
}

/** Accept the return the way the originating tab does, over a port of its own. */
function acceptReturn(openerOrigin: string) {
  const port = { postMessage: vi.fn(), close: vi.fn() }
  const acceptance = new MessageEvent('message', {
    origin: openerOrigin,
    data: { type: 'hilos.oauth.accept', state: STATE },
  })
  Object.defineProperties(acceptance, {
    source: { value: window.opener },
    ports: { value: [port] },
  })
  act(() => {
    window.dispatchEvent(acceptance)
  })

  return port
}

/** Prepare a session whose person has not accepted the lapsed terms. */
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
  it('hands the return once to a live tab on another origin and stays open', async () => {
    const postMessage = setOpener(false)
    const world = mountReturn()
    await world.welcome()
    expect(byId('auth-oauth-verifying')?.textContent).toBe('Signing you in…')
    expect(world.actionsSent()).toEqual([])
    expect(postMessage).not.toHaveBeenCalled()

    await world.session()
    expect(world.dispatch).toHaveBeenCalledExactlyOnceWith(
      AUTH_ACTION_OAUTH_RETURN_TARGET,
      { state: STATE, callbackOrigin: window.location.origin },
      expect.objectContaining({ replySchema: expect.anything() }),
    )
    expect(postMessage).not.toHaveBeenCalled()

    await world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      openerOrigin: OPENER_ORIGIN,
      sameSession: false,
    })
    expect(postMessage).toHaveBeenCalledExactlyOnceWith(
      { type: 'hilos.oauth.ready' },
      OPENER_ORIGIN,
    )

    const port = acceptReturn(OPENER_ORIGIN)
    await flush()
    expect(port.postMessage).toHaveBeenCalledExactlyOnceWith({
      type: OAUTH_RETURN_MESSAGE_TYPE,
      code: CODE,
      state: STATE,
      error: '',
    })
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    expect(window.close).not.toHaveBeenCalled()
    expect(byId('auth-oauth-verifying')).not.toBeNull()
  })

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

    expect(byId('auth-consent-provider')?.textContent).toBe(email)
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
        await world.session({
          accountBlocked: { identifier: 'blocked@example.test' },
        })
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
    expect(refusal?.textContent).toBe(
      'Sign-in was not completed. Return to the site where you started and try again.',
    )
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])

    const back = byId('auth-oauth-to-login')
    expect(back?.textContent).toBe('Back to sign in')
    fireEvent.click(back!)
    await flush()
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

    expect(byId('auth-oauth-callback-error')?.textContent).toBe(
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

      expect(byId('auth-oauth-callback-error')?.textContent).toBe(reason)
      expect(byId('auth-oauth-to-login') !== null).toBe(offersSignIn)
      expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    },
  )

  it.each([
    ['a repeated state', `${COMPLETE_QUERY}&state=${STATE}`],
    ['an error beside the code', `${COMPLETE_QUERY}&error=`],
  ])('refuses a return with %s before any request', async (_label, query) => {
    const world = await openReturn(query)

    expect(byId('auth-oauth-callback-error')?.textContent).toBe(
      'This sign-in link is invalid or incomplete.',
    )
    expect(world.actionsSent()).toEqual([])
  })

  it('relays the return of a session with unaccepted terms, then shows the terms screen on the profile', async () => {
    const postMessage = setOpener(false)
    const world = mountReturn(COMPLETE_QUERY, 'shell', CUSTOM_CALLBACK_PATH)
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
    const port = acceptReturn(OPENER_ORIGIN)
    expect(port.postMessage).toHaveBeenCalledExactlyOnceWith({
      type: OAUTH_RETURN_MESSAGE_TYPE,
      code: CODE,
      state: STATE,
      error: '',
    })

    await world.navigate(PROFILE_PATH)
    expect(byId('legal-frozen-screen')).not.toBeNull()
    expect(byId('auth-oauth-callback')).toBeNull()
    expect(byId('hilos-page-slot')).toBeNull()
  })

  it('keeps a return page beside other content behind the terms screen', async () => {
    const world = mountReturn(COMPLETE_QUERY, 'shell-with-sibling')
    await world.welcome()
    expect(byId('auth-oauth-callback')).not.toBeNull()
    expect(document.body.textContent).toContain('Project page content')

    await frozenSession(world)
    expect(byId('legal-frozen-screen')).not.toBeNull()
    expect(byId('auth-oauth-callback')).toBeNull()
    expect(document.body.textContent).not.toContain('Project page content')
    expect(world.actionsSent()).not.toContain(AUTH_ACTION_OAUTH_RETURN_TARGET)
  })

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
