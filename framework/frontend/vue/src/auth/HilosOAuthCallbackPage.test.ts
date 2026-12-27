import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, markRaw } from 'vue'
import {
  AUTH_ACTION_LEGAL_CONSENT,
  AUTH_ACTION_OAUTH_CALLBACK,
  AUTH_ACTION_OAUTH_RETURN_TARGET,
  AUTH_OAUTH_CALLBACK_PATH,
  bootHilos,
  createAppPageRouter,
  createHilosAuthContext,
  createHilosConnection,
  createOAuthLogin,
  dropOAuthAccount,
  HILOS_PAGE_ROUTES,
  HilosPages,
  OAUTH_REASON_ACCOUNT_BLOCKED,
  OAUTH_REASON_CONSENT_REQUIRED,
  OAUTH_REASON_REAUTH_REQUIRED,
  OAUTH_REASON_SECOND_FACTOR,
  OAUTH_RESULT_SIGNAL,
  OAUTH_RETURN_MESSAGE_TYPE,
  relayOAuthReturn,
  ScopeManager,
  sessionUserId,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '@hilos/core/base'
import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../../core/src/protocol/constants.js'
import { consentTerms } from '../../../core/test/legal/consentFixture.js'
import { Socket } from '../../../core/test/status/fixtures.js'
import { layoutReconsentHandshake } from '../../../test-support/layoutReconsentFixtures.js'
import HilosLayout from '../HilosLayout.vue'
import HilosView from '../HilosView.vue'
import { hilosRouterKey } from '../hilosRouterKey.js'
import { HILOS_VIEW_LAYER } from '../hilosViewLayer.js'
import { useSignal } from '../useSignal.js'
import HilosAuthSurface from './HilosAuthSurface.vue'
import HilosOAuthCallbackPage from './HilosOAuthCallbackPage.vue'

const PROVIDER = 'oauth:github'
const CODE = 'provider-code'
const STATE = 'issued-attempt.signature'
const COMPLETE_QUERY = `code=${CODE}&state=${STATE}`
const PROFILE_PATH = HILOS_PAGE_ROUTES[HilosPages.PROFILE]
const CUSTOM_CALLBACK_PATH = '/sign-in/return'
const RETURN_TARGET = {
  mode: 'login',
  provider: PROVIDER,
  openerOrigin: window.location.origin,
  sameSession: true,
  validForMs: 10_000,
}

let cleanup: (() => void) | undefined

/** Mount the return and the routed outlet over the same document, connection, and auth context. */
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
  const context = markRaw(
    createHilosAuthContext({ connection, actions, scopes, channels: [] }),
  )
  const AuthSurface = markRaw(
    defineComponent(() => () => h(HilosAuthSurface, { context })),
  )
  const App = defineComponent(() => {
    const renderPath = useSignal(router.currentPath)

    const renderPage = () =>
      renderPath.value === callbackPath
        ? h(HilosOAuthCallbackPage, { context })
        : h(HilosView, { pages: {}, authSurface: AuthSurface })

    return () =>
      layout === 'bare'
        ? renderPage()
        : h(HilosLayout, { connection }, () =>
            layout === 'shell'
              ? renderPage()
              : [renderPage(), h('p', 'Project page content')],
          )
  })
  const wrapper = mount(App, {
    global: { provide: { [hilosRouterKey as symbol]: router } },
  })
  cleanup = () => {
    wrapper.unmount()
    router.stop()
    connection.close()
  }

  function answer(action: string, reply?: unknown): void {
    const index = dispatch.mock.calls.map(([name]) => name).lastIndexOf(action)
    const handle = dispatch.mock.results[index]?.value
    expect(handle?.sent).toBe(true)
    const requestId = handle!.requestId
    socket.emit('message', {
      data: JSON.stringify({
        type: SIGNAL_TYPE_ACTION_SUCCESS,
        outcome: 'success',
        requestId,
        data: { action, requestId, reply },
      }),
    })
  }

  return {
    wrapper,
    context,
    router,
    dispatch,
    socket,
    answer,
    welcome() {
      socket.emit('open')
      socket.push(SIGNAL_TYPE_HANDSHAKE, { build: 'test-build' })
    },
    session(data: Record<string, unknown> = {}, userId?: number) {
      socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
        entities: { currentUser: userId === undefined ? null : { id: userId } },
        data: {
          accessLossReason: null,
          authMethods: [{ key: PROVIDER, name: 'GitHub' }],
          ...data,
        },
      })
    },
    async openProfileForm() {
      await flushPromises()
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
      await flushPromises()
      expect(wrapper.findComponent(HilosAuthSurface).exists()).toBe(true)
    },
    actionsSent: () => dispatch.mock.calls.map(([action]) => action),
  }
}

async function openReturn(query?: string, userId?: number) {
  const world = mountReturn(query)
  world.welcome()
  world.session({}, userId)
  await flushPromises()

  return world
}

function setOpener(closed: boolean) {
  const postMessage = vi.fn()
  Object.defineProperty(window, 'opener', {
    configurable: true,
    value: { closed, postMessage },
  })

  return postMessage
}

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
  window.dispatchEvent(acceptance)

  return port
}

function frozenSession(world: ReturnType<typeof mountReturn>): void {
  const { data, entities } = layoutReconsentHandshake({
    frozen: true,
    lapsed: [{ document: 'terms', deadline: '2026-09-01' }],
  })
  world.session(data, entities.currentUser!.id)
}

afterEach(() => {
  vi.unstubAllGlobals()
  cleanup?.()
  cleanup = undefined
  dropOAuthAccount()
  vi.restoreAllMocks()
  Reflect.deleteProperty(window, 'opener')
  sessionStorage.clear()
  window.history.replaceState({}, '', '/')
})

describe('HilosOAuthCallbackPage', () => {
  it('waits for the session, then reads the target before contacting a live opener', async () => {
    const postMessage = setOpener(false)
    const close = vi.spyOn(window, 'close').mockImplementation(() => {})
    const world = mountReturn()
    world.welcome()
    await flushPromises()
    expect(world.wrapper.get('[role="status"]').text()).toBe('Signing you in…')
    expect(world.actionsSent()).toEqual([])
    expect(postMessage).not.toHaveBeenCalled()

    world.session()
    await flushPromises()
    expect(world.dispatch).toHaveBeenCalledExactlyOnceWith(
      AUTH_ACTION_OAUTH_RETURN_TARGET,
      { state: STATE, callbackOrigin: window.location.origin },
      expect.objectContaining({ replySchema: expect.anything() }),
    )
    expect(postMessage).not.toHaveBeenCalled()

    const openerOrigin = 'https://origin.test'
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      openerOrigin,
    })
    await flushPromises()

    expect(postMessage).toHaveBeenCalledExactlyOnceWith(
      { type: 'hilos.oauth.ready' },
      openerOrigin,
    )
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    expect(close).not.toHaveBeenCalled()
    expect(world.wrapper.get('[role="status"]').text()).toBe('Signing you in…')
  })

  it.each([AUTH_OAUTH_CALLBACK_PATH, CUSTOM_CALLBACK_PATH])(
    'relays a return at %s through the Vue layout when the ready session is frozen',
    async (callbackPath) => {
      const postMessage = setOpener(false)
      const world = mountReturn(COMPLETE_QUERY, 'shell', callbackPath)
      world.welcome()
      await flushPromises()
      const verifying = world.wrapper.get('[data-id="auth-oauth-verifying"]')
      expect(verifying.text()).toBe('Signing you in…')
      expect(world.actionsSent()).not.toContain(AUTH_ACTION_OAUTH_RETURN_TARGET)

      frozenSession(world)
      await flushPromises()
      expect(world.actionsSent()).toContain(AUTH_ACTION_OAUTH_RETURN_TARGET)
      expect(
        world.wrapper.get('[data-id="auth-oauth-verifying"]').element,
      ).toBe(verifying.element)
      expect(postMessage).not.toHaveBeenCalled()

      const openerOrigin = 'https://origin.test'
      world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
        ...RETURN_TARGET,
        openerOrigin,
        sameSession: false,
      })
      await flushPromises()
      expect(postMessage).toHaveBeenCalledExactlyOnceWith(
        { type: 'hilos.oauth.ready' },
        openerOrigin,
      )

      const port = acceptReturn(openerOrigin)
      expect(port.postMessage).toHaveBeenCalledExactlyOnceWith({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: CODE,
        state: STATE,
        error: '',
      })
      expect(world.actionsSent()).not.toContain(AUTH_ACTION_OAUTH_CALLBACK)

      world.router.navigate(PROFILE_PATH)
      await flushPromises()
      expect(window.location.pathname).toBe(PROFILE_PATH)
      expect(
        world.wrapper.find('[data-id="legal-frozen-screen"]').exists(),
      ).toBe(true)
      expect(world.wrapper.findComponent(HilosView).exists()).toBe(false)
      expect(world.wrapper.findComponent(HilosOAuthCallbackPage).exists()).toBe(
        false,
      )
    },
  )

  it.each([AUTH_OAUTH_CALLBACK_PATH, CUSTOM_CALLBACK_PATH])(
    'keeps a mixed page slot at %s behind the freeze',
    async (callbackPath) => {
      const world = mountReturn(
        COMPLETE_QUERY,
        'shell-with-sibling',
        callbackPath,
      )
      world.welcome()
      await flushPromises()
      expect(world.wrapper.text()).toContain('Project page content')

      frozenSession(world)
      await flushPromises()

      const screen = world.wrapper.get('[data-id="legal-frozen-screen"]')
      expect(screen.isVisible()).toBe(true)
      expect(world.wrapper.text()).not.toContain('Project page content')
      expect(world.actionsSent()).not.toContain(AUTH_ACTION_OAUTH_RETURN_TARGET)
    },
  )

  it('continues a first sign-in on the profile form with a closed opener and empty storage', async () => {
    const postMessage = setOpener(true)
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const world = await openReturn()
    expect(sessionStorage.length).toBe(0)
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
    await flushPromises()
    expect(world.actionsSent()).toEqual([
      AUTH_ACTION_OAUTH_RETURN_TARGET,
      AUTH_ACTION_OAUTH_CALLBACK,
    ])
    expect(world.dispatch.mock.calls[1]?.[1]).toMatchObject({
      provider: PROVIDER,
      code: CODE,
      state: STATE,
    })
    world.answer(AUTH_ACTION_OAUTH_CALLBACK)
    await flushPromises()
    expect(world.wrapper.get('[role="status"]').text()).toBe('Signing you in…')

    const email = 'new@example.test'
    world.socket.push(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'return-window',
      provider: PROVIDER,
      reason: OAUTH_REASON_CONSENT_REQUIRED,
      message: null,
      email,
      accountToken: 'account-proof',
    })
    await world.openProfileForm()
    world.answer(AUTH_ACTION_LEGAL_CONSENT, consentTerms())
    await flushPromises()

    expect(world.wrapper.get('[data-id="auth-consent-provider"]').text()).toBe(
      email,
    )
    expect(
      world.wrapper
        .find('input[type="checkbox"][data-id="auth-consent-accept"]')
        .exists(),
    ).toBe(true)
    expect(world.wrapper.find('[data-id="auth-restart"]').exists()).toBe(true)
    expect(world.wrapper.find('[data-id="auth-oauth-callback"]').exists()).toBe(
      false,
    )
    expect(sessionStorage.length).toBe(0)
    expect(open).not.toHaveBeenCalled()
    expect(postMessage).not.toHaveBeenCalled()
    expect(createOAuthLogin(world.context).peekOAuthAccount()?.email).toBe(
      email,
    )

    world.router.navigate('/')
    await flushPromises()
    expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
  })

  it('opens the sign-in form after a provider refusal on the originating session', async () => {
    setOpener(true)
    const world = await openReturn(`error=access_denied&state=${STATE}`)
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
    await world.openProfileForm()

    expect(
      world.wrapper.get('button[data-id="auth-icon-oauth-github"]').isVisible(),
    ).toBe(true)
    expect(world.wrapper.get('[data-id="auth-live-assertive"]').text()).toBe('')
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
  })

  it('refuses a return in another session and opens the form with Back to sign in', async () => {
    setOpener(true)
    const world = await openReturn()
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      sameSession: false,
    })
    await flushPromises()

    expect(world.wrapper.get('[role="alert"]').text()).toBe(
      'Sign-in was not completed. Return to the site where you started and try again.',
    )
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    const back = world.wrapper.get('button[data-id="auth-oauth-to-login"]')
    expect(back.text()).toBe('Back to sign in')
    await back.trigger('click')
    await world.openProfileForm()
    expect(world.wrapper.find('[data-id="auth-identifier"]').exists()).toBe(
      true,
    )
  })

  it('returns to the protected profile from a refused callback in a frozen session', async () => {
    const postMessage = setOpener(true)
    const world = mountReturn(COMPLETE_QUERY, 'shell', CUSTOM_CALLBACK_PATH)
    world.welcome()
    frozenSession(world)
    await flushPromises()
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      sameSession: false,
    })
    await flushPromises()

    const back = world.wrapper.get('button[data-id="auth-oauth-to-login"]')
    expect(back.text()).toBe('Back to sign in')
    await back.trigger('click')
    await flushPromises()

    expect(window.location.pathname).toBe(PROFILE_PATH)
    expect(
      world.wrapper.get('[data-id="legal-frozen-screen"]').isVisible(),
    ).toBe(true)
    expect(world.wrapper.findComponent(HilosAuthSurface).exists()).toBe(false)
    expect(world.actionsSent()).not.toContain(AUTH_ACTION_OAUTH_CALLBACK)
    expect(postMessage).not.toHaveBeenCalled()
  })

  it.each([
    ['missing state', `code=${CODE}`],
    ['missing result', `state=${STATE}`],
    ['repeated state', `${COMPLETE_QUERY}&state=${STATE}`],
    ['repeated code', `${COMPLETE_QUERY}&code=${CODE}`],
    [
      'repeated error',
      `state=${STATE}&error=access_denied&error=access_denied`,
    ],
    ['both results', `${COMPLETE_QUERY}&error=`],
  ])(
    'refuses an incomplete return with %s before reading the target',
    async (_label, query) => {
      const world = await openReturn(query)

      expect(world.wrapper.get('[role="alert"]').text()).toBe(
        'This sign-in link is invalid or incomplete.',
      )
      expect(
        world.wrapper.get('button[data-id="auth-oauth-to-login"]').text(),
      ).toBe('Back to sign in')
      expect(world.actionsSent()).toEqual([])
    },
  )

  it('displays the exact server refusal of a complete return', async () => {
    const world = await openReturn()
    const requestId = world.dispatch.mock.results[0].value!.requestId
    const reason = 'This sign-in attempt has expired. Start a new sign-in.'
    world.socket.emit('message', {
      data: JSON.stringify({
        type: SIGNAL_TYPE_ACTION_ERROR,
        outcome: 'fail',
        requestId,
        data: { action: AUTH_ACTION_OAUTH_RETURN_TARGET, requestId, reason },
      }),
    })
    await flushPromises()

    expect(world.wrapper.get('[role="alert"]').text()).toBe(reason)
    expect(
      world.wrapper.find('[data-id="auth-oauth-verifying"]').exists(),
    ).toBe(false)
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
  })

  it.each(['oauth_link_expired', undefined])(
    'uses the target refusal code %s to decide whether to offer sign-in',
    async (errorCode) => {
      const postMessage = setOpener(false)
      const world = await openReturn(undefined, 8)
      const requestId = world.dispatch.mock.results[0].value!.requestId
      const reason =
        'Linking was not completed. Return to your original profile and try again.'
      world.socket.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_ERROR,
          outcome: 'fail',
          requestId,
          data: {
            action: AUTH_ACTION_OAUTH_RETURN_TARGET,
            requestId,
            reason,
            errorCode,
          },
        }),
      })
      await flushPromises()

      expect(world.wrapper.get('[role="alert"]').text()).toBe(reason)
      expect(
        world.wrapper.find('[data-id="auth-oauth-to-login"]').exists(),
      ).toBe(errorCode === undefined)
      expect(postMessage).not.toHaveBeenCalled()
      expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
      expect(window.location.pathname).toBe(AUTH_OAUTH_CALLBACK_PATH)
    },
  )

  it('ignores a target reply after the callback page leaves', async () => {
    const postMessage = setOpener(false)
    const world = await openReturn()
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])

    world.router.navigate('/')
    await flushPromises()
    expect(world.wrapper.findComponent(HilosOAuthCallbackPage).exists()).toBe(
      false,
    )
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
    await flushPromises()

    expect(postMessage).not.toHaveBeenCalled()
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    expect(window.location.pathname).toBe('/')
  })

  it('returns a profile link through the assigned port while another person owns the callback session', async () => {
    const postMessage = setOpener(false)
    const world = await openReturn(undefined, 8)
    const openerOrigin = 'https://profile.test'
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      mode: 'link',
      openerOrigin,
      sameSession: false,
    })
    await flushPromises()
    expect(postMessage).toHaveBeenCalledExactlyOnceWith(
      { type: 'hilos.oauth.ready' },
      openerOrigin,
    )
    const port = acceptReturn(openerOrigin)
    expect(port.postMessage).toHaveBeenCalledExactlyOnceWith({
      type: OAUTH_RETURN_MESSAGE_TYPE,
      code: CODE,
      state: STATE,
      error: '',
    })
    expect(port.close).toHaveBeenCalledOnce()
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
    expect(sessionUserId(world.context.scopes).get()).toBe(8)
    expect(window.location.pathname).toBe(AUTH_OAUTH_CALLBACK_PATH)
    expect(window.location.search).toBe('')
  })

  it.each(['closed opener', 'expired delivery'])(
    'leaves a same-session link incomplete on %s',
    async (ending) => {
      const postMessage = setOpener(ending === 'closed opener')
      const world = await openReturn(undefined, 7)
      const readProvider = vi.fn().mockReturnValueOnce(PROVIDER)
      vi.stubGlobal('sessionStorage', {
        getItem: readProvider,
        removeItem: vi.fn(),
      })
      world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
        ...RETURN_TARGET,
        mode: 'link',
        validForMs: ending === 'closed opener' ? RETURN_TARGET.validForMs : 0,
      })
      await flushPromises()

      expect(world.wrapper.get('[role="alert"]').text()).toBe(
        'Linking was not completed. Return to your original profile and try again.',
      )
      expect(
        world.wrapper.find('[data-id="auth-oauth-to-login"]').exists(),
      ).toBe(false)
      expect(postMessage).not.toHaveBeenCalled()
      expect(readProvider).not.toHaveBeenCalled()
      expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
      expect(window.location.pathname).toBe(AUTH_OAUTH_CALLBACK_PATH)
    },
  )

  it('leaves the link incomplete when the deadline passes after the target reply', async () => {
    const postMessage = setOpener(false)
    const now = vi.spyOn(performance, 'now').mockReturnValue(0)
    const world = await openReturn(undefined, 7)
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, {
      ...RETURN_TARGET,
      mode: 'link',
    })
    await flushPromises()
    expect(postMessage).toHaveBeenCalledExactlyOnceWith(
      { type: 'hilos.oauth.ready' },
      RETURN_TARGET.openerOrigin,
    )

    now.mockReturnValue(RETURN_TARGET.validForMs)
    const port = acceptReturn(RETURN_TARGET.openerOrigin)
    await flushPromises()

    expect(port.postMessage).not.toHaveBeenCalled()
    expect(port.close).toHaveBeenCalledOnce()
    expect(world.wrapper.get('[role="alert"]').text()).toBe(
      'Linking was not completed. Return to your original profile and try again.',
    )
    expect(world.wrapper.find('[data-id="auth-oauth-to-login"]').exists()).toBe(
      false,
    )
    expect(world.actionsSent()).toEqual([AUTH_ACTION_OAUTH_RETURN_TARGET])
  })

  it('restores a held second factor through the profile form', async () => {
    const world = await openReturn()
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
    await flushPromises()
    world.answer(AUTH_ACTION_OAUTH_CALLBACK)
    world.session({
      pendingAuthStep: {
        identifier: null,
        kind: null,
        intent: 'login',
        step: 'second_factor',
        channel: null,
        expiresAt: Date.now() + 60_000,
        code: null,
        message: null,
        secondFactor: { trustDeviceDays: null, resetEffectiveAt: null },
      },
    })
    world.socket.push(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'return-window',
      provider: PROVIDER,
      reason: OAUTH_REASON_SECOND_FACTOR,
      message: null,
    })
    await world.openProfileForm()

    expect(world.wrapper.get('h2[data-id="auth-heading"]').text()).toBe(
      'Two-step verification',
    )
    expect(world.wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
  })

  it('offers repeated sign-in with the existing address through the profile form', async () => {
    const world = await openReturn()
    const email = 'existing@example.test'
    world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
    await flushPromises()
    world.answer(AUTH_ACTION_OAUTH_CALLBACK)
    const oauth = createOAuthLogin(world.context)
    const stopReplay = oauth.bindOAuthLinkReplay(
      sessionUserId(world.context.scopes),
    )
    try {
      world.socket.push(OAUTH_RESULT_SIGNAL, {
        acceptKey: 'return-window',
        provider: PROVIDER,
        reason: OAUTH_REASON_REAUTH_REQUIRED,
        message: null,
        email,
        linkToken: 'link-proof',
      })
      await world.openProfileForm()

      expect(world.wrapper.find('[data-id="auth-link-prompt"]').exists()).toBe(
        true,
      )
      expect(
        world.wrapper.get<HTMLInputElement>('[data-id="auth-identifier"]')
          .element.value,
      ).toBe(email)
    } finally {
      // The session upgrade consumes the pending link.
      world.session({}, 7)
      stopReplay()
    }
  })

  it.each(['signed in', 'blocked'])(
    'continues to the shell when the session is %s',
    async (outcome) => {
      const world = await openReturn()
      world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
      await flushPromises()
      world.answer(AUTH_ACTION_OAUTH_CALLBACK)

      if (outcome === 'signed in') {
        world.session({}, 7)
      } else {
        world.session({
          accountBlocked: { identifier: 'blocked@example.test' },
        })
        world.socket.push(OAUTH_RESULT_SIGNAL, {
          acceptKey: 'return-window',
          provider: PROVIDER,
          reason: OAUTH_REASON_ACCOUNT_BLOCKED,
          message: null,
        })
      }
      await flushPromises()

      expect(window.location.pathname).toBe('/')
      expect(world.wrapper.findComponent(HilosOAuthCallbackPage).exists()).toBe(
        false,
      )
    },
  )

  it('releases the local exchange and ignores other return outcomes after leaving', async () => {
    setOpener(true)
    const world = await openReturn()
    const navigate = vi.spyOn(world.router, 'navigate')
    const outcome = vi.fn()
    const unsubscribe = createOAuthLogin(world.context).subscribeOAuthOutcome(
      outcome,
    )
    try {
      world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
      await flushPromises()
      expect(world.actionsSent()).toEqual([
        AUTH_ACTION_OAUTH_RETURN_TARGET,
        AUTH_ACTION_OAUTH_CALLBACK,
      ])

      world.router.navigate('/')
      await flushPromises()
      world.answer(AUTH_ACTION_OAUTH_CALLBACK)
      world.session({}, 7)
      await flushPromises()
      expect(outcome).not.toHaveBeenCalled()
      expect(navigate).toHaveBeenCalledExactlyOnceWith('/')

      const stop = relayOAuthReturn(world.context, {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: '',
        state: STATE,
        error: 'access_denied',
      })
      try {
        await flushPromises()
        world.answer(AUTH_ACTION_OAUTH_RETURN_TARGET, RETURN_TARGET)
        await flushPromises()
        expect(outcome).toHaveBeenCalledExactlyOnceWith({
          kind: 'canceled',
          message: '',
        })
        expect(navigate).toHaveBeenCalledExactlyOnceWith('/')
      } finally {
        stop()
      }
    } finally {
      unsubscribe()
    }
  })
})
